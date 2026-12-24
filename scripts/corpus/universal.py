"""Offline corpus index. Only inspect the synthetic Office/PDF dialect in universal_inputs."""
import argparse
import gzip
import hashlib
import io
import json
import re
import struct
import zipfile
from collections import Counter
from decimal import Decimal, ROUND_HALF_UP
from pathlib import Path
from xml.etree import ElementTree as ET

from build_synthetic import sources
from universal_inputs import compress, inventory

ROOT = Path(__file__).resolve().parents[2] / 'resources/corpus'


def require(condition, message):
    if not condition:
        raise ValueError(message)


def read(path):
    return json.loads(path.read_text(encoding='utf-8'))


def sha(body):
    return hashlib.sha256(body).hexdigest()


def safe(root, name):
    path = root / name
    require(path.resolve().is_relative_to(root.resolve()) and not path.is_symlink(), f'bad path {name}')
    return path


def load_body(root, item, legacy):
    name = item['source_path']
    if legacy:
        require(re.fullmatch(r'[A-Z0-9-]+\.[a-z0-9]+', name) and name.split('.')[0] == item['code'], name)
        name = f'estimates/sources/{name}.gz'
    else:
        require(name == f"sources/{item['code']}.{item['source_format']}.gz", name)
        name = 'common/' + name
    path = safe(root, name)
    limit = item['size_bytes']
    require(0 < limit <= 48 * 1024**2 and path.stat().st_size <= 49 * 1024**2, name)
    blob = path.read_bytes()
    require(blob[:8] == bytes.fromhex('1f8b080000000000'), f'gzip header {name}')
    with gzip.GzipFile(fileobj=io.BytesIO(blob)) as stream:
        body = stream.read(limit + 1)
    require(len(body) == limit and sha(body) == item['sha256'], f'checksum {name}')
    if not legacy:
        require(compress(body) == blob, f'non-reproducible {name}')
    return body


def verify_dictionary(z, gold):
    shared = gold.get('shared_strings', [])
    require(bool(shared) == ('xl/sharedStrings.xml' in z.namelist()), 'shared strings')
    if not shared:
        return
    sst = ET.fromstring(z.read('xl/sharedStrings.xml'))
    items = sst.findall('{*}si')
    require([''.join(t.text for t in si.iterfind('.//{*}t')) for si in items] == shared, 'shared strings')
    runs = {str(i): [[r.findtext('{*}t'), r.find('{*}rPr/{*}b') is not None]
                     for r in si.findall('{*}r')] for i, si in enumerate(items) if si.find('{*}r') is not None}
    require(runs == gold.get('rich_runs', {}), 'rich runs')
    require(int(sst.get('uniqueCount')) == len(set(shared)) == len(items)
            and int(sst.get('count')) == sum(len(p['shared_refs']) for p in gold['parts']), 'string count')
    styles = ET.fromstring(z.read('xl/styles.xml'))
    formats = {item.get('numFmtId'): item.get('formatCode') for item in styles.findall('{*}numFmts/{*}numFmt')}
    indices = [int(item.get('numFmtId')) for item in styles.findall('{*}cellXfs/{*}xf')]
    require(formats == gold['num_formats'] and indices == gold['style_num_formats'], 'number formats')


