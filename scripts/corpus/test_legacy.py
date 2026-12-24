"""Constructed records only. Fixture header and stream names never leave the reader."""
import io
import json
import struct
import unittest
from unittest.mock import patch

import legacy
from structure import Profile


def record(kind, data=b''):
    return struct.pack('<HH', kind, len(data)) + data


def workbook():
    bof = record(0x809, struct.pack('<HH', 0x600, 5))
    eof = record(0x0A)
    sheet = record(0x85, struct.pack('<IBB', len(bof)+len(eof)+13, 2, 0) + b'\x01\x00A')
    row = record(0x208, bytes(12) + b'\x20' + bytes(3))
    number = record(0xBD, bytes(16) + b'\x01\x00')
    formula = record(6, struct.pack('<HH', 0, 2) + bytes(16) + b'\x03\x00\x1e\x07\x00')
    merge = record(0xE5, struct.pack('<5H', 1, 2, 3, 2, 4))
    return bof + sheet + eof + record(0x809, struct.pack('<HH', 0x600, 16)) + row + number + formula + merge + eof


class FakeOle:
    files = {}

    def __init__(self, data, raise_defects):
        pass

    def __enter__(self):
        return self

    def __exit__(self, *args):
        pass

    def listdir(self):
        return [name.split('/') for name in self.files]

    def get_size(self, path):
        return len(self.files['/'.join(path)])

    def openstream(self, path):
        if len(path) != 1:
            raise AssertionError('embedded stream opened')
        return io.BytesIO(self.files[path[0]])


def inspect(files):
    fake = type('Reader', (), dict(OleFileIO=FakeOle, DEFECT_INCORRECT=30))
    data = legacy.OLE + bytes(1024)
    profile = Profile(data)
    with patch.dict('sys.modules', olefile=fake), patch.object(FakeOle, 'files', files):
        legacy.inspect_legacy(profile, data)
    return profile.result()


class LegacyTest(unittest.TestCase):
    def test_hidden_formula_chain_with_an_empty_intermediate_sheet(self):
        # Reduced synthetic BIFF8 stream. The first two sheets refer to hidden
        # sheets, including one after an empty sheet. Never evaluate expressions.
        eof = record(0x0A)
        bof = record(0x809, struct.pack('<HH', 0x600, 16))

        def formula(column, tokens, cache=bytes(8)):
            return record(6, struct.pack('<HHH8sHIH', 0, column, 0, cache, 0, 0, len(tokens)) + tokens)

        def reference(sheet):
            return struct.pack('<BHHH', 0x5A, sheet, 0, 0)  # PtgRef3d, A1

        error_cache = bytes.fromhex('020007000000ffff')
        value = record(0x203, struct.pack('<HHHd', 0, 0, 0, 2.0))
        sheets = [formula(0, reference(2), error_cache), formula(0, reference(7)),
                  formula(0, reference(3)), formula(0, reference(4)),
                  formula(0, reference(5)), value, b'', value + formula(215, reference(5))]
        header = record(0x809, struct.pack('<HH', 0x600, 5))
        header += record(0x1AE, struct.pack('<HH', len(sheets), 0x401))  # internal SupBook
        header += record(0x17, struct.pack('<H', len(sheets)) + b''.join(
            struct.pack('<HHH', 0, i, i) for i in range(len(sheets))))
        position = len(header) + 13 * len(sheets) + len(eof)
        for i, sheet in enumerate(sheets):
            header += record(0x85, struct.pack('<IBBBBB', position, int(i >= 2), 0, 1, 0, 65 + i))
            position += len(bof) + len(sheet) + len(eof)
        data = header + eof + b''.join(bof + sheet + eof for sheet in sheets)
        out = inspect({'Workbook': data})['stats']
        self.assertEqual(('profiled', 8, 6, 8, 7, 8, 6, 5, 3), tuple(
            out[key] for key in ('status', 'sheets', 'hidden', 'worksheet_parts', 'rows', 'cells',
                                 'formulas', 'formula_patterns', 'shapes')))
        self.assertEqual('unreadable', inspect({'Workbook': data[:-len(eof)]})['stats']['status'])

    def test_sheet_geometry(self):
        entry = inspect({'Workbook': workbook(), 'VBA/secret': b'private'})
        out = entry['stats']
        self.assertEqual(('profiled', 'xls', 1, 1, 1, 1, 1, 3, 1, 1, True),
                         tuple(out[k] for k in ('status', 'format', 'sheets', 'hidden', 'rows', 'hidden_rows',
                                               'merges', 'cells', 'formulas', 'formula_patterns', 'macros')))
        self.assertEqual(2, out['shapes'])
        self.assertNotIn('secret', json.dumps(entry))

    def test_truncation_and_encryption(self):
        self.assertEqual('unreadable', inspect({'Book': workbook()[:-2]})['stats']['status'])
        protected = workbook()[:8] + record(0x2F, bytes(12))
        out = inspect({'Workbook': protected})['stats']
        self.assertEqual(('inventory_only', True), (out['status'], out['encrypted']))
        with patch.object(legacy, 'MAX_STREAM', 2):
            self.assertEqual('stream_limit', inspect({'Book': workbook()})['stats']['reason'])

    def test_embedded_workbook_is_not_a_root(self):
        files = {'WordDocument': struct.pack('<HH6xH', 0xA5EC, 193, 512), '1Table': b'',
                 'ObjectPool/secret/Workbook': workbook()}
        entry = inspect(files)
        out = entry['stats']
        self.assertEqual(('doc', 193, True, True, 'inventory_only'), tuple(
            out[k] for k in ('format', 'fib_version', 'table_stream', 'embedding_hint', 'status')))
        self.assertNotIn('secret', json.dumps(entry))

    def test_no_optional_reader(self):
        profile = Profile(legacy.OLE)
        with patch.dict('sys.modules', olefile=None):
            legacy.inspect_legacy(profile, legacy.OLE)
        self.assertEqual('no_ole_reader', profile.out['reason'])

    def test_opaque_binary_rtf(self):
        data = br'{\rtf1 secret\cell x\cell\row\object\bin5 \cell\\cell\field\par}'
        p = Profile(data)
        legacy.inspect_legacy(p, data)
        self.assertEqual((1, 2, 1, 1, 1), tuple(p.out[k] for k in ('rows', 'cells', 'objects', 'fields', 'paragraphs')))
        self.assertNotIn('secret', json.dumps(p.result()))
        legacy.inspect_legacy(p, br'{\rtf1\bin400 secret}')
        self.assertEqual('unreadable', p.out['status'])


if __name__ == '__main__':
    unittest.main()
