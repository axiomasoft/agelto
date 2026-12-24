"""Publish only categorical and numeric fields of a completed review. No raw metadata or hashes."""
import argparse
import csv
import hashlib
import json
from pathlib import Path
import re
import sys

METADATA = 'rank id family fmt category signals copies score reason novelty origin confidence size'.split()
RECEIPT = 'parent status attempts http bytes same_size same_sha same_name decision duplicate similar'.split()
MEASURES = ('pages empty_text_pages rotated sheets hidden hidden_rows cells formulas uncached merges tables '
            'embeddings external_link_parts entries nested_archives positions chapters pixels words material_rows matched_image matched_checkout').split()
FIELDS = METADATA + RECEIPT + ['detected', 'detail'] + MEASURES + ['action', 'basis']


def verdict(row):
    decision = row['decision']
    if decision == 'not_requested':
        return 'defer', 'not_sent'
    if decision in ('similar_template', 'in_corpus', 'duplicate'):
        return 'exclude', decision
    if decision == 'needs_source_review':
        profile = row['structure']
        if profile.get('pages') and profile['pages'] == profile.get('empty_text_pages'):
            return 'defer', 'needs_ocr'
        return 'defer', 'no_independent_label'
    return 'defer', row.get('structure', {}).get('reason', decision)


def report(candidates, output, decisions, target):
    digest = hashlib.sha256(candidates.read_bytes()).hexdigest()
    if (output / 'selection').read_text() != digest + ' online':
        raise ValueError('changed selection')
    with candidates.open(newline='') as stream:
        source = list(csv.DictReader(stream))
    reviews = list(map(json.loads, (output / 'review.jsonl').read_text().splitlines()))
    if [str(r['id']) for r in reviews] != [r['id'] for r in source]:
        raise ValueError('incomplete review')
    inputs = output / 'inputs.jsonl'
    if inputs.exists():
        rows = list(map(json.loads, inputs.read_text().splitlines()))
        if len(rows) > 200 or [r for r in rows if not r.get('parent')] != [r for r in reviews if 'status' in r]:
            raise ValueError('stale or oversized journal')
        for r in rows:
            if r.get('parent'):
                reviews.append(r)
                source.append(dict(r, origin='version', confidence='high', size=r['bytes']))
    if len({str(r['id']) for r in reviews}) != len(reviews):
        raise ValueError('duplicate ID')
    writer = csv.DictWriter(target, fieldnames=FIELDS, lineterminator='\n')
    writer.writeheader()
    for meta, row in zip(source, reviews, strict=True):
        data = {key: meta.get(key) for key in METADATA}
        data.update({key: row.get(key) for key in RECEIPT})
        profile = row.get('structure', {})
        data.update({key: profile.get(key) for key in MEASURES})
        data['detected'], data['detail'] = profile.get('format'), profile.get('reason')
        action, basis = decisions.pop(str(row['id']), verdict(row))
        if action in ('derive', 'regression') and row['decision'] != 'needs_source_review':
            raise ValueError('cannot promote this review status')
        data.update(action=action, basis=basis)
        if any(v is not None and not re.fullmatch(r'[a-zA-Z0-9_][a-zA-Z0-9_.|-]*|', str(v)) for v in data.values()):
            raise ValueError('unexpected value in public report')
        writer.writerow(data)
    if decisions:
        raise ValueError('unknown decision ID')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('candidates', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--decisions', type=Path, help='JSON object mapping local ID to [action,basis]')
    args = parser.parse_args()
    report(args.candidates, args.output, json.loads(args.decisions.read_text()) if args.decisions else {}, sys.stdout)
