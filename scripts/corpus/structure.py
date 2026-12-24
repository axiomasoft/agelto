"""Offline, bounded document comparison. Output excludes source names, strings and formulas."""
import argparse
from collections import Counter
import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import xml.etree.ElementTree as ET
import zipfile

IMAGE = 'agelto/worker-prepare:local-dba6a3545-p4'
MIB = 1024 * 1024
MAX_INPUT = 128 * MIB
MAX_XML = 24 * MIB
MAX_SKETCH = 1024
EXTENSIONS = set('pdf xml xlsx docx xls doc jpg png dwg txt rtf ods odt gge gsfx zip rar 7z dbf dbt mdx'.split())


class Unsafe(Exception):
    """Only constant reason codes may leave the sandbox."""


class NoDoctype(ET.TreeBuilder):
    def doctype(self, *args):
        raise Unsafe('doctype')


def xml(data):
    return ET.fromstring(data, parser=ET.XMLParser(target=NoDoctype()))


def digest(text):
    return hashlib.blake2b(text.encode(), digest_size=12).hexdigest()


class Profile:
    def __init__(self, data):
        self.out = dict(sha256=hashlib.sha256(data).hexdigest(), size_bytes=len(data),
                        format='unknown', status='unsupported')
        self.words = []
        self.shapes = set()
        self.formulas = set()

    def text(self, text):
        if len(self.words) >= 100_000:
            self.out['text_truncated'] = True
            return
        for word in re.finditer(r'[^\W\d_]+', text.casefold().replace('ё', 'е')):
            self.words.append(word[0][:80])
            if len(self.words) >= 100_000:
                self.out['text_truncated'] = True
                break

    def shape(self, value):
        self.shapes.add(digest(value))

    def result(self):
        self.out['words'] = len(self.words)
        self.out['shapes'] = len(self.shapes)
        self.out['formula_patterns'] = len(self.formulas)
        features = {digest(' '.join(self.words[i:i + 3])) for i in range(len(self.words) - 2)}
        # Bottom-k samples contain no quoted strings. The reference index stays local.
        return dict(stats=self.out, text=sorted(features)[:MAX_SKETCH],
                    layout=sorted(self.shapes)[:MAX_SKETCH], formulas=sorted(self.formulas)[:MAX_SKETCH])


def inventory(profile, names):
    kinds = Counter()
    unsafe = nested = 0
    for name in names:
        name = name.replace('\\', '/').casefold()
        if name.startswith('/') or '..' in name.split('/') or re.match(r'^[a-z]:', name):
            unsafe += 1
        if not name.endswith('/'):
            ext = name.rpartition('.')[2]
            nested += ext in ('zip', 'rar', '7z', 'tar', 'gz') or bool(re.fullmatch(r'\d{3}', ext))
            kinds[ext if ext in EXTENSIONS else 'other'] += 1
    profile.out.update(entries=len(names), member_types=dict(kinds), nested_archives=nested, unsafe_paths=unsafe)


