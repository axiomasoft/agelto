"""Compare frozen candidates with the corpus and earlier originals without opening documents on the host."""
import argparse
from collections import Counter
import csv
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess

from preflight import selected
from structure import compare, sandbox


def profile(objects, sha, cache):
    if not re.fullmatch('[0-9a-f]{64}', sha):
        raise ValueError('invalid receipt hash')
    path = objects / sha
    with path.open('rb') as source:
        if hashlib.file_digest(source, 'sha256').hexdigest() != sha:
            raise ValueError('changed object')
    saved = cache / sha
    if not saved.exists():
        raw = sandbox(argparse.Namespace(file=path, index=None, build_index=False, corpus=False, sketch=True))
        if json.loads(raw)['stats']['sha256'] != sha:
            raise ValueError('profile hash mismatch')
        temp = saved.with_suffix('.tmp')
        temp.write_bytes(raw)
        temp.replace(saved)
    return json.loads(saved.read_text())


def near(nearest):
    return next((m['code'] for m in nearest if (m['text'] or 0) >= .85 and (m['layout'] or 0) >= .8), None)


def profile_cache(output):
    version = hashlib.sha256()
    for name in ('structure.py', 'legacy.py'):
        path = Path(__file__).with_name(name)
        if path.exists():
            version.update(path.read_bytes())
    cache = output / ('profiles-' + version.hexdigest()[:16])
    cache.mkdir(mode=0o700, exist_ok=True)
    return cache


def review(candidates, output):
    ids = selected(candidates)
    key = hashlib.sha256(candidates.read_bytes()).hexdigest()
    if (output / 'selection').read_text() != key + ' online':
        raise ValueError('not the frozen online selection')
    receipts = list(map(json.loads, (output / 'journal.jsonl').read_text().splitlines()))
    rows = {str(r['id']): r for r in receipts}
    if len(rows) != len(receipts) or rows.keys() - set(ids):
        raise ValueError('unknown or repeated document')
    index = json.loads(sandbox(argparse.Namespace(file=None, index=None, build_index=True, corpus=False)))
    cache = profile_cache(output)
    previous, decisions, known = {}, [], {}
    with candidates.open(newline='') as source:
        for candidate in csv.DictReader(source):
            key = candidate['id']
            row = dict(id=key, family=candidate['family'], reason=candidate['reason'], decision='not_requested')
            decisions.append(row)
            if key not in rows:
                continue
            receipt = rows[key]
            row.update(receipt)
            row['decision'] = receipt['status']
            if receipt['status'] != 'received':
                continue
            sha = receipt['sha256']
            if sha in known:
                row.update(decision='duplicate', duplicate=known[sha])
                continue
            try:
                entry = profile(output / 'objects', sha, cache)
            except (subprocess.SubprocessError, json.JSONDecodeError):
                row['decision'] = 'sandbox_failure'
                continue
            known[sha] = key
            if entry['stats']['size_bytes'] != receipt['bytes']:
                raise ValueError('inconsistent receipt')
            stats = compare(entry, index)
            stats['peers'] = compare(entry, previous)['nearest']
            row['structure'] = stats
            template = near(stats['nearest']) or near(stats['peers'])
            if stats.get('exact'):
                row.update(decision='in_corpus', duplicate=stats['exact'])
            elif stats['status'] != 'profiled':
                row['decision'] = stats['status']
            elif template:
                row.update(decision='similar_template', similar=template)
            else:
                row['decision'] = 'needs_source_review'
            previous[key] = entry
    temp = output / 'review.tmp'
    temp.write_text(''.join(json.dumps(row, sort_keys=True) + '\n' for row in decisions))
    temp.replace(output / 'review.jsonl')
    return dict(decisions=Counter(r['decision'] for r in decisions), distinct=len(known),
                formats=Counter(e['stats']['format'] for e in previous.values()))


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('candidates', type=Path)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    print(json.dumps(review(args.candidates, args.output), sort_keys=True))