def verify_sheets(z, structure):
    verify_dictionary(z, structure)
    parts = structure['parts']
    sheets = ET.fromstring(z.read('xl/workbook.xml')).findall('.//{*}sheet')
    require(len(sheets) == len(parts), 'sheet count')
    for i, (sheet, gold) in enumerate(zip(sheets, parts), 1):
        require((sheet.get('name'), sheet.get('state'), gold['address']) ==
                (gold['name'], gold['visibility'], f'sheet:{i}'), 'sheet order or visibility')
        xml = ET.fromstring(z.read(f'xl/worksheets/sheet{i}.xml'))
        require([e.get('ref') for e in xml.iterfind('.//{*}mergeCell')] == gold['merged'], 'merge')
        hidden = [int(e.get('r')) for e in xml.iterfind('.//{*}row[@hidden="1"]')]
        cols = [n for e in xml.iterfind('.//{*}col[@hidden="1"]')
                for n in range(int(e.get('min')), int(e.get('max')) + 1)]
        require((hidden, cols) == (gold.get('hidden_rows', []), gold.get('hidden_columns', [])), 'hidden')
        cells = {chr(65 + c) + r: v for r, values in gold['rows'].items()
                 for c, v in enumerate(values) if v is not None}
        shared = gold.get('shared_refs', {})
        styles = gold.get('styles', {})
        raw = gold.get('raw_numbers', {})
        require((shared.keys() | styles.keys() | raw.keys()) <= cells.keys(), 'orphan cell metadata')
        require([row.get('r') for row in xml.findall('{*}sheetData/{*}row')] == list(gold['rows']), 'row order')
        for e in xml.iterfind('.//{*}c'):
            address = e.get('r')
            require(address in cells, f'unexpected cell {address}')
            v = cells.pop(address)
            kind = e.get('t', 'n')
            formula = value = None
            expected_kind = 'n'
            if isinstance(v, dict):
                if 'error' in v:
                    expected_kind, value = 'e', v['error']
                elif 'formula' in v:
                    formula = v['formula']
                    value = None if v['cache'] is None else str(v['cache'])
                else:
                    require(v == {'blank': True}, address)
            else:
                value = str(v)
                if isinstance(v, str):
                    expected_kind = 'inlineStr'
            if address in shared:
                index = shared[address]
                require(expected_kind == 'inlineStr' and 0 <= index < len(structure['shared_strings'])
                        and structure['shared_strings'][index] == value, 'shared value ' + address)
                expected_kind, value = 's', str(index)
            if address in raw:
                require(expected_kind == 'n' and Decimal(raw[address]) == Decimal(value), 'raw number ' + address)
                value = raw[address]
            style = styles.get(address, 0)
            require(0 <= style < len(structure.get('style_num_formats', [0]))
                    and e.get('s', '0') == str(style), 'style ' + address)
            actual = e.findtext('{*}is/{*}t') if kind == 'inlineStr' else e.findtext('{*}v')
            require((kind, actual, e.findtext('{*}f')) == (expected_kind, value, formula), address)
        require(not cells, f'missing {list(cells)}')


def verify_pdf(body, parts):
    # Fixed streams in the in-house fixture writer, no external renderer.
    pages = re.findall(rb'/MediaBox \[([0-9 ]+)] /Rotate (\d+).*?\nstream\n(.*?)endstream', body, re.S)
    require(len(parts) == len(pages), 'page count')
    for n, ((box, angle, content), gold) in enumerate(zip(pages, parts), 1):
        require(gold['address'] == f'page:{n}' and list(map(int, box.split())) == gold['media_box']
                and int(angle) == gold['rotation'], 'page metadata')
        lines = [[int(x), int(y), bytes.fromhex(s.decode()).decode('cp1251')]
                 for x, y, s in re.findall(rb'(\d+) (\d+) Tm <([0-9a-f]+)> Tj', content)]
        require(lines == gold['blocks'], 'pdf blocks')
        rects = [list(map(int, values.split())) for values in re.findall(rb'(\d+ \d+ \d+ \d+) re S', content)]
        images = [[int(x), int(y), int(w), int(h)] for w, h, x, y in
                  re.findall(rb'q (\d+) 0 0 (\d+) (\d+) (\d+) cm\nBI ', content)]
        require(rects == gold.get('vectors', []) and images == gold.get('images', []), 'geometry')


def verify_rtf(body, parts):
    # This checks only the generated subset, never general RTF or external content.
    header, marker, stream = body.partition(b'\\fs20 ')
    require(header.startswith(b'{\\rtf1\\ansi\\ansicpg1251') and marker and stream.endswith(b'}'), 'rtf header')
    pages = stream[:-1].split(b'\\page ')
    require(len(pages) == len(parts), 'rtf pages')
    for n, (page, part) in enumerate(zip(pages, parts), 1):
        blocks = []
        for paragraph in page.split(b'\\par '):
            require(re.fullmatch(rb"(?:[ -\[\]-z|~]|\\'[0-9a-f]{2})+", paragraph), 'rtf text')
            data = re.sub(rb"\\'([0-9a-f]{2})", lambda match: bytes([int(match[1], 16)]), paragraph)
            blocks.append([None, None, data.decode('cp1251')])
        require(part['address'] == f'page:{n}' and blocks == part['blocks'], 'rtf blocks')


