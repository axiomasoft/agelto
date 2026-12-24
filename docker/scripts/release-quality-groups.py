#!/usr/bin/env python3
"""Bind independently collected release samples to one candidate and fixture set."""

import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import xml.etree.ElementTree as ET


GROUPS = {
    'serial': [f'serial-{i}' for i in range(1, 6)],
    'profile': ['profile'],
    'coverage': ['coverage'],
    'random': [f'random-{seed}' for seed in (104729, 130363, 155921)],
}
SHARDS = {f'coverage-{i}': [f'coverage-{i}'] for i in range(1, 5)}
# Every sample is collected by its own job, so each one carries its own proof. Only the
# unsharded coverage group is a merge of the four shards and keeps one proof for the whole group.
SAMPLES = {sample: [sample] for group, samples in GROUPS.items() if group != 'coverage' for sample in samples}
WRITABLE_GROUPS = {'coverage': GROUPS['coverage'], **SAMPLES, **SHARDS}


def units(group):
    return [group] if group == 'coverage' else GROUPS[group]


def sha256(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def candidate():
    return subprocess.check_output(['git', 'rev-parse', 'HEAD'], text=True).strip()


def validate_samples(group, directory):
    for sample in WRITABLE_GROUPS[group]:
        duration = int((directory / f'{sample}.milliseconds').read_text().strip())
        cases = ET.parse(directory / f'{sample}.xml').getroot().findall('.//testcase')
        if (duration <= 0 or not cases or sum(int(case.get('assertions', '0')) for case in cases) <= 0
                or any(any(case.find(tag) is not None for tag in ('failure', 'error', 'skipped')) for case in cases)):
            raise ValueError(f'{sample} has no passing executed evidence')
    if group == 'coverage' and not (directory / 'coverage-clover.xml').is_file():
        raise ValueError('coverage report missing')
    if group in SHARDS and not (directory / f'{group}.php').is_file():
        raise ValueError(f'{group} serialized coverage missing')


def check_candidate(root):
    head = candidate()
    if subprocess.check_output(['git', 'status', '--porcelain', '--untracked-files=all'], text=True).strip():
        raise ValueError('release samples require a clean worktree')
    runtime = json.loads((root / 'docker/tests/process-core/runtime-inputs/metadata.json').read_text())
    if runtime.get('candidate_head') != head:
        raise ValueError('runtime candidate differs from checkout')
    return head, runtime


def write(group, directory, root):
    validate_samples(group, directory)
    head, runtime = check_candidate(root)
    proof = {
        'format': 'release-quality-group/v1', 'group': group, 'candidate': head,
        'samples': WRITABLE_GROUPS[group], 'dependencies': runtime['dependencies'],
        'manifest_sha256': sha256(root / 'tests/Fixtures/ProcessCore/manifest.json'),
        'runtime_inputs_sha256': sha256(root / 'tests/Fixtures/ProcessCore/runtime-inputs.json'),
    }
    (directory / f'provenance-{group}.json').write_text(json.dumps(proof, sort_keys=True, indent=2) + '\n')


def verify(directory, output, head, root, require_coverage_shards=False):
    runtime_inputs = root / 'tests/Fixtures/ProcessCore/runtime-inputs.json'
    baseline = (json.loads(runtime_inputs.read_text())['repositories'],
                sha256(root / 'tests/Fixtures/ProcessCore/manifest.json'), sha256(runtime_inputs))
    for group in GROUPS:
        for unit in units(group):
            unit_dir = directory / f'release-quality-group-{head}-{unit}'
            proof = json.loads((unit_dir / f'provenance-{unit}.json').read_text())
            if (proof.get('format') != 'release-quality-group/v1' or proof.get('group') != unit
                    or proof.get('candidate') != head or proof.get('samples') != WRITABLE_GROUPS[unit]):
                raise ValueError(f'{unit} has invalid candidate or sample provenance')
            identity = (proof['dependencies'], proof['manifest_sha256'], proof['runtime_inputs_sha256'])
            if identity != baseline:
                raise ValueError(f'{unit} has different dependencies or fixtures')
            validate_samples(unit, unit_dir)
            if unit == 'coverage':
                verify_coverage_shards(proof, unit_dir, directory, head, require_coverage_shards)
    output.mkdir(parents=True, exist_ok=False)
    for group in GROUPS:
        for unit in units(group):
            unit_dir = directory / f'release-quality-group-{head}-{unit}'
            names = [f'provenance-{unit}.json']
            for sample in WRITABLE_GROUPS[unit]:
                names.extend((f'{sample}.xml', f'{sample}.milliseconds', f'{sample}.txt'))
            if unit == 'coverage':
                names.append('coverage-clover.xml')
            for name in names:
                shutil.copyfile(unit_dir / name, output / name)


def verify_coverage_shards(proof, group_dir, directory, head, required):
    shards = proof.get('coverage_shards')
    if shards is None and required:
        raise ValueError('coverage shard provenance missing')
    if shards is None:
        return
    if not isinstance(shards, list) or [item.get('group') for item in shards] != list(SHARDS):
        raise ValueError('coverage shard provenance is incomplete')
    duration = 0
    for item in shards:
        name = item['group']
        shard = directory / f'release-quality-group-{head}-{name}'
        validate_samples(name, shard)
        files = {'junit_sha256': shard / f'{name}.xml', 'coverage_sha256': shard / f'{name}.php',
                 'duration_sha256': shard / f'{name}.milliseconds',
                 'provenance_sha256': shard / f'provenance-{name}.json'}
        if any(item.get(key) != sha256(path) for key, path in files.items()):
            raise ValueError(f'{name} evidence does not match merged provenance')
        duration += int((shard / f'{name}.milliseconds').read_text().strip())
    if duration != int((group_dir / 'coverage.milliseconds').read_text().strip()):
        raise ValueError('coverage shard durations do not sum to the sample time')


def main():
    root = Path.cwd()
    if sys.argv[1:] == ['preflight']:
        check_candidate(root)
    elif len(sys.argv) == 4 and sys.argv[1] == 'write' and sys.argv[2] in WRITABLE_GROUPS:
        write(sys.argv[2], Path(sys.argv[3]), root)
    elif len(sys.argv) in (4, 5) and sys.argv[1] == 'verify' and (len(sys.argv) == 4 or sys.argv[4] == '--require-coverage-shards'):
        verify(Path(sys.argv[2]), Path(sys.argv[3]), candidate(), root, require_coverage_shards=len(sys.argv) == 5)
    else:
        raise ValueError('usage: release-quality-groups.py preflight | write GROUP DIR | verify GROUP_DIR OUTPUT_DIR [--require-coverage-shards]')


if __name__ == '__main__':
    main()
