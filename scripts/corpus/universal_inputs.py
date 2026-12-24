"""Trusted synthetic inputs only. Gold is authored independently in resources/corpus."""
import gzip
import io
import zipfile
from functools import partial

from build_synthetic import document, workbook as build_workbook

workbook = partial(build_workbook, default_style=True)


def mixed_book():
    header = ['№', 'Наименование работ', 'Ед. изм.', 'Количество', 'Цена', 'Сумма']
    return workbook(
        ('Требования', [
            ['Техническое задание'],
            header,
            [1, 'Монтаж ограждения', 'м', 5, 120, ('D3*E3', 600)],
            ['Требование: высота ограждения не менее 2 м.'],
        ], ['A1:F1'], 'visible'),
        ('Сметы', [
            ['Локальная смета № 1'],
            header,
            [1, 'Монтаж ограждения', 'м', ("'Требования'!D3", 5), 120, ('D3*E3', 600)],
            None,
            ['Локальная смета № 2'],
            header,
            [1, 'Окраска ворот', 'м²', 3, 200, ('D7*E7', 600)],
        ], ['A1:F1', 'A5:F5'], 'visible'),
        ('График', [
            ['Проект договора'],
            ['Срок выполнения работ: 10 календарных дней.'],
            ['Штраф за нарушение срока: 300 рублей.'],
        ], [], 'visible'),
    )


def compress(data):
    out = io.BytesIO()
    with gzip.GzipFile(filename='', fileobj=out, mode='wb', mtime=0) as stream:
        stream.write(data)
    return out.getvalue()


def pdf(pages):
    """Emit a Win1251 subset with explicit Unicode mapping and PDF user-space origins."""
    letters = sorted(set(''.join(text for _, lines, _ in pages for _, _, text in lines)))
    differences = ' '.join(f'{c.encode("cp1251")[0]} /afii{10017 + ord(c) - 1040 + (c >= "Ж") + (c >= "а") * 15 + (c >= "ж")}'
                           for c in letters if 'А' <= c <= 'я')
    cmap = ' '.join(f'<{c.encode("cp1251").hex()}> <{ord(c):04x}>' for c in letters)
    mapping = ('/CIDInit /ProcSet findresource begin 12 dict begin begincmap '
               '/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def '
               '/CMapName /Adobe-Identity-UCS def /CMapType 2 def '
               '1 begincodespacerange <00> <ff> endcodespacerange '
               f'{len(letters)} beginbfchar {cmap} endbfchar '
               'endcmap CMapName currentdict /CMap defineresource pop end end\n')
    kids = ' '.join(f'{5 + i * 2} 0 R' for i in range(len(pages)))
    objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        f'<< /Type /Pages /Kids [{kids}] /Count {len(pages)} >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /ToUnicode 4 0 R '
        f'/FirstChar 32 /LastChar 255 /Widths [{"600 " * 224}] '
        f'/Encoding << /Type /Encoding /BaseEncoding /WinAnsiEncoding /Differences [{differences}] >> >>',
        f'<< /Length {len(mapping)} >>\nstream\n{mapping}endstream',
    ]
    for rotation, lines, graphics in pages:
        size = '800 600' if rotation else '600 800'
        matrix = '0 1 -1 0' if rotation else '1 0 0 1'
        stream = graphics + ''.join(
            f'BT /F 12 Tf {matrix} {x} {y} Tm <{text.encode("cp1251").hex()}> Tj ET\n'
            for x, y, text in lines)
        objects.append(f'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {size}] /Rotate {rotation} '
                       f'/Resources << /Font << /F 3 0 R >> >> /Contents {len(objects) + 2} 0 R >>')
        objects.append(f'<< /Length {len(stream)} >>\nstream\n{stream}endstream')
    body = '%PDF-1.4\n'
    offsets = ['0000000000 65535 f ']
    for index, obj in enumerate(objects, 1):
        offsets.append(f'{len(body):010} 00000 n ')
        body += f'{index} 0 obj\n{obj}\nendobj\n'
    xref = f'xref\n0 {len(offsets)}\n' + '\n'.join(offsets) + '\n'
    trailer = f'trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{len(body)}\n%%EOF\n'
    return (body + xref + trailer).encode('ascii')


