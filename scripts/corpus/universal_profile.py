"""Read-only structural baseline. Never an estimate or semantic label.

Raw corpus documents are opened only by the bounded, disconnected worker. No
Office renderer, macro engine, executable attachment or application class runs.
"""
import argparse
from collections import Counter
import gzip
import hashlib
import io
import json
from pathlib import Path
import re
import stat
import struct
import subprocess
import sys
import tempfile
import zipfile

INSIDE = __name__ == '__main__' and sys.argv[1:] == ['--inside']
if INSIDE:
    sys.path.insert(0, '/')

from legacy import CELLS, MAX_RECORDS, OLE, inspect_legacy
from structure import IMAGE, MAX_XML, MIB, Profile, Unsafe, command, xml
from worksheet_proof import worksheets, records

ROOT = Path('/') if INSIDE else Path(__file__).resolve().parents[2] / 'resources/corpus'
INVENTORY = ROOT / 'common/legacy-profile.json'


def sha(data):
    return hashlib.sha256(data).hexdigest()


def part(address, raw, **counts):
    return dict(address=address, bytes=len(raw), sha256=sha(raw), **counts)


def check(ok):
    if not ok:
        raise Unsafe('invalid_structure')


def worksheet(root, number):
    counts = Counter()
    first = last = None
    for _, addr, kind, _, formula, value, _ in records(root, number):
        first = first or addr
        last = addr
        counts['cells'] += 1
        counts['formulas'] += formula is not None
        counts['uncached'] += formula is not None and not value
        counts['errors'] += kind == 'e'
        counts['shared_refs'] += kind == 's'
        counts['blank'] += formula is None and value is None
    rows = root.findall('{*}sheetData/{*}row')
    columns = root.findall('{*}cols/{*}col')
    return dict(counts, first=first, last=last, rows=len(rows),
                merges=len(root.findall('{*}mergeCells/{*}mergeCell')),
                hidden_rows=sum(r.get('hidden') in ('1', 'true') for r in rows),
                hidden_column_ranges=sum(c.get('hidden') in ('1', 'true') for c in columns))


def package(data, fmt):
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        names = set(z.namelist())
        check(0 < len(names) == len(z.infolist()) <= 10000)
        check(sum(e.file_size for e in z.infolist()) <= 128 * MIB)
        for e in z.infolist():
            check(not e.flag_bits & 1 and not stat.S_ISLNK(e.external_attr >> 16)
                  and e.file_size <= min(32*MIB, 200 * max(1, e.compress_size)))
        sheets = {}
        if fmt == 'xlsx':
            paths = {n for n in names if re.fullmatch(r'xl/worksheets/[^/]+\.xml', n)}
            order = list(worksheets(lambda name: xml(z.read(name)), paths))
            states = xml(z.read('xl/workbook.xml')).findall('{*}sheets/{*}sheet')
            for i, ((_, name), sheet) in enumerate(zip(order, states, strict=True), 1):
                visibility = sheet.get('state', 'visible')
                check(visibility in ('visible', 'hidden', 'veryHidden'))
                sheets[name] = (i, visibility)
        for ordinal, entry in enumerate(z.infolist(), 1):
            name = entry.filename
            raw = z.read(entry)
            metadata = {}
            address = f'member:{ordinal}'
            if name in sheets:
                i, state = sheets[name]
                check(len(raw) <= MAX_XML)
                address = f'sheet:{i}'
                metadata.update(visibility=state, **worksheet(xml(raw), i))
            elif name == 'xl/sharedStrings.xml':
                address = 'shared_strings'
                metadata['strings'] = len(xml(raw).findall('{*}si'))
            elif name == 'xl/styles.xml':
                address = 'styles'
                metadata['formats'] = len(xml(raw).findall('{*}cellXfs/{*}xf'))
            elif name == 'word/document.xml':
                address = 'document'
                body = xml(raw)
                metadata.update(paragraphs=len(body.findall('.//{*}p')), tables=len(body.findall('.//{*}tbl')),
                                rows=len(body.findall('.//{*}tr')), cells=len(body.findall('.//{*}tc')),
                                sections=len(body.findall('.//{*}sectPr')))
            elif fmt == 'gsfx' and name == 'Data.xml':
                address = 'data'
                body = xml(raw)
                metadata.update(chapters=len(body.findall('.//{*}Chapter')),
                                positions=len(body.findall('.//{*}Position')),
                                resources=len(body.findall('.//{*}Resource')))
            elif name.lower().endswith('.rels'):
                metadata['external_refs'] = sum(link.get('TargetMode') == 'External' for link in xml(raw))
            elif '/media/' in name or '/embeddings/' in name:
                metadata['binary_object'] = True
            yield part(address, raw, member=ordinal, **metadata)


