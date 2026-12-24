"""Rank private JSONL metadata offline. SQLite contains fingerprints, never URLs or titles."""
import argparse
import csv
import hashlib
import json
import os
import re
import sqlite3
from collections import Counter
from pathlib import Path

from families import describe

MANIFEST = Path(__file__).resolve().parents[2] / 'resources/corpus/estimates/manifest.json'
SCHEMA = """
CREATE TABLE IF NOT EXISTS checkpoint(identity text, offset integer, last_id integer);
CREATE TABLE IF NOT EXISTS doc(
 id integer primary key, parent integer, family text, fmt text, category text, vague integer,
 source text, source_key text, sha text, size integer, origin text, confidence text, flags text, risk integer,
 random_key text, known integer, revisions integer);
CREATE TABLE IF NOT EXISTS link(doc integer, procurement integer, topic text);
CREATE INDEX IF NOT EXISTS by_parent ON doc(parent);
CREATE INDEX IF NOT EXISTS by_package ON link(procurement,doc);
"""
# Archived entries inform the root score. They do not become extra download requests.
CONTEXT = """
CREATE TEMP TABLE package AS
 SELECT procurement, fingerprint(group_concat(token,'|')) AS signature, count(*) AS n
 FROM (SELECT procurement, topic||':'||category||':'||fmt AS token
       FROM link JOIN doc ON doc.id=link.doc ORDER BY procurement,token)
 GROUP BY procurement;
CREATE UNIQUE INDEX procurement_key ON package(procurement);
CREATE TEMP TABLE frequency AS
 SELECT signature,count(*) AS pack_frequency FROM package GROUP BY signature;
CREATE UNIQUE INDEX signature_key ON frequency(signature);
CREATE TEMP TABLE context AS
 SELECT doc, min(signature) AS pack, max(n) AS neighbors, min(procurement) AS procurement
 FROM link JOIN package USING(procurement) GROUP BY doc;
CREATE UNIQUE INDEX context_key ON context(doc);
CREATE TEMP TABLE children AS
 WITH RECURSIVE tree(root,id,depth) AS (
  SELECT p.id,c.id,1 FROM doc p JOIN doc c ON c.parent=p.id WHERE p.parent IS NULL
  UNION ALL SELECT t.root,c.id,depth+1 FROM tree t JOIN doc c ON c.parent=t.id)
 SELECT root,count(*) AS entries,max(depth) AS depth,max(risk) AS child_risk,
        count(distinct fmt) AS formats,group_concat(distinct flags) AS child_flags
 FROM tree JOIN doc USING(id) GROUP BY root;
CREATE UNIQUE INDEX children_key ON children(root);
CREATE TEMP TABLE pool AS
 WITH roots AS (
  SELECT d.*,c.pack,c.procurement,c.neighbors,a.entries,a.depth,a.formats,a.child_flags,
         coalesce(a.child_risk,0) AS child_risk,
         count(*) OVER(PARTITION BY family) AS copies,
         count(*) OVER(PARTITION BY fmt,category,source) AS prevalence,
         f.pack_frequency
  FROM doc d LEFT JOIN context c ON d.id=c.doc LEFT JOIN children a ON a.root=d.id
  LEFT JOIN frequency f ON f.signature=c.pack
  WHERE parent IS NULL AND known=0
 ), scored AS (
  SELECT *,risk+child_risk+
    CASE WHEN copies=1 THEN 4 WHEN copies<=10 THEN 2 ELSE 0 END+
    CASE WHEN prevalence<=10 THEN 6 WHEN prevalence<=200 THEN 3 ELSE 0 END+
    CASE WHEN pack IS NOT NULL AND pack_frequency=1 THEN 2+vague*4 ELSE 0 END+
    CASE WHEN depth>=2 THEN 4 ELSE 0 END+
    CASE WHEN entries>=10 OR formats>=3 THEN 3 ELSE 0 END AS score
  FROM roots
 ), ranked AS (
  SELECT *,row_number() OVER(PARTITION BY coalesce(sha,id) ORDER BY score DESC,id) AS duplicate
  FROM scored)
 SELECT * FROM ranked WHERE duplicate=1;
"""
FIELDS = ('rank id family fmt category source pack neighbors entries depth size origin confidence sha '
          'signals copies prevalence pack_frequency score reason novelty').split()


def fingerprint(value):
    return hashlib.sha256(str(value).encode()).hexdigest()[:20]


def topic(p):
    title = str(p.get('title') or '').lower()
    work = next((key for key in ('реконструк', 'капитальн', 'ремонт', 'строительств',
                                 'благоустрой', 'монтаж', 'проектир', 'снос') if key in title), '')
    return fingerprint((work, sorted({str(code)[:5] for code in p.get('codes') or []})))


