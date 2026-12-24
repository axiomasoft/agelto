"""Fail closed on drift, unverified receipts and exhausted wave budgets."""
import csv
import hashlib
import math
from pathlib import Path
import re
import time

DIGEST = '6c4f66fe79e5ed07db2d619b1bad64a28289ed3a6f80b048ef18b460646924ce'
MAX_TRANSFER = 512 * 1024**2
MAX_OBJECT = 256 * 1024**2
MAX_SECONDS = 7200
CANDIDATES = Path(__file__).resolve().parents[2] / 'docs/dev/corpus-wave2.csv'
SHA = re.compile('[0-9a-f]{64}')


def signature(path, fmt):
    # No extraction, XML decoding or third-party parsers in the network process.
    if path.is_symlink() or not path.is_file():
        return False
    with path.open('rb') as stream:
        prefix = stream.read(8)
    markers = {
        'pdf': (b'%PDF-',), 'rar': (b'Rar!\x1a\x07\x00', b'Rar!\x1a\x07\x01\x00'),
        '7z': (b"7z\xbc\xaf'\x1c",),
        **dict.fromkeys(('xls', 'doc'), (bytes.fromhex('d0cf11e0a1b11ae1'),)),
        **dict.fromkeys(('xlsx', 'docx', 'odt', 'zip'), (b'PK\x03\x04',)),
    }
    return fmt in markers and prefix.startswith(markers[fmt])


def _selection():
    data = CANDIDATES.read_bytes()
    if hashlib.sha256(data).hexdigest() != DIGEST:
        raise ValueError('changed wave selection')
    return {row['id']: row for row in csv.DictReader(data.decode('utf-8').splitlines())}


def _charge(row, expected):
    attempts = row.get('attempts')
    status = row.get('status')
    elapsed = row.get('elapsed_ms')
    deferred = row.get('deferrals', 0)
    if (type(attempts) is not int or attempts not in (0, 1)
            or type(elapsed) is not int or not 0 <= elapsed <= MAX_SECONDS * 1000
            or type(deferred) is not int or not 0 <= deferred <= MAX_SECONDS // 6
            or 'http' not in row or row.get('family') != expected['family']):
        raise ValueError('invalid receipt counters')
    if status == 'received':
        size, sha = row.get('bytes'), row.get('sha256')
        if (attempts != 1 or type(row['http']) is not int or row['http'] != 200
                or type(size) is not int or not 0 < size <= MAX_OBJECT
                or not isinstance(sha, str) or not SHA.fullmatch(sha)
                or row.get('same_container') is not True or row.get('same_name') is not True):
            raise ValueError('unverified response')
        if expected['size']:
            if (size != int(expected['size']) or row.get('same_size') is not True
                    or row.get('same_sha') is not True):
                raise ValueError('version drift')
        elif 'same_size' in row or 'same_sha' in row:
            raise ValueError('unexpected version claim')
        return size
    if (row['http'] is not None or any(k in row for k in
            ('bytes', 'sha256', 'same_size', 'same_sha', 'same_name', 'same_container'))):
        raise ValueError('ambiguous failure')
    if status == 'rate_limit' and attempts == 0:
        return 0
    if status == 'dependency_unavailable' or (status == 'attempts_exhausted' and attempts == 1):
        return attempts * MAX_OBJECT
    raise ValueError('unknown send outcome')


def available(rows, now, started):
    # False denotes a valid closed journal for offline inspection. Malformed
    # journals must raise even after expiry, otherwise review would accept them.
    if (type(started) is not int or started < 0 or type(now) not in (int, float)
            or not math.isfinite(now) or now < started or not isinstance(rows, list)):
        raise ValueError('invalid wave clock or journal')
    selection = _selection()
    seen = set()
    charged = 0
    failures = 0
    for index, row in enumerate(rows):
        if not isinstance(row, dict) or type(row.get('id')) is not int:
            raise ValueError('invalid receipt')
        key = str(row['id'])
        if key not in selection or key in seen or failures >= 3 or charged + MAX_OBJECT > MAX_TRANSFER:
            raise ValueError('duplicate, unknown or over-budget receipt')
        seen.add(key)
        charged += _charge(row, selection[key])
        if row['status'] == 'rate_limit':
            if index != len(rows) - 1:
                raise ValueError('unresolved deferral')
            seen.remove(key)
        else:
            failures = 0 if row['status'] == 'received' else failures + 1
    return (now - started < MAX_SECONDS - 120 and failures < 3 and len(seen) < len(selection)
            and charged + MAX_OBJECT <= MAX_TRANSFER)


