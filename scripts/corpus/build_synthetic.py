"""Recreate trusted Office inputs only. Annotations live separately in gold/."""
import argparse
import gzip
import io
import string
import zipfile
from pathlib import Path
from xml.sax.saxutils import escape

ROOT = Path(__file__).resolve().parents[2] / 'resources/corpus/estimates/sources'
XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
NS = 'http://schemas.openxmlformats.org/'
REL = NS + 'officeDocument/2006/relationships'
SHEET = NS + 'spreadsheetml/2006/main'
MIME = 'application/vnd.openxmlformats-officedocument.'


def relations(kind, paths):
    links = ''.join(f'<Relationship Id="rId{i}" Type="{REL}/{kind}" Target="{path}"/>'
                    for i, path in enumerate(paths, 1))
    return f'<Relationships xmlns="{NS}package/2006/relationships">{links}</Relationships>'


def package(main, parts):
    types = ''.join(f'<Override PartName="/{path}" ContentType="{MIME}{kind}+xml"/>'
                    for path, (kind, body) in parts.items() if kind)
    data = {
        '[Content_Types].xml': (
            f'<Types xmlns="{NS}package/2006/content-types">'
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            f'<Default Extension="xml" ContentType="application/xml"/>{types}</Types>'),
        '_rels/.rels': relations('officeDocument', [main]),
        **{path: body for path, (kind, body) in parts.items()},
    }
    out = io.BytesIO()
    # Fixed date, uncompressed members. The outer gzip handles compression.
    with zipfile.ZipFile(out, 'w') as book:
        for path, xml in data.items():
            info = zipfile.ZipInfo(path)
            info.create_system = 3
            book.writestr(info, (XML + xml).encode())
    return out.getvalue()


def cell(address, value):
    if value is None:
        return ''
    if isinstance(value, str):
        return f'<c r="{address}" t="inlineStr"><is><t>{escape(value)}</t></is></c>'
    if isinstance(value, dict):
        if value == {'blank': True}:
            return f'<c r="{address}"/>'
        if 'error' in value:
            return f'<c r="{address}" t="e"><v>{escape(value["error"])}</v></c>'
        raise ValueError('unexpected scalar')
    formula = ''
    if isinstance(value, tuple):
        expr, value = value
        formula = f'<f>{escape(expr)}</f>'
        if value is None:
            return f'<c r="{address}">{formula}</c>'
    return f'<c r="{address}">{formula}<v>{value}</v></c>'


def workbook(*sheets, hidden_rows=(), hidden_columns=(), default_style=False):
    paths = []
    listing = ''
    parts = {}
    for i, (name, data, merges, state) in enumerate(sheets, 1):
        paths.append(f'worksheets/sheet{i}.xml')
        listing += f'<sheet name="{name}" sheetId="{i}" state="{state}" r:id="rId{i}"/>'
        rows = ''
        for r, values in enumerate(data, 1):
            if values is None:
                continue
            hidden = ' hidden="1"' if r in hidden_rows else ''
            entries = ''.join(cell(f'{col}{r}', v) for col, v in zip(string.ascii_uppercase, values))
            rows += f'<row r="{r}"{hidden}>{entries}</row>'
        spans = ''.join(f'<mergeCell ref="{span}"/>' for span in merges)
        if spans:
            spans = f'<mergeCells count="{len(merges)}">{spans}</mergeCells>'
        columns = ''
        if hidden_columns:
            start, end = hidden_columns
            columns = f'<cols><col min="{start}" max="{end}" hidden="1"/></cols>'
        parts['xl/' + paths[-1]] = ('spreadsheetml.worksheet',
                                    f'<worksheet xmlns="{SHEET}">{columns}<sheetData>{rows}</sheetData>{spans}</worksheet>')
    links = relations('worksheet', paths)
    if default_style:
        parts['xl/styles.xml'] = ('spreadsheetml.styles',
                                  f'<styleSheet xmlns="{SHEET}"><fonts count="1"><font><sz val="11"/>'
                                  '<name val="Calibri"/></font></fonts><fills count="1"><fill>'
                                  '<patternFill patternType="none"/></fill></fills><borders count="1">'
                                  '<border/></borders><cellXfs count="1"><xf numFmtId="0" '
                                  'fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs></styleSheet>')
        links = links.replace('</Relationships>', f'<Relationship Id="rId{len(paths) + 1}" '
                              f'Type="{REL}/styles" Target="styles.xml"/></Relationships>')
    return package('xl/workbook.xml', {
        'xl/workbook.xml': ('spreadsheetml.sheet.main',
                            f'<workbook xmlns="{SHEET}" xmlns:r="{REL}"><sheets>{listing}</sheets></workbook>'),
        'xl/_rels/workbook.xml.rels': (None, links),
        **parts,
    })