def verify_archive(body, parts, entries):
    if not zipfile.is_zipfile(io.BytesIO(body)):
        size, length, extra = struct.unpack_from('<IHH', body, 22)
        end = 30 + length + extra
        require(body[:4] == b'PK\x03\x04' and len(body) - end < size and parts == [{
            'address': f'bytes:0-{len(body)-1}', 'status': 'truncated',
            'name': body[30:30 + length].decode(), 'declared_size': size, 'available_size': len(body)-end,
        }], 'truncated member')
        return
    remaining = iter(parts)
    seen = set()

    def visit(data, prefix='', depth=1):
        require(depth <= 3, 'nesting')
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            for i, member in enumerate(z.infolist(), 1):
                addr = prefix + f'member:{i}'
                p = next(remaining, None)
                require(p and (addr, member.filename, member.file_size, depth) ==
                        (p['address'], p['name'], p['bytes'], p['depth']), addr)
                try:
                    child = z.read(member)
                except zipfile.BadZipFile as exc:
                    require('CRC' in str(exc) and p['status'] == 'crc_mismatch' and p['sha256'] is None, addr)
                    continue
                digest = sha(child)
                require(digest == p['sha256'], addr)
                if 'target' in p:
                    require(entries[p['target']]['sha256'] == digest, 'duplicate hash')
                    seen.add(digest)
                nested = member.filename.endswith('.zip')
                status = 'duplicate' if digest in seen else 'nested' if nested else 'read'
                require(p['status'] == status, addr)
                seen.add(digest)
                if nested:
                    visit(child, addr + '/', depth + 1)
    visit(body)
    require(next(remaining, None) is None, 'missing member')


def verify_source(fmt, body, gold, entries):
    parts = gold['parts']
    if fmt == 'xlsx':
        with zipfile.ZipFile(io.BytesIO(body)) as z:
            verify_sheets(z, gold)
    elif fmt == 'pdf':
        verify_pdf(body, parts)
    elif fmt == 'rtf':
        verify_rtf(body, parts)
    elif fmt == 'zip':
        verify_archive(body, parts, entries)
    elif fmt == 'bin':
        require(parts == [{'address': f'bytes:0-{len(body)-1}', 'hex': body.hex()}], 'binary')
    elif fmt == 'gge':
        xml = ET.fromstring(body)
        require(xml.tag == 'Construction' and list(xml.attrib.values()) == [gold['schema_hint']], 'schema hint')
        section = xml.find('Object/Estimate/Sections/Section')
        require({k: section.findtext(k) for k in ('Num', 'Name')} == gold['section'], 'section')
        nodes = section.findall('Items/Item/Material')
        require(len(nodes) == len(parts), 'material count')
        for i, (node, p) in enumerate(zip(nodes, parts), 1):
            require(p['address'] == f'/Construction/Object/Estimate/Sections/Section/Items/Item[{i}]/Material'
                    and {e.tag: e.text for e in node} == p['fields'], 'material')
    elif fmt in ('txt', 'docx'):
        if fmt == 'txt':
            lines = body.decode().splitlines()
        else:
            with zipfile.ZipFile(io.BytesIO(body)) as z:
                document = ET.fromstring(z.read('word/document.xml')).find('{*}body')
            # The synthetic writer uses explicit hard page breaks, never layout guesses.
            require(len(document) == len(parts) * 4 - 1, 'page count')
            for n, part in enumerate(parts):
                offset = 4 * n
                if n:
                    br = document[offset-1].find('.//{*}br')
                    require(br is not None and list(br.attrib.values()) == ['page'], 'page break')
                rows = [[''.join(c.itertext()) for c in r.findall('{*}tc')]
                        for r in document[offset+1].findall('{*}tr')]
                require(part['tables'] == [{'start_block': 2, 'rows': rows}], 'table rows')
                lines = [''.join(document[offset].itertext()), *[' '.join(r) for r in rows],
                         ''.join(document[offset+2].itertext())]
                require(part['address'] == f'page:{n+1}'
                        and part['blocks'] == [[None, None, s] for s in lines], 'text order')
            return
        require(len(parts) == 1 and parts[0]['address'] == 'page:1'
                and parts[0]['blocks'] == [[None, None, s] for s in lines], 'text order')
    else:
        raise ValueError(fmt)


