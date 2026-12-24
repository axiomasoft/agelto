"""Offline integration tests. The fixture cluster lives in a disposable container."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


class ExportTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = subprocess.check_output([
            'docker', 'run', '--pull', 'never', '--network', 'none', '--rm', '-d',
            '-e', 'POSTGRES_HOST_AUTH_METHOD=trust', '-e', 'POSTGRES_INITDB_ARGS=--encoding=UTF8',
            'postgres:17',
        ], text=True).strip()
        cls.addClassCleanup(subprocess.run, ['docker', 'stop', cls.server], check=True, stdout=subprocess.DEVNULL)
        subprocess.run(['docker', 'exec', cls.server, 'sh', '-c',
                        'until [ "$(cat /proc/1/comm)" = postgres ] && pg_isready -U postgres -q; do sleep 1; done'],
                       timeout=60, check=True)

    def extract(self, sql):
        subprocess.run(['docker', 'exec', '-i', self.server, 'psql', '-U', 'postgres', '-Xq', '-v', 'ON_ERROR_STOP=1'],
                       input=sql, text=True, check=True)
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / 'test.jsonl'
            subprocess.run([sys.executable, '-B', Path(__file__).with_name('export.py'),
                            '--container', self.server, '--user', 'postgres', '--database', 'postgres', path],
                           check=True)
            self.assertEqual(os.stat(path).st_mode & 0o777, 0o600)
            raw = path.read_text()
            self.assertNotIn('SECRET', raw)
            return [json.loads(line) for line in raw.splitlines()], json.loads(Path(str(path) + '.coverage.json').read_text())

    def test_same_hash_different_resource_ownership(self):
        self.extract("""
            DROP SCHEMA public CASCADE;
            CREATE SCHEMA public;
            CREATE TABLE prc_documents AS SELECT id FROM generate_series(1,2) id;
            CREATE TABLE prc_document_versions AS SELECT id, id AS document_id,
                decode(repeat('aa',32),'hex') AS content_hash FROM prc_documents;
            CREATE TABLE prc_estimates AS SELECT id, id AS document_version_id, 1 AS ordinal,
                2 AS rows_expected, 2 AS rows_extracted, 99 AS total_amount FROM prc_documents;
            CREATE TABLE prc_estimate_items AS SELECT * FROM (VALUES
                (1,1,1,'Работа'), (2,1,2,'Итого'), (3,2,1,'Работа'), (4,2,2,'Итого')
            ) t(id, estimate_id, row_index, name);
            CREATE TABLE prc_estimate_resources AS SELECT * FROM (VALUES (1), (4)) t(item_id);
            CREATE TABLE prc_estimate_totals AS SELECT 2 AS estimate_id, 'grand_total' AS kind, 100 AS amount;
        """)
        sql = Path(__file__).with_name('estimate_audit.sql')
        output = subprocess.check_output(['docker', 'exec', '-i', self.server, 'psql', '-U', 'postgres',
                                          '-XqAtw', '-v', 'signals=1'], text=True, input=sql.read_text())
        one, two = map(json.loads, output.splitlines())
        self.assertEqual(one['signals'], ['same_hash_layout_drift'])
        self.assertEqual(two['signals'], ['total_owns_resources', 'total_mismatch', 'same_hash_layout_drift'])

    def test_minimal_schema(self):
        rows, report = self.extract("""
            DROP SCHEMA public CASCADE;
            CREATE SCHEMA public;
            CREATE TABLE prc_documents AS SELECT id, 'ЛСР' AS title, 'SECRET' AS source_url
                FROM generate_series(1201,1,-1) id;
        """)
        self.assertEqual([row['id'] for row in rows], list(range(1, 1202)))
        self.assertIsNone(rows[0]['version_count'])
        self.assertEqual(rows[0]['title'], 'ЛСР')
        self.assertEqual(report['counts']['size_unknown'], 1201)

    def test_linked_documents(self):
        rows, report = self.extract("""
            DROP SCHEMA public CASCADE;
            CREATE SCHEMA public;
            CREATE TABLE prc_documents AS SELECT id, CASE WHEN id <= 4 THEN id END AS current_version_id,
                CASE WHEN id = 2 THEN 1 END AS parent_document_id, 'SECRET' AS last_error,
                'SECRET' AS source_document_key, 77 AS declared_size_bytes, id AS procurement_id
                FROM generate_series(1,10) id;
            CREATE TABLE prc_document_versions (
                id int, document_id int, content_hash bytea, size_bytes bigint, blob_id uuid);
            INSERT INTO prc_document_versions VALUES
                (1, 1, decode(repeat('aa',32),'hex'), 100, NULL),
                (2, 2, NULL, NULL, '00000000-0000-0000-0000-000000000012'),
                (3, 1, NULL, 321, NULL),
                (4, 4, decode(repeat('cc',32),'hex'), NULL, '00000000-0000-0000-0000-000000000012'),
                (12, 5, NULL, 789, NULL);
            CREATE TABLE prc_document_blobs AS SELECT '00000000-0000-0000-0000-000000000012'::uuid AS id,
                decode(repeat('bb',32),'hex') AS content_hash, 234 AS size_bytes;
            CREATE TABLE prc_document_representations AS SELECT 1 AS document_version_id,
                43 AS page_count, 500 AS token_estimate, 909 AS size_bytes;
            CREATE TABLE prc_procurement_documents AS SELECT * FROM (VALUES
                (1, 2, NULL), (1, 3, NULL), (1, 4, 'removed')) t(document_id, procurement_id, removed_at);
            CREATE TABLE prc_procurements AS SELECT 2 AS id, 'Ремонт' AS title;
            CREATE TABLE prc_items AS SELECT 2 AS procurement_id, '41' AS classifier_code;
            CREATE TABLE prc_lots AS SELECT 3 AS procurement_id, '42' AS okpd2_code;
            CREATE TABLE prc_estimates AS SELECT 1 AS document_version_id, 3 AS rows_expected,
                0 AS rows_extracted, 'suspicious' AS validation_status;
            CREATE TABLE prc_analysis_runs AS SELECT 1 AS document_version_id, 'abc' AS id,
                'extract' AS screening_disposition;
            CREATE TABLE prc_process_work AS SELECT 44 AS id, '{"analysis_run_id":"abc"}'::jsonb AS input_payload,
                'extraction_incomplete' AS last_error_code;
            CREATE TABLE prc_process_failures AS SELECT 44 AS work_id, 'document_quality' AS error_code;
            CREATE TABLE prc_browsehub_task_links AS SELECT id AS task_id, id AS document_id,
                CASE id WHEN 7 THEN 'listing_csv' WHEN 8 THEN 'detail_part' ELSE 'document' END AS task_kind,
                'blob' AS uploaded_blob_id FROM generate_series(6,10) id;
            CREATE TABLE bh_tasks AS SELECT id, 'fetch_binary' AS operation_kind, 2000 AS max_bytes,
                CASE id WHEN 9 THEN 'leased' ELSE 'consumed' END AS status,
                CASE id WHEN 10 THEN 'other' ELSE 'blob' END AS artifact_ref,
                1234 AS artifact_size_bytes, decode(repeat('dd',32),'hex') AS artifact_sha256
                FROM generate_series(6,10) id;
        """)
        self.assertEqual([row['size_bytes'] for row in rows], [100, 234, None, None, None, 1234, None, None, None, None])
        self.assertEqual(rows[0]['page_count'], 43)
        self.assertEqual(rows[0]['token_estimate'], 500)
        self.assertEqual(rows[0]['sha256'], 'aa' * 32)
        self.assertEqual(rows[0]['version_count'], 2)
        self.assertEqual([p['id'] for p in rows[0]['procurements']], [2, 3])
        self.assertEqual(rows[0]['procurements'][0]['codes'], ['41'])
        self.assertEqual(rows[0]['procurements'][1]['codes'], ['42'])
        self.assertTrue(rows[0]['row_mismatch'])
        self.assertTrue(rows[0]['empty_estimate'])
        self.assertEqual(rows[0]['validation_statuses'], ['suspicious'])
        self.assertEqual(rows[0]['screening_dispositions'], ['extract'])
        self.assertEqual(rows[0]['work_errors'], ['document_quality', 'extraction_incomplete'])
        self.assertEqual(rows[1]['sha256'], 'bb' * 32)
        self.assertEqual(rows[1]['size_source'], 'blob')
        self.assertEqual(rows[3]['sha256'], 'cc' * 32)
        self.assertEqual(rows[4]['versions'][0]['size_bytes'], 789)
        self.assertEqual(rows[5]['size_source'], 'browsehub')
        self.assertEqual(report['counts']['root_logical_bytes'], 100)
        self.assertEqual(report['counts']['blob_conflicts'], 1)
        self.assertEqual(report['counts']['unresolved_current_version'], 1)


if __name__ == '__main__':
    unittest.main()