def spreadsheet(profile, names, read):
    book = read('xl/workbook.xml')
    sheets = list(book.iterfind('.//{*}sheet'))
    paths = sorted(n for n in names if re.fullmatch(r'xl/worksheets/[^/]+\.xml', n))
    out = profile.out
    out.update(format='xlsx', sheets=len(sheets), worksheet_parts=len(paths),
               hidden=sum(s.get('state') in ('hidden', 'veryHidden') for s in sheets),
               rows=0, cells=0, formulas=0, uncached=0, merges=0, hidden_rows=0)
    if len(paths) != len(sheets) or not sheets:
        raise Unsafe('incomplete_sheet_inventory')
    shared = []
    if 'xl/sharedStrings.xml' in names:
        shared = [''.join(si.itertext()) for si in read('xl/sharedStrings.xml').iterfind('{*}si')]
    types = Counter()
    for path in paths:
        sheet = read(path)
        for row in sheet.iterfind('.//{*}row'):
            out['rows'] += 1
            out['hidden_rows'] += row.get('hidden') in ('1', 'true')
            shape = []
            for cell in row.iterfind('{*}c'):
                col = re.match('[A-Z]{1,3}', cell.get('r', ''))
                value = cell.findtext('{*}v')
                kind = cell.get('t', 'n')
                formula = cell.find('{*}f')
                if formula is not None:
                    out['formulas'] += 1
                    out['uncached'] += value is None or value == ''
                    kind = 'formula'
                    profile.formulas.add(digest(re.sub(r'\d+', '#', formula.text or '')))
                elif kind == 's' and value is not None:
                    if not value.isdecimal() or int(value) >= len(shared):
                        raise Unsafe('shared_string_index')
                    profile.text(shared[int(value)])
                    kind = 'text'
                elif kind in ('inlineStr', 'str'):
                    profile.text(''.join(cell.itertext()))
                    kind = 'text'
                elif value is None:
                    continue
                elif kind not in ('n', 'd', 'b', 'e'):
                    kind = 'other'
                types[kind] += 1
                shape.append((col[0] if col else '?') + ':' + kind)
                out['cells'] += 1
            if shape:
                profile.shape('|'.join(shape))
        for merged in sheet.iterfind('.//{*}mergeCell'):
            out['merges'] += 1
            profile.shape('merge:' + re.sub(r'\d+', '#', merged.get('ref', '')))
    out['cell_types'] = dict(types)


def opendocument(profile, doc):
    # Count encoded nodes once. Never expand repeated cells, rows or spaces.
    sheets = list(doc.iterfind('.//{*}table'))
    attrs = '{urn:oasis:names:tc:opendocument:xmlns:table:1.0}'
    out = profile.out
    out.update(format='ods' if doc.find('.//{*}spreadsheet') is not None else 'odt',
               tables=len(sheets), rows=0, cells=0, formulas=0, repetitions=0, merges=0)
    for row in doc.iterfind('.//{*}table-row'):
        out['rows'] += 1
        out['repetitions'] += attrs + 'number-rows-repeated' in row.attrib
        shape = []
        for cell in row:
            out['cells'] += 1
            out['repetitions'] += attrs + 'number-columns-repeated' in cell.attrib
            out['merges'] += attrs + 'number-columns-spanned' in cell.attrib
            formula = cell.get(attrs + 'formula')
            if formula:
                out['formulas'] += 1
                profile.formulas.add(digest(re.sub(r'\d+', '#', formula)))
            shape.append('f' if formula else 'v' if len(cell) else '-')
        profile.shape(''.join(shape))
    for paragraph in doc.iterfind('.//{*}p'):
        profile.text(''.join(paragraph.itertext()))


def inspect_zip(profile, data):
    out = profile.out
    out.update(format='zip', status='inventory_only')
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        members = archive.infolist()
        if len(members) > 10000:
            raise Unsafe('member_limit')
        inventory(profile, archive.namelist())
        names = set(archive.namelist())
        out.update(unpacked_bytes=sum(m.file_size for m in members),
                   encrypted=sum(bool(m.flag_bits & 1) for m in members),
                   symlinks=sum(stat.S_ISLNK(m.external_attr >> 16) for m in members),
                   high_ratio=sum(m.file_size > max(1, m.compress_size) * 200 for m in members),
                   embeddings=sum('/embeddings/' in n for n in names),
                   external_link_parts=sum('/externalLinks/' in n for n in names),
                   macros=any(n.lower().endswith('vbaproject.bin') for n in names))
        if (len(names) != len(members) or out['unsafe_paths'] or out['symlinks'] or out['high_ratio']
                or out['encrypted'] or out['unpacked_bytes'] > 256 * MIB):
            raise Unsafe('archive_risk')
        remaining = 64 * MIB

        def read(name):
            nonlocal remaining
            item = archive.getinfo(name)
            if item.file_size > min(MAX_XML, remaining):
                raise Unsafe('xml_limit')
            remaining -= item.file_size
            return xml(archive.read(item))

        if '[Content_Types].xml' in names and 'xl/workbook.xml' in names:
            spreadsheet(profile, names, read)
        elif '[Content_Types].xml' in names and 'word/document.xml' in names:
            body = read('word/document.xml')
            out.update(format='docx', tables=len(body.findall('.//{*}tbl')),
                       paragraphs=len(body.findall('.//{*}p')), rows=0, cells=0)
            for row in body.iterfind('.//{*}tr'):
                cells = row.findall('{*}tc')
                out['rows'] += 1
                out['cells'] += len(cells)
                profile.shape('row:' + ','.join(str(len(c.findall('{*}p'))) for c in cells))
            for p in body.iterfind('.//{*}p'):
                profile.text(''.join(t.text or '' for t in p.iterfind('.//{*}t')))
        elif {'mimetype', 'content.xml', 'META-INF/manifest.xml'} <= names:
            opendocument(profile, read('content.xml'))
        elif 'Data.xml' in names and 'properties.txt' in {n.lower() for n in names}:
            doc = read('Data.xml')
            positions = doc.findall('.//Position')
            if not positions:
                return
            out.update(format='gsfx', chapters=len(doc.findall('.//Chapter')), positions=len(positions))
            for pos in positions:
                profile.text(pos.get('Caption', ''))
                profile.shape('|'.join(child.tag for child in pos))
        else:
            return
        out['status'] = 'profiled'