def embedded_count(data):
    # pdfdetach needs seekable input. The private file stays on the worker tmpfs.
    # Read only the count. Names and attachment bytes must not enter the profile.
    with tempfile.NamedTemporaryFile() as document:
        document.write(data)
        document.flush()
        output = command(['pdfdetach', '-list', document.name], b'')
    header = re.match(rb'([0-9]{1,6}) embedded files?\r?\n', output)
    if not header:
        raise Unsafe('attachment_inventory')
    return int(header[1])


def pdf(data):
    # Hash the page observation, not the source PDF as a whole. Poppler supplies
    # physical dimensions and text-layer geometry; no page text leaves the worker.
    info = command(['pdfinfo', '-'], data)
    total = int(re.search(rb'(?m)^Pages:\s*(\d+)', info)[1])
    check(0 < total <= 200)
    info = command(['pdfinfo', '-f', '1', '-l', str(total), '-'], data)
    rotations = [int(deg) for deg in re.findall(rb'(?m)^Page\s+\d+ rot:\s*(-?\d+)', info)]
    check(len(rotations) == total)
    body = command(['pdftotext', '-bbox-layout', '-', '-'], data)
    pages = xml(body[body.index(b'<doc>'):body.rindex(b'</doc>')+6]).findall('page')
    check(len(pages) == total)
    for n, (page, angle) in enumerate(zip(pages, rotations, strict=True), 1):
        words = page.findall('.//word')
        geometry = [[float(w.get(k)) for k in ('xMin', 'yMin', 'xMax', 'yMax')] for w in words]
        dims = [float(page.get(k)) for k in ('width', 'height')]
        check(all(0 < d <= 1000000 for d in dims))
        observation = json.dumps([n, dims, angle, geometry], separators=(',', ':'), allow_nan=False).encode()
        raster = command(['pdftoppm', '-gray', '-scale-to', '256', '-singlefile', '-f', str(n), '-l', str(n), '-'], data)
        header = re.match(rb'P5\s+([0-9]+)\s+([0-9]+)\s+255\n', raster)
        check(header and len(raster)-header.end() == int(header[1])*int(header[2]) <= 256**2)
        yield dict(address=f'page:{n}', layout_sha256=sha(observation), preview_sha256=sha(raster),
                   ink_pixels=sum(px < 240 for px in raster[header.end():]), rotation=angle, points=dims,
                   lines=len(page.findall('.//line')), words=len(words), no_text=not words)


def biff(data):
    # BoundSheet8 points into the Workbook stream. Cross-check BOF/EOF framing
    # against legacy.inspect_legacy before using these ordinal-only addresses.
    pos = 0
    offsets = []
    while pos + 4 <= len(data):
        kind, size = struct.unpack_from('<HH', data, pos)
        if kind == 0x85:
            offset, state, category = struct.unpack_from('<IBB', data, pos+4)
            check(category == 0 and state & 3 < 3)
            offsets.append((offset, state & 3))
        if kind == 0x0A:
            break
        pos += 4 + size
    check(0 < len(offsets) <= 4096)
    for i, (start, state) in enumerate(offsets, 1):
        pos = start
        depth = cells = formulas = merged = 0
        rows = set()
        for _ in range(MAX_RECORDS):
            kind, size = struct.unpack_from('<HH', data, pos)
            payload = pos + 4
            pos = payload + size
            check(pos <= len(data))
            if kind == 0x809:
                depth += 1
            elif kind == 0x0A:
                depth -= 1
                if depth == 0:
                    break
            elif depth == 1 and kind in CELLS:
                row, column = struct.unpack_from('<HH', data, payload)
                rows.add(row + 1)
                cells += struct.unpack_from('<H', data, pos-2)[0] - column + 1 if kind == 0xBD else 1
                formulas += kind == 0x06
            elif depth == 1 and kind == 0xE5:
                merged += struct.unpack_from('<H', data, payload)[0]
        check(depth == 0)
        yield part(f'sheet:{i}', data[start:pos], offset=start, visibility=('visible','hidden','veryHidden')[state],
                   cells=cells, formulas=formulas, merges=merged, rows=len(rows),
                   first_row=min(rows, default=None), last_row=max(rows, default=None))


