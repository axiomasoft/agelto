#!/usr/bin/env python3
"""Targeted mutation testing of the profiles in tests/mutation-profiles.json on the Process Core rig.

Runs on demand only (.github/workflows/deep-checks.yml). A profile names a few critical classes and
the unit tests that pin them; `pest --mutate` changes each class and re-runs those tests once per
mutant. pest-plugin-mutate 5.x counts a mutant as killed whenever the child run exits non-zero, so a
broken child (missing temp folder, failing bootstrap, unknown option) reports a false 100%. The guards
below therefore fail the run instead of publishing a score nobody can trust:

  * the selected tests pass on their own first, so a red suite cannot "kill" every mutant;
  * Pest runs serially: its --parallel mutation mode is broken (pestphp/pest#1937);
  * the plugin's temp folder exists (5.0.2 writes mutated sources there but never creates it);
  * the run prints no PHP fatal or write failure and visits every listed class with at least one mutant.

    mutation-run.py PROFILE [--summary FILE]

Needs a running rig (`make core-test-up`). Evidence goes to storage/app/testing/process-core/reports.
"""

import argparse
import datetime
import importlib.util
import json
import re
import sys
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PROFILES = ROOT / "tests/mutation-profiles.json"
PROFILES_FORMAT = "mutation-profiles/v1"
# The plugin resolves this relative to its own src/ (Mutation::TMP_FOLDER) and does not create it.
PLUGIN_TEMP = "vendor/pestphp/pest-plugin-mutate/.temp/mutations"
COVERAGE_PHP = "vendor/pestphp/pest/.temp/coverage.php"
BUDGET_SECONDS = 2400
PCOV = ["-d", "pcov.enabled=1", "-d", "pcov.directory=/var/www/html",
        "-d", "pcov.exclude=~/(?:vendor/(?!axiomasoft/controllm-core/src/)|storage/|node_modules/)~"]
BROKEN_CHILD_MARKERS = ("Fatal error", "Failed to open stream", "ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА")
CONTROL_SOURCES = "vendor/axiomasoft/controllm-core/src/"
NAMESPACE_ROOTS = {"App\\": "app/", "ControLlm\\": CONTROL_SOURCES}


class MutationRunError(RuntimeError):
    pass


@dataclass(frozen=True)
class Profile:
    name: str
    classes: tuple[str, ...]
    tests: tuple[str, ...]
    min_score: float | None


@dataclass(frozen=True)
class Outcome:
    counts: dict[str, int]
    score: float

    @property
    def total(self) -> int:
        return sum(self.counts.values())


def load_profile(name: str, path: Path = PROFILES) -> Profile:
    document = json.loads(path.read_text())
    if document.get("format") != PROFILES_FORMAT:
        raise MutationRunError(f"{path.name}: expected format {PROFILES_FORMAT}")
    raw = document["profiles"].get(name)
    if raw is None:
        raise MutationRunError(f"unknown mutation profile {name!r}; known: {', '.join(sorted(document['profiles']))}")
    profile = Profile(name, tuple(raw["classes"]), tuple(raw["tests"]), raw["min_score"])
    if not profile.classes or not profile.tests:
        raise MutationRunError(f"profile {name!r} needs classes and tests")
    for test in profile.tests:
        if not (path.parent.parent / test).is_file():
            raise MutationRunError(f"profile {name!r}: test file {test} does not exist")
    for cls in profile.classes:
        if not (path.parent.parent / class_path(cls)).is_file():
            raise MutationRunError(f"profile {name!r}: class {cls} has no source file {class_path(cls)}")
    return profile


def class_path(cls: str) -> str:
    if not re.fullmatch(r"[a-zA-Z_]\w*(?:\\[a-zA-Z_]\w*)+", cls):
        raise MutationRunError("invalid PHP class name")
    for prefix, folder in NAMESPACE_ROOTS.items():
        if cls.startswith(prefix):
            return folder + cls.removeprefix(prefix).replace("\\", "/") + ".php"
    raise MutationRunError(f"{cls} is outside the mutated namespaces {sorted(NAMESPACE_ROOTS)}")


