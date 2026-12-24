import unittest

from score_universal import audit_arithmetic, cell_match, facts, region_score, replay_status, structure


class UniversalScoreTest(unittest.TestCase):
    def test_no_credit_for_empty_or_missing_replay(self):
        empty = {'parts': [{'rows': {}}], 'native': []}
        self.assertEqual('empty', replay_status(empty, empty))
        self.assertEqual('no_ir', replay_status({}, {}))
        self.assertEqual('different', replay_status(empty, {}))

    def test_wrong_owner_or_cell_is_not_a_match(self):
        row = {'address': 'sheet:1!A1:C1', 'name': 'item', 'amount': 7}
        region = {'addresses': ['sheet:1!A1:C1'], 'rows': [row]}
        gold = [{'analyzer': 'estimate', 'regions': [region], 'forbid': ['contract_draft']}]
        self.assertEqual(1, facts({'estimates': [region]}, gold)['estimate'])
        self.assertEqual(0, facts({'estimates': [region | {'addresses': ['sheet:2!A1:C1']}]}, gold)['numbers'])
        wrong = region | {'rows': [row | {'address': 'sheet:1!A2:C2'}]}
        self.assertEqual(0, facts({'estimates': [wrong]}, gold)['estimate'])
        actual = [region | {'analyzer': k} for k in ['estimate', 'estimate', 'contract_draft']]
        self.assertEqual(2, region_score(actual, gold)['fp'])
        self.assertEqual(1, region_score(actual, gold)['forbidden'])

    def test_incomplete_source_and_mismatched_cache(self):
        event = ['cell', 'B1', 'n', '0', 'A1', None, None]
        self.assertTrue(cell_match({'formula': 'A1', 'cache': None}, event))
        self.assertFalse(cell_match({'formula': 'A1', 'cache': 0}, event))
        gold = {'parts': [{'address': 'sheet:1', 'name': 'x', 'visibility': 'visible', 'merged': [], 'rows': {'1': [0]}}]}
        missing = structure({}, gold)
        self.assertEqual((0, 1, 1), (missing['parts'], missing['numeric_values_expected'], missing['outside_grid']))

    def test_replay_consumer_preserves_sign_and_rounds_halfway_away_from_zero(self):
        rows = [{'quantity': '-0.25', 'price': '2.50', 'amount': amount} for amount in ['-0.63', '0.63', '-0.62']]
        self.assertEqual({'arithmetic': 1, 'arithmetic_expected': 3},
                         audit_arithmetic({'estimates': [{'rows': rows}]}))

    def test_header_unit_must_retain_its_own_source(self):
        amount = {'term': 'amount', 'address': 'page:1/block:3', 'amount': 50,
                  'unit': 'руб.', 'unit_address': 'page:1/block:2'}
        term = {'category': 'amount', 'address': amount['address'], 'payment_amount': '50.00', 'currency': 'RUB'}
        region = {'addresses': [amount['address']], 'rows': [amount]}
        gold = [{'analyzer': 'contract_draft', 'regions': [region]}]
        self.assertEqual(0, facts({'contracts': [region | {'rows': [term]}]}, gold)['contract_draft'])
        term['unit_address'] = amount['unit_address']
        self.assertEqual(1, facts({'contracts': [region | {'rows': [term]}]}, gold)['contract_draft'])

    def test_zip_replay_requires_matching_hash_address_and_diagnostic(self):
        from score_universal import archive_replay
        parts = [{'address': 'member:1', 'sha256': 'ok'}]
        inventory = {'parts': parts, 'coverage': 'partial', 'gaps': [{'address': 'member:2', 'reason': 'crc_mismatch'}]}
        source = {'detected': 'zip', 'inventory': inventory}
        self.assertEqual(1, archive_replay(source, {'archive': inventory}, inventory, 'zip')['inventory_same'])
        for fault in ({'parts': []}, {'gaps': []}, {'parts': [{'address': 'member:1', 'sha256': 'invalid'}]}):
            self.assertEqual(0, archive_replay(source, {'archive': inventory | fault}, inventory, 'zip')['inventory_same'])

    def test_duplicate_members_need_parent_proof_and_equal_prices_are_not_duplicates(self):
        from score_universal import project_package
        entries = [{'address': 'member:1', 'sha256': 'abc', 'status': 'duplicate'}]
        book = {'source': 'abc', 'ir': {'estimates': [{'rows': [{'amount': '4'}, {'amount': '4'}]}]}}
        bundle = {'source': 'xyz', 'ir': {'estimates': [], 'archive': {'parts': entries}}}
        items = {'book': book, 'zip': bundle}
        package = {'sources': [{'version': 'a', 'code': 'book', 'revision': 1},
                               {'version': 'b', 'code': 'zip', 'revision': 1},
                               {'version': 'c', 'code': 'book', 'revision': 1, 'parent': 'b', 'address': 'member:1'}]}
        self.assertEqual({'active': ['a'], 'total': 8, 'duplicates': 1}, project_package(package, items))
        entries[0]['sha256'] = 'wrong'
        with self.assertRaisesRegex(ValueError, 'attachment'):
            project_package(package, items)

    def test_pdf_numbers_require_original_page_and_block(self):
        from score_universal import flow_replay
        row = {'address': 'page:2/block:1', 'name': 'item', 'unit': 'm', 'quantity': 1, 'price': 2, 'amount': 2}
        gold = [{'analyzer': 'estimate', 'regions': [{'rows': [row]}]}]
        item = {'name': 'item', 'unit': 'm', 'quantity': '1', 'unit_price_curr': '2', 'total_price_curr': '2.00',
                'geometry_spans': {'name': [[1, 0, 0, 4]]}}
        actual = {'flow': {'items': [item]}}
        self.assertEqual(3, flow_replay(actual, gold, 'pdf')['flow_numbers'])
        item['geometry_spans']['name'][0][0] = 0
        self.assertEqual(0, flow_replay(actual, gold, 'pdf')['flow_numbers'])

    def test_shared_index_is_not_resolved_text_and_number_scale_is_significant(self):
        import universal
        gold = universal.load()['RATE-XLSX-001']['structure']
        sheet = {'name': 'Смета', 'state': 'visible', 'observations': [
            ['cell', 'B3', 's', '0', None, '7', None],
            ['cell', 'D3', 'n', '1', None, '2.400', None],
        ]}
        part = {'address': 'sheet:1', 'rows': {'3': {'2': 'Резка профиля'}}}
        source = {'ir': {'sheets': [sheet], 'parts': [part]}}
        score = structure(source, gold)
        self.assertEqual((2, 1, 1), (score['values'], score['resolved_strings'], score['style_refs']))
        part['rows']['3']['2'] = '7'
        sheet['observations'][1][5] = '2.4'
        score = structure(source, gold)
        self.assertEqual((1, 0, 1), (score['values'], score['resolved_strings'], score['style_refs']))
        sheet['observations'][1][3] = '0'
        self.assertEqual(0, structure(source, gold)['style_refs'])

    def test_same_amount_and_wrong_resource_owner(self):
        resource = {'owner': 'sheet:1!A2', 'address': 'sheet:1!A3', 'amount': 8}
        region = {'addresses': ['sheet:1!A1:A3'], 'rows': [{'address': 'sheet:1!A2'}], 'resources': [resource]}
        gold = [{'analyzer': 'estimate', 'regions': [region]}]
        self.assertEqual(1, facts({'estimates': [region]}, gold)['resources'])
        wrong = region | {'resources': [resource | {'owner': 'sheet:1!A1'}]}
        self.assertEqual(0, facts({'estimates': [wrong]}, gold)['resources'])