def document(*pages, widths=(600, 3300, 1050, 1150, 1400, 1650)):
    def paragraph(content):
        return f'<w:p><w:r><w:t>{escape(str(content))}</w:t></w:r></w:p>'

    body = ''
    for i, (title, rows, note) in enumerate(pages):
        if i:
            body += '<w:p><w:r><w:br w:type="page"/></w:r></w:p>'
        body += paragraph(title) + '<w:tbl><w:tblGrid>'
        body += ''.join(f'<w:gridCol w:w="{width}"/>' for width in widths)
        body += '</w:tblGrid>'
        for row in rows:
            body += '<w:tr>' + ''.join(f'<w:tc>{paragraph(v)}</w:tc>' for v in row) + '</w:tr>'
        body += '</w:tbl>' + paragraph(note)
    return package('word/document.xml', {
        'word/document.xml': ('wordprocessingml.document.main',
                              f'<w:document xmlns:w="{NS}wordprocessingml/2006/main"><w:body>{body}</w:body></w:document>')
    })


def pilot_excerpt():
    # Pilot 29410. Only occupied addresses, types, spans and visibility survive.
    # Preserve the original row numbers without padding the gap with blank rows.
    data = [None] * 1662
    data[29] = [
        '№ позиции', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Количество',
        None, None, 'Сметная стоимость, руб.', *([None] * 7),
        '№ позиции', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Сметная стоимость, руб.',
    ]
    data[30] = [None] * 4 + [
        'на единицу', 'коэффициент', 'всего с учетом коэффициента', 'на единицу в базисных ценах',
        'индекс', 'на единицу в текущих ценах', 'коэффициент', 'всего в текущих ценах',
    ]
    data[31] = list(map(str, range(1, 13)))
    data[1620] = ['Раздел 1. Учебный стенд'] + [None] * 13 + ['Раздел 1. Учебный стенд']
    merges = ['A30:A31', 'B30:B31', 'C30:C31', 'D30:D31', 'E30:G30', 'H30:L30', 'A1621:L1621']
    amount = 0
    for i, (name, qty, price) in enumerate([
        ('Сборка макета', 2, 15), ('Окраска корпуса', 3, 25), ('Установка флажков', 4, 9),
        ('Крепление табличек', 5, 11), ('Наклейка меток', 6, 4),
    ]):
        line = 1622 + 4 * i
        amount += qty * price
        data[line - 1] = [str(i + 1), f'ТЕСТ-{i + 1}', name, 'шт', qty, None, qty, None, None, price, None, qty * price]
        data[line] = [None, None, f'Примечание к образцу {i + 1}']
        data[line + 1] = [None, None, 'Всего по позиции'] + [None] * 6 + [price, None, qty * price]
        data[line + 2] = []
        merges.extend([f'C{line + 1}:L{line + 1}', f'A{line + 3}:L{line + 3}'])
    for line, label in enumerate([
        None, 'Всего до округления', 'Итого по разделу', 'Расшифровка', 'Расходы по образцу', 'Всего к оплате',
        'Контрольная таблица', None, 'Итого для сверки', 'В том числе', 'Вид затрат', 'Учебный стенд',
        'Состав', 'Труд', 'Машины', 'Оплата труда', 'Материалы', 'Контрольная сумма',
        'Фонд оплаты труда', 'Накладные расходы', 'Сметная прибыль',
    ], 1642):
        row = [None] * 22
        row[2] = row[21] = label
        if line in (1643, 1644, 1646, 1647, 1650, 1653, 1659):
            row[11] = amount
        data[line - 1] = row
        merges.append(f'C{line}:F{line}')
    return workbook(('Учебный раздел', data, merges, 'visible'),
                    hidden_rows={1643, *range(1648, 1663)}, hidden_columns=(13, 22))