def features(row, extra):
    data = describe(row)
    flags = set(data['signals'])
    if row.get('work_errors'):
        flags.add('work_error')
        if 'extraction_incomplete' in row['work_errors']:
            flags.add('incomplete')
    if row.get('empty_estimate'):
        flags.add('empty')
    if row.get('row_mismatch'):
        flags.add('row_mismatch')
    if (row.get('estimate_count') or 0) > 1:
        flags.add('multiple')
    statuses = set(row.get('validation_statuses') or [])
    if statuses & {'invalid', 'suspicious', 'arithmetic_discrepancy_flagged'}:
        flags.add('validation')
    if 'ignore' in (row.get('screening_dispositions') or []) and data['group'] in ('lsr', 'ssr', 'vor', 'estimate'):
        flags.add('screening_conflict')
    if data['format'] in {'dbf', 'mdx', 'dbt', 'gge', 'gsfx'}:
        flags.add('format_' + data['format'])
    if extra:
        if not row.get('sha256') or row['sha256'] != extra['sha256']:
            raise ValueError('Audit and current version disagree')
        for signal in extra['signals']:
            if not re.fullmatch('[a-z_]+', signal):
                raise ValueError('Invalid audit flag')
            flags.add(signal)
    risk = 8 * bool(flags & {'same_hash_layout_drift', 'total_mismatch', 'total_owns_resources'})
    risk += min(6, len(flags - {'attachment', 'archive'}))
    risk += 6 * bool(flags & {'incomplete', 'multipart', 'native', 'screening_conflict', 'validation', 'orphan'})
    risk += 12 * bool(flags & {'row_mismatch', 'empty'} or extra and extra['signals'])
    if 'prior_error' in flags and data['group'] not in ('other', 'archive'):
        risk += 3
    if data['vague']:
        flags.add('vague')
    return data, flags, risk


def ingest(db, source, manifest, audit, seed, batch):
    with source.open('rb') as stream:
        identity = [hashlib.file_digest(stream, 'sha256').hexdigest(), seed]
        for path in (manifest, audit, Path(__file__), Path(__file__).with_name('families.py')):
            identity.append(hashlib.sha256(path.read_bytes()).hexdigest() if path else None)
        identity = json.dumps(identity)
        saved = db.execute('SELECT * FROM checkpoint').fetchone()
        if saved and saved[0] != identity:
            raise ValueError('Checkpoint inputs changed, choose a new output directory')
        if not saved:
            db.execute('INSERT INTO checkpoint VALUES (?,0,0)', (identity,))
        _, offset, last = saved or (identity, 0, 0)
        stream.seek(offset)
        known = {f['sha256'].lower() for f in json.loads(manifest.read_text())['fixtures']}
        facts = {}
        if audit:
            with audit.open() as records:
                facts = {r['id']: r for r in map(json.loads, records)}
        while True:
            with db:
                for _ in range(batch):
                    line = stream.readline()
                    if not line:
                        break
                    row = json.loads(line)
                    key = row['id']
                    if type(key) is not int or key <= last:
                        raise ValueError('Expected increasing positive document ids')
                    last = key
                    data, flags, risk = features(row, facts.get(key))
                    sha = (row.get('sha256') or '').lower() or None
                    if sha and not re.fullmatch('[0-9a-f]{64}', sha):
                        raise ValueError('Invalid SHA-256')
                    origin = row.get('size_source')
                    size = row.get('size_bytes')
                    if origin not in ('version', 'blob', 'browsehub') or type(size) is not int or size < 0:
                        size, origin = None, 'unknown'
                    confidence = dict(version='high', blob='high', browsehub='historical', unknown='unknown')[origin]
                    source_key = fingerprint((row.get('platform_id'), row.get('kind')))
                    db.execute('INSERT INTO doc VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', (
                        key, row.get('parent_document_id'), data['family'], data['format'], data['group'],
                        data['vague'], source_key, fingerprint(row['source_document_key']) if row.get('source_document_key') else None,
                        sha, size, origin, confidence, '|'.join(sorted(flags)), risk,
                        fingerprint(f'{seed}/{key}'), sha in known, row.get('version_count')))
                    for p in row.get('procurements') or []:
                        db.execute('INSERT INTO link VALUES(?,?,?)', (key, int(p['id']), topic(p)))
                db.execute('UPDATE checkpoint SET offset=?,last_id=?', (stream.tell(), last))
            if not line:
                return