def locations(gold):
    loc, values = {}, {}
    for p in gold['parts']:
        key = p['address']
        require(key not in loc, key)
        loc[key] = {key}
        if 'fields' in p:
            values[key] = tuple(p['fields'].values())
        for kind in ('block', 'vector', 'image'):
            for i in range(len(p.get(kind + 's', []))):
                addr = f'{key}/{kind}:{i+1}'
                loc[addr] = {addr}
                if kind == 'block':
                    values[addr] = [p['blocks'][i][2]]
        for table in p.get('tables', []):
            for i, cells in enumerate(table['rows'], table['start_block']):
                values[f'{key}/block:{i}'] = cells
        if 'rows' in p:
            for r, row in p['rows'].items():
                for i, v in enumerate(row):
                    if v is not None:
                        addr = f'{key}!{chr(65+i)}{r}'
                        loc[addr] = {addr}
                        values[addr] = [v.get('cache') if isinstance(v, dict) else v]

    def resolve(address):
        if address in loc:
            return loc[address]
        match = re.fullmatch(r'(sheet:\d+)!([A-Z])(\d+):([A-Z])(\d+)', address)
        require(match, f'unknown address {address}')
        sheet, a, top, b, bottom = match.groups()
        cells = {addr for addr in loc if addr.startswith(sheet + '!') and
                 a <= addr.split('!')[1][0] <= b and int(top) <= int(addr.split('!')[1][1:]) <= int(bottom)}
        require(cells and {addr.split('!')[1][0] for addr in cells} >= {a, b}
                and {addr.split('!')[1][1:] for addr in cells} >= {top, bottom}, address)
        return cells
    return resolve, values


def verify_details(row, values):
    """Cross-check semantic names and printed numbers against the exact source span."""
    strings = [str(x).casefold() for x in values if x is not None]
    for key in ('name', 'unit', 'field_type', 'scale'):
        if key in row:
            token = row[key].casefold()
            if token == 'руб.':
                token = 'руб'
            require(any(token in s for s in strings), f"{key} at {row['address']}")
    tokens = {Decimal(num.replace(' ', '').replace(',', '.')) for s in strings
              for num in re.findall(r'-?\d+(?: \d{3})*(?:[.,]\d+)?', s)}
    for key, target in row.items():
        if key == 'additional_cost':
            continue
        for value in target if isinstance(target, list) else [target]:
            if type(value) in (int, float, Decimal):
                require(Decimal(str(value)) in tokens, f"{key} at {row['address']}")
    if 'is_return' in row:
        require(str(row['is_return']).lower() in strings, 'return flag')


def verify_columns(row, region, resolve, values):
    columns = region.get('columns')
    if columns is None:
        return
    span = resolve(row['address'])
    sheet, line = row['address'].split('!')
    number = re.match(r'[A-Z]+([0-9]+)', line)[1]
    for key, column in columns.items():
        cell = f'{sheet}!{column}{number}'
        require(cell in span and key in row, f'{key} outside row at {cell}')
        token = values[cell][0]
        value = row[key]
        if type(value) in (int, float):
            require(type(token) in (int, float) and Decimal(str(token)) == Decimal(str(value)), cell)
        else:
            require(value == token, cell)


def amount(row):
    def dec(key):
        return Decimal(str(row[key]))

    if 'base_price' in row:
        require(dec('base_price') * dec('quantity') == dec('base_amount'), row['address'])
        value = dec('base_amount') * dec('index')
    elif 'price' in row:
        value = dec('quantity') * dec('price')
    elif 'rate' in row:
        value = dec('days') * dec('rate')
    else:
        return Decimal(0)
    require(value.quantize(Decimal('0.01'), rounding=ROUND_HALF_UP) == dec('amount'), row['address'])
    return dec('amount')


