"""Offline acceptance using the local application image and fake descriptors."""
import json
import os
from pathlib import Path
import tempfile
import unittest

from preflight import resolve, selected


class PreflightTest(unittest.TestCase):
    def test_selection_bound(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'candidates.csv'
            for bad in ('', '1\n1', '0', '1+1', '9223372036854775808',
                        '\n'.join(map(str, range(1, 202)))):
                path.write_text('id\n' + bad)
                with self.assertRaises(ValueError):
                    selected(path)
            path.write_text('rank,id\n1,3\n2,1')
            self.assertEqual(selected(path), ['3', '1'])

    def test_offline_resolution(self):
        origin = 'https://zakupki.gov.ru:443'
        profile = dict(code='sample', connect_seconds=1, low_speed_seconds=1, total_seconds=5,
                       max_entity_bytes=1024, max_text_bytes=None, redirects=0, attempts=1,
                       distinct_routes=1, delays_ms=[], response_kind='binary', charset_default=None, version=1)
        target = dict(platform_id=1, id='2e965f23-0272-4351-8eb2-927168d1b55f',
                      canonical_origin=origin, endpoint_policy_schema_version=1,
                      endpoint_policy=json.dumps(dict(origin=origin, profiles=[profile])))
        base = dict(title='private.xls', platform_id=1, platform_code='eis', access_schema_version=1,
                    access_descriptor_version=1, head_generation=1, access_hash='a'*64,
                    intent_id='f34a8b04-afd9-4880-ad90-bbb3a9496d49', procurement_detail_url=None,
                    procurement_identity_value=None, procurement_procedure_type=None,
                    procurement_procedure_type_raw=None)
        urls = [origin + '/sample?key=PRIVATE', 'https://int.zakupki.gov.ru/sample',
                'https://unregistered.invalid/path', 'malformed']
        docs = [dict(base, id=i, descriptor=json.dumps(dict(url=url, expires_at=None)))
                for i, url in enumerate(urls, 1)]
        docs.extend([dict(docs[0], id=5, intent_id=None), dict(docs[0], id=6, descriptor=None)])
        snapshot = json.dumps(dict(targets=[target], documents=docs)).encode()
        actual = resolve([str(d['id']) for d in docs],
                         os.getenv('PREFLIGHT_IMAGE', 'agelto/app:local-dba6a3545-p4'), snapshot)
        self.assertEqual(actual, b'id,status,max_bytes\n1,planned_offline,1024\n2,policy_review,\n'
                         b'3,configuration_hold,\n4,invalid_descriptor_or_profile,\n5,no_intent,\n6,no_live_descriptor,\n')


if __name__ == '__main__':
    unittest.main()