def command(args, data):
    result = subprocess.run(args, input=data, stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, timeout=12, check=True)
    if len(result.stdout) > MAX_XML:
        raise Unsafe('tool_output_limit')
    return result.stdout


def pdf(profile, data):
    out = profile.out
    out['format'] = 'pdf'
    info = command(['pdfinfo', '-'], data)
    out['pages'] = int(re.search(rb'(?m)^Pages:\s*(\d+)', info)[1])
    limit = min(out['pages'], 200)
    out['page_limit'] = out['pages'] > limit
    info = command(['pdfinfo', '-f', '1', '-l', str(limit), '-'], data)
    out['rotated'] = sum(int(v) % 360 != 0 for v in re.findall(rb'(?m)^Page\s+\d+ rot:\s*(-?\d+)', info))
    # Discard Poppler's XHTML prologue and metadata, never resolve its public DTD.
    body = command(['pdftotext', '-bbox-layout', '-l', str(limit), '-', '-'], data)
    doc = xml(body[body.index(b'<doc>'):body.rindex(b'</doc>') + 6])
    pages = doc.findall('page')
    out.update(inspected_pages=len(pages), empty_text_pages=0, lines=0)
    for page in pages:
        lines = page.findall('.//line')
        out['empty_text_pages'] += not lines
        out['lines'] += len(lines)
        profile.shape('size:' + page.get('width') + 'x' + page.get('height'))
        for line in lines:
            profile.shape(','.join(str(round(float(line.get(key)) / 12)) for key in ('xMin', 'xMax', 'yMin')))
            profile.text(' '.join(word.text or '' for word in line.findall('word')))
    out['status'] = 'profiled' if len(pages) == out['pages'] else 'partial'


def raster(profile, data):
    # Headers only. No pixel allocation, EXIF export, disk paths or external resolvers.
    code = ('$s=@getimagesizefromstring(stream_get_contents(STDIN));'
            'if(!$s)exit(1);echo json_encode([$s[0],$s[1]]);')
    width, height = json.loads(command(['php', '-n', '-d', 'memory_limit=384M', '-r', code], data))
    if min(width, height) <= 0:
        raise Unsafe('invalid_dimension')
    profile.out.update(status='inventory_only', width=width, height=height, pixels=width * height)