def revision():
    return pdf([
        (0, [(40, 750, 'Приложение 1. Редакция 2'),
             (40, 720, 'Техническое задание'),
             (40, 700, 'Высота ограждения не менее 3 м.'),
             (40, 650, 'Проект договора'),
             (40, 630, 'Срок выполнения работ: 12 дней.'),
             (40, 580, 'Локальная смета'),
             (40, 560, 'Номер   Работа                Ед. изм.    Количество     Цена      Сумма'),
             (40, 540, '1       Монтаж ограждения     м           5              120       600')], ''),
        (90, [(60, 40, 'Продолжение сметы'),
              (80, 40, '2       Окраска ворот         м2          3              200       600'),
              (100, 40, 'Итого 1200')], ''),
    ])


def drawing():
    return pdf([
        (0, [(40, 50, 'Лист 1. Схема ограждения. Масштаб 1:50')],
         '40 100 520 600 re S\n40 100 m 560 700 l S\n'),
        (90, [], 'q 680 0 0 520 60 40 cm\nBI /W 2 /H 2 /CS /G /BPC 8 /F /AHx ID\n00FFFF00>\nEI\nQ\n'),
    ])


def archive(entries):
    out = io.BytesIO()
    with zipfile.ZipFile(out, 'w') as bundle:
        for name, data in entries:
            info = zipfile.ZipInfo(name)
            info.create_system = 3
            bundle.writestr(info, data)
    return out.getvalue()


def damaged_archive():
    nested = archive([('a.txt', b'BAD-CRC'), ('b.txt', b'intact')])
    return archive([('nested.zip', nested.replace(b'BAD-CRC', b'BAD-XYZ')), ('last.txt', b'intact')])


def shared_book():
    # Two cells reference the same rich string. Source prices retain their written scale.
    from build_synthetic import REL, SHEET, package, relations
    links = relations('worksheet', ['worksheets/sheet1.xml', 'worksheets/sheet2.xml'])
    links = links.replace('</Relationships>',
                          f'<Relationship Id="rId3" Type="{REL}/styles" Target="styles.xml"/>'
                          f'<Relationship Id="rId4" Type="{REL}/sharedStrings" Target="sharedStrings.xml"/>'
                          '</Relationships>')
    return package('xl/workbook.xml', {
        'xl/workbook.xml': ('spreadsheetml.sheet.main',
            f'<workbook xmlns="{SHEET}" xmlns:r="{REL}"><sheets>'
            '<sheet name="Смета" sheetId="1" state="visible" r:id="rId1"/>'
            '<sheet name="Цены" sheetId="2" state="veryHidden" r:id="rId2"/>'
            '</sheets></workbook>'),
        'xl/_rels/workbook.xml.rels': (None, links),
        'xl/styles.xml': ('spreadsheetml.styles',
            f'<styleSheet xmlns="{SHEET}"><numFmts count="1"><numFmt numFmtId="164" formatCode="0.000"/>'
            '</numFmts><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
            '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
            '<borders count="1"><border/></borders><cellXfs count="2">'
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            '</cellXfs></styleSheet>'),
        'xl/sharedStrings.xml': ('spreadsheetml.sharedStrings',
            f'<sst xmlns="{SHEET}" count="11" uniqueCount="9">'
            '<si><t>Локальная смета</t></si><si><t>№</t></si><si><t>Наименование работ</t></si>'
            '<si><t>Ед. изм.</t></si><si><t>Количество</t></si><si><t>Цена</t></si><si><t>Сумма</t></si>'
            '<si><r><t xml:space="preserve">Резка </t></r><r><rPr><b/></rPr><t>профиля</t></r></si>'
            '<si><t>м</t></si></sst>'),
        'xl/worksheets/sheet1.xml': ('spreadsheetml.worksheet',
            f'<worksheet xmlns="{SHEET}"><cols><col min="5" max="6" hidden="1"/></cols><sheetData>'
            '<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            '<row r="2"><c r="A2" t="s"><v>1</v></c><c r="B2" t="s"><v>2</v></c>'
            '<c r="C2" t="s"><v>3</v></c><c r="D2" t="s"><v>4</v></c>'
            '<c r="E2" t="s"><v>5</v></c><c r="F2" t="s"><v>6</v></c></row>'
            '<row r="3"><c r="A3"><v>1</v></c><c r="B3" t="s"><v>7</v></c><c r="C3" t="s"><v>8</v></c>'
            '<c r="D3" s="1"><v>2.400</v></c><c r="E3" s="1"><f>\'Цены\'!B2</f><v>1.250</v></c>'
            '<c r="F3" s="1"><f>D3*E3</f><v>3.000</v></c></row>'
            '</sheetData><mergeCells count="1"><mergeCell ref="A1:F1"/></mergeCells></worksheet>'),
        'xl/worksheets/sheet2.xml': ('spreadsheetml.worksheet',
            f'<worksheet xmlns="{SHEET}"><sheetData><row r="1"><c r="B1" t="s"><v>5</v></c></row>'
            '<row r="2" hidden="1"><c r="A2" t="s"><v>7</v></c><c r="B2" s="1"><v>1.250</v></c></row>'
            '</sheetData></worksheet>'),
    })