def binary(data, fmt, stats):
    check(not stats.get('encrypted'))
    if fmt == 'rtf':
        check(stats['status'] == 'profiled')
        yield part('rtf:1', data, **{k: stats[k] for k in ('paragraphs', 'sections', 'rows', 'cells',
                                                           'pictures', 'objects', 'fields')})
        return
    import olefile
    with olefile.OleFileIO(io.BytesIO(data), raise_defects=olefile.DEFECT_INCORRECT) as ole:
        check(stats['status'] in ('profiled', 'inventory_only'))
        for i, path in enumerate(ole.listdir(), 1):
            check(ole.get_size(path) <= len(data))
            with ole.openstream(path) as stream:
                raw = stream.read(len(data)+1)
            check(len(raw) == ole.get_size(path))
            role = path[0].casefold() if len(path) == 1 else ''
            if role in ('book', 'workbook') and fmt == 'xls':
                check(stats['status'] == 'profiled')
                sheets = list(biff(raw))
                check(len(sheets) == stats['worksheet_parts'] and sum(s['cells'] for s in sheets) == stats['cells'])
                yield part('workbook', raw, stream=i)
                yield from sheets
            elif role == 'worddocument' and fmt == 'doc':
                yield part('word', raw, stream=i, fib=stats['fib_version'], table_stream=stats['table_stream'])
            else:
                yield part(f'stream:{i}', raw)


LIMITS = {'xlsx': ['formula_execution', 'rendering'], 'docx': ['layout', 'pagination'],
          'pdf': ['full_resolution', 'ocr', 'vector_paths'], 'gsfx': ['business_fields', 'attachment_content'],
          'xls': ['formula_execution', 'rendering'], 'doc': ['paragraphs', 'tables', 'pagination'],
          'rtf': ['layout', 'pagination'], 'jpg': ['pixels', 'ocr']}


def detect(data):
    if data.startswith((OLE, b'{\\rtf')):
        profile = Profile(data)
        inspect_legacy(profile, data)
        return profile.out['format'], profile.out
    if data.startswith(b'%PDF-'):
        return 'pdf', {}
    if data.startswith(b'\xff\xd8\xff'):
        return 'jpg', {}
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        names = set(z.namelist())
        kinds = [fmt for key, fmt in (('xl/workbook.xml', 'xlsx'), ('word/document.xml', 'docx'),
                                      ('Data.xml', 'gsfx')) if key in names]
        check(len(kinds) == 1)
        return kinds[0], {}


def describe(data, fmt, stats):
    if fmt in ('xlsx', 'docx', 'gsfx'):
        return list(package(data, fmt))
    if fmt in ('rtf', 'xls', 'doc'):
        return list(binary(data, fmt, stats))
    if fmt == 'pdf':
        return list(pdf(data))
    if fmt == 'jpg':
        from PIL import Image
        with Image.open(io.BytesIO(data), formats=['JPEG']) as photo:
            return [part('image:1', data, width=photo.width, height=photo.height, bands=len(photo.getbands()))]
    raise Unsafe('unsupported')


