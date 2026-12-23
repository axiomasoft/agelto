"""Exercise the bounded worker with --network none and the example proxy only."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import call, patch

import fetch


class FetchTest(unittest.TestCase):
    def setUp(self):
        private = tempfile.TemporaryDirectory()
        self.addCleanup(private.cleanup)
        root = Path(private.name)
        self.args = argparse.Namespace(candidates=root / 'selection.csv', output=root / 'out', send=False,
                                       image=os.getenv('PREFLIGHT_IMAGE', 'agelto/app:local-dba6a3545-p4'),
                                       ids='1', limit=1, max_bytes=268435456)
        self.args.candidates.write_text('id,family\n1,example\n2,another\n')

    def test_stops_on_denial_or_uncertainty_and_bounds_no_response(self):
        success = {'status': 'received'}
        timeout = {'status': 'attempts_exhausted', 'http': None}
        self.assertFalse(fetch.stopped([success, timeout, timeout]))
        self.assertTrue(fetch.stopped([success, timeout, timeout, timeout]))
        self.assertFalse(fetch.stopped([timeout, timeout, success, timeout]))
        self.assertTrue(fetch.stopped([dict(timeout, http=403)]))
        for status in ('unknown', 'unexpected_content', 'response_rejected', 'policy_review', 'paused'):
            self.assertTrue(fetch.stopped([success, {'status': status}]))

    def test_selection_must_be_frozen_and_private(self):
        for bad in ('3', '1,1', '1,2,3', '0', '1;2'):
            self.args.ids = bad
            with self.assertRaises(ValueError):
                fetch.execute(self.args)
        self.args.ids = '1'
        self.args.output.mkdir(mode=0o700)
        self.args.output.chmod(0o755)
        with self.assertRaisesRegex(ValueError, 'private'):
            fetch.execute(self.args)
        self.args.output.chmod(0o700)
        (self.args.output / 'selection').write_text('different')
        with self.assertRaisesRegex(ValueError, 'changed'):
            fetch.execute(self.args)

    @patch('fetch.read_snapshot', return_value=b'{"documents":[{"id":1}]}')
    @patch('fetch.resolve', return_value=b'id,status,max_bytes\n1,planned_offline,268435456\n')
    @patch('fetch.catalog')
    def test_interrupt_does_not_repeat_an_uncertain_send(self, catalog, resolve, read_snapshot):
        catalog.return_value.__enter__.return_value = ([], {})
        with patch('fetch.worker', side_effect=TimeoutError), self.assertRaises(TimeoutError):
            fetch.execute(self.args)
        journal = (self.args.output / 'journal.jsonl').read_text()
        self.assertEqual(json.loads(journal)['status'], 'unknown')
        for self.args.ids in ['1', '2']:
            with self.assertRaisesRegex(ValueError, 'stopped'):
                fetch.execute(self.args)
        self.args.send = True
        with self.assertRaisesRegex(ValueError, 'changed'):
            fetch.execute(self.args)
        read_snapshot.assert_called_once()

    @patch('fetch.read_snapshot', return_value=b'{"documents":[{"id":1}]}')
    @patch('fetch.resolve', return_value=b'id,status,max_bytes\n1,planned_offline,268435456\n')
    @patch('fetch.catalog')
    @patch('fetch.time.sleep')
    @patch('fetch.worker')
    def test_bound_local_rate_limit_without_repeating_a_send(self, worker, sleep, catalog, resolve, snapshot):
        catalog.return_value.__enter__.return_value = ([], {})
        limit = dict(status='rate_limit', attempts=0, http=None)
        worker.return_value = limit
        fetch.execute(self.args)
        self.assertEqual(worker.call_count, 4)
        self.assertEqual(sleep.call_args_list, [call(6), call(15), call(60)])
        catalog.assert_called_once()
        journal = self.args.output / 'journal.jsonl'
        self.assertEqual(json.loads(journal.read_text())['deferrals'], 3)
        worker.return_value = dict(limit, attempts=1, http=429)
        fetch.execute(self.args)
        self.assertEqual(worker.call_count, 5)
        self.assertEqual(sleep.call_count, 3)
        receipt = json.loads(journal.read_text())
        self.assertEqual(receipt['deferrals'], 4)
        self.assertEqual(receipt['http'], 429)
        with self.assertRaisesRegex(ValueError, 'stopped'):
            fetch.execute(self.args)
        for terminal in (dict(limit, attempts=1), dict(limit, http=429), dict(limit, attempts=None)):
            self.assertTrue(fetch.stopped([terminal]))

    def test_one_object_per_hash_and_verify_bytes(self):
        data = b'test'
        sha = hashlib.sha256(data).hexdigest()
        objects = self.args.output
        objects.mkdir()
        def response(command, **kwargs):
            output = Path(command[command.index('-v') + 1].split(':')[0])
            (output / '1').write_bytes(data)
            receipt = dict(status='received', attempts=1, bytes=len(data), sha256=sha)
            return fetch.subprocess.CompletedProcess(command, 0, json.dumps(receipt).encode())

        with patch('fetch.subprocess.run', side_effect=response):
            for _ in range(2):
                fetch.worker([], {}, 'local', 'none', {'id': 1}, objects)
            self.assertEqual([p.name for p in objects.iterdir()], [sha])
            sha = '0' * 64
            with self.assertRaisesRegex(ValueError, 'invalid object'):
                fetch.worker([], {}, 'local', 'none', {'id': 1}, objects)

    def test_offline_proxyma_catalog_and_boundaries(self):
        # No database, proxy secret, document or network connection from the owner.
        doc = dict(id=1, title='synthetic.xls', platform_code='eis', access_schema_version=1,
                   access_descriptor_version=1, head_generation=1, access_hash='a'*64,
                   intent_id='f34a8b04-afd9-4880-ad90-bbb3a9496d49', procurement_detail_url=None,
                   procurement_identity_value=None, procurement_procedure_type=None,
                   procurement_procedure_type_raw=None,
                   descriptor=json.dumps(dict(url='https://zakupki.gov.ru/example', expires_at=None)))
        self.args.output.mkdir()
        image = self.args.image
        with fetch.catalog(image, fetch.ROOT / 'resources/proxies/list.example.json') as (php, env):
            info = fetch.worker(php, env, image, 'none', doc, self.args.output)
            self.assertEqual(info, {'attempts': 0, 'http': None, 'status': 'dependency_unavailable'})
            doc['descriptor'] = json.dumps(dict(url='https://foreign.invalid/example', expires_at=None))
            with self.assertRaises(ValueError):
                fetch.worker(php, env, image, 'none', doc, self.args.output)
            self.assertFalse(list(self.args.output.iterdir()))


if __name__ == '__main__':
    unittest.main()