def sources():
    rows = [
        ['Локальный сметный расчет. Базисно-индексный метод'],
        ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Кол-во на ед.', 'Коэфф.',
         'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'],
        range(1, 13),
    ]
    for n, code, name, unit, qty, price, index in [
        ('7.', 'ФЕР01-01-001', 'Подготовка основания', 'м²', 5, 100, 3),
        ('7.1.', '04.1.02.05', 'Щебень', 'т', 2, 50, 3),
        ('7.2', '91.01.01', 'Каток', 'маш.-ч', 4, 100, 3),
        ('8', 'ФЕР01-02-001', 'Обратная засыпка', 'м³', 3, 30, 2),
        ('8.1.', '01.1.01', 'Песок', 'м³', 6, 15, 2),
    ]:
        r = len(rows) + 1
        rows.append([n, code, name, unit, None, None, qty, price, None,
                     (f'G{r}*H{r}', qty * price), index, (f'J{r}*K{r}', qty * price * index)])
    rows.append([None, None, 'Итого по смете'] + [None] * 8 + [('L4+L7', 1680)])
    yield 'EST-XLSX-LSR-005.xlsx', workbook(('БИМ', rows, [], 'visible'))

    rows = [['Ведомость объемов работ'], ['№ п/п', 'Наименование работ', 'Ед. изм.', 'Количество', 'Расчет объема']]
    areas = [['Участок', 'Длина', 'Ширина']]
    for i in range(1, 42):
        areas.append([i, i + 1, 2])
        expr = f"'Размеры'!B{i+1}*'Размеры'!C{i+1}"
        rows.append([i, f'Разметка участка {i}', 'м²', (expr, 2 * (i + 1)), f'{i + 1} × 2'])
    yield 'EST-XLSX-VOR-004.xlsx', workbook(('ВОР', rows, [], 'visible'), ('Размеры', areas, [], 'veryHidden'))

    rows = [
        ['Локальная смета. Ресурсный метод'],
        ['№', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Цена за единицу', 'Стоимость всего, руб.'],
        [1, 'Монтаж опор', 'шт', 2, 45, 90],
        [None, 'Материалы'],
        [None, 'Болт анкерный', 'шт', 10, 10, 100],
        [None, 'Возврат крепежа', 'шт', -1, 10, -10],
        [2, 'Монтаж консолей', 'шт', 3, 20, 60],
        [None, 'Материалы'],
        [None, 'Болт анкерный', 'шт', 6, 10, 60],
        [None, 'Всего по смете', None, None, None, ('F3+F7', 150)],
    ]
    yield 'EST-XLSX-LSR-006.xlsx', workbook(('Ресурсы', rows, [], 'visible'))

    first = [
        ['Акт КС-2 № 1'],
        ['№ п/п', 'Наименование работ', 'Ед. изм.', 'Количество', None, None, 'Цена за единицу', 'Стоимость, руб.'],
        [None, None, None, 'по проекту', 'коэффициент', 'фактически'],
        [1, 'Прокладка кабеля', 'м', 100, 0.5, ('D4*E4', 50), 8, 400],
        [2, 'Подключение линии', 'шт', 4, 0.75, ('D5*E5', 3), 100, 300],
        [None, 'Всего по акту', None, None, None, None, None, ('SUM(H4:H5)', 700)],
    ]
    second = [
        ['Акт КС-2 № 2'],
        ['Номер', 'Обоснование', 'Наименование работ', 'Единица измерения', 'Объем', 'Цена за единицу', 'Всего, руб.'],
        [1, 'ФЕРм08-01-001', 'Монтаж шкафа', 'шт', 2, 350, 700],
        [None, None, 'Всего по акту', None, None, None, 700],
    ]
    yield 'EST-XLSX-KS2-004.xlsx', workbook(('Этап А', first, ['D2:F2'], 'visible'), ('Этап Б', second, [], 'visible'))

    report = [
        ['Справка КС-3 о стоимости выполненных работ'],
        ['№', 'Наименование объектов', 'Стоимость выполненных работ и затрат, руб.'],
        [None, None, 'с начала работ', 'с начала года', 'за отчетный период'],
        [1, 'Корпус', 5000, 2500, 0],
        [2, 'Пристройка', 6000, 2100, 350],
        [None, 'Итого', 11000, 4600, 350],
    ]
    yield 'EST-XLSX-KS3-001.xlsx', workbook(('КС-3', report, ['C2:E2'], 'visible'))

    header = ['№', 'Наименование работ', 'Ед. изм.', 'Кол-во', 'Цена, руб.', 'Всего, руб.']
    yield 'EST-DOCX-COM-001.docx', document(
        ('Коммерческая смета', [header, [1, 'Установка окон', 'шт', '2', '1 250,50', '2 501,00']],
         'Перенос на следующую страницу 2 501,00 руб.'),
        ('Продолжение сметы', [header, [2, 'Установка отливов', 'м', '2,5', '200', '500']],
         'Итого по смете 3 001,00 руб.'))

    yield 'NEG-DOCX-CONTRACT-002.docx', document(
        ('Проект договора. Штрафы за нарушение сроков предоставления документов',
         [['№', 'Документ', 'Ед. изм.', 'Просрочка', 'Ставка, руб.', 'Штраф, руб.'],
          [1, 'Локальный сметный расчет', 'день', 5, 100, 500],
          [2, 'Акт КС-2', 'день', 3, 200, 600]],
         'Стоимость работ определяет отдельная смета. Расчет штрафов приведен для примера.'))

    spec = [
        ['Техническое задание на разработку программы проверки смет'],
        ['Раздел', 'Требуемое поле', 'Тип', 'Тестовое значение'],
        [1, 'Наименование работ', 'Строка', 'Устройство кровли'],
        [2, 'Ед. изм.', 'Строка', 'м²'],
        [3, 'Количество', 'Число', 100],
        [4, 'Цена за единицу', 'Число', 20],
        [5, 'Итого по смете', 'Формула', ('D5*D6', 2000)],
    ]
    yield 'NEG-XLSX-SPEC-001.xlsx', workbook(('Требования', spec, [], 'visible'))
    yield 'EST-XLSX-LSR-007.xlsx', pilot_excerpt()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, help='Create gzip files in a separate, empty directory')
    target = parser.parse_args().output
    if target is not None:
        target.mkdir(parents=True, exist_ok=True)
    for name, content in sources():
        buffer = io.BytesIO()
        with gzip.GzipFile(mode='wb', fileobj=buffer, mtime=0, compresslevel=9) as archive:
            archive.write(content)
        if target is None:
            if (ROOT / (name + '.gz')).read_bytes() != buffer.getvalue():
                raise SystemExit('Changed source: ' + name)
        else:
            with (target / (name + '.gz')).open('xb') as dest:
                dest.write(buffer.getvalue())
