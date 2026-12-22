#!/usr/bin/env python3
"""Build tests/.pest/shards.json, the timing table Pest uses to balance shards, from JUnit reports.

Pest 5 splits a shard by class using these timings when the file exists and falls back to
round-robin when it does not. Use separate JUnit inputs for routine CI and release coverage. Never seed the routine cache from coverage timings.
"""

import argparse
import hashlib
import json
import os
from math import isfinite
from statistics import median
from collections import defaultdict
from datetime import datetime, timezone
from pathlib import Path
import xml.etree.ElementTree as ET


def class_name(junit_name: str) -> str:
    """JUnit writes Pest classes as `P.Tests.Feature.FooTest`; Pest lists them as `Tests\\Feature\\FooTest`."""
    return junit_name.removeprefix('P.').replace('.', '\\')


def class_timings(reports: list[Path], *, verify_routine: bool = False) -> dict[str, float]:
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
            if verify_routine and name in timings:
                raise ValueError(f'{name} ran in more than one routine report')
            timings[name] = max(timings.get(name, 0.0), seconds)
    if not timings:
        raise ValueError('the reports contain no test cases')
    return {name: round(seconds, 3) for name, seconds in sorted(timings.items())}


def routine_classes(root: Path) -> set[str]:
    return {
        class_name('Tests.' + '.'.join(path.relative_to(root).with_suffix('').parts))
        for suite in ('Unit', 'Feature', 'Integration')
        for path in (root / suite).rglob('*Test.php')
        if not path.is_relative_to(root / 'Integration/Procurement/Load')
    }


def verify_classes(timings: dict[str, float], root: Path) -> None:
    """Load is a separate release suite. The other classes must run exactly once."""
    expected = routine_classes(root)
    missing, extra = expected - timings.keys(), timings.keys() - expected
    if missing or extra:
        raise ValueError(f'routine class mismatch: missing={sorted(missing)}, unexpected={sorted(extra)}')


def shards_file(timings: dict[str, float], updated_at: datetime) -> str:
    # The checksum mirrors Pest's: md5 over the sorted class list, newline separated.
    checksum = hashlib.md5('\n'.join(sorted(timings)).encode()).hexdigest()
    return json.dumps({'timings': timings, 'checksum': checksum, 'updated_at': updated_at.isoformat(timespec='seconds')},
                      indent=4, ensure_ascii=False) + '\n'


def prepare(cache: Path, output: Path, root: Path) -> None:
    """Give every worker identical input to Pest's longest-processing-time partitioner."""
    fallback_file = root / '.pest/routine.json'
    source = json.loads((cache if cache.is_file() else fallback_file).read_text())
    known = source['timings']
    if not known or not all(isfinite(weight) and weight >= 0 for weight in known.values()):
        raise ValueError('Invalid shard weights')
    fallback = median(known.values())
    weights = {name: known.get(name, fallback) for name in sorted(routine_classes(root))}
    verify_classes(weights, root)
    output.write_text(shards_file(weights, datetime.fromisoformat(source['updated_at'])))


def record_green(current: Path, output: Path, run: str, root: Path) -> None:
    """Only ci-gate publishes this cache. A rerun replaces its sample."""
    source = json.loads(current.read_text())
    weights = source['timings']
    verify_classes(weights, root)
    history = output.with_name('history.json')
    samples = json.loads(history.read_text()) if history.exists() else {}
    samples.pop(run, None)
    samples[run] = weights
    samples = dict(list(samples.items())[-3:])
    for sample in samples.values():
        if not sample or not all(isfinite(value) and value >= 0 for value in sample.values()):
            raise ValueError('Invalid green timings')
    if len(samples) == 3:
        weights = {name: median(sample[name] for sample in samples.values() if name in sample)
                   for name in weights}
    output.parent.mkdir(parents=True, exist_ok=True)
    history.write_text(json.dumps(samples))
    output.write_text(shards_file(weights, datetime.fromisoformat(source['updated_at'])))
    print(f'{len(samples)} green runs, {len(weights)} classes')


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('reports', nargs='*', type=Path, help='JUnit XML files of one complete sharded run')
    parser.add_argument('--record-green', type=Path, help='Record a verified main run after the gate')
    parser.add_argument('--prepare', type=Path, help='Use verified cached timings or the committed fallback')
    parser.add_argument('--verify-routine', action='store_true', help='Require one result per routine test class')
    parser.add_argument('--output', type=Path, default=Path('tests/.pest/shards.json'))
    arguments = parser.parse_args()
    if arguments.record_green:
        if arguments.prepare or arguments.verify_routine or arguments.reports:
            parser.error('--record-green requires a verified timings file')
        record_green(arguments.record_green, arguments.output, os.environ['GITHUB_RUN_ID'], Path('tests'))
        return
    if arguments.prepare:
        if arguments.verify_routine or arguments.reports:
            parser.error('--prepare cannot replace routine report verification')
        prepare(arguments.prepare, arguments.output, Path('tests'))
        return
    timings = class_timings(arguments.reports, verify_routine=arguments.verify_routine)
    if arguments.verify_routine:
        verify_classes(timings, Path('tests'))
    arguments.output.parent.mkdir(parents=True, exist_ok=True)
    arguments.output.write_text(shards_file(timings, datetime.now(timezone.utc)))
    print(f'{arguments.output}: {len(timings)} classes, {sum(timings.values()):.0f} s in total')


if __name__ == '__main__':
    main()
