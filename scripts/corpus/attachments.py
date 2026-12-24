"""Spend the unused input budget once on small, unchanged ZIPs after the transport has stopped."""
import argparse
from collections import Counter
import fcntl
import hashlib
import json
import os
from pathlib import Path
import sqlite3

from fetch import stopped
from review import near, profile, profile_cache
from structure import compare, sandbox


def plan(roots, remaining):
    for row in roots:
        stats = row.get('structure', {})
        if (not row.get('same_sha') or stats.get('format') != 'zip'
                or stats['status'] != 'inventory_only' or stats['unpacked_bytes'] > 32 * 1024**2):
            continue
        count = sum(stats['member_types'].values())
        if 1 <= count <= min(25, remaining):
            remaining -= count
            yield row, count


def inspect(output, checkpoint, candidates):
    digest = hashlib.sha256(candidates.read_bytes()).hexdigest()
    if (output / 'selection').read_text() != digest + ' online':
        raise ValueError('changed selection')
    receipts = list(map(json.loads, (output / 'journal.jsonl').read_text().splitlines()))
    roots = list(map(json.loads, (output / 'review.jsonl').read_text().splitlines()))
    ids = {r['id']: r['status'] for r in receipts}
    if (len(ids) != len(receipts) or not stopped(receipts)
            or ids != {r['id']: r['status'] for r in roots if 'status' in r}):
        raise ValueError('require terminal journal and complete review')
    schedule = list(plan(roots, 200 - len(ids)))
    if len(ids) > 200:
        raise ValueError('input limit')
    # Persist the exact reservation before reading any child, including on failure or interruption.
    allocation = json.dumps([digest, [(r['id'], r['sha256'], n) for r, n in schedule]])
    frozen = output / 'allocation'
    if not frozen.exists():
        with frozen.open('x') as stream:
            stream.write(allocation)
    if frozen.read_text() != allocation:
        raise ValueError('changed allocation')
    db = sqlite3.connect(checkpoint.resolve().as_uri() + '?mode=ro', uri=True)
    index = json.loads(sandbox(argparse.Namespace(file=None, index=None, build_index=True, corpus=False)))
    cache = profile_cache(output)
    peers = {str(r['id']): profile(output / 'objects', r['sha256'], cache)
             for r in roots if 'structure' in r}
    known = {r['sha256']: r['id'] for r in receipts if r['status'] == 'received'}
    rows = [r for r in roots if r.get('status')]
    for parent, count in schedule:
        root = parent['id']
        path = output / 'objects' / parent['sha256']
        if not path.is_file() or path.name != hashlib.sha256(path.read_bytes()).hexdigest():
            raise ValueError('changed parent')
        history = list(db.execute('SELECT id,family,sha,size,fmt,flags FROM doc WHERE parent=? ORDER BY id', (root,)))
        if len(history) != count:
            raise ValueError('incomplete metadata')
        children = json.loads(sandbox(argparse.Namespace(file=path, index=None, build_index=False, corpus=False,
                                                       sketch=True, members=count)))
        if Counter(c['stats']['sha256'] for c in children) != Counter(h[2] for h in history):
            raise ValueError('changed child inventory')
        by_sha = {c['stats']['sha256']: c for c in children}
        for key, family, sha, size, fmt, flags in history:
            entry = by_sha[sha]
            if entry['stats']['size_bytes'] != size or key in ids:
                raise ValueError('inconsistent child')
            ids[key] = 'offline'
            row = dict(id=key, family=family, parent=root, sha256=sha, bytes=size, same_sha=True, same_size=True,
                       fmt=fmt, signals=flags, attempts=0, cost=0, status='offline', reason='small_zip')
            rows.append(row)
            if sha in known:
                row.update(decision='duplicate', duplicate=known[sha])
                continue
            known[sha] = key
            stats = compare(entry, index)
            stats['peers'] = compare(entry, peers)['nearest']
            row.update(structure=stats, decision=stats['status'])
            template = near(stats['nearest']) or near(stats['peers'])
            if stats.get('exact'):
                row.update(decision='in_corpus', duplicate=stats['exact'])
            elif template:
                row.update(decision='similar_template', similar=template)
            elif stats['status'] == 'profiled':
                row['decision'] = 'needs_source_review'
            peers[str(key)] = entry
    # Up to four high-risk GGE files from an already counted nested archive.
    candidates = []
    for parent in rows[len(receipts):]:
        stats = parent.get('structure', {})
        if stats.get('format') == 'zip' and stats.get('status') == 'inventory_only':
            candidates.extend(db.execute("""
                SELECT id,parent,family,sha,size,flags FROM doc d WHERE parent=? AND fmt='gge'
                  AND known=0 AND size BETWEEN 1 AND 25165824 AND sha IS NOT NULL
                  AND (SELECT count(*) FROM doc WHERE parent=d.parent AND size=d.size)=1
                ORDER BY risk DESC,id""", (parent['id'],)))
    selection = [c for c in candidates if c[3] not in known][:min(4, 200 - len(rows))]
    reserved = output / 'nested'
    if not reserved.exists():
        with reserved.open('x') as stream:
            stream.write(json.dumps(selection))
    if reserved.read_text() != json.dumps(selection):
        raise ValueError('changed nested allocation')
    for key, parent, family, sha, size, flags in selection:
        archive = next(r for r in rows if r['id'] == parent)
        root = next(r for r in rows if r['id'] == archive['parent'])
        path = output / 'objects' / root['sha256']
        request = [(archive['bytes'], archive['sha256']), (size, sha)]
        entry = json.loads(sandbox(argparse.Namespace(file=path, index=None, build_index=False, corpus=False,
                                                     sketch=True, gge=request)))
        if entry['stats']['sha256'] != sha or key in ids:
            raise ValueError('changed nested entry')
        stats = compare(entry, index)
        stats['peers'] = compare(entry, peers)['nearest']
        row = dict(id=key, family=family, parent=parent, sha256=sha, bytes=size, same_sha=True, same_size=True,
                   fmt='gge', signals=flags, attempts=0, cost=0, status='offline', reason='nested_gge',
                   structure=stats, decision=stats['status'])
        template = near(stats['nearest']) or near(stats['peers'])
        if sha in known:
            row.update(decision='duplicate', duplicate=known[sha])
        elif stats.get('exact'):
            row.update(decision='in_corpus', duplicate=stats['exact'])
        elif template:
            row.update(decision='similar_template', similar=template)
        elif stats['status'] == 'profiled':
            row['decision'] = 'needs_source_review'
        rows.append(row)
        known[sha] = key
        peers[str(key)] = entry
    db.close()
    temp = output / 'inputs.tmp'
    temp.write_text(''.join(json.dumps(row, sort_keys=True) + '\n' for row in rows))
    temp.replace(output / 'inputs.jsonl')
    members = rows[len(receipts):]
    return dict(inputs=len(rows), members=len(members), distinct=len(known),
                formats=Counter(r['fmt'] for r in members), decisions=Counter(r['decision'] for r in members))


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    parser.add_argument('checkpoint', type=Path)
    parser.add_argument('candidates', type=Path)
    args = parser.parse_args()
    with (args.output / 'selection').open('r') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        print(json.dumps(inspect(**vars(args)), sort_keys=True))
