"""Reproduce a synthetic contract estimate. No input or text from pilot 27174 is required."""
import argparse
import gzip
import io
from decimal import Decimal
from pathlib import Path

from build_synthetic import REL, ROOT, SHEET, cell, package, relations

NAME = 'EST-XLSX-COM-002.xlsx.gz'


def source():
    # Only layout, dependency patterns and the two opposite penny differences
    # survive. These are invented works, quantities and amounts.
    rows = []
    spans = ['A9:A10', 'B9:D10', 'E9:E10', 'F9:F10', 'G9:H9', 'I9:I10']

    def row(number, **values):
        body = ''.join(cell(f'{col}{number}', val) for col, val in values.items())
        rows.append(f'<row r="{number}">{body}</row>')

    row(4, A='Синтетическая смета контракта')
    row(9, A='№', B='Наименование работ', E='Единица измерения', F='Количество',
        G='Цена, руб.', I='Примечание')
    row(10, G='за единицу', H='всего')
    row(11, A=1, B=2, E=3, F=4, G=5, H=6, I=7)
    spans.append('B11:D11')
    positions = 0
    net = 0
    for section, (start, end, adjustment) in enumerate([
        (12, 46, 0), (49, 84, -1), (87, 147, 1), (150, 192, 0),
    ], 1):
        title = f'Раздел {section}'
        row(start, A=title, S=title)
        spans.append(f'A{start}:I{start}')
        subtotal = 0
        for r in range(start + 1, end):
            if r in (13, 37, 50, 62, 88, 96, 124, 151, 184):
                title = f'Группа работ {r}'
                row(r, A=title, T=title)
                spans.append(f'A{r}:I{r}')
                continue
            positions += 1
            title = f'Установка учебного модуля {positions}'
            qty = 1 if r == 181 else 1 + positions % 4
            price = positions + 100
            subtotal += qty * price
            row(r, A=positions, B=title, E='шт', F=qty,
                G=(f'100+{positions}', price) if r == 181 else price,
                H=('G181', price) if r == 181 else qty * price, U=title)
            spans.append(f'B{r}:D{r}')
        net += subtotal
        vat = Decimal(subtotal) / 5 + Decimal(adjustment) / 100
        for j, (label, value, formula, mirror) in enumerate([
            (f'Итого по разделу {section}', subtotal, f'{subtotal - 1}+1', 'V'),
            ('НДС 20%', vat, 'ROUND(H192*0.2,2)', 'W'),
            (f'Всего по разделу {section} с НДС', subtotal + vat, 'H192+H193', 'X'),
        ]):
            row(end + j, B=label, H=(formula, value) if section == 4 else value, **{mirror: label})
            spans.append(f'B{end + j}:G{end + j}')
    tax = Decimal(net) / 5
    row(195, B='Итого по смете', H=('H46+H84+H147+H192', net), Y='Итого по смете')
    row(196, B='НДС 20%', H=('ROUND(H195*0.2,2)', tax), AE='НДС по смете')
    row(197, B='Всего по смете с НДС', H=('H195+H196', net + tax), AF='Всего с НДС')
    spans.extend(['B195:G195', 'B196:G196', 'B197:G197'])
    merges = ''.join(f'<mergeCell ref="{span}"/>' for span in spans)
    return package('xl/workbook.xml', {
        'xl/workbook.xml': ('spreadsheetml.sheet.main',
                            f'<workbook xmlns="{SHEET}" xmlns:r="{REL}"><sheets>'
                            '<sheet name="Контракт" sheetId="1" r:id="rId1"/></sheets></workbook>'),
        'xl/_rels/workbook.xml.rels': (None, relations('worksheet', ['worksheets/sheet1.xml'])),
        'xl/worksheets/sheet1.xml': ('spreadsheetml.worksheet',
            f'<worksheet xmlns="{SHEET}"><cols><col min="10" max="32" hidden="1"/></cols>'
            f'<sheetData>{"".join(rows)}</sheetData><mergeCells count="{len(spans)}">{merges}</mergeCells>'
            '</worksheet>'),
    })


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', type=Path, help='Create the source under this directory')
    output = parser.parse_args().output
    data = io.BytesIO()
    with gzip.GzipFile(mode='wb', fileobj=data, mtime=0, compresslevel=9) as archive:
        archive.write(source())
    if output is not None:
        output.mkdir(parents=True, exist_ok=True)
        with (output / NAME).open('xb') as dest:
            dest.write(data.getvalue())
    elif (ROOT / NAME).read_bytes() != data.getvalue():
        raise SystemExit('Changed source: ' + NAME)
