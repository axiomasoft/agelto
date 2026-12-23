"""Check hand-picked structural landmarks against the frozen legacy bytes, offline.

This script neither reads a generated profile nor produces annotations. It emits
only public fixture IDs, chosen addresses, format codes and counts.
"""
from collections import Counter
import gzip
import hashlib
import io
import json
from pathlib import Path
import re
import struct
import subprocess
import sys
import zipfile

INSIDE = __name__ == '__main__' and sys.argv[1:] == ['--inside']
if INSIDE:
    sys.path.insert(0, '/')

from legacy import CELLS, MAX_RECORDS, OLE
from structure import IMAGE, MIB, Unsafe, command, xml
from worksheet_proof import bounded_reader, worksheets

ROOT = Path('/') if Path(__file__).parent == Path('/') else Path(__file__).resolve().parents[2] / 'resources/corpus'


def require(valid):
    if not valid:
        raise Unsafe('landmark_structure')


def unique(pairs):
    require(len(pairs) == len(dict(pairs)))
    return dict(pairs)


def selection(root):
    def read(name):
        return json.loads((root / name).read_text(), object_pairs_hook=unique)

    prior = {item['code'] for item in read('common/manifest.json')['overlays']}
    rows = read('estimates/manifest.json')['fixtures']
    expected = read('common/legacy-landmarks.json')
    subset = [r for r in rows if r['code'] not in prior]
    checks = expected['fixtures']
    require(expected['schema'] == 'manual-landmarks/1' and len(rows) == 51 and len(prior) == 9
            and len(subset) == len(checks) == 42 and set(checks) == {r['code'] for r in subset})
    for item in subset:
        code = item['code']
        require(re.fullmatch('[A-Z0-9-]+', code) and re.fullmatch('[a-z0-9]+', item['source_format']))
        require(isinstance(checks[code], dict) and 2 <= len(checks[code]) <= 64)
        require(all(re.fullmatch(r'[a-zA-Z0-9:/!]{1,60}', a) for a in checks[code]))
    return [(item, checks[item['code']]) for item in subset]


def xlsx(archive, read):
    paths = {p for p in archive.namelist() if re.fullmatch(r'xl/worksheets/[^/]+\.xml', p)}
    for n, (_, path) in enumerate(worksheets(read, paths), 1):
        prefix = f'sheet:{n}'
        sheet = read(path)
        empty = True
        for row in sheet.iterfind('{*}sheetData/{*}row'):
            if row.get('hidden') in ('1', 'true'):
                yield prefix + '/row:' + row.get('r'), 'hidden'
            for cell in row.iterfind('{*}c'):
                empty = False
                value = cell.findtext('{*}v')
                kind = cell.get('t', 'n')
                if cell.find('{*}f') is not None:
                    feature = 'cached' if value else 'uncached'
                elif kind == 'inlineStr':
                    feature = 'inline'
                elif value is None:
                    feature = 'blank'
                else:
                    feature = {'n': 'numeric', 'e': 'error', 's': 'shared'}.get(kind, 'other')
                yield prefix + '!' + cell.get('r'), feature
        if empty:
            yield prefix, 'no_cells'
        for merge in sheet.iterfind('{*}mergeCells/{*}mergeCell'):
            yield prefix + '!' + merge.get('ref'), 'merge'


def xml_members(archive, fmt):
    raw = bounded_reader(archive)

    def read(name):
        return xml(raw(name))

    if fmt == 'xlsx':
        yield from xlsx(archive, read)
    elif fmt == 'docx':
        for t, table in enumerate(read('word/document.xml').iterfind('.//{*}tbl'), 1):
            for r, row in enumerate(table.iterfind('{*}tr'), 1):
                prefix = f'table:{t}/row:{r}'
                cells = row.findall('{*}tc')
                yield prefix, dict(cells=len(cells))
                for i, cell in enumerate(cells, 1):
                    yield prefix + f'/cell:{i}', dict(paragraphs=len(cell.findall('{*}p')))
    elif fmt == 'gsfx':
        for n, pos in enumerate(read('Data.xml').iterfind('.//{*}Position'), 1):
            yield f'data/position:{n}', dict(children=len(pos), attributes=len(pos.attrib),
                                             descendants=sum(1 for _ in pos.iter()) - 1)
    else:
        raise Unsafe('unknown_container')


def substream(data, pos, stream_type):
    depth = 0
    for _ in range(MAX_RECORDS):
        require(pos + 4 <= len(data))
        kind, length = struct.unpack_from('<HH', data, pos)
        pos += 4
        require(length <= 8224 and pos + length <= len(data) and kind != 0x2F)
        if not depth:
            require(kind == 0x809 and struct.unpack_from('<HH', data, pos) == (0x600, stream_type))
        if kind == 0x809:
            depth += 1
        elif kind == 10:
            depth -= 1
            if depth == 0:
                return
        elif depth == 1:
            yield kind, data[pos:pos+length]
        pos += length
    raise Unsafe('biff_limit')


def xls(data):
    import olefile
    with olefile.OleFileIO(io.BytesIO(data), raise_defects=olefile.DEFECT_INCORRECT) as ole:
        key = 'Workbook' if ole.exists('Workbook') else 'Book'
        require(ole.get_size(key) <= min(32*MIB, len(data)))
        with ole.openstream(key) as stream:
            body = stream.read(32*MIB+1)
    offsets = [struct.unpack_from('<I', value)[0] for kind, value in substream(body, 0, 5) if kind == 0x85]
    require(0 < len(offsets) == len(set(offsets)) <= 4096)
    types = {0xFD: 'labelsst', 0xBD: 'mulrk', 0x27E: 'rk', 6: 'formula', 0x203: 'number'}
    for n, start in enumerate(offsets, 1):
        empty = True
        for kind, value in substream(body, start, 0x10):
            if kind in CELLS:
                empty = False
                row, col = struct.unpack_from('<HH', value)
                yield f'sheet:{n}!R{row+1}C{col+1}', types.get(kind, 'other')
        if empty:
            yield f'sheet:{n}', 'no_cells'