def inside():
    entries = json.loads(Path('/manifest.json').read_text())['fixtures']
    for entry in entries:
        code = entry['code']
        fmt = entry['source_format']
        check(re.fullmatch('[A-Z0-9-]+', code) and fmt in LIMITS)
        path = Path('/sources', f'{code}.{fmt}.gz')
        check(not path.is_symlink() and path.stat().st_size <= 49*MIB)
        with gzip.open(path, 'rb') as stream:
            data = stream.read(48*MIB+1)
        check(len(data) == entry['size_bytes'] <= 48*MIB and sha(data) == entry['sha256'])
        try:
            physical, stats = detect(data)
            parts = describe(data, physical, stats)
            check(parts and len({p['address'] for p in parts}) == len(parts))
            record = dict(code=code, sha256=sha(data), declared=fmt, format=physical, parts=parts, unverified=LIMITS[physical])
            if physical == 'pdf':
                record['embedded_files'] = embedded_count(data)
        except Exception as error:
            record = dict(code=code, failed=str(error) if isinstance(error, Unsafe) else type(error).__name__)
        print(json.dumps(record, separators=(',', ':')))


def run():
    folder = Path(__file__).resolve().parent
    mounts = {folder / name: '/' + name for name in ('universal_profile.py', 'structure.py', 'legacy.py', 'worksheet_proof.py')}
    mounts.update({ROOT / 'estimates/manifest.json': '/manifest.json', ROOT / 'estimates/sources': '/sources',
                   Path('/usr/lib/python3/dist-packages/olefile'): '/olefile'})
    args = ['docker', 'run', '--rm', '--network', 'none', '--pull', 'never', '--read-only', '--user', '65534:65534',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--log-driver', 'none', '--cpus', '1',
            '--memory', '768m', '--memory-swap', '768m', '--pids-limit', '24', '--ulimit', 'cpu=90:100',
            '--tmpfs', '/tmp:rw,noexec,nosuid,nodev,size=32m,nr_inodes=128,mode=1777']
    for src, dest in mounts.items():
        check(src.exists() and not src.is_symlink() and ',' not in str(src.resolve()))
        args.extend(['--mount', f'type=bind,src={src.resolve()},dst={dest},readonly'])
    args.extend(['--entrypoint', 'timeout', IMAGE, '120', 'python3', '-IB', '/universal_profile.py', '--inside'])
    result = subprocess.run(args, capture_output=True, timeout=140, check=True)
    rows = list(map(json.loads, result.stdout.splitlines()))
    failures = {r['code']: r['failed'] for r in rows if 'failed' in r}
    if failures:
        raise Unsafe(failures)
    expected = json.loads((ROOT / 'estimates/manifest.json').read_text())['fixtures']
    check(len(rows) == 51 and len(set(row['sha256'] for row in rows)) == 51)
    check([(r['code'], r['sha256'], r['declared']) for r in rows]
          == [(r['code'], r['sha256'], r['source_format']) for r in expected])
    return dict(schema='offline-profile/1', image=IMAGE, fixtures=rows)


def differences(expected, observed):
    changed = []
    check(expected['schema'] == observed['schema'] and expected['image'] == observed['image'])
    for old, new in zip(expected['fixtures'], observed['fixtures'], strict=True):
        code = old['code']
        if old | {'parts': []} != new | {'parts': []}:
            changed.append(code)
        previous = {part['address']: part for part in old['parts']}
        current = {part['address']: part for part in new['parts']}
        if [p['address'] for p in old['parts']] != [p['address'] for p in new['parts']]:
            changed.append(code + '/order')
        changed.extend(code + '/' + address for address in sorted(previous.keys() | current.keys())
                       if previous.get(address) != current.get(address))
    return changed


if __name__ == '__main__':
    if INSIDE:
        inside()
    else:
        parser = argparse.ArgumentParser(description=__doc__)
        parser.add_argument('--write', type=Path, help='Write a new baseline to a non-existing path')
        args = parser.parse_args()
        profile = run()
        if args.write:
            with args.write.open('x') as f:
                json.dump(profile, f, indent=2)
                f.write('\n')
        else:
            changed = differences(json.loads(INVENTORY.read_text()), profile)
            if changed:
                sys.exit('Structural profile mismatch ' + ', '.join(changed[:20]))
        print(len(profile['fixtures']), 'documents,', sum(len(r['parts']) for r in profile['fixtures']), 'observations')