def describe(data, *, nested=False):
    p = Profile(data)
    try:
        if len(data) > MAX_INPUT:
            raise Unsafe('input_limit')
        if data.startswith(b'PK'):
            inspect_zip(p, data)
        elif b'%PDF-' in data[:1024]:
            pdf(p, data)
        elif data.startswith((b'Rar!\x1a\x07', b'7z\xbc\xaf\x27\x1c')):
            p.out['format'] = 'rar' if data.startswith(b'Rar') else '7z'
            if nested:
                p.out['reason'] = 'nested_archive'
                return p.result()
            # A 7z central directory may require a seekable input.
            listing = command(['bsdtar', '-tf', '/input'], b'') if Path('/input').is_file() else command(['bsdtar', '-tf', '-'], data)
            names = listing.decode(errors='replace').splitlines()
            inventory(p, names)
            p.out['status'] = 'inventory_only'
        elif data.startswith(b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1'):
            from legacy import inspect_legacy
            inspect_legacy(p, data)
        elif data.startswith(b'{\\rtf'):
            from legacy import inspect_legacy
            inspect_legacy(p, data)
        elif data.startswith(b'\xff\xd8\xff'):
            p.out['format'] = 'jpeg'
        elif data.startswith(b'\x89PNG\r\n\x1a\n'):
            p.out['format'] = 'png'
        elif data.startswith((b'II*\0', b'MM\0*')):
            p.out['format'] = 'tiff'
        elif data.startswith(b'BM'):
            p.out['format'] = 'bmp'
        elif data.lstrip()[:1] in (b'{', b'[') and len(data) <= MIB:
            p.out['format'] = 'json'
            root = json.loads(data)
            p.out.update(status='inventory_only', entries=len(root), container=type(root).__name__)
        elif data.lstrip(b'\xef\xbb\xbf \r\n\t').startswith(b'<') and len(data) <= MAX_XML:
            root = xml(data)
            p.out.update(format='xml', status='profiled', elements=0)
            for node in root.iter():
                p.out['elements'] += 1
                p.shape(node.tag + '|' + ','.join(sorted(node.attrib)))
                if node.text:
                    p.text(node.text)
        if p.out['format'] in ('jpeg', 'png', 'tiff', 'bmp'):
            raster(p, data)
    except Unsafe as error:
        p.out.update(status='blocked', reason=str(error))
    except (ValueError, TypeError, LookupError, RuntimeError, OSError, subprocess.SubprocessError,
            ET.ParseError, zipfile.BadZipFile, NotImplementedError):
        p.out['status'] = 'unreadable'
    return p.result()


def similarity(left, right):
    union = sorted(set(left) | set(right))[:MAX_SKETCH]
    return round(len(set(union) & set(left) & set(right)) / len(union), 4) if left and right else None


def compare(entry, index, code=None):
    out = entry['stats'].copy()
    matches = []
    for key, ref in index.items():
        if key == code:
            continue
        if ref['stats']['sha256'] == out['sha256']:
            out['exact'] = key
        if out['status'] != 'profiled' or ref['stats']['status'] != 'profiled':
            continue
        same_format = ref['stats']['format'] == out['format']
        text = similarity(entry['text'], ref['text'])
        layout = similarity(entry['layout'], ref['layout']) if same_format else None
        formulas = similarity(entry['formulas'], ref['formulas']) if same_format else None
        if text or layout or formulas:
            matches.append(dict(code=key, text=text, layout=layout, formulas=formulas))
    out['nearest'] = sorted(matches, key=lambda m: (-(m['text'] or 0), -(m['layout'] or 0), m['code']))[:3]
    return out


def baseline():
    result = {}
    for f in json.loads(Path('/manifest.json').read_text())['fixtures']:
        with gzip.open(Path('/sources') / (f['source_path'] + '.gz')) as src:
            item = describe(src.read(MAX_INPUT + 1))
        if item['stats']['sha256'] != f['sha256'] or item['stats']['size_bytes'] != f['size_bytes']:
            raise Unsafe('corpus_mismatch')
        result[f['code']] = item
    return result


def attachments(data, count):
    """Only inspect complete, small ZIP inventories. Never extract names or recurse."""
    parent = describe(data)['stats']
    if (parent['format'] != 'zip' or parent['status'] != 'inventory_only'
            or not 1 <= count <= 25 or sum(parent['member_types'].values()) != count
            or parent['unpacked_bytes'] > 32 * MIB):
        raise Unsafe('invalid_inventory')
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        files = [m for m in archive.infolist() if not m.is_dir()]
        if len(files) != count:
            raise Unsafe('invalid_count')
        return [describe(archive.read(member), nested=True) for member in files]


def verify_materials(data, items):
    # Child output stays in this networkless sandbox. Only aggregate comparisons leave it.
    fields = ('Num', 'Name', 'Code', 'Unit', 'Consumption', 'PriceTotalCur')
    expected = {index: [(m.findtext('{*}' + name) or '').strip() for name in fields]
                for index, item in enumerate(items)
                if (m := item.find('{*}Material')) is not None and item.find('{*}Cost') is None
                and len(item.findall('{*}Material')) == 1}
    code = r'''
        require "vendor/autoload.php";
        if ($argv[1] === "checkout") require "/parser.php";
        $path = "/tmp/input.gge";
        file_put_contents($path, stream_get_contents(STDIN));
        $parsed = (new App\Services\Procurement\Prepare\Gge\GgeXmlParser)->parse($path);
        foreach ($parsed["items"] as $row) {
            echo json_encode(array_map(fn($k) => $row[$k] ?? null,
                ["num", "name", "code", "unit", "quantity", "price_cur"]), JSON_THROW_ON_ERROR)."\n";
        }
    '''
    result = {'material_rows': len(expected)}
    for version in ('image', 'checkout'):
        try:
            raw = command(['php', '-d', 'memory_limit=256M', '-d', 'display_errors=0', '-r', code, version], data)
            rows = [json.loads(line) for line in raw.splitlines()]
            if len(rows) == len(items):
                result['matched_' + version] = sum(all(values) and values == rows[index]
                                                   for index, values in expected.items())
        except (subprocess.SubprocessError, ValueError, Unsafe):
            result['matched_' + version] = None
    return result


def nested_gge(data, plan):
    # Exactly two ZIP levels. Never select by a path supplied by an untrusted archive.
    for i, (size, sha) in enumerate(plan):
        stats = describe(data)['stats']
        if (stats['format'] != 'zip' or stats['status'] != 'inventory_only'
                or stats['unpacked_bytes'] > 32 * MIB or size > MAX_XML):
            raise Unsafe('invalid_inventory')
        with zipfile.ZipFile(io.BytesIO(data)) as archive:
            match = [m for m in archive.infolist() if not m.is_dir() and m.file_size == size]
            if len(match) != 1 or (i == 1 and not match[0].filename.lower().endswith('.gge')):
                raise Unsafe('ambiguous_inventory')
            data = archive.read(match[0])
            if hashlib.sha256(data).hexdigest() != sha:
                raise Unsafe('changed_member')
    entry = describe(data, nested=True)
    stats = entry['stats']
    if stats['format'] == 'xml' and stats['status'] == 'profiled':
        root = xml(data)
        tags = Counter(node.tag.split('}')[-1] for node in root.iter())
        # Count direct child roles separately from resources inside a rate.
        items = root.findall('.//{*}Item')
        if Path('/parser.php').is_file():
            stats.update(verify_materials(data, items))
        materials = root.findall('.//{*}Item/{*}Material')
        stats['roles'] = {tag: sum(r.find('{*}' + tag) is not None for r in items)
                          for tag in ('Cost', 'Material', 'Equipment', 'Machine', 'Transport', 'Name', 'Num', 'Totals')}
        stats['material_fields'] = {tag: sum(r.find('{*}' + tag) is not None for r in materials)
                                    for tag in ('Num', 'Name', 'Unit', 'Code', 'Quantity', 'QuantityTotal',
                                                'QuantityFormula', 'Consumption', 'PriceCur', 'PriceTotalCur', 'IsReturnMat')}
        stats['return_true'] = sum((n.text or '').lower() in ('true', '1') for n in root.iterfind('.//{*}IsReturnMat'))
        stats.update(sections=tags['Section'], positions=tags['Item'], works=tags['Work'],
                     costs=tags['Cost'], quantities=tags['Quantity'], formulas=tags['QuantityFormula'],
                     overheads=tags['Overheads'], profits=tags['Profits'], resource_groups=tags['Resources'],
                     totals=tags['Totals'], returns=tags['IsReturnMat'])
    return entry


def inside():
    if sys.argv[1].startswith('gge:'):
        plan = json.loads(sys.argv[1][4:])
        if len(plan) != 2:
            raise Unsafe('depth')
        with Path('/input').open('rb') as source:
            return nested_gge(source.read(MAX_INPUT + 1), plan)
    sys.path.insert(0, '/')
    if sys.argv[1].startswith('members-'):
        with Path('/input').open('rb') as source:
            return attachments(source.read(MAX_INPUT + 1), int(sys.argv[1].split('-')[1]))
    if sys.argv[1] == 'sketch':
        with Path('/input').open('rb') as source:
            return describe(source.read(MAX_INPUT + 1))
    if Path('/reference.json').is_file():
        index = json.loads(Path('/reference.json').read_text())
        expected = {f['code']: f['sha256'] for f in json.loads(Path('/manifest.json').read_text())['fixtures']}
        if {k: v['stats']['sha256'] for k, v in index.items()} != expected:
            raise Unsafe('index_mismatch')
    else:
        index = baseline()
    if sys.argv[1] == 'index':
        return index
    if sys.argv[1] == 'corpus':
        return [dict(code=key, **compare(item, index, key)) for key, item in index.items()]
    with Path('/input').open('rb') as source:
        return compare(describe(source.read(MAX_INPUT + 1)), index)


def sandbox(args):
    mode = 'corpus' if args.corpus else 'index' if args.build_index else 'input'
    script = Path(__file__).resolve()
    root = script.parents[2] / 'resources/corpus/estimates'
    mounts = {script: '/structure.py', root / 'manifest.json': '/manifest.json'}
    legacy = script.with_name('legacy.py')
    if legacy.is_file():
        mounts[legacy] = '/legacy.py'
        ole = Path('/usr/lib/python3/dist-packages/olefile')
        if ole.is_dir():
            mounts[ole] = '/olefile'
    if getattr(args, 'sketch', False):
        mode = 'members-' + str(args.members) if getattr(args, 'members', None) else 'sketch'
        if getattr(args, 'gge', None):
            mounts[script.parents[2] / 'app/Services/Procurement/Prepare/Gge/GgeXmlParser.php'] = '/parser.php'
            mode = 'gge:' + json.dumps(args.gge)
    elif args.index:
        mounts[args.index] = '/reference.json'
    else:
        mounts[root / 'sources'] = '/sources'
    if args.file:
        mounts[args.file] = '/input'
    command = ['docker', 'run', '--pull', 'never', '--rm', '--read-only', '--network', 'none',
               '--user', f'{os.getuid() or 65534}:{os.getgid() or 65534}', '--cap-drop', 'ALL',
               '--security-opt', 'no-new-privileges', '--log-driver', 'none', '--cpus', '1',
               '--memory', '768m', '--memory-swap', '768m', '--pids-limit', '24', '--ulimit', 'cpu=55:60',
               '--tmpfs', '/tmp:rw,noexec,nosuid,nodev,size=16m,nr_inodes=64,mode=1777']
    for src, dest in mounts.items():
        if src.is_symlink() or (dest not in ('/sources', '/olefile') and not src.is_file()) or ',' in str(src.resolve()):
            raise Unsafe('invalid_mount')
        command.extend(['--mount', f'type=bind,src={src.resolve()},dst={dest},readonly'])
    command += ['--entrypoint', 'timeout', IMAGE, '80', 'python3', '-IB', '/structure.py', mode]
    return subprocess.run(command, capture_output=True, timeout=100, check=True).stdout


if __name__ == '__main__':
    try:
        if __file__ == '/structure.py' and Path('/.dockerenv').is_file():
            print(json.dumps(inside(), sort_keys=True, separators=(',', ':')))
        else:
            parser = argparse.ArgumentParser(description=__doc__)
            mode = parser.add_mutually_exclusive_group(required=True)
            mode.add_argument('file', type=Path, nargs='?')
            mode.add_argument('--corpus', action='store_true')
            mode.add_argument('--build-index', action='store_true')
            parser.add_argument('--index', type=Path)
            options = parser.parse_args()
            if options.index and not options.file:
                parser.error('--index requires one original file')
            sys.stdout.buffer.write(sandbox(options))
    except Exception:
        print('{"status":"sandbox_failure"}')
        sys.exit(1)
