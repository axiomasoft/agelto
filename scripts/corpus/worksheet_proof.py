"""Private, independent cell-stream proof. Use only inside the bounded XLSX sandbox."""
import hashlib
import json
import re
import stat

from structure import MAX_XML, MIB, Unsafe, xml


def worksheets(read, paths):
    relationships = {}
    for link in read('xl/_rels/workbook.xml.rels').findall('{*}Relationship'):
        key = link.get('Id')
        if not key or key in relationships:
            raise Unsafe('relationship_id')
        relationships[key] = link
    seen = set()
    names = set()
    book = read('xl/workbook.xml')
    for sheet in book.iterfind('{*}sheets/{*}sheet'):
        name = sheet.get('name')
        keys = [v for k, v in sheet.attrib.items() if k.endswith('}id')]
        link = relationships.get(keys[0]) if len(keys) == 1 else None
        if (not name or name in names or link is None or link.get('TargetMode', 'Internal') != 'Internal'
                or not link.get('Type', '').endswith('/worksheet')):
            raise Unsafe('worksheet_relationship')
        target = link.get('Target', '')
        path = target[1:] if target.startswith('/') else 'xl/' + target
        if path not in paths or path in seen:
            raise Unsafe('worksheet_target')
        seen.add(path)
        names.add(name)
        yield name, path
    if not seen or seen != paths:
        raise Unsafe('worksheet_inventory')


def records(sheet, index):
    seen = set()
    for cell in sheet.iterfind('{*}sheetData/{*}row/{*}c'):
        address = cell.get('r', '')
        if not re.fullmatch('[A-Z]{1,3}[1-9][0-9]{0,6}', address) or address in seen:
            raise Unsafe('cell_address')
        seen.add(address)
        kind = cell.get('t', 'n')
        formula = cell.find('{*}f')
        value = cell.findtext('{*}v')
        if len(cell.findall('{*}f')) > 1 or len(cell.findall('{*}v')) > 1:
            raise Unsafe('cell_conflict')
        if kind == 'inlineStr':
            runs = cell.findall('{*}is//{*}t')
            if value is not None:
                raise Unsafe('inline_value')
            value = ''.join(t.text or '' for t in runs) if runs else None
        yield [index, address, kind, cell.get('s', '0'), cell.findtext('{*}f'), value,
               formula.get('si') if formula is not None else None]
    if len(seen) != sum(1 for _ in sheet.iterfind('.//{*}c')):
        raise Unsafe('cell_inventory')


def bounded_reader(archive):
    """One expansion budget per pass. Never extract archive-controlled paths."""
    entries = archive.infolist()
    unique = set(archive.namelist())
    if len(entries) > 10000 or len(entries) != len(unique):
        raise Unsafe('entry_inventory')
    remaining = 64 * MIB

    def read(path):
        nonlocal remaining
        if path not in unique:
            raise Unsafe('missing_part')
        entry = archive.getinfo(path)
        if (entry.flag_bits & 1 or stat.S_ISLNK(entry.external_attr >> 16)
                or entry.file_size > min(remaining, MAX_XML, 200 * max(1, entry.compress_size))):
            raise Unsafe('xml_limit')
        remaining -= entry.file_size
        return archive.read(entry)

    return read


def index_value(text):
    if not text or not re.fullmatch('[0-9]{1,10}', text):
        raise Unsafe('cell_index')
    return int(text)