def rtf(*pages):
    """Synthetic paragraph subset with explicit page boundaries and CP1251 escapes."""
    def encode(line):
        return ''.join(chr(c) if 32 <= c < 127 and c not in b'{}\\' else "\\'%02x" % c
                       for c in line.encode('cp1251'))

    body = r'\page '.join(r'\par '.join(map(encode, lines)) for lines in pages)
    return (r'{\rtf1\ansi\ansicpg1251\deff0{\fonttbl{\f0\fmodern\fcharset204 Courier New;}}'
            r'\paperw11906\paperh16838\margl800\margr800\pard\f0\fs20 ' + body + '}').encode('ascii')


def continuation_cases():
    head = 'Номер  Наименование работ        Ед. изм.  Количество  Цена    Сумма'
    yield 'CONT-PDF-001.pdf', pdf([
        (0, [(30, 750, 'Локальная смета'), (30, 715, head),
             (30, 690, '1      Установка флажков         шт        4           13      52'),
             (30, 665, 'Перенос 52')], ''),
        (0, [(30, 750, 'Продолжение сметы'), (30, 715, head),
             (30, 690, '2      Сборка полки              шт        2           26      52'),
             (30, 665, 'Итого 104')], ''),
    ])
    header = '№ | Наименование работ | Ед. изм. | Количество | Цена | Сумма'
    yield 'CONT-RTF-001.rtf', rtf(
        ['Локальная смета', header, '1 | Оклейка стенда | м2 | 1,5 | 60 | 90', 'Перенос 90'],
        ['Продолжение сметы', header, '2 | Установка таблички | шт | 1 | 40 | 40', 'Итого 130'])
    yield 'NEG-RTF-001.rtf', rtf([
        'Техническое задание', 'Сервис проверки смет должен отклонять строку ниже.',
        'Пример ошибки: сумма не равна произведению количества и цены.', header,
        '1 | Маркировка образца | шт | 3 | 8 | 25'])
    yield 'CONT-DOCX-001.docx', document(
        ('Локальная смета', [
            ['№', 'Наименование работ', 'Ед. изм.', 'Количество', 'Цена', 'Сумма'],
            [1, 'Печать плакатов', 'шт', 3, 11, 33],
        ], 'Перенос 33'),
        ('Продолжение сметы', [
            ['№', 'Наименование работ', 'Ед. изм.', 'Количество', 'Цена', 'Сумма'],
            [2, 'Резка ленты', 'м', 6, 5, 30],
        ], 'Итого 63'))