def verify_facts(gold, analyses):
    resolve, values = locations(gold)
    links = gold.get('links', [])
    names = {part['name']: part['address'] for part in gold['parts'] if 'rows' in part}
    require(len(names) == sum('rows' in p for p in gold['parts']), 'duplicate sheet name')
    for p in gold['parts']:
        for row_num, cells in p.get('rows', {}).items():
            for col, value in enumerate(cells):
                if not isinstance(value, dict) or 'formula' not in value:
                    continue
                cell = f"{p['address']}!{chr(65+col)}{row_num}"
                targets = [b for a, b in links if a == cell]
                if value['cache'] is None:
                    require(not targets and any(g['address'] == cell for g in gold['gaps']), 'unresolved formula')
                    continue
                formula = value['formula']
                refs = re.findall(r"(?:'([^']+)'!)?([A-Z][0-9]+)", formula)
                require(all((name or p['name']) in names for name, _ in refs), 'unknown sheet')
                require(targets == [names[name or p['name']] + '!' + addr for name, addr in refs], cell)
                # Independent arithmetic on literals and caches. Never evaluate formula text.
                nums = [Decimal(str(values[b][0])) for b in targets]
                if len(nums) == 1:
                    expected = nums[0]
                elif len(nums) == 2:
                    expected = nums[0] * nums[1] if '*' in formula else sum(nums)
                else:
                    raise ValueError(f'unsupported test relation {cell}')
                require(expected == Decimal(str(value['cache'])), cell)
    for a, b in links:
        resolve(a)
        resolve(b)
    require(bool(gold.get('gaps')) == (gold['coverage'] != 'complete'), 'gap status')
    for gap in gold.get('gaps', []):
        resolve(gap['address'])
    names = {a['analyzer'] for a in analyses}
    require(len(names) == len(analyses), 'duplicate analyzer')
    for a in analyses:
        require(not names.intersection(a.get('forbid', [])), 'forbidden analyzer')
        require(a['status'] in {'expected', 'inventory', 'partial', 'unsupported'}, 'status')
        require(a['regions'] or a['status'] == 'unsupported' and a['reason'], 'empty analysis')
        if 'counterexample' in a:
            row = a['counterexample']
            addr = row['address']
            require('estimate' in a['forbid'] and resolve(addr), 'forbidden estimate')
            verify_details(row, values[addr])
            require(row['quantity'] * row['price'] != row['amount'], 'valid counterexample')
        total = Decimal(0)
        for region in a['regions']:
            cells = set().union(*(resolve(address) for address in region['addresses']))
            require(cells and region['rows'], 'empty region')
            subtotal = Decimal(0)
            for row in region['rows']:
                addr = row['address']
                require(resolve(addr) <= cells, addr)
                span = [v for cell in resolve(addr) for v in values.get(cell, [])]
                if span:
                    fact = dict(row)
                    if 'unit_address' in row:
                        require(resolve(row['unit_address']) <= cells, addr)
                        verify_details({'unit': fact.pop('unit'), 'address': row['unit_address']},
                                       values[row['unit_address']])
                    verify_details(fact, span)
                if 'same_as' in row:
                    resolve(row['same_as'])
                verify_columns(row, region, resolve, values)
                subtotal += amount(row)
                if 'first_day' in row:
                    require(row['days'] == row['last_day'] - row['first_day'] + 1 > 0, addr)
                if 'subtotal' in row:
                    require(subtotal == row['subtotal'], addr)
                if 'opening' in row:
                    require(row['opening'] + row['delta'] == row['cumulative'], addr)
                if row.get('summary'):
                    for key in ('cumulative', 'year', 'delta'):
                        require(row[key] == sum(r[key] for r in region['rows'] if not r.get('summary')), addr)
            if 'carry_address' in region:
                addr = region['carry_address']
                require(resolve(addr) <= cells, 'carry address')
                verify_details({'address': addr, 'carry': region['carry']}, values[addr])
                before = region['addresses'][:region['addresses'].index(addr)]
                require(sum(amount(r) for r in region['rows'] if r['address'] in before)
                        == Decimal(str(region['carry'])), 'wrong carry')
            if 'total_address' in region:
                addr = region['total_address']
                require(resolve(addr) <= cells, 'total address')
                verify_details({'address': addr, 'subtotal': subtotal}, values[addr])
            owners = [row['address'] for row in region['rows']]
            for resource in region.get('resources', []):
                addr = resource['address']
                sheet, line = addr.split('!')
                prior = [r for r in owners if r.startswith(sheet + '!')
                         and int(re.search(r'!(?:[A-Z]+)([0-9]+)', r)[1]) < int(re.search(r'[0-9]+', line)[0])]
                require(prior and prior[-1] == resource['owner'], 'resource owner')
                require(resolve(addr) <= cells, addr)
                verify_details(resource, [v for cell in resolve(addr) for v in values.get(cell, [])])
                verify_columns(resource, region, resolve, values)
                amount(resource)
            total += subtotal
        if 'total' in a:
            require(total == Decimal(str(a['total'])), 'wrong total')


def verify_packages(packages, items):
    seen = set()
    for package in packages:
        scope = package['procurement']
        require(scope not in seen, scope)
        seen.add(scope)
        versions = {}
        current = {}
        for v in package['sources']:
            version, code = v['version'], v['code']
            entry = items[code]
            require(version not in versions and entry['family'] == package['family'], version)
            if 'parent' in v:
                outer = items[versions[v['parent']]['code']]
                require(any(p['address'] == v['address'] and p.get('target') == code
                            for p in outer['structure']['parts']), 'wrong parent')
            if 'supersedes' in v:
                prior = versions[v['supersedes']]
                require(v['revision'] > prior['revision'], 'old revision')
                current.pop(prior['code'])
            versions[version] = v
            for a in entry['labels']:
                if a['analyzer'] == 'estimate':
                    current.setdefault(code, (version, a['total']))
        require([v for v, _ in current.values()] == package['active'] and
                sum(total for _, total in current.values()) == package['expected_total'], scope)