def select(db, limit):
    # Separate unrestricted pseudo-random baseline. Control slots in the final list obey the same caps.
    sample = list(db.execute('SELECT * FROM pool ORDER BY random_key,id LIMIT ?', (limit,)))
    choices, families, packs = [], Counter(), Counter()

    def take(row, reason):
        if families[row['family']] >= 2 or row['procurement'] and packs[row['procurement']] >= 2:
            return
        families[row['family']] += 1
        packs[row['procurement']] += 1
        choices.append((row, reason))

    for row in sample:
        if len(choices) == limit // 10:
            break
        take(row, 'control')
    controls = {r['id'] for r, _ in choices}
    # First cover each format and semantic group, then alternate measured and unknown sizes.
    for row in db.execute("""
        SELECT *, row_number() OVER(PARTITION BY fmt,category,size IS NULL
                                    ORDER BY score DESC,random_key,id) AS turn
        FROM pool ORDER BY CASE WHEN child_risk>=14 OR risk>=14 THEN 0 ELSE turn END,
                           score DESC,random_key,id"""):
        if len(choices) == limit:
            break
        if row['id'] not in controls:
            take(row, 'risk' if row['risk'] or row['child_risk'] else 'diversity')
    choices.sort(key=lambda pair: (-pair[0]['score'], pair[0]['id']))
    return choices, sample


def distribution(rows):
    return dict(count=len(rows), unknown=sum(row['size'] is None for row in rows),
                families=len({row['family'] for row in rows}),
                risky=sum(bool(row['risk'] or row['child_risk']) for row in rows),
                formats=Counter(row['fmt'] for row in rows), groups=Counter(row['category'] for row in rows))


def scan(source, output, manifest=MANIFEST, audit=None, seed=20261223, limit=200, batch=1000):
    if not 1 <= limit <= 200 or not 1 <= batch <= 10000:
        raise ValueError('Invalid sample limit or batch size')
    output.mkdir(mode=0o700, parents=True, exist_ok=True)
    db = sqlite3.connect(output / 'checkpoint.sqlite')
    db.row_factory = sqlite3.Row
    db.create_function('fingerprint', 1, fingerprint)
    try:
        db.executescript(SCHEMA)
        ingest(db, source, manifest, audit, seed, batch)
        db.executescript(CONTEXT)
        choices, sample = select(db, limit)
        report = dict(db.execute("""
            SELECT count(*) documents, count(distinct family) families, sum(parent IS NULL) roots,
                   sum(revisions) versions, count(distinct source_key) source_keys, count(distinct sha) hashes, sum(known) corpus_hits,
                   sum(size IS NULL) unknown, count(size) measured, sum(size) bytes,
                   (SELECT count(*) FROM pool) eligible, (SELECT count(*) FROM package) procurements,
                   (SELECT count(distinct signature) FROM package) packages FROM doc""").fetchone())
        for name in ('category', 'origin', 'fmt'):
            report[name] = dict(db.execute(f'SELECT {name},count(*) FROM doc GROUP BY 1'))
        report.update(seed=seed, control=sum(reason == 'control' for _, reason in choices),
                      selected=distribution([r for r, _ in choices]), random=distribution(sample))
        with (output / 'candidates.tmp').open('w', newline='') as target:
            writer = csv.DictWriter(target, FIELDS, lineterminator='\n')
            writer.writeheader()
            for rank, (row, reason) in enumerate(choices, 1):
                flags = set(filter(None, row['flags'].split('|')))
                if row['child_flags']:
                    flags.update('child_' + f for f in re.split('[|,]', row['child_flags']) if f)
                if row['pack'] and row['pack_frequency'] == 1:
                    flags.add('rare_package')
                novelty = 'rare_combination' if row['prevalence'] <= 200 else (
                    'rare_family' if row['copies'] <= 10 else 'inspect_structure')
                writer.writerow(dict({k: row[k] for k in FIELDS if k in row.keys()}, rank=rank,
                                     reason=reason, signals='|'.join(sorted(flags)), novelty=novelty))
        (output / 'candidates.tmp').replace(output / 'candidates.csv')
        report['csv_sha256'] = hashlib.sha256((output / 'candidates.csv').read_bytes()).hexdigest()
        (output / 'summary.json').write_text(json.dumps(report, indent=2, sort_keys=True) + '\n')
        return report
    finally:
        db.close()


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('source', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--audit', type=Path)
    parser.add_argument('--seed', type=int, default=20261223)
    parser.add_argument('--limit', type=int, default=200)
    parser.add_argument('--batch', type=int, default=1000)
    scan(**vars(parser.parse_args()))