def _verify_objects(output, rows, hashes, selection):
    objects = output / 'objects'
    expected = {r['sha256'] for r in rows if r['status'] == 'received'}
    if objects.is_symlink() or (objects.exists() and {p.name for p in objects.iterdir()} != expected):
        raise ValueError('object inventory mismatch')
    for row in rows:
        if row['status'] != 'received':
            continue
        key, sha = str(row['id']), row['sha256']
        path = objects / sha
        if (hashes.get(key, sha) != sha or not signature(path, selection[key]['fmt'])
                or path.stat().st_size != row['bytes']):
            raise ValueError('object drift')
        with path.open('rb') as stream:
            if hashlib.file_digest(stream, 'sha256').hexdigest() != sha:
                raise ValueError('object checksum mismatch')


def guard(output, rows, snapshot, requested):
    selection = _selection()
    if len(requested) != 48 or set(requested) != set(selection):
        raise ValueError('incomplete wave')
    hashes = version_hashes(snapshot, selection)
    lines = [key + '|' + value for key, value in hashes.items()]
    now = time.time()
    pinned = output / 'wave-start'
    seal = output / 'wave-inventory'
    if pinned.is_symlink() or seal.is_symlink():
        raise ValueError('unsafe wave marker')
    fresh = not pinned.exists()
    if fresh:
        if rows or seal.exists() or (output / 'journal.jsonl').exists():
            raise ValueError('missing wave start')
        start = int(now)
    else:
        raw = pinned.read_text()
        if not re.fullmatch('[1-9][0-9]{0,18}', raw):
            raise ValueError('invalid wave start')
        start = int(raw)
    if not available(rows, now, start):
        raise ValueError('wave stopped')
    _verify_objects(output, rows, hashes, selection)
    # Pin the start and the complete historical inventory before the first send.
    # An old closed journal is only read by available(), never upgraded here.
    fingerprint = hashlib.sha256((str(start) + '\n' + '\n'.join(sorted(lines))).encode()).hexdigest()
    if fresh:
        with pinned.open('x') as stream:
            stream.write(str(start))
        with seal.open('x') as stream:
            stream.write(fingerprint)
    elif not seal.is_file() or seal.read_text() != fingerprint or not rows:
        raise ValueError('missing receipts or version inventory drift')
    return start, hashes


def version_hashes(snapshot, selection):
    expected = {key for key, row in selection.items() if row['origin'] == 'version'}
    if snapshot.is_symlink() or not snapshot.is_file():
        raise ValueError('invalid version inventory')
    lines = snapshot.read_text().splitlines()
    hashes = dict(line.split('|') for line in lines)
    if (len(lines) != 34 or set(hashes) != expected or len(set(hashes.values())) != 34
            or any(not SHA.fullmatch(sha) for sha in hashes.values())):
        raise ValueError('invalid version inventory')
    return hashes


def verify_closed_sources(root, rows):
    selection = _selection()
    csv_path = root / 'candidates.csv'
    expected = [(5419, 'received'), (17513, 'received'), (21168, 'received'), (19439, 'attempts_exhausted')]
    if (csv_path.is_symlink() or hashlib.sha256(csv_path.read_bytes()).hexdigest() != DIGEST
            or [(r['id'], r['status']) for r in rows] != expected):
        raise ValueError('unexpected closed selection')
    hashes = version_hashes(root / 'versions', selection)
    if any(str(r['id']) not in hashes for r in rows if r['status'] == 'received'):
        raise ValueError('missing historical version')
    _verify_objects(root / 'fetched', rows, hashes, selection)
