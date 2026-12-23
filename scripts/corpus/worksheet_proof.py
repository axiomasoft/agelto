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


def worksheet_proof(archive):
    """Return names for the local reader and a proof for in-memory comparison only."""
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
        return xml(archive.read(entry))

    paths = {n for n in unique if re.fullmatch(r'xl/worksheets/[^/\\:?#]+\.xml', n)}
    names = []
    digest = hashlib.sha256()
    size = cells = formulas = 0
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
    return names, dict(frames_cells=cells, frames_formulas=formulas,
                       frames_bytes=size, frames_digest=digest.hexdigest())