def load(root=ROOT):
    base = root / 'common'
    index = read(base / 'manifest.json')
    include = index['include']
    legacy = read(safe(root, include['manifest']))['fixtures']
    old_splits = read(safe(root, include['splits']))
    require(set(old_splits['hard']) <= set(old_splits['holdout']), 'legacy hard')
    groups = {}
    for family, group in read(base / 'splits.json').items():
        require(group['split'] in ('tune', 'holdout') and (not group.get('hard') or group['split'] == 'holdout'), family)
        for code in group['members']:
            require(code not in groups, f'duplicate split {code}')
            groups[code] = (family, group['split'], group.get('hard', False))
    items, families, hashes = {}, {}, set()
    overlays = {o['code']: o for o in index['overlays']}
    require(len(overlays) == len(index['overlays']), 'duplicate overlay')
    for original in legacy:
        item = original.copy()
        code = item['code']
        require(code not in items, code)
        selection = [s for s in ('tune', 'holdout') if code in old_splits[s]]
        require(len(selection) == int(bool(item['gold_path'])), code)
        if item['gold_path']:
            require(item['gold_path'] == f'resources/corpus/estimates/gold/{code}.gold.json' and
                    safe(root, f'estimates/gold/{code}.gold.json').is_file(), 'legacy gold')
        overlay = overlays.pop(code, {})
        require(not overlay or set(overlay) == {'code', 'family', 'gold', 'analyses'}, 'overlay keys')
        item.update(overlay)
        require(item.get('family', item['cluster_id']) == item['cluster_id'], 'overlay family')
        item.update(family=item['cluster_id'], split=selection[0] if selection else 'unscored',
                    hard=code in old_splits['hard'], legacy=True)
        items[code] = item
    require(not overlays, 'orphan overlay')
    for item in index['fixtures']:
        code = item['code']
        family, split, hard = groups.pop(code)
        require(code not in items and item['family'] == family, 'family mismatch')
        items[code] = dict(item, split=split, hard=hard, legacy=False)
    require(not groups, 'orphan group')
    trusted = dict(inventory())
    existing = dict(sources())
    for code, item in items.items():
        require(re.fullmatch('[A-Z0-9-]+', code) and item['sha256'] not in hashes, code)
        hashes.add(item['sha256'])
        if item['split'] != 'unscored':
            require(families.setdefault(item['family'], item['split']) == item['split'], 'split leakage')
        body = load_body(root, item, item['legacy'])
        if item['legacy'] and 'analyses' not in item:
            continue
        if item['legacy']:
            require(body == existing[item['source_path']], 'untrusted overlay')
        else:
            require(body == trusted.pop(code + '.' + item['source_format']), 'synthetic source drift')
        require(item['gold'] == f'gold/{code}.json' and item['analyses'] and
                item['analyses'] == sorted(str(p.relative_to(root)) for p in root.glob(f'*/{code}.json')), code)
        gold = read(safe(base, item['gold']))
        labels = [read(safe(root, p)) for p in item['analyses']]
        require(all(a['family'] == item['family'] and a['id'] == code for a in [gold, *labels]), 'label family')
        verify_source(item['source_format'], body, gold, items)
        verify_facts(gold, labels)
        item.update(structure=gold, labels=labels)
    require(not trusted, 'unlisted source')
    verify_packages(read(safe(base, index['packages'])), items)
    return items


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--inventory', action='store_true')
    options = parser.parse_args()
    corpus = load()
    if options.inventory:
        for code, item in corpus.items():
            print(code, item['family'], item['split'], 'hard' if item['hard'] else '-', item['sha256'])
    print(json.dumps({
        'sources': len(corpus),
        'bytes': sum(x['size_bytes'] for x in corpus.values()),
        'legacy': sum(x['legacy'] for x in corpus.values()),
        'structures': sum('structure' in x for x in corpus.values()),
        'parts': sum(len(x['structure']['parts']) for x in corpus.values() if 'structure' in x),
        'analyses': Counter(a['analyzer'] for x in corpus.values() for a in x.get('labels', [])),
    }, sort_keys=True))
