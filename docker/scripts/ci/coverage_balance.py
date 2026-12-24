"""Model four coverage shards from JUnit only. Never write Pest weights or release evidence."""
import argparse
from collections import Counter
import json
from math import isfinite
from pathlib import Path
from statistics import median
import xml.etree.ElementTree as ET


def report(path):
    tests, seconds = Counter(), Counter()
    for case in ET.parse(path).iter('testcase'):
        cls = case.get('classname', '').removeprefix('P.')
        name = case.get('name')
        duration = float(case.get('time', 'nan'))
        if not cls or not name or not isfinite(duration) or duration < 0:
            raise ValueError(f'Invalid JUnit identity or duration in {path}')
        if any(case.find(tag) is not None for tag in ('failure', 'error', 'skipped')):
            raise ValueError(f'Non-passing test in {path}')
        tests[cls, name] += 1  # Dataset rows can share a name.
        seconds[cls] += duration
    if not tests:
        raise ValueError(f'Empty JUnit in {path}')
    return tests, seconds


def coverage(root):
    paths = sorted(root.rglob('coverage-[0-9]*.xml'), key=lambda p: p.name)
    if [p.name for p in paths] != [f'coverage-{i}.xml' for i in range(1, 5)]:
        raise ValueError('Expected exactly one JUnit per coverage shard')
    tests, seconds, totals = Counter(), Counter(), []
    for path in paths:
        cases, classes = report(path)
        if classes.keys() & seconds.keys():
            raise ValueError('Class split across coverage shards')
        tests.update(cases)
        seconds.update(classes)
        totals.append(sum(classes.values()))
    return tests, seconds, totals


def partition(classes, weights):
    """Longest processing time first. Break ties by class and shard number."""
    fallback = median(weights.values()) if weights else 1
    bins, cost = [[] for _ in range(4)], [0.0] * 4
    for cls in sorted(classes, key=lambda key: (-weights.get(key, fallback), key)):
        slot = cost.index(min(cost))
        bins[slot].append(cls)
        cost[slot] += weights.get(cls, fallback)
    return bins


def simulate(current, previous=None, serial=None):
    cases, actual, observed = coverage(current)
    if serial and report(serial)[0] != cases:
        raise ValueError('Coverage and serial test identities or multiplicities differ')
    weights = coverage(previous)[1] if previous else {}
    bins = partition(actual, weights)
    model = [sum(actual[cls] for cls in group) for group in bins]
    return dict(tests=cases.total(), classes=len(actual), new=len(actual.keys() - weights.keys()),
                removed=len(weights.keys() - actual.keys()), observed_seconds=observed,
                model_seconds=model, observed_max=max(observed), model_max=max(model),
                junit_sum=sum(observed))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('current', type=Path)
    parser.add_argument('--previous', type=Path, help='Earlier coverage JUnit directory, omit for equal weights')
    parser.add_argument('--serial', type=Path, help='Check identities against this serial JUnit file')
    print(json.dumps(simulate(**vars(parser.parse_args())), indent=2))
