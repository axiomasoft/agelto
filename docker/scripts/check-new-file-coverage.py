#!/usr/bin/env python3
"""Fail CI when newly added app/**/*.php files have zero executed lines in Clover."""

from __future__ import annotations

import argparse
import json
from pathlib import Path
import sys
import xml.etree.ElementTree as ET


def normalize_path(raw: str, app_root: str | None = None) -> str:
    value = raw.replace("\\", "/")
    if value.startswith("/var/www/html/"):
        return value.removeprefix("/var/www/html/")
    if app_root:
        prefix = app_root.rstrip("/") + "/"
        if value.startswith(prefix):
            return value.removeprefix(prefix)
    cwd_prefix = str(Path.cwd()).rstrip("/") + "/"
    if value.startswith(cwd_prefix):
        return value.removeprefix(cwd_prefix)
    return value.removeprefix("./")


def parse_clover(clover_path: Path, app_root: str | None = None) -> dict[str, tuple[int, int]]:
    root = ET.parse(clover_path).getroot()
    stats: dict[str, tuple[int, int]] = {}
    for file_node in root.findall(".//file"):
        name = normalize_path(file_node.attrib.get("name", ""), app_root)
        metrics = file_node.find("./metrics")
        if metrics is None:
            continue
        statements = int(metrics.attrib["statements"])
        covered = int(metrics.attrib["coveredstatements"])
        if name in stats or not 0 <= covered <= statements:
            raise ValueError(f"Invalid or duplicate Clover metrics for {name}")
        stats[name] = (covered, statements)
    return stats


def evaluate(
    clover_path: Path,
    files: list[str],
    expected_sha: str,
    provenance_path: Path,
    *,
    base_missing: bool = False,
    app_root: str | None = None,
) -> tuple[bool, list[dict[str, object]], str]:
    if base_missing:
        return False, [], "Comparison base SHA is unavailable; cannot prove new app/**/*.php files are covered."
    if not files:
        return True, [], "No new app/**/*.php files in this change (pure renames and deletions excluded)."
    if not provenance_path.is_file():
        return False, [], f"Coverage provenance file missing: {provenance_path}"
    provenance = json.loads(provenance_path.read_text(encoding="utf-8"))
    actual_sha = provenance.get("candidate")
    if actual_sha != expected_sha:
        return False, [], f"Coverage provenance SHA mismatch: expected {expected_sha}, got {actual_sha}"
    if not clover_path.is_file():
        return False, [], f"Clover coverage report missing: {clover_path}"

    try:
        clover = parse_clover(clover_path, app_root=app_root)
    except (ValueError, KeyError, ET.ParseError) as exc:
        return False, [], f"Invalid Clover report: {exc}"
    rows: list[dict[str, object]] = []
    failed = False
    for raw_file in sorted(dict.fromkeys(files)):
        rel = normalize_path(raw_file, app_root)
        if rel not in clover:
            failed = True
            rows.append({
                "path": rel,
                "covered": 0,
                "statements": 0,
                "status": "missing_from_report",
                "reason": "missing coverage data in Clover report",
            })
            continue
        covered, statements = clover[rel]
        if statements == 0:
            rows.append({
                "path": rel,
                "covered": 0,
                "statements": 0,
                "status": "no_executable_statements",
                "reason": "declaration-only file (0 executable statements)",
            })
        elif covered > 0:
            rows.append({
                "path": rel,
                "covered": covered,
                "statements": statements,
                "status": "covered",
                "reason": "ok",
            })
        else:
            failed = True
            rows.append({
                "path": rel,
                "covered": 0,
                "statements": statements,
                "status": "uncovered",
                "reason": "0 executed statements in new app PHP file",
            })
    return not failed, rows, ""


def format_report(ok: bool, rows: list[dict[str, object]], note: str) -> str:
    lines = ["### New app PHP file coverage"]
    if note:
        lines.append(note)
    if rows:
        lines.append("")
        lines.append("| File | Covered / Executable | Status | Reason |")
        lines.append("| --- | --- | --- | --- |")
        for row in rows:
            path = str(row["path"]).replace("|", r"\|").replace("\n", r"\n").replace("\r", r"\r").replace("\x60", "%60")
            lines.append(
                f"| `{path}` | {row['covered']} / {row['statements']} | `{row['status']}` | {row['reason']} |"
            )
    if not ok:
        lines.append("")
        lines.append(
            "Local repeat: run the covering test with PCOV (`php -d pcov.enabled=1 ./vendor/bin/pest --no-tia --coverage-clover=clover.xml <test>`) "
            "and verify via `python3 docker/scripts/check-new-file-coverage.py`."
        )
    return "\n".join(lines) + "\n"


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--clover", type=Path, required=True)
    parser.add_argument("--files-json", required=True)
    parser.add_argument("--expected-sha", required=True)
    parser.add_argument("--provenance", type=Path, required=True)
    parser.add_argument("--summary", type=Path)
    parser.add_argument("--app-root")
    parser.add_argument("--base-missing", action="store_true")
    args = parser.parse_args(argv)

    try:
        files = json.loads(args.files_json)
    except json.JSONDecodeError as exc:
        print(f"Invalid --files-json: {exc}", file=sys.stderr)
        return 1
    if not isinstance(files, list) or not all(isinstance(item, str) for item in files):
        print("--files-json must be a JSON list of file paths", file=sys.stderr)
        return 1

    ok, rows, note = evaluate(
        clover_path=args.clover,
        files=files,
        expected_sha=args.expected_sha,
        provenance_path=args.provenance,
        base_missing=args.base_missing,
        app_root=args.app_root,
    )
    report = format_report(ok, rows, note)
    print(report, end="")
    if args.summary:
        with args.summary.open("a", encoding="utf-8") as handle:
            handle.write(report + "\n")
    return 0 if ok else 1


if __name__ == "__main__":
    raise SystemExit(main())
