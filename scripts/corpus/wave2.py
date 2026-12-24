"""Offline gap sampling for the two verified pilot snapshots. No transport or credentials."""
import argparse
from collections import Counter, defaultdict
import csv
import hashlib
import json
import os
from pathlib import Path
import re
import sqlite3
import sys

from scan import CONTEXT, MANIFEST, fingerprint

FIRST = '8688b2eb0042ed9d32bfc1313d4366c20f60c26073837525b10543c0c7a321d6'
DECISIONS = Path(__file__).resolve().parents[2] / 'docs/dev/corpus-discovery-candidates.csv'
COLUMNS = ('rank id gap fmt category family copies flags child_flags score neighbors entries depth '
           'size origin first_unsent').split()
# Title hints never establish content. No arbitrary strings are exported.
HINTS = {
    'drawing': r'чертеж|чертёж|генплан|схем[аы]|планировк|план этаж|фасад|проектн\w* документац',
    'schedule': r'график|календарн\w* план',
    'protocol': r'протокол',
    'goods': r'спецификац|номенклатур',
    'act': r'\bакт\b|\bакты\b',
    'technical': r'техническ\w* требован',
    'object': r'встроенн|вложенн|внешн\w* ссылк|\bole\b',
}
# Slot order is priority. Never fill a missing stratum with unrelated high-score rows.
SLOTS = {
    'rar': 3, 'multipart': 3, 'drawing': 3, 'scan': 3, 'pages': 2, 'object': 2,
    'office': 2, 'formula': 2, 'sheet': 2, 'mixed_page': 2, 'mixed': 4, 'technical': 2, 'contract': 2, 'goods': 2,
    'act': 2, 'schedule': 2, 'protocol': 1, 'nested': 2, 'mass': 2, 'negative': 2, 'control': 5,
}


def require(condition):
    if not condition:
        raise ValueError('snapshot or selection mismatch')


def keyed(rows, size):
    rows = list(rows)
    result = {int(r['id']): r for r in rows}
    require(len(rows) == len(result) == size)
    return result


def receipts(db, old, full):
    """Require the original frozen list, terminal sends and attachment lineage."""
    for path in (old, full):
        require(hashlib.sha256((path / 'candidates.csv').read_bytes()).hexdigest() == FIRST)
    require((old / 'plans.csv').read_bytes() == (full / 'plans.csv').read_bytes())
    require((full / 'history.check').read_bytes() == (full / 'pilot.check').read_bytes())
    require(len((full / 'history.check').read_text().splitlines()) == 9)
    with DECISIONS.open() as stream:
        public = keyed(csv.DictReader(stream), 271)
    with (old / 'candidates.csv').open() as stream:
        first = keyed(csv.DictReader(stream), 200)
    fetched = old / 'fetched'
    require((fetched / 'selection').read_text() == FIRST + ' online')
    with (fetched / 'journal.jsonl').open() as stream:
        journal = keyed(map(json.loads, stream), 129)
    with (fetched / 'inputs.jsonl').open() as stream:
        inputs = keyed(map(json.loads, stream), 200)
    require(set(public) == set(first) | set(inputs) and set(first) & set(inputs) == set(journal))
    for key, row in public.items():
        doc = db.execute('SELECT * FROM doc WHERE id=?', (key,)).fetchone()
        parent = int(row['parent']) if row['parent'] else None
        require(doc and doc['family'] == row['family'] and doc['parent'] == parent)
        if key in first:
            require(doc['parent'] is None and (doc['sha'] or '') == first[key]['sha'])
        if key not in inputs:
            require(not row['status'] and not row['attempts'])
            continue
        entry = inputs[key]
        require(entry['status'] == row['status'] and entry['family'] == doc['family'])
        require(entry.get('parent') == doc['parent'] and entry['attempts'] == int(row['attempts']))
        if key in journal:
            require(all(journal[key].get(k) == entry.get(k)
                        for k in ('family', 'sha256', 'status', 'attempts', 'bytes')))
        else:
            require(doc['parent'] in inputs and entry['status'] == 'offline')
        if entry['status'] in ('offline', 'received'):
            require(re.fullmatch('[a-f0-9]{64}', entry['sha256']) and entry['bytes'] == int(row['bytes']))
            if doc['sha'] or doc['parent']:
                require(doc['sha'] == entry['sha256'] and doc['size'] == entry['bytes'])
    hashes = {r['sha256'] for r in inputs.values() if 'sha256' in r}
    require(len(hashes) == 191)
    return inputs, set(first) - set(journal)


def hints(source):
    with source.open() as stream:
        for row in map(json.loads, stream):
            if row.get('parent_document_id') is None:
                title = str(row.get('title') or '').casefold()
                labels = [k for k, pattern in HINTS.items() if re.search(pattern, title)]
                if labels:
                    yield row['id'], '|'.join(labels)


