#!/usr/bin/env python3
"""Flaky-test report from the JUnit artifacts CI already uploads.

A test is *flaky* when it both passed and failed on the same commit: re-runs of a CI job
(`gh run rerun --failed`) and repeated runs on one SHA execute identical code, so a different
outcome can only come from the test or its environment. Tests that failed on some commits and
passed on others are listed separately as *unstable*: code changed between those runs, so they
are candidates to look at, not proof.

The suite runs without retries, so every failure in a report is a real execution; this script
only reads results and never re-runs anything.

    flaky-report.py collect --repo owner/name --workflow ci.yml --runs 30 --out DIR
    flaky-report.py analyze DIR [--summary FILE] [--json FILE]

`collect` needs GITHUB_TOKEN with actions:read. `analyze` works offline on a directory laid out
as DIR/<artifact-id>/meta.json plus the unpacked artifact.
"""

import argparse
import io
import json
import os
import re
import shutil
import stat
import sys
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
import zipfile
from collections import defaultdict
from dataclasses import dataclass, field
from enum import Enum
from pathlib import Path

API = "https://api.github.com"
# Artifacts of jobs that run the PHP suites without retries (tests shards and the fault suite).
DEFAULT_PREFIXES = ("junit-shard-", "junit-unit-", "junit-docs-", "junit-kit-", "faults-")


class Outcome(str, Enum):
    PASSED = "passed"
    FAILED = "failed"
    SKIPPED = "skipped"


@dataclass
class TestHistory:
    """Outcomes of one test, keyed by commit SHA, each with the artifacts that observed it."""

    by_sha: dict[str, dict[Outcome, list[int]]] = field(default_factory=lambda: defaultdict(lambda: defaultdict(list)))

    def record(self, sha: str, outcome: Outcome, artifact_id: int) -> None:
        self.by_sha[sha][outcome].append(artifact_id)

    def flaky_shas(self) -> list[str]:
        return sorted(sha for sha, outcomes in self.by_sha.items()
                      if outcomes.get(Outcome.PASSED) and outcomes.get(Outcome.FAILED))

    def failed_shas(self) -> list[str]:
        return sorted(sha for sha, outcomes in self.by_sha.items() if outcomes.get(Outcome.FAILED))

    def passed_shas(self) -> list[str]:
        return sorted(sha for sha, outcomes in self.by_sha.items() if outcomes.get(Outcome.PASSED))


def testcase_outcome(case: ET.Element) -> Outcome:
    if case.find("failure") is not None or case.find("error") is not None:
        return Outcome.FAILED
    if case.find("skipped") is not None:
        return Outcome.SKIPPED
    return Outcome.PASSED


def testcase_id(case: ET.Element) -> str:
    # Pest writes "path/to/FileTest.php::test name" into `file`; PHPUnit classes use class::name.
    return case.get("file") or f"{case.get('classname', '')}::{case.get('name', '')}"


def analyze(root: Path) -> dict:
    histories: dict[str, TestHistory] = defaultdict(TestHistory)
    artifacts = []
    for meta_path in sorted(root.glob("*/meta.json")):
        meta = json.loads(meta_path.read_text())
        reports = sorted(meta_path.parent.rglob("junit*.xml"))
        artifacts.append({**meta, "reports": len(reports)})
        for report in reports:
            try:
                tree = ET.parse(report)
            except ET.ParseError as exc:
                raise ValueError(f"Malformed JUnit XML in {report}: {exc}") from exc
            for case in tree.iter("testcase"):
                histories[testcase_id(case)].record(meta["head_sha"], testcase_outcome(case), meta["artifact_id"])

    flaky = []
    unstable = []
    for test, history in sorted(histories.items()):
        if shas := history.flaky_shas():
            flaky.append({"test": test, "shas": shas,
                          "failed_artifacts": sorted({a for sha in shas for a in history.by_sha[sha][Outcome.FAILED]})})
        elif history.failed_shas() and history.passed_shas():
            unstable.append({"test": test, "failed_shas": history.failed_shas(), "passed_shas": len(history.passed_shas())})
    return {
        "artifacts": len(artifacts),
        "commits": len({a["head_sha"] for a in artifacts}),
        "runs": len({a["run_id"] for a in artifacts}),
        "tests": len(histories),
        "flaky": flaky,
        "unstable": unstable,
    }


