"""Mutation tests for the manually selected landmarks. No legacy bytes are read here."""
import json
import struct
import unittest
from unittest.mock import patch

from build_synthetic import document
from legacy_landmarks import ROOT, mismatch, observe, pdf, rtf, selection, substream, unique
from structure import Unsafe
from universal_inputs import archive, shared_book


class LegacyLandmarkTest(unittest.TestCase):
    def test_exact_complement_no_free_text_or_duplicate_keys(self):
        rows = selection(ROOT)
        self.assertEqual(len(rows), 42)
        self.assertEqual(sum(len(marks) for _, marks in rows), 149)
        allowed = {'numeric', 'labelsst', 'number', 'rk', 'mulrk', 'formula', 'error', 'inline', 'shared',
                   'cached', 'uncached', 'hidden', 'blank', 'no_cells', 'merge', 'progressive'}
        for _, marks in rows:
            for feature in marks.values():
                if isinstance(feature, str):
                    self.assertIn(feature, allowed)
                else:
                    self.assertTrue(set(feature) <= {'children', 'attributes', 'descendants', 'paragraphs',
                                                     'horizontal', 'vertical', 'quantization', 'width', 'height',
                                                     'cells', 'nonempty_lines', 'count'})
                    self.assertTrue(feature and all(type(v) is int and v >= 0 for v in feature.values()))
        with self.assertRaises(Unsafe):
            json.loads('{"row:2":"cached","row:2":"uncached"}', object_pairs_hook=unique)

    def test_shared_numeric_cached_and_hidden_addresses(self):
        expected = {'sheet:1!B3': 'shared', 'sheet:1!D3': 'numeric', 'sheet:1!F3': 'cached',
                    'sheet:2/row:2': 'hidden', 'sheet:1!A1:F1': 'merge'}
        events = list(observe(shared_book(), 'xlsx'))
        self.assertEqual([], mismatch(expected, events))
        for key in expected:
            self.assertEqual([key], mismatch(expected, [(k,v) for k,v in events if k != key]))
            self.assertEqual([key], mismatch(expected, [*events, (key, expected[key])]))
        self.assertEqual(['sheet:1!F3'], mismatch(expected | {'sheet:1!F3': 'uncached'}, events))

    def test_nested_positions_do_not_assign_descendants_to_a_sibling(self):
        sample = archive([('Data.xml', b'<Root><Position><Resources><R/></Resources></Position>'
                                       b'<Position id="3"><Item/></Position></Root>')])
        expected = {'data/position:1': dict(children=1, attributes=0, descendants=2),
                    'data/position:2': dict(children=1, attributes=1, descendants=1)}
        self.assertEqual([], mismatch(expected, observe(sample, 'gsfx')))
        expected['data/position:2']['descendants'] = 2
        self.assertEqual(['data/position:2'], mismatch(expected, observe(sample, 'gsfx')))

    def test_word_table_cell_has_local_paragraph_count(self):
        data = document(('A', [['X', 'Y'], ['A', 'B']], 'End'), ('B', [['Z']], 'End'))
        expected = {'table:1/row:2': {'cells': 2}, 'table:2/row:1/cell:1': {'paragraphs': 1}}
        self.assertEqual([], mismatch(expected, observe(data, 'docx')))
        self.assertEqual(['table:2/row:2'], mismatch({'table:2/row:2': {'cells': 2}}, observe(data, 'docx')))

    def test_biff_encryption_truncation_and_nested_substream(self):
        def rec(kind, payload=b''):
            return struct.pack('<HH', kind, len(payload)) + payload
        start = rec(0x809, struct.pack('<HH', 0x600, 0x10))
        end = rec(10)
        value = rec(0xfd, bytes(10))
        records = list(substream(start + start + value + end + value + end, 0, 0x10))
        self.assertEqual([(0xfd, bytes(10))], records)
        for malformed in (start + value, start + rec(0x2F) + end, value + end):
            with self.assertRaises(Unsafe):
                list(substream(malformed, 0, 0x10))

    @patch('legacy_landmarks.command')
    def test_page_image_ordinal_excludes_masks_and_restarts(self, invoke):
        invoke.side_effect = [b'header\n-----\n1 0 image 20 30\n1 1 mask 40 60\n2 2 image 21 31\n',
                              b'\x0cOne\n\nTwo\n\x0c']
        self.assertEqual([], mismatch({'page:1/rasters': {'count': 1}, 'page:2/image:1': {'width': 21, 'height': 31},
                                       'page:1/layout': {'nonempty_lines': 0},
                                       'page:2/layout': {'nonempty_lines': 2}}, pdf(b'not a PDF')))

    def test_rtf_binary_payload_and_escaped_control_words_are_not_cells(self):
        data = rb'{\rtf1\cell\row\bin5 \cell\\cell\cell\cell\row}'
        self.assertEqual([('row:1', {'cells': 1}), ('row:2', {'cells': 2})], list(rtf(data)))
        with self.assertRaises(Unsafe):
            list(rtf(rb'{\rtf1\bin55 \cell}'))
