"""Read-only exclusion inventory for offline selection. Never authorizes transmission."""
import argparse
import csv
import hashlib
import json
from pathlib import Path
import time

from rar_review import verify_saved
from wave2 import FIRST, DECISIONS, keyed, require
from wave_guard import DIGEST, SHA, available, verify_closed_sources


def excluded(rows, members):
    ids, families, digests = set(), set(), set()
    for row in rows:
        key = int(row['id'])
        require(key > 0 and key not in ids and bool(row['family']))
        ids.add(key)
        families.add(row['family'])
        if row['status'] in ('received', 'offline'):
            require(bool(SHA.fullmatch(row['sha256'])))
            digests.add(row['sha256'])
    for book in members:
        require(bool(SHA.fullmatch(book)))
        digests.add(book)
    return ids, families, digests


def inventory(folder):
    first = folder / FIRST[:12]
    second = folder / DIGEST[:12]
    require(hashlib.sha256((first / 'candidates.csv').read_bytes()).hexdigest() == FIRST)
    with DECISIONS.open() as stream:
        decisions = keyed(csv.DictReader(stream), 271)
    a = first / 'fetched'
    require((a / 'selection').read_text() == FIRST + ' online')
    sent = keyed(map(json.loads, (a / 'journal.jsonl').read_text().splitlines()), 129)
    known = keyed(map(json.loads, (a / 'inputs.jsonl').read_text().splitlines()), 200)
    for key, row in known.items():
        require(decisions[key]['family'] == row['family'] and decisions[key]['status'] == row['status'])
        if key in sent:
            require(all(sent[key].get(k) == row.get(k) for k in ('family', 'status', 'sha256', 'attempts')))
        else:
            require(row['status'] == 'offline' and row['parent'] in known)
    require(sent.keys() <= known.keys())
    b = second / 'fetched'
    require((b / 'selection').read_text() == DIGEST + ' online')
    entries = list(map(json.loads, (b / 'journal.jsonl').read_text().splitlines()))
    require(not available(entries, time.time(), int((b / 'wave-start').read_text())))
    verify_closed_sources(second, entries)
    plan = json.loads((b / 'rar-allocation.json').read_text())
    require([(r['id'], r['members'], r['allowed']) for r in plan] ==
            [(5419, 20, True), (17513, 12, True), (21168, 18, False)])
    for item, receipt in zip(plan, entries):
        require(item['sha'] == receipt['sha256'])
    books = [sha for rows in verify_saved(b, plan).values() for sha, size in rows]
    ids, families, hashes = excluded([*known.values(), *entries], books)
    with (second / 'candidates.csv').open() as stream:
        plans = keyed(csv.DictReader(stream), 48)
    versions = dict(line.split('|') for line in (second / 'versions').read_text().splitlines())
    remaining = [r for key, r in plans.items() if key not in ids]
    matches = sum(r['family'] in families or versions.get(r['id']) in hashes for r in remaining)
    return dict(sent_first=len(sent), nested_first=len(known) - len(sent), sent_second=len(entries),
                nested_second=len(books), excluded_ids=len(ids), excluded_families=len(families),
                excluded_sha=len(hashes), remaining=len(remaining), extra_matches=matches,
                unknown_sha=sum(r['id'] not in versions for r in remaining))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('folder', type=Path)
    try:
        print(json.dumps(inventory(parser.parse_args().folder)))
    except (OSError, KeyError, ValueError, TypeError) as failure:
        raise SystemExit('Invalid offline inventory: ' + type(failure).__name__) from None