def xml_proof(archive):
    """Bind XML bytes to exact part names and ZIP order. Keep the digest in the sandbox."""
    raw = bounded_reader(archive)
    digest = hashlib.sha256()
    strings = styles = string_refs = style_refs = size = count = 0
    max_string = max_style = -1
    hidden_columns = merges = rich = custom_formats = 0
    seen = set()
    for name in archive.namelist():
        path = name.lower()
        if not name.startswith('xl/') or not path.endswith(('.xml', '.rels')):
            continue
        if path in seen or '\\' in name or any(p in ('', '.', '..') for p in name.split('/')):
            raise Unsafe('xml_path')
        seen.add(path)
        body = raw(name)
        digest.update(name.encode('utf-8') + b'\0' + hashlib.sha256(body).hexdigest().encode('ascii') + b'\n')
        size += len(body)
        count += 1
        root = xml(body)
        if path == 'xl/sharedstrings.xml':
            for item in root.iterfind('{*}si'):
                strings += 1
                rich += item.find('{*}r') is not None
        elif path == 'xl/styles.xml':
            styles = len(root.findall('{*}cellXfs/{*}xf'))
            custom_formats = len(root.findall('{*}numFmts/{*}numFmt'))
        elif re.fullmatch(r'xl/worksheets/[^/]+\.xml', path):
            merges += len(root.findall('{*}mergeCells/{*}mergeCell'))
            hidden_columns += sum(col.get('hidden') in ('1', 'true') for col in root.iterfind('{*}cols/{*}col'))
            for cell in root.iterfind('{*}sheetData/{*}row/{*}c'):
                if cell.get('s') is not None:
                    style_refs += 1
                    max_style = max(max_style, index_value(cell.get('s')))
                if cell.get('t') == 's':
                    string_refs += 1
                    max_string = max(max_string, index_value(cell.findtext('{*}v')))
        del root, body
    # The directory can list sheets before dictionaries. Bounds come from actual
    # elements, never the declared count attributes or implicit style zero.
    if max_style >= styles or max_string >= strings:
        raise Unsafe('cell_reference')
    if not count:
        raise Unsafe('empty_inventory')
    return dict(xml_digest=digest.hexdigest(), xml_bytes=size, xml_count=count,
                shared_strings=strings, style_count=styles, shared_refs=string_refs, style_refs=style_refs,
                rich_strings=rich, custom_formats=custom_formats, hidden_column_ranges=hidden_columns,
                xml_merges=merges)


def worksheet_proof(archive, *, formula_check=False, resolve=False):
    """Return names for the local reader and a proof for in-memory comparison only."""
    raw = bounded_reader(archive)
    unique = set(archive.namelist())

    def read(path):
        return xml(raw(path))

    paths = {n for n in unique if re.fullmatch(r'xl/worksheets/[^/\\:?#]+\.xml', n)}
    names = []
    digest = hashlib.sha256()
    size = cells = formulas = 0
    formula_hash = hashlib.sha256()
    counts = dict(cached=0, uncached=0, literal_errors=0, cached_errors=0, uncached_errors=0)
    dictionary = []
    resolved = hashlib.sha256()
    references = 0
    if resolve and 'xl/sharedStrings.xml' in unique:
        for entry in read('xl/sharedStrings.xml').iterfind('{*}si'):
            # Ignore phonetic annotations. Hash each value once, so repeated
            # references cannot amplify a long shared string during validation.
            parts = entry.findall('{*}t') + entry.findall('{*}r/{*}t')
            value = ''.join(t.text or '' for t in parts).encode('utf-8')
            if len(dictionary) >= 262144 or len(value) > 131072:
                raise Unsafe('dictionary_limit')
            digest_text = hashlib.sha256(value).digest()
            dictionary.append(digest_text)
            resolved.update(digest_text)
    for index, (name, path) in enumerate(worksheets(read, paths), 1):
        names.append(name)
        for record in records(read(path), index):
            encoded = (json.dumps(record, ensure_ascii=False, separators=(',', ':')) + '\n').encode('utf-8')
            size += len(encoded)
            if size > 128 * MIB:
                raise Unsafe('cell_stream_limit')
            digest.update(encoded)
            cells += 1
            formulas += record[4] is not None
            if resolve and record[2] == 's':
                slot = index_value(record[5])
                if slot >= len(dictionary):
                    raise Unsafe('dictionary_offset')
                resolved.update(f'sheet:{index}!{record[1]}\0'.encode('ascii') + dictionary[slot])
                references += 1
            if formula_check and (record[4] is not None or record[2] == 'e'):
                formula = record[4] is not None
                cache = record[5] not in ('', None)
                error = record[2] == 'e'
                formula_hash.update(f'sheet:{index}!{record[1]}\t{int(formula)}{int(cache)}{int(error)}\n'.encode('ascii'))
                if formula:
                    bucket = 'cached' if cache else 'uncached'
                    counts[bucket] += 1
                    counts[bucket + '_errors'] += error
                else:
                    counts['literal_errors'] += 1
    result = dict(frames_cells=cells, frames_formulas=formulas,
                  frames_bytes=size, frames_digest=digest.hexdigest())
    if formula_check:
        result['inspection'] = dict(**counts, digest=formula_hash.hexdigest())
    if resolve:
        result['resolved'] = dict(dictionary=len(dictionary), references=references, resolved_digest=resolved.hexdigest())
    return names, result