def pdf(data):
    images = command(['pdfimages', '-list', '-'], data)
    layout = command(['pdftotext', '-layout', '-', '-'], data)
    require(layout.endswith(b'\x0c'))
    counts = Counter()
    for line in images.splitlines()[2:]:
        cols = line.split()
        require(len(cols) >= 5 and cols[0].isdigit())
        if cols[2] == b'image':
            page = int(cols[0])
            counts[page] += 1
            yield f'page:{page}/image:{counts[page]}', dict(width=int(cols[3]), height=int(cols[4]))
    for n, page in enumerate(layout.split(b'\x0c')[:-1], 1):
        yield f'page:{n}/layout', dict(nonempty_lines=sum(bool(line.strip()) for line in page.splitlines()))
        yield f'page:{n}/rasters', dict(count=counts[n])


def rtf(data):
    token = re.compile(rb'\\(?:([a-zA-Z]+)(-?\d+)? ?|.)', re.S)
    pos = cells = rows = 0
    for _ in range(MAX_RECORDS):
        match = token.search(data, pos)
        if not match:
            return
        pos = match.end()
        if match[1] == b'bin':
            require(match[2] and match[2].isdigit() and len(match[2]) <= 8)
            pos += int(match[2])
            require(pos <= len(data))
        elif match[1] == b'cell':
            cells += 1
        elif match[1] == b'row':
            rows += 1
            yield f'row:{rows}', dict(cells=cells)
            cells = 0
    raise Unsafe('rtf_limit')


def jpeg(data):
    from PIL import Image
    with Image.open(io.BytesIO(data), formats=['JPEG']) as image:
        yield 'image:1/frame:1', 'progressive' if image.info.get('progressive') else 'sequential'
        for channel, h, v, table in image.layer:
            yield f'image:1/component:{channel}', dict(horizontal=h, vertical=v, quantization=table)


def observe(data, fmt):
    if data.startswith(OLE):
        yield from xls(data)
    elif fmt == 'jpg':
        yield from jpeg(data)
    elif fmt == 'pdf':
        yield from pdf(data)
    elif fmt == 'rtf':
        yield from rtf(data)
    else:
        with zipfile.ZipFile(io.BytesIO(data)) as archive:
            yield from xml_members(archive, fmt)


def mismatch(expected, observations):
    hits = Counter()
    for address, feature in observations:
        if address in expected:
            hits[address] += 1 if feature == expected[address] else 2
    return [address for address in expected if hits[address] != 1]


def verify():
    for item, expected in selection(ROOT):
        code, fmt = item['code'], item['source_format']
        path = ROOT / 'estimates/sources' / f'{code}.{fmt}.gz'
        require(not path.is_symlink() and path.stat().st_size <= 49*MIB)
        with gzip.open(path, 'rb') as stream:
            data = stream.read(48*MIB+1)
        require(len(data) == item['size_bytes'] <= 48*MIB and hashlib.sha256(data).hexdigest() == item['sha256'])
        bad = mismatch(expected, observe(data, fmt))
        print(json.dumps(dict(code=code, format='xls' if data.startswith(OLE) else fmt,
                              count=len(expected), failed=bad)))


def run():
    here = Path(__file__).resolve().parent
    mounts = {here / name: '/' + name for name in ('legacy_landmarks.py', 'legacy.py', 'structure.py', 'worksheet_proof.py')}
    for name in ('estimates/manifest.json', 'common/manifest.json', 'common/legacy-landmarks.json', 'estimates/sources'):
        mounts[ROOT / name] = '/' + name
    mounts[Path('/usr/lib/python3/dist-packages/olefile')] = '/olefile'
    args = ['docker', 'run', '--rm', '--network', 'none', '--pull', 'never', '--read-only', '--user', '65534:65534',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--log-driver', 'none', '--cpus', '1',
            '--memory', '768m', '--memory-swap', '768m', '--pids-limit', '24', '--ulimit', 'cpu=90:100',
            '--tmpfs', '/tmp:rw,noexec,nosuid,nodev,size=32m,nr_inodes=128,mode=1777']
    for src, dest in mounts.items():
        require(src.exists() and not src.is_symlink() and ',' not in str(src.resolve()))
        args.extend(['--mount', f'type=bind,src={src.resolve()},dst={dest},readonly'])
    args.extend(['--entrypoint', 'timeout', IMAGE, '120', 'python3', '-IB', '/legacy_landmarks.py', '--inside'])
    result = subprocess.run(args, capture_output=True, timeout=140, check=True)
    records = list(map(json.loads, result.stdout.splitlines()))
    require([r['code'] for r in records] == [item['code'] for item, _ in selection(ROOT)])
    failed = {r['code']: r['failed'] for r in records if r['failed']}
    if failed:
        sys.exit('Unverified landmarks ' + json.dumps(failed))
    print(len(records), 'documents', sum(r['count'] for r in records), 'landmarks')
    for fmt in sorted({r['format'] for r in records}):
        rows = [r for r in records if r['format'] == fmt]
        print(fmt, len(rows), sum(r['count'] for r in rows))


if __name__ == '__main__':
    if INSIDE:
        verify()
    else:
        run()