def inventory():
    yield from continuation_cases()
    yield 'RATE-XLSX-001.xlsx', shared_book()
    yield 'TIME-XLSX-001.xlsx', workbook(
        ('Календарь', [
            ['График выполнения работ'],
            ['Этап', 'Начало, день', 'Конец, день', 'Дней'],
            ['Согласование сметы', 1, 2, 2],
            ['Сдача макета', 3, 5, 3],
        ], ['A1:D1'], 'visible'),
        ('Условия', [
            ['Проект договора'],
            ['Срок выполнения работ: 5 календарных дней.'],
            ['Штраф за нарушение срока: 900 рублей.'],
            ['Смета прилагается отдельно.'],
        ], [], 'visible'),
    )
    book = mixed_book()
    yield 'MIX-XLSX-001.xlsx', book
    yield 'MIX-PDF-001.pdf', revision()
    yield 'MIX-ZIP-001.zip', archive([('copy.xlsx', book)])
    yield 'ARC-ZIP-001.zip', damaged_archive()
    yield 'DRAW-PDF-001.pdf', drawing()
    yield 'ACT-XLSX-001.xlsx', workbook(('Акт', [
        ['Акт приёмки. Период 2'],
        ['Работа', 'До начала периода', 'За период', 'С начала работ'],
        ['Сборка', 100, 50, ('B3+C3', 150)],
        ['Итого', 100, 50, 150],
    ], [], 'visible'))
    yield 'SPEC-XLSX-001.xlsx', workbook(
        ('Спецификация', [
            ['Спецификация к техническому заданию'],
            ['Товар', 'Размер, мм', 'Ед. изм.', 'Количество', 'Цена', 'Сумма'],
            ['Крепёж', '8–10', 'шт', 4, 25, ('D3*E3', 100)],
        ], [], 'visible'),
        ('Допуск', [
            ['Техническое задание'],
            ['Крепёж от 8 до 10 мм, кроме 9 мм.'],
            ['Резерв', 0],
        ], [], 'hidden'),
        hidden_rows=(2,), hidden_columns=(5, 5))
    yield 'UNKNOWN-BIN-001.bin', b'\x00\x00\x00\xff\xde\xad\xbe\xef'
    yield 'TERM-DOCX-001.docx', document((
        'Проект договора. Заказчик — Учебная лаборатория. Подрядчик — Мастерская макетов.',
        [['Условие', 'Сумма, руб.'], ['Цена договора', 2400], ['Обеспечение исполнения', 240]],
        'Срок выполнения работ: 14 календарных дней. Смета приложена отдельным файлом.',
    ), widths=(4600, 3200))
    yield 'REQ-TXT-001.txt', (
        'Техническое задание\n'
        'Поставка 6 рулонов ленты.\n'
        'Ширина от 10 до 15 мм, кроме 12 мм.\n'
    ).encode()
    yield 'MEETING-TXT-001.txt', (
        'Протокол рассмотрения заявок\n'
        'Пункт 1. Отклонить предложение о переносе срока договора на 5 дней.\n'
        'Пункт 2. Утвердить перечень приложений.\n'
    ).encode()
    yield 'SPEC-XLSX-002.xlsx', workbook(
        ('Заявка', [
            ['Спецификация'],
            ['Товар', 'Количество', 'Резерв', 'Цена', 'Сумма', 'Примечание'],
            ['Гайка', 4, 0, ("'[1]Прайс'!B2", None), {'error': '#N/A'}, {'blank': True}],
        ], [], 'visible'),
    )
    # Retain the first local header and truncate the stored entry before the central directory.
    yield 'ARC-ZIP-002.zip', archive([('readme.txt', b'first-and-second')])[:45]
    yield 'MAT-GGE-001.gge', (
        '<?xml version="1.0" encoding="UTF-8"?>\n'
        '<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" '
        'xsi:noNamespaceSchemaLocation="LocalEstimateResourceIndexMethod-3_01.xsd">'
        '<Object><Estimate><Sections><Section><Num>1</Num><Name>Учебный возврат</Name><Items>'
        '<Item><Material><Num>1</Num><Name>Лента</Name><Code>Л-1</Code><Unit>м</Unit>'
        '<Consumption>1.25</Consumption><PriceCur>2.50</PriceCur><PriceTotalCur>3.13</PriceTotalCur>'
        '<IsReturnMat>false</IsReturnMat></Material></Item>'
        '<Item><Material><Num>2</Num><Name>Обрезок</Name><Code>Л-2</Code><Unit>м</Unit>'
        '<Consumption>-0.25</Consumption><PriceCur>2.50</PriceCur><PriceTotalCur>-0.63</PriceTotalCur>'
        '<IsReturnMat>true</IsReturnMat></Material></Item>'
        '</Items></Section></Sections></Estimate></Object></Construction>\n'
    ).encode()


if __name__ == '__main__':
    import argparse
    from pathlib import Path

    parser = argparse.ArgumentParser(description='Write synthetic sources into a new directory')
    parser.add_argument('output', type=Path)
    output = parser.parse_args().output
    output.mkdir(mode=0o700)
    for key, body in inventory():
        (output / (key + '.gz')).write_bytes(compress(body))