def mutate_command(profile: Profile) -> list[str]:
    roots = sorted({folder for prefix, folder in NAMESPACE_ROOTS.items()
                    if any(cls.startswith(prefix) for cls in profile.classes)})
    filters = ["--coverage-filter=" + folder for folder in roots]
    return ["php", "-d", "memory_limit=1G", *PCOV, "./vendor/bin/pest", "--no-tia", "--mutate", "--covered-only",
            "--coverage-php=" + COVERAGE_PHP, "--path=" + ",".join(roots), *filters,
            "--class=" + ",".join(profile.classes), *profile.tests]


def parse_outcome(output: str) -> Outcome:
    # Pest prints e.g. "Mutations: 2 escaped, 3 untested, 36 tested" and "Score: 92.68%", with ANSI codes.
    plain = re.sub(r"\x1b\[[0-9;]*[A-Za-z]", "", output)
    summary = re.search(r"Mutations:\s*((?:\d+ [a-z]+(?:, )?)+)", plain)
    score = re.search(r"Score:\s*([0-9]+(?:\.[0-9]+)?)%", plain)
    if summary is None or score is None:
        raise MutationRunError("pest --mutate printed no mutation summary")
    counts = {kind: int(number) for number, kind in re.findall(r"(\d+) ([a-z]+)", summary.group(1))}
    return Outcome(counts, float(score.group(1)))


def verify(profile: Profile, exit_code: int, output: str) -> Outcome:
    problems = [f"pest --mutate exited {exit_code}"] if exit_code != 0 else []
    problems += [f"output contains {marker!r}: a mutant child run broke" for marker in BROKEN_CHILD_MARKERS
                 if marker in output]
    problems += [f"{cls} was never mutated" for cls in profile.classes if class_path(cls) not in output]
    outcome = parse_outcome(output)
    if outcome.total == 0:
        problems.append("no mutants were generated")
    if profile.min_score is not None and outcome.score < profile.min_score:
        problems.append(f"score {outcome.score:.2f}% is below the profile floor {profile.min_score:.2f}%")
    if problems:
        raise MutationRunError("; ".join(problems))
    return outcome


def summary_line(profile: Profile, outcome: Outcome) -> str:
    counts = ", ".join(f"{n} {kind}" for kind, n in sorted(outcome.counts.items()))
    floor = "none" if profile.min_score is None else f"{profile.min_score:.2f}%"
    return f"| {profile.name} | {outcome.score:.2f}% | {counts} | {floor} |"


def load_rig():
    spec = importlib.util.spec_from_file_location("rig", ROOT / "docker/tests/process-core/rig.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def run_profile(rig, profile: Profile, summary: Path | None) -> int:
    with rig.project_lock():
        rig.verify_composer_install()
        rig.identity()
        rig.prepare_runtime()
        folder = rig.REPORTS / ("mutation-" + profile.name + "-"
                                + datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%SZ"))
        folder.mkdir()
        rig.compose("exec", "-T", "app", "mkdir", "-p", PLUGIN_TEMP)
        rig.compose("exec", "-T", "app", "rm", "-f", COVERAGE_PHP)
        bounded = ["timeout", "--kill-after=30", str(BUDGET_SECONDS)]
        plain = rig.compose("exec", "-T", "app", *bounded, "php", "-d", "memory_limit=1G", "./vendor/bin/pest",
                            "--no-tia", *profile.tests, check=False)
        (folder / "plain.log").write_text(plain.stdout + plain.stderr)
        if plain.returncode != 0:
            raise MutationRunError(f"the profile tests fail without mutations (exit {plain.returncode}); see plain.log")
        mutated = rig.compose("exec", "-T", "app", *bounded, *mutate_command(profile), check=False)
        output = mutated.stdout + mutated.stderr
        (folder / "mutate.log").write_text(output)
        outcome = verify(profile, mutated.returncode, output)
        (folder / "result.json").write_text(json.dumps(
            {"profile": profile.name, "score": outcome.score, "counts": outcome.counts,
             "min_score": profile.min_score}, indent=2) + "\n")
    if summary is not None:
        with summary.open("a") as handle:
            handle.write("| Profile | Score | Mutants | Floor |\n|---|---|---|---|\n"
                         + summary_line(profile, outcome) + "\n")
    print(summary_line(profile, outcome))
    return 0


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("profile")
    parser.add_argument("--summary", type=Path)
    arguments = parser.parse_args(argv)
    rig = load_rig()
    try:
        return run_profile(rig, load_profile(arguments.profile), arguments.summary)
    except (MutationRunError, rig.GuardError) as failure:
        print(f"mutation-run: {failure}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