def markdown(report: dict) -> str:
    lines = [
        "## Flaky-test report",
        "",
        f"{report['tests']} tests in {report['artifacts']} JUnit artifacts from {report['runs']} runs "
        f"on {report['commits']} commits.",
        "",
        f"### Flaky: passed and failed on the same commit ({len(report['flaky'])})",
    ]
    lines += [f"- `{item['test']}` — commits {', '.join(sha[:7] for sha in item['shas'])}"
              for item in report["flaky"]] or ["- none"]
    lines += ["", f"### Unstable: failed on some commits, passed on others ({len(report['unstable'])})"]
    lines += [f"- `{item['test']}` — failed on {', '.join(sha[:7] for sha in item['failed_shas'])}, "
              f"passed on {item['passed_shas']} commit(s)" for item in report["unstable"]] or ["- none"]
    return "\n".join(lines) + "\n"


MAX_ARCHIVE_BYTES = 128 * 1024 * 1024
MAX_MEMBER_BYTES = 32 * 1024 * 1024
MAX_TOTAL_EXTRACTED_BYTES = 256 * 1024 * 1024
REPO_RE = re.compile(r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$")


def _read_bounded(stream, max_bytes: int, label: str) -> bytes:
    data = stream.read(max_bytes + 1)
    if len(data) > max_bytes:
        raise ValueError(f"{label} exceeds maximum allowed size ({max_bytes} bytes)")
    return data


def api(path: str, token: str) -> urllib.request.Request:
    if path.startswith("https://"):
        parsed = urllib.parse.urlparse(path)
        if parsed.netloc != "api.github.com":
            raise ValueError(f"Refusing to send GitHub token to unexpected host: {parsed.netloc}")
        url = path
    else:
        url = API + path
    request = urllib.request.Request(url)
    request.add_header("Accept", "application/vnd.github+json")
    request.add_header("X-GitHub-Api-Version", "2022-11-28")
    # Unredirected: the artifact download redirects to signed blob storage, which must not get the token.
    request.add_unredirected_header("Authorization", f"Bearer {token}")
    return request


def get_json(path: str, token: str) -> dict:
    with urllib.request.urlopen(api(path, token), timeout=60) as response:
        return json.load(response)


def collect(repo: str, workflow: str, branch: str | None, runs: int, prefixes: tuple[str, ...], out: Path, token: str) -> int:
    if not REPO_RE.fullmatch(repo):
        raise ValueError(f"Invalid repository identifier: {repo!r}")
    query = {"status": "completed", "per_page": str(min(runs, 100))}
    if branch:
        query["branch"] = branch
    listing = get_json(f"/repos/{repo}/actions/workflows/{urllib.parse.quote(workflow)}/runs?"
                       + urllib.parse.urlencode(query), token)
    stored = 0
    for run in listing["workflow_runs"][:runs]:
        artifacts_list = []
        page_num = 1
        while True:
            page = get_json(
                f"/repos/{repo}/actions/runs/{run['id']}/artifacts?per_page=100&page={page_num}",
                token,
            )
            batch = page.get("artifacts") or []
            artifacts_list.extend(batch)
            total_count = page.get("total_count")
            if len(batch) < 100 or (isinstance(total_count, int) and len(artifacts_list) >= total_count):
                break
            page_num += 1
        for artifact in artifacts_list:
            if artifact["expired"] or not artifact["name"].startswith(prefixes):
                continue
            target = out / str(artifact["id"])
            if target.exists():
                continue
            with urllib.request.urlopen(api(artifact["archive_download_url"], token), timeout=300) as response:
                payload = _read_bounded(response, MAX_ARCHIVE_BYTES, f"artifact {artifact['id']}")
            staging = out / f".tmp-{artifact['id']}-{os.getpid()}"
            if staging.exists():
                shutil.rmtree(staging)
            try:
                staging.mkdir(parents=True)
                with zipfile.ZipFile(io.BytesIO(payload)) as archive:
                    total_extracted = 0
                    # Keep only regular JUnit XML reports; reject symlinks, traversal and oversized members.
                    for info in archive.infolist():
                        rel = Path(info.filename)
                        if info.is_dir() or not (rel.name.startswith("junit") and rel.name.endswith(".xml")):
                            continue
                        if rel.is_absolute() or ".." in rel.parts:
                            continue
                        mode = info.external_attr >> 16
                        if stat.S_ISLNK(mode):
                            continue
                        if info.file_size > MAX_MEMBER_BYTES:
                            raise ValueError(f"JUnit member {info.filename} exceeds {MAX_MEMBER_BYTES} bytes")
                        if total_extracted + info.file_size > MAX_TOTAL_EXTRACTED_BYTES:
                            raise ValueError(
                                f"Artifact {artifact['id']} total extracted JUnit size exceeds {MAX_TOTAL_EXTRACTED_BYTES} bytes"
                            )
                        dest = staging / rel
                        dest.parent.mkdir(parents=True, exist_ok=True)
                        with archive.open(info, "r") as src:
                            remaining = MAX_TOTAL_EXTRACTED_BYTES - total_extracted
                            member_bytes = _read_bounded(src, min(MAX_MEMBER_BYTES, remaining), info.filename)
                            total_extracted += len(member_bytes)
                            dest.write_bytes(member_bytes)
                (staging / "meta.json").write_text(json.dumps({
                    "artifact_id": artifact["id"], "name": artifact["name"], "run_id": run["id"],
                    "run_attempt": run.get("run_attempt"), "head_sha": run["head_sha"],
                    "head_branch": run["head_branch"], "created_at": artifact["created_at"],
                }, indent=2))
                staging.rename(target)
                stored += 1
            except Exception:
                shutil.rmtree(staging, ignore_errors=True)
                raise
    return stored


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command", required=True)
    collect_parser = commands.add_parser("collect")
    collect_parser.add_argument("--repo", required=True)
    collect_parser.add_argument("--workflow", default="ci.yml")
    collect_parser.add_argument("--branch")
    collect_parser.add_argument("--runs", type=int, default=30)
    collect_parser.add_argument("--prefix", action="append", dest="prefixes")
    collect_parser.add_argument("--out", type=Path, required=True)
    analyze_parser = commands.add_parser("analyze")
    analyze_parser.add_argument("root", type=Path)
    analyze_parser.add_argument("--summary", type=Path)
    analyze_parser.add_argument("--json", type=Path)
    args = parser.parse_args(argv)

    if args.command == "collect":
        token = os.environ.get("GITHUB_TOKEN", "")
        if not token:
            parser.error("GITHUB_TOKEN is required for collect")
        if not 1 <= args.runs <= 100:
            parser.error("--runs must be between 1 and 100")
        args.out.mkdir(parents=True, exist_ok=True)
        stored = collect(args.repo, args.workflow, args.branch, args.runs,
                         tuple(args.prefixes or DEFAULT_PREFIXES), args.out, token)
        print(f"stored {stored} JUnit artifacts in {args.out}")
        return 0

    report = analyze(args.root)
    if report["artifacts"] == 0:
        print("No JUnit artifacts to analyze", file=sys.stderr)
        return 1
    text = markdown(report)
    print(text)
    if args.summary:
        with args.summary.open("a") as summary:
            summary.write(text)
    if args.json:
        args.json.write_text(json.dumps(report, indent=2, ensure_ascii=False) + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