def gaps(row, flags):
    fmt, group = row['fmt'], row['category']
    sheet = fmt in {'xlsx', 'xls', 'ods'}
    office = sheet or fmt in {'doc', 'docx', 'odt'}
    pdf = fmt == 'pdf'
    if fmt == 'rar' and 'multipart' not in flags:
        yield 'rar'
    if 'multipart' in flags and fmt in {'rar', 'zip', '7z'}:
        yield 'multipart'
    if pdf and 'drawing' in flags:
        yield 'drawing'
    if pdf and flags & {'scan', 'ocr'}:
        yield 'scan'
    if pdf and flags & {'many_pages', 'rotated', 'continuation'}:
        yield 'pages'
    if office and flags & {'embedded', 'object'}:
        yield 'object'
    if fmt == 'docx' and flags & {'many_tokens', 'many_pages'}:
        yield 'office'
    if sheet and flags & {'formula', 'hidden'}:
        yield 'formula'
    if sheet and flags & {'many_tokens', 'multiple_estimates', 'section'}:
        yield 'sheet'
    if pdf and 'mixed' in flags:
        yield 'mixed_page'
    if office and 'mixed' in flags:
        yield 'mixed'
    if office or pdf:
        if group == 'spec' or 'technical' in flags:
            yield 'technical'
        if group == 'contract' and not sheet:
            yield 'contract'
        if group in {'ks2', 'ks3'} or 'act' in flags:
            yield 'act'
        for gap in ('goods', 'schedule', 'protocol'):
            if gap in flags and (gap != 'protocol' or group == 'other'):
                yield gap
        if group in {'price', 'other'} and flags & {'protocol', 'schedule', 'goods', 'act'}:
            yield 'negative'
    if (row['depth'] or 0) > 1:
        yield 'nested'
    if (office or pdf) and row['copies'] >= 100 and flags & {'incomplete', 'work_error', 'prior_error'}:
        yield 'mass'


def exclusions(db, inputs):
    """Reject repeated families and digests even when buried inside a different archive."""
    families = {r['family'] for r in inputs.values()}
    hashes = {r['sha256'] for r in inputs.values() if 'sha256' in r}
    hashes.update(f['sha256'] for f in json.loads(MANIFEST.read_text())['fixtures'])
    # Also block historical hashes of failed sends and aliases of excluded templates.
    hashes.update(sha for family, sha in db.execute('SELECT family,sha FROM doc WHERE sha IS NOT NULL')
                  if family in families)
    children = defaultdict(set)
    for root, sha in db.execute("""
            WITH RECURSIVE tree(root,id) AS (
              SELECT id,id FROM doc WHERE parent IS NULL AND id IN (SELECT parent FROM doc)
              UNION ALL SELECT root,d.id FROM tree t JOIN doc d ON d.parent=t.id
            ) SELECT root,sha FROM tree JOIN doc USING(id) WHERE sha IS NOT NULL"""):
        children[root].add(sha)
    return families, hashes, children


def select(rows, inputs, unsent, families, hashes, children, slots=SLOTS):
    choices = []
    packs, procurements = set(), set()
    buckets = defaultdict(list)
    for row in rows:
        key = row['id']
        if key in inputs or row['family'] in families or row['sha'] in hashes or hashes & children.get(key, set()):
            continue
        flags = set(filter(None, (row['flags'] + '|' + (row['hint'] or '')).split('|')))
        groups = tuple(gaps(row, flags))
        if not groups:
            continue
        score = row['score'] + 3 * bool(flags & {'mixed', 'revision', 'formula', 'scan', 'ocr'})
        record = {k: row[k] for k in COLUMNS if k in row.keys()}
        children_flags = set(filter(None, re.split('[|,]', row['child_flags'] or '')))
        record.update(flags='|'.join(sorted(flags)), child_flags='|'.join(sorted(children_flags)),
                      score=score, first_unsent=int(key in unsent))
        for gap in groups + ('control',):
            order = (0 if gap == 'control' else -score, fingerprint(f'wave2/20261223/{key}'), key)
            buckets[gap].append((order, record, row['pack'], row['procurement'], row['sha']))
    # Reserve controls before targeted choices to avoid preferentially removing the high-risk tail.
    for gap in sorted(slots, key=lambda g: g != 'control'):
        count = 0
        for _, record, pack, procurement, sha in sorted(buckets[gap]):
            family = record['family']
            digests = children.get(record['id'], set())
            if family in families or pack in packs or procurement in procurements or sha in hashes or digests & hashes:
                continue
            families.add(family)
            if pack:
                packs.add(pack)
            if procurement:
                procurements.add(procurement)
            if sha:
                hashes.add(sha)
            hashes.update(digests)
            choices.append(dict(record, gap=gap))
            count += 1
            if count == slots[gap]:
                break
    choices.sort(key=lambda r: (list(slots).index(r['gap']), -r['score'], r['id']))
    return [dict(row, rank=i) for i, row in enumerate(choices, 1)], {g: len(buckets[g]) for g in slots}


def generate(old, full):
    db = sqlite3.connect((full / 'checkpoint.sqlite').resolve().as_uri() + '?mode=ro', uri=True)
    db.row_factory = sqlite3.Row
    db.create_function('fingerprint', 1, fingerprint)
    try:
        inputs, unsent = receipts(db, old, full)
        drift = list(db.execute("SELECT sha,count(*) FROM doc WHERE flags LIKE '%same_hash_layout_drift%' GROUP BY sha"))
        require(len(drift) == 5 and all(n == 2 and sha in {r.get('sha256') for r in inputs.values()} for sha, n in drift))
        db.executescript(CONTEXT)
        db.execute('CREATE TEMP TABLE hint(id INTEGER PRIMARY KEY, hint TEXT)')
        db.executemany('INSERT INTO hint VALUES (?,?)', hints(full / 'rows.jsonl'))
        blocked = exclusions(db, inputs)
        rows = db.execute('SELECT pool.*,hint FROM pool LEFT JOIN hint USING(id)')
        return select(rows, inputs, unsent, *blocked)
    finally:
        db.close()


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('closed', type=Path)
    parser.add_argument('full', type=Path)
    args = parser.parse_args()
    try:
        selected, counts = generate(args.closed, args.full)
    except (ValueError, TypeError, OSError, KeyError, sqlite3.Error, csv.Error):
        parser.error('verify both snapshots and the frozen first session')
    print(json.dumps(dict(eligible=counts, selected=Counter(row['gap'] for row in selected))), file=sys.stderr)
    writer = csv.DictWriter(sys.stdout, COLUMNS, lineterminator='\n')
    writer.writeheader()
    writer.writerows(selected)
