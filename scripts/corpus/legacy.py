"""Static legacy Office features. Real inputs belong only in structure.py's sandbox."""
from collections import Counter
import hashlib
import io
import re
import struct

OLE = b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1'
MAX_STREAM = 32 * 1024**2
MAX_RECORDS = 500_000
# BIFF8 nonblank cells only. MulRk packs several consecutive numbers in one record.
CELLS = {0x06: 'formula', 0x203: 'number', 0x27E: 'number', 0xBD: 'number',
         0xFD: 'text', 0x204: 'text', 0x205: 'bool_error'}


def _biff(profile, data):
    """Inventory worksheet substreams. No formula evaluation or external references."""
    out = profile.out
    out.update(sheets=0, hidden=0, rows=0, hidden_rows=0, merges=0, cells=0, formulas=0,
               worksheet_parts=0, macro_sheets=0)
    offsets = set()
    types = Counter()
    stack = []
    pos = 0
    last_row = None
    row = []
    for _ in range(MAX_RECORDS):
        if not stack and pos and (pos == len(data) or data[pos:pos+4] == bytes(4)):
            break
        kind, size = struct.unpack_from('<HH', data, pos)
        end = pos + 4 + size
        if size > 8224 or end > len(data):
            raise ValueError
        record = data[pos+4:end]
        if kind == 0x809:  # BOF
            version, stream_type = struct.unpack_from('<HH', record)
            if version != 0x600:
                out['reason'] = 'unsupported_biff'
                return
            if not pos and stream_type != 5:
                raise ValueError
            if stream_type == 0x10:
                offsets.remove(pos)
                out['worksheet_parts'] += 1
                last_row = None
            stack.append(stream_type)
        elif kind == 0x0A:  # EOF
            if stack.pop() == 0x10 and row:
                profile.shape('|'.join(row))
                row.clear()
        elif kind == 0x2F:  # FilePass
            out.update(encrypted=True, reason='encrypted')
            return
        elif stack[-1] == 5 and kind == 0x85:  # BoundSheet8
            start, state, sheet_type = struct.unpack_from('<IBB', record)
            out['sheets'] += 1
            out['hidden'] += (state & 3) in (1, 2)
            out['macro_sheets'] += sheet_type in (1, 6)
            if sheet_type == 0:
                if start in offsets or start >= len(data):
                    raise ValueError
                offsets.add(start)
        elif stack[-1] == 0x10:
            if kind == 0x208:
                out['hidden_rows'] += bool(record[12] & 0x20)
            elif kind == 0xE5:
                count, = struct.unpack_from('<H', record)
                if size != 2 + count * 8:
                    raise ValueError
                out['merges'] += count
                for first, last, left, right in struct.iter_unpack('<HHHH', record[2:]):
                    profile.shape(f'merge:{left}:{right}:{last-first}')
            elif kind in CELLS:
                r, col = struct.unpack_from('<HH', record)
                n = 1
                if kind == 0xBD:
                    n = struct.unpack_from('<H', record, size-2)[0] - col + 1
                    if n < 1 or size != n * 6 + 6:
                        raise ValueError
                if col + n > 256 or size < 6:
                    raise ValueError
                if r != last_row:
                    if row:
                        profile.shape('|'.join(row))
                        row.clear()
                    last_row = r
                    out['rows'] += 1
                if len(row) + n > 256:
                    raise ValueError
                if kind == 0x06:
                    length, = struct.unpack_from('<H', record, 20)
                    if not length or length + 22 > size:
                        raise ValueError
                    out['formulas'] += 1
                    profile.formulas.add(hashlib.blake2b(record[22:22+length], digest_size=12).hexdigest())
                types[CELLS[kind]] += n
                out['cells'] += n
                row.extend(f'{c}:{CELLS[kind]}' for c in range(col, col+n))
        pos = end
    else:
        out.update(status='blocked', reason='record_limit')
        return
    if stack or offsets or any(data[pos:]):
        raise ValueError
    out.update(cell_types=dict(types), status='profiled' if out['worksheet_parts'] else 'inventory_only')


def _ole(profile, data):
    out = profile.out
    out.update(format='ole', status='unsupported')
    try:
        import olefile
    except ImportError:
        out['reason'] = 'no_ole_reader'
        return
    with olefile.OleFileIO(io.BytesIO(data), raise_defects=olefile.DEFECT_INCORRECT) as ole:
        paths = ole.listdir()
        if len(paths) > 4096 or any(len(path) > 32 for path in paths):
            out.update(status='blocked', reason='stream_limit')
            return
        roots = {p[0].casefold(): p for p in paths if len(p) == 1}
        names = {part.casefold() for p in paths for part in p}
        out.update(status='inventory_only', streams=len(paths), nested_streams=len(paths)-len(roots),
                   macros=bool(names & {'vba', 'macros', '_vba_project_cur'}),
                   embedding_hint=bool(names & {'objectpool', '\x01ole10native', 'package'}),
                   encrypted='encryptedpackage' in roots)
        main = {'workbook', 'book', 'worddocument'} & roots.keys()
        if out['encrypted'] or len(main) != 1:
            return
        key = main.pop()
        out['format'] = 'doc' if key == 'worddocument' else 'xls'
        size = ole.get_size(roots[key])
        if size > min(len(data), MAX_STREAM):
            out.update(status='blocked', reason='stream_limit')
            return
        with ole.openstream(roots[key]) as stream:
            if key == 'worddocument':
                marker, version, flags = struct.unpack('<HH6xH', stream.read(12))
                if marker != 0xA5EC:
                    raise ValueError
                out.update(fib_version=version, encrypted=bool(flags & 0x100),
                           table_stream=('1table' if flags & 0x200 else '0table') in roots)
            else:
                _biff(profile, stream.read(MAX_STREAM + 1))


def _rtf(profile, data):
    """Control word counts only. Escaped slashes and binary payloads are opaque."""
    out = profile.out
    out.update(format='rtf', status='partial')
    if len(data) > MAX_STREAM:
        out.update(status='blocked', reason='stream_limit')
        return
    control = re.compile(rb'\\(?:([A-Za-z]+)(-?[0-9]+)? ?|.)', re.S)
    counts = Counter()
    pos = 0
    width = 0
    for _ in range(MAX_RECORDS):
        match = control.search(data, pos)
        if not match:
            out.update(status='profiled', rows=counts[b'row'], cells=counts[b'cell'],
                       pictures=counts[b'pict'], objects=counts[b'object'], paragraphs=counts[b'par'],
                       fields=counts[b'field'], sections=counts[b'sect'])
            return
        pos = match.end()
        name = match[1]
        if name == b'bin':
            if not match[2] or len(match[2]) > 8 or not match[2].isdigit():
                raise ValueError
            pos += int(match[2])
            if pos > len(data):
                raise ValueError
        elif name in (b'cell', b'row', b'pict', b'object', b'par', b'field', b'sect'):
            counts[name] += 1
            if name == b'cell':
                width += 1
            elif name == b'row':
                profile.shape(f'row:{width}')
                width = 0
    out.update(status='blocked', reason='record_limit')


def inspect_legacy(profile, data):
    try:
        if data.startswith(OLE):
            _ole(profile, data)
        elif data.startswith(b'{\\rtf'):
            _rtf(profile, data)
    except (OSError, ValueError, LookupError, TypeError, RuntimeError, struct.error, OverflowError, AssertionError):
        profile.out['status'] = 'unreadable'
