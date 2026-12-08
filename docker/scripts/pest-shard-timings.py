#!/usr/bin/env python3
"""Build tests/.pest/shards.json, the timing table Pest uses to balance shards, from JUnit reports.

Pest 5 splits a shard by class using these timings when the file exists and falls back to
round-robin when it does not. Feed this script the JUnit files of any green sharded run (the
`junit-shard-*` CI artifacts); the per-class sums are written in Pest's own file format.
"""

import argparse
import hashlib
import json
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path
import xml.etree.ElementTree as ET


def class_name(junit_name: str) -> str:
    """JUnit writes Pest classes as `P.Tests.Feature.FooTest`; Pest lists them as `Tests\\Feature\\FooTest`."""
    return junit_name.removeprefix('P.').replace('.', '\\')


def class_timings(reports: list[Path]) -> dict[str, float]:
    """Sum the cases of a class within one report; when several reports ran the same class, keep the slowest."""
    timings: dict[str, float] = {}
    for report in reports:
        per_report: dict[str, float] = defaultdict(float)
        for case in ET.parse(report).getroot().iter('testcase'):
            name = case.get('classname')
            if not name:
                raise ValueError(f'{report} has a test case without a class name')
            per_report[class_name(name)] += float(case.get('time', '0'))
        for name, seconds in per_report.items():
            timings[name] = max(timings.get(name, 0.0), seconds)
    if not timings:
        raise ValueError('the reports contain no test cases')
    return {name: round(seconds, 3) for name, seconds in sorted(timings.items())}


def shards_file(timings: dict[str, float], updated_at: datetime) -> str:
    # The checksum mirrors Pest's: md5 over the sorted class list, newline separated.
    checksum = hashlib.md5('\n'.join(sorted(timings)).encode()).hexdigest()
    return json.dumps({'timings': timings, 'checksum': checksum, 'updated_at': updated_at.isoformat(timespec='seconds')},
                      indent=4, ensure_ascii=False) + '\n'


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('reports', nargs='+', type=Path, help='JUnit XML files of one complete sharded run')
    parser.add_argument('--output', type=Path, default=Path('tests/.pest/shards.json'))
    arguments = parser.parse_args()
    timings = class_timings(arguments.reports)
    arguments.output.parent.mkdir(parents=True, exist_ok=True)
    arguments.output.write_text(shards_file(timings, datetime.now(timezone.utc)))
    print(f'{arguments.output}: {len(timings)} classes, {sum(timings.values()):.0f} s in total')


if __name__ == '__main__':
    main()
