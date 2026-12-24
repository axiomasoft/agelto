"""Compare two complete verification runs and a separate restore, without scoring empty replays as extra matches."""
import argparse
import csv
import json
import re
from pathlib import Path


def load(path, replay):
    rows = list(map(json.loads, path.read_text().splitlines()))
    end = rows.pop()
    indexed = {row['code']: row for row in rows}
    if end['replay'] != replay or len(indexed) != len(rows) or len(rows) != end['summary']['all']['files']:
        raise ValueError(f'Incomplete or duplicate records in {path}')
    return indexed


def verified_replay(row, replay):
    code = row['code']
    for outcome in (row, replay):
        if type(outcome.get('restored')) is not bool or type(outcome.get('private_bytes', False)) is not bool:
            raise ValueError(f'{code} invalid restoration flag')
        if outcome['restored'] and outcome.get('private_bytes'):
            raise ValueError(f'{code} ambiguous recovery source')
    if row['restored'] != replay['restored'] or row.get('private_bytes') != replay.get('private_bytes'):
        raise ValueError(f'{code} recovery source mismatch')
    if not row['restored'] and not row.get('private_bytes'):
        return False
    if row.get('analysis_same') is not True or row.get('batches_same', True) is not True:
        raise ValueError(f'{code} local mismatch')
    digest = row.get('analysis_digest')
    if not isinstance(digest, str) or not re.fullmatch('[a-f0-9]{64}', digest) or digest != replay.get('analysis_digest'):
        raise ValueError(f'{code} digest mismatch')
    if type(row.get('positions')) is not int or row['positions'] < 0 or row['positions'] != replay.get('positions'):
        raise ValueError(f'{code} position count mismatch')
    return True


def compare(old, new, restored, additions):
    if (old.keys() | additions.keys()) != new.keys() or old.keys() & additions.keys() or new.keys() != restored.keys():
        raise ValueError('Input sets differ')
    metrics = ['positions', 'resources', 'matched_names', 'matched_resources', 'numbers', 'units', 'mapped', 'unmapped']
    groups = {}
    for code, row in new.items():
        previous = old.get(code)
        replay = restored[code]
        for field in ('detected', 'source_bytes', 'gold_positions', 'gold_numbers', 'gold_resources', 'gold_units'):
            if previous and str(row.get(field, '')) != previous[field]:
                raise ValueError(f'{code} changed {field}')
        if not (row.get('verified') and row.get('db_read') and replay.get('db_read')) or row['restored'] != replay['restored']:
            raise ValueError(f"{code} failed verification: {row.get('gaps')} / {replay.get('gaps')}")
        if verified_replay(row, replay):
            for field in metrics[:-2]:
                if row.get(field) != replay.get(field):
                    raise ValueError(f'{code} replay mismatch for {field}')
        if 'gold_positions' in row:
            # Preserve phase3 strict order and ownership. An insertion can shift later matches.
            tp = row['matched_names']
            row['false_positions'] = row['positions'] - tp
            row['missed_positions'] = row['gold_positions'] - tp
            row['precision'] = round(tp / row['positions'], 6) if row['positions'] else None
            row['recall'] = round(tp / row['gold_positions'], 6) if row['gold_positions'] else None
        row['restore_ms'] = replay['elapsed_ms']
        row['split'] = previous['split'] if previous else additions[code]
        row['cohort'] = 'baseline' if previous else 'synthetic'
        row['restore_digest_same'] = True if row['restored'] else None
        if row.get('private_bytes'):
            row['private_digest_same'] = True
            row['private_nonempty'] = row['positions'] > 0
        row.update(row.pop('page_status', {}))
        row['gaps'] = '|'.join(row['gaps'])
        for field in metrics:
            if previous and field in row:
                row['delta_' + field] = row[field] - int(previous[field])
        for group in ['all', row['detected'], *filter(None, row['split'].split('/'))]:
            groups.setdefault(row['cohort'] + '/' + group, []).append(row)
            groups.setdefault(group, []).append(row)
    for group, rows in groups.items():
        gold = [r for r in rows if 'gold_positions' in r]
        if not gold:
            continue
        def score(field, expected):
            total = sum(r[field] for r in gold)
            delta = sum(r['delta_' + field] for r in gold) if all('delta_' + field in r for r in gold) else None
            if delta is None:
                return f"{total}/{sum(r[expected] for r in gold)}"
            return f"{total}/{sum(r[expected] for r in gold)} ({delta:+})"
        tp = sum(r['matched_names'] for r in gold)
        fp = sum(r['false_positions'] for r in gold)
        fn = sum(r['missed_positions'] for r in gold)
        print(group, f'TP={tp} FP={fp} FN={fn}', len(gold), sum(r['positions'] == 0 for r in gold), score('matched_names', 'gold_positions'),
              score('numbers', 'gold_numbers'), score('matched_resources', 'gold_resources'), score('units', 'gold_units'))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for arg in ('baseline', 'measurement', 'restore', 'output'):
        parser.add_argument(arg, type=Path)
    parser.add_argument('--corpus', type=Path, help='Require the full manifest, including new synthetic families')
    args = parser.parse_args()
    with args.baseline.open() as source:
        reader = csv.DictReader(source)
        fields = reader.fieldnames
        originals = list(reader)
    baseline = {row['code']: row for row in originals}
    if len(originals) != len(baseline) or args.output.resolve() in {
        path.resolve() for path in (args.baseline, args.measurement, args.restore)
    }:
        parser.error('Duplicate baseline or output would overwrite an input')
    results = load(args.measurement, False)
    additions = {}
    if args.corpus:
        fixtures = json.loads((args.corpus / 'manifest.json').read_text())['fixtures']
        splits = json.loads((args.corpus / 'eval-splits.json').read_text())
        if {f['code'] for f in fixtures} != results.keys() or len(fixtures) != len(results):
            parser.error('Incomplete corpus')
        for fixture in fixtures:
            code = fixture['code']
            split = '/'.join(key for key in ('tune', 'holdout', 'hard') if code in splits[key])
            if code not in baseline:
                if 'SYNTHETIC' not in fixture['quirks'] or results[code]['source_bytes'] != fixture['size_bytes']:
                    parser.error(f'Unexpected addition {code}')
                additions[code] = split
            elif baseline[code]['split'] != split:
                parser.error(f'Changed split {code}')
    compare(baseline, results, load(args.restore, True), additions)
    fields.extend(sorted(set().union(*results.values()) - set(fields) - {'analysis_digest'}))
    with args.output.open('w', newline='') as output:
        writer = csv.DictWriter(output, fieldnames=fields, lineterminator='\n', extrasaction='ignore')
        writer.writeheader()
        writer.writerows(results.values())
