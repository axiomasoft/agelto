"""Write the mixed-orientation regression without reading private PDF files.

Pilot 6398 pages 8–10 share a landscape media box. Page 9 alone is
rotated 270°, with words below the unrotated height. Use invented
dimensions and repeat a synthetic decimal on all three pages.
"""
from pathlib import Path


SAMPLE = 'resources/corpus/estimates/samples/EST-PDF-PILOT-001.pdf'


def build():
    objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [4 0 R 6 0 R 8 0 R] /Count 3 >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ]
    for label, rotation in [('Before', 0), ('Middle', 270), ('After', 0)]:
        objects.append(f'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 750 490] /Rotate {rotation} '
                       f'/Resources << /Font << /F 3 0 R >> >> /Contents {len(objects) + 2} 0 R >>')
        # Anchor the decimal near the right edge, below y=490 on the rotated page.
        matrix = '0 -1 1 0 100 445' if rotation else '1 0 0 1 45 70'
        distance = 350 if rotation else 610
        stream = f'BT /F 12 Tf {matrix} Tm ({label}) Tj {distance} 0 Td (37.25) Tj ET\n'
        objects.append(f'<< /Length {len(stream)} >>\nstream\n{stream}endstream')

    body = '%PDF-1.4\n'
    xref = ['0000000000 65535 f ']
    for number, item in enumerate(objects, 1):
        xref.append(f'{len(body):010} 00000 n ')
        body += f'{number} 0 obj\n{item}\nendobj\n'
    table = f'xref\n0 {len(xref)}\n' + '\n'.join(xref) + '\n'
    trailer = f'trailer\n<< /Size {len(xref)} /Root 1 0 R >>\nstartxref\n{len(body)}\n%%EOF\n'
    return (body + table + trailer).encode('ascii')


if __name__ == '__main__':
    (Path(__file__).resolve().parents[2] / SAMPLE).write_bytes(build())
