"""Build a trusted ODS regression from the shape of pilot 230457, never from its bytes."""
import argparse
import hashlib
import io
from pathlib import Path
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape
import zipfile

SAMPLE = Path(__file__).resolve().parents[2] / 'resources/corpus/estimates/samples/EST-ODS-PILOT-001.ods'
MIME = 'application/vnd.oasis.opendocument.spreadsheet'
NS = 'urn:oasis:names:tc:opendocument:xmlns:'
XML = '<?xml version="1.0" encoding="UTF-8"?>'
WIDTH = 16384
# Protected source, computed inside the isolated reader. No cell values enter this digest.
SHAPE = 'b95c532b51ccf5d46ea38051229ed221ea7351696234aa64f5e72c9a70841e2e'


def build():
    columns = ''.join(f'<table:table-column table:number-columns-repeated="{n}" table:visibility="{state}"/>'
                      for n, state in [(16, 'visible'), (2, 'collapse'), (9, 'visible'),
                                       (264, 'collapse'), (WIDTH - 291, 'visible')])
    rows = []

    def row(cells, count=1, hidden=False):
        # Each row encodes all 16,384 columns. Never inflate the repeated suffixes.
        parts = []
        next_col = 1
        for col, cell in sorted(cells.items()):
            if col > next_col:
                parts.append(f'<table:table-cell table:number-columns-repeated="{col-next_col}"/>')
            value, span, depth = cell if isinstance(cell, tuple) else (cell, 1, 1)
            next_col = col + span
            if value == 'covered':
                parts.append(f'<table:covered-table-cell table:number-columns-repeated="{span}"/>')
                continue
            attrs = ''
            if span > 1:
                attrs += f' table:number-columns-spanned="{span}"'
            if depth > 1:
                attrs += f' table:number-rows-spanned="{depth}"'
            if value is None:
                parts.append(f'<table:table-cell{attrs}/>')
            else:
                if isinstance(value, str):
                    attrs += ' office:value-type="string"'
                else:
                    attrs += f' office:value-type="float" office:value="{value}"'
                parts.append(f'<table:table-cell{attrs}><text:p>{escape(str(value))}</text:p></table:table-cell>')
            if span > 1:
                parts.append(f'<table:covered-table-cell table:number-columns-repeated="{span-1}"/>')
        parts.append(f'<table:table-cell table:number-columns-repeated="{WIDTH-next_col+1}"/>')
        repeat = f' table:number-rows-repeated="{count}"' if count > 1 else ''
        visibility = ' table:visibility="collapse"' if hidden else ''
        rows.append(f'<table:table-row{repeat}{visibility}>' + ''.join(parts) + '</table:table-row>')

    row({}, count=40)
    row({1: ('№', 1, 3), 2: ('Обоснование', 1, 3), 3: ('Наименование работ', 5, 3),
         8: ('Ед. изм.', 1, 3), 9: ('Количество', 3, 2), 12: ('Сметная стоимость', 5, 2)})
    row({1: ('covered', 16, 1)})
    row({1: ('covered', 8, 1), 9: 'На единицу', 10: 'Коэффициент', 11: 'Всего',
         12: 'Цена базисная', 13: 'Индекс', 14: 'Цена текущая', 15: 'Коэффициент', 16: 'Всего'})
    row({1: 1, 2: 2, 3: (3, 5, 1), **{i: i-4 for i in range(8, 17)}})
    row({1: ('Раздел 1. Стенд', 16, 1), 233: 'Раздел 1. Стенд'})
    row({1: '1', 2: 'ТЕСТ-01', 3: ('Сборка рамы', 5, 1), 8: 'шт', 9: 2, 10: 1.5, 11: 3, 234: 'Работа'})
    row({3: ('Примечание к сборке', 14, 1), 239: 'Примечание'})
    row({2: 'Т-1', 3: ('Труд', 5, 1), 8: 'чел.-ч', 11: 6, 16: 120, 240: 'Группа'})
    row({2: 'Т-2', 3: ('Сборщик', 5, 1), 8: 'чел.-ч', 9: 2, 11: 6, 14: 20, 16: 120, 241: 'Труд'})
    row({2: 'М-1', 3: ('Машины', 5, 1), 16: 210, 240: 'Группа'})
    row({3: ('В том числе труд', 5, 1), 8: 'чел.-ч', 11: 3, 16: 30, 240: 'Группа'})
    row({2: 'М-2', 3: ('Пресс', 5, 1), 8: 'маш.-ч', 9: 1, 11: 3, 12: 15, 13: 2, 14: 30, 16: 90, 241: 'Машина'})
    row({2: 'Т-3', 3: ('Оператор', 5, 1), 8: 'чел.-ч', 9: 1, 11: 3, 14: 10, 16: 30, 242: 'Оператор'})
    row({2: 'М-3', 3: ('Зажим', 5, 1), 8: 'маш.-ч', 9: 2, 11: 6, 12: 10, 13: 2, 14: 20, 16: 120, 241: 'Машина'})
    row({}, count=64)
    row({}, hidden=True)
    row({}, count=6)
    for i in range(3):
        row({1: (f'Скрытая пометка {i+1}', 16, 1)}, hidden=True)
    row({})
    row({1: (None, 16, 1)})
    row({}, count=33)
    row({}, count=1_048_413)
    content = (XML + f'<office:document-content xmlns:office="{NS}office:1.0" xmlns:table="{NS}table:1.0" '
               f'xmlns:text="{NS}text:1.0" office:version="1.3"><office:body><office:spreadsheet>'
               '<table:table table:name="Стенд">' + columns + ''.join(rows) +
               '</table:table></office:spreadsheet></office:body></office:document-content>')
    if footprint(ET.fromstring(content)) != SHAPE:
        raise ValueError('Unexpected address, repetition, visibility or cell type')
    manifest = (XML + f'<manifest:manifest xmlns:manifest="{NS}manifest:1.0" manifest:version="1.3">'
                f'<manifest:file-entry manifest:full-path="/" manifest:media-type="{MIME}"/>'
                '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
                '</manifest:manifest>')
    out = io.BytesIO()
    with zipfile.ZipFile(out, 'w') as package:
        for path, data in [('mimetype', MIME), ('META-INF/manifest.xml', manifest), ('content.xml', content)]:
            info = zipfile.ZipInfo(path)
            info.create_system = 3
            package.writestr(info, data.encode())
    return out.getvalue()