class ReaderAcceptanceTest(unittest.TestCase):
    def test_expected_refusal_is_never_counted_as_recovery(self):
        from score_universal import acceptance, acceptance_report
        fixture = {'code': 'x', 'split': 'tune', 'source_format': 'bin', 'labels': [],
                   'structure': {'coverage': 'unsupported', 'expected_stop': 'unsupported_format',
                                 'parts': [{'address': 'bytes:0-1', 'hex': 'ffff'}]}}
        row = dict(replay='no_ir', bytes_same=0, inventory_same=0, outside_grid=0,
                   fp=0, fn=0, forbidden=0, links_fp=0, gaps='', estimate=0, estimate_found=0,
                   parts=0, parts_expected=1)
        case = acceptance(fixture, {'stop': 'unsupported_format'}, {}, row)
        self.assertEqual('expected_rejection', case['outcome'])
        report = acceptance_report([case], True)
        self.assertEqual(0, report['readbacks'])
        self.assertFalse(report['strict'])
        self.assertIn('parts_expected', report['strict_losses'])
        self.assertEqual('incorrect_rejection', acceptance(fixture, {'stop': 'conversion_failed'}, {}, row)['outcome'])
        self.assertEqual('incorrect_rejection', acceptance(fixture, {'stop': 'unsupported_format'},
                                                         {'ir': {'native': [1]}}, row)['outcome'])

    def test_partial_is_not_complete_and_gaps_need_address_evidence(self):
        from score_universal import acceptance
        gap = {'address': 'member:1', 'reason': 'crc_mismatch'}
        gold = {'parts': [{'address': 'member:1', 'status': 'crc_mismatch'}], 'coverage': 'partial', 'gaps': [gap]}
        fixture = {'code': 'x', 'split': 'tune', 'source_format': 'zip', 'structure': gold, 'labels': []}
        row = dict(replay='same', bytes_same=0, inventory_same=1, outside_grid=0, fp=0,
                   fn=0, forbidden=0, links_fp=0, gaps='crc_mismatch', estimate=0, estimate_found=0)
        def record(archive):
            return {'ir': {'archive': archive, 'sha': 'a'*64}}

        case = acceptance(fixture, record(gold), record(gold), row)
        self.assertEqual('partial_as_expected', case['outcome'])
        self.assertTrue(case['readback'])
        wrong = gold | {'gaps': [gap | {'address': 'member:2'}]}
        self.assertEqual('missing_gap_evidence', acceptance(fixture, record(wrong), record(wrong), row)['outcome'])

    def test_dimension_bindings_and_unadmitted_rates_are_distinct(self):
        from score_universal import subject_readback
        row = {'name': 'pipe', 'address': 'sheet:1!A3:E3', 'quantity': 2, 'unit': 'm'}
        region = {'addresses': ['sheet:1!A1:E3'], 'rows': [row], 'columns': {'quantity': 'D'}}
        label = {'regions': [region], 'analyzer': 'estimate', 'reader': 'vor_dimensions'}
        refs = ['sheet:2!A3', 'sheet:2!B3']
        fixture = {'labels': [label], 'structure': {'links': [['sheet:1!D3', r] for r in refs]}}
        for dimensions, expected in [(refs, 1), (refs[::-1], 0), (refs[:1], 0)]:
            content = {'quantities': [region | {'rows': [row | {'dimensions': dimensions}]}]}
            self.assertEqual(expected, subject_readback(fixture, content)['vor_dimensions']['matched'])
        label['reader'] = 'rate_review'
        self.assertEqual(0, subject_readback(fixture, {'estimates': [region]})['rate_review']['matched'])
        self.assertEqual(1, subject_readback(fixture, {'preview': [region]})['rate_review']['matched'])

    def test_gge_reads_native_values_only_and_rejects_extra_rows(self):
        from score_universal import subject_readback
        fields = {'Num': '1', 'Name': 'item', 'Code': 'X', 'Unit': 'm', 'Consumption': '-1',
                  'PriceCur': '5', 'PriceTotalCur': '-5', 'IsReturnMat': 'true'}
        label = {'regions': [{'rows': [{}]}], 'analyzer': 'estimate', 'reader': 'native_materials'}
        fixture = {'labels': [label], 'structure': {'parts': [{'fields': fields}]}}
        row = {'num': '1', 'name': 'item', 'code': 'X', 'unit': 'm', 'quantity': '-1', 'price_per_unit_cur': '5',
               'price_cur': '-5', 'is_deductible': True}
        for rows, expected in [([row], 'match'), ([row, row], 'mismatch'),
                               ([row | {'is_deductible': False}], 'mismatch')]:
            self.assertEqual(expected, subject_readback(fixture, {'native': rows})['native_materials']['status'])

    def test_consumer_drift_does_not_erase_verified_storage(self):
        from score_universal import acceptance
        gold = {'parts': [{'address': 'page:1', 'blocks': [[None, None, 'text']]}], 'coverage': 'complete'}
        fixture = {'code': 'x', 'split': 'tune', 'source_format': 'txt', 'structure': gold, 'labels': []}
        row = dict(replay='different', bytes_same=0, inventory_same=0, outside_grid=0, fp=0,
                   fn=0, forbidden=0, links_fp=0, gaps='')
        ir = {'sha': 'a'*64, 'bytes': True, 'parts': [{'address': 'page:1', 'rows': {'1': {'1': 'text'}}}]}
        case = acceptance(fixture, {'ir': ir}, {'ir': ir | {'plan': []}}, row)
        self.assertTrue(case['readback'])
        self.assertIn('replay.different', case['strict_losses'])
        self.assertFalse(acceptance(fixture, {'ir': ir}, {'ir': ir | {'sha': 'b'*64}}, row)['readback'])

    def test_flow_addresses_use_logical_tables_and_delimited_cells(self):
        from score_universal import flow_replay
        gold = [{'analyzer': 'estimate', 'regions': [{'rows': [
            {'address': 'page:2/block:3', 'name': 'item', 'unit': 'm', 'quantity': 1, 'price': 2, 'amount': 2}
        ]}]}]
        row = dict(name='item', unit='m', quantity='1', unit_price_curr='2', total_price_curr='2')
        for fmt, fields in [('docx', {'word_cells': {'name': [[1, 2, 1]]}, 'geometry_spans': {'name': [[1, 3, 1]]}}),
                            ('rtf', {'cells': {'name': [[1, 2, 1]]}})]:
            with self.subTest(fmt=fmt):
                self.assertEqual(1, flow_replay({'flow': {'items': [row | fields]}}, gold, fmt)['flow'])
