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


def inventory():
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