def footprint(doc):
    table = '{' + NS + 'table:1.0}'
    office = '{' + NS + 'office:1.0}'
    shape = []
    pos = 1
    for col in doc.iter(table + 'table-column'):
        repeat = int(col.get(table + 'number-columns-repeated', 1))
        if col.get(table + 'visibility') == 'collapse':
            shape.extend('col' + str(i) for i in range(pos, pos + repeat))
        pos += repeat
    r = 1
    for row in doc.iter(table + 'table-row'):
        repeat = int(row.get(table + 'number-rows-repeated', 1))
        if 41 <= r <= 54 or 126 <= r <= 131 or r == 164:
            visibility = 'H' if row.get(table + 'visibility') == 'collapse' else 'V'
            shape.append(f'{r}:{repeat}:{visibility}')
            pos = 1
            for cell in row:
                kind = {'float': 'N', 'string': 'T'}.get(cell.get(office + 'value-type'), '_')
                cols = int(cell.get(table + 'number-columns-spanned', 1))
                depth = int(cell.get(table + 'number-rows-spanned', 1))
                if kind != '_' or cols > 1 or depth > 1:
                    shape.append(f'{r}:{pos}:{kind}:{cols}:{depth}')
                pos += int(cell.get(table + 'number-columns-repeated', 1))
            shape.append(f'{r}={pos-1}')
        r += repeat
    return hashlib.sha256('|'.join(sorted(shape)).encode()).hexdigest()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, help='Create a new file instead of verifying the committed sample')
    path = parser.parse_args().output
    data = build()
    if path:
        with path.open('xb') as target:
            target.write(data)
    elif SAMPLE.read_bytes() != data:
        raise SystemExit('Sample does not match generator')
