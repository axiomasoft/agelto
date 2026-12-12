"""Compare complete pre/post Pest JUnit runs for a batch of test moves."""
import argparse
import json
from pathlib import Path
import xml.etree.ElementTree as ET

MAP = Path(__file__).resolve().parents[3] / "tests/Fixtures/ProcessCore/platforms-move-map.json"


def pest_class(file):
    return file[:-4].replace("/", ".").replace("tests.", "Tests.", 1)


def collect(reports, aliases, forbidden):
    cases = {}
    seen = set()
    for report in reports:
        for case in ET.parse(report).iter("testcase"):
            raw = case.get("file", "").split("::", 1)[0].replace("\\", "/")
            file = "tests/" + raw.rsplit("/tests/", 1)[1] if "/tests/" in raw else raw
            if file in forbidden:
                raise ValueError(f"{report}: unexpected path {file}")
            if file not in aliases:
                continue
            seen.add(file)
            name = case.get("name")
            classname = case.get("classname")
            assertions = case.get("assertions", "")
            if not name or not classname or not assertions.isdecimal():
                raise ValueError(f"{report}: incomplete testcase in {file}")
            if any(case.find(tag) is not None for tag in ("failure", "error", "skipped")):
                raise ValueError(f"{report}: nonpassing {file}::{name}")
            target = aliases[file]
            if classname in (pest_class(file), "P."+pest_class(file)):
                classname = classname.removesuffix(pest_class(file)) + pest_class(target)
            key = (target, classname, name)
            if key in cases:
                raise ValueError(f"{report}: duplicate {key}")
            cases[key] = int(assertions)
    missing = aliases.keys() - seen
    if missing:
        raise ValueError(f"{len(missing)} files absent from JUnit: {sorted(missing)[:10]}")
    return cases


def compare(before, after, moves):
    aliases = {move["old"]: move["new"] for move in moves}
    targets = {path: path for path in aliases.values()}
    if not aliases or len(aliases) != len(moves) or len(targets) != len(moves) or aliases.keys() & targets.keys():
        raise ValueError("expected nonempty one-to-one moves without chains")
    original = collect(before, aliases, targets)
    current = collect(after, targets, aliases)
    if original != current:
        changed = sorted(key for key in original.keys() | current.keys() if original.get(key) != current.get(key))
        examples = [(key, original.get(key), current.get(key)) for key in changed[:10]]
        raise ValueError(f"{len(changed)} scenario differences (before, after): {examples}")
    if not sum(current.values()):
        raise ValueError("no assertions")
    return {"files": len(aliases), "cases": len(current), "assertions": sum(current.values())}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--before", type=Path, nargs="+", required=True)
    parser.add_argument("--after", type=Path, nargs="+", required=True)
    args = parser.parse_args()
    batch = [m for m in json.loads(MAP.read_text())["moves"] if m.get("batch") == "domain-layout"]
    try:
        print(json.dumps(compare(args.before, args.after, batch)))
    except (ValueError, OSError, ET.ParseError) as error:
        parser.error(str(error))
