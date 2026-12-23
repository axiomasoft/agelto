#!/usr/bin/env python3
"""Private metadata snapshot from an offline Agelto PostgreSQL copy."""
import argparse
import collections
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

# Only these identifiers can enter SQL. Missing optional fields become typed
# NULLs so that an older copy still yields a useful, explicitly partial scan.
FIELDS = {
    'prc_documents': 'id title extension kind platform_id source_document_key status last_error '
                     'unprocessable_reason parent_document_id archive_depth current_version_id '
                     'procurement_id declared_size_bytes',
    'prc_document_versions': 'id document_id parent_version_id revision_no blob_id filename '
                             'extension content_hash size_bytes',
    'prc_document_blobs': 'id content_hash size_bytes',
    'prc_document_representations': 'document_version_id page_count token_estimate',
    'prc_procurement_documents': 'procurement_id document_id removed_at',
    'prc_procurements': 'id title',
    'prc_lots': 'procurement_id okpd2_code',
    'prc_estimates': 'document_version_id rows_expected rows_extracted validation_status',
    'prc_analysis_runs': 'id document_version_id screening_disposition',
    'prc_process_work': 'id document_id document_version_id analysis_run_id input_payload last_error_code',
    'prc_process_failures': 'work_id error_code',
    'prc_items': 'procurement_id classifier_code',
    'prc_browsehub_task_links': 'task_id document_id task_kind uploaded_blob_id',
    'bh_tasks': 'id operation_kind status artifact_ref artifact_sha256 artifact_size_bytes',
}
NUMBERS = set('platform_id parent_document_id archive_depth current_version_id procurement_id '
              'rows_expected rows_extracted document_id parent_version_id revision_no document_version_id page_count '
              'token_estimate declared_size_bytes size_bytes artifact_size_bytes'.split())


def projection(table, columns):
    fields = []
    for name in FIELDS[table].split():
        numeric = name in NUMBERS or name == 'id' and table in ('prc_documents', 'prc_document_versions', 'prc_procurements')
        value = name if name in columns else 'NULL'
        if name in ('content_hash', 'artifact_sha256') and columns.get(name) == 'bytea':
            value = f"encode({name},'hex')"
        elif name == 'source_document_key':
            value = f"encode(sha256(convert_to({value}::text, 'UTF8')), 'hex')"
        elif name == 'input_payload':
            value = f"({value}::jsonb ->> 'analysis_run_id')"
        elif name == 'last_error':
            # Free text can include access URLs and tokens.
            value = f"CASE WHEN {value} IS NOT NULL THEN 'prior_error' END"
        fields.append(f"{value}::{'bigint' if numeric else 'text'} AS {name}")
    source = f'FROM public.{table}' if columns else 'WHERE false'
    return f"{table} AS (SELECT {', '.join(fields)} {source})"


def query(schema):
    sources = ',\n'.join(projection(t, schema.get(t, {})) for t in FIELDS)
    return f"""
SELECT row_to_json(entry) FROM (
WITH {sources},
classifiers AS (
    SELECT procurement_id, classifier_code FROM prc_items
    UNION ALL
    SELECT procurement_id, okpd2_code FROM prc_lots
),
codes AS (
    SELECT procurement_id, array_agg(DISTINCT classifier_code ORDER BY classifier_code) AS codes
    FROM classifiers WHERE classifier_code IS NOT NULL GROUP BY procurement_id
),
links AS (
    SELECT document_id, procurement_id FROM prc_procurement_documents
    WHERE removed_at IS NULL AND procurement_id IS NOT NULL
    UNION
    SELECT id, procurement_id FROM prc_documents d WHERE procurement_id IS NOT NULL
    AND NOT EXISTS (SELECT FROM prc_procurement_documents pd WHERE pd.document_id = d.id)
),
packs AS (
    SELECT document_id, json_agg(json_build_object('id', l.procurement_id, 'title', p.title,
        'codes', coalesce(c.codes, '{{}}')) ORDER BY l.procurement_id) AS procurements
    FROM links l LEFT JOIN prc_procurements p ON p.id = l.procurement_id
    LEFT JOIN codes c ON c.procurement_id = l.procurement_id GROUP BY document_id
),
reps AS (
    SELECT document_version_id, max(page_count) AS page_count, max(token_estimate) AS token_estimate
    FROM prc_document_representations GROUP BY document_version_id
),
errors AS (
    SELECT coalesce(w.document_id, v.document_id) AS document_id,
        array_agg(DISTINCT e.code ORDER BY e.code) AS work_errors
    FROM prc_process_work w
    LEFT JOIN prc_process_failures f ON f.work_id = w.id
    LEFT JOIN prc_analysis_runs a ON a.id = coalesce(w.analysis_run_id, w.input_payload)
    LEFT JOIN prc_document_versions v ON v.id = coalesce(w.document_version_id, a.document_version_id)
    CROSS JOIN LATERAL (VALUES (w.last_error_code), (f.error_code)) e(code)
    WHERE (w.last_error_code IS NOT NULL OR f.error_code IS NOT NULL)
      AND e.code ~ '^[a-z0-9_]{{1,80}}$'
    GROUP BY 1
),
screening AS (
    SELECT document_version_id,
        array_agg(DISTINCT screening_disposition ORDER BY screening_disposition) AS screening_dispositions
    FROM prc_analysis_runs WHERE screening_disposition IS NOT NULL GROUP BY document_version_id
),
estimates AS (
    SELECT document_version_id, count(*) AS estimate_count,
        array_agg(DISTINCT validation_status ORDER BY validation_status)
            FILTER (WHERE validation_status IS NOT NULL) AS validation_statuses,
        bool_or(rows_expected <> rows_extracted) AS row_mismatch,
        bool_or(rows_extracted = 0) AS empty_estimate
    FROM prc_estimates GROUP BY document_version_id
),
versions AS (
    SELECT v.document_id, json_agg(json_build_object(
        'id', v.id, 'parent_version_id', v.parent_version_id, 'revision_no', v.revision_no,
        'filename', v.filename, 'extension', v.extension, 'sha256', v.content_hash,
        'size_bytes', v.size_bytes, 'blob_sha256', b.content_hash, 'blob_size_bytes', b.size_bytes,
        'page_count', r.page_count, 'token_estimate', r.token_estimate
    ) ORDER BY v.id) AS versions
    FROM prc_document_versions v LEFT JOIN prc_document_blobs b ON b.id = v.blob_id
    LEFT JOIN reps r ON r.document_version_id = v.id GROUP BY v.document_id
),
downloads AS (
    SELECT l.document_id, json_agg(json_build_object(
        'sha256', t.artifact_sha256, 'size_bytes', t.artifact_size_bytes
    ) ORDER BY t.id) AS downloads
    FROM prc_browsehub_task_links l JOIN bh_tasks t ON t.id = l.task_id
    WHERE l.task_kind = 'document' AND t.operation_kind = 'fetch_binary'
      AND t.status IN ('uploaded', 'consumed') AND t.artifact_ref = l.uploaded_blob_id
      AND t.artifact_size_bytes > 0 AND t.artifact_sha256 IS NOT NULL
    GROUP BY l.document_id
)
SELECT d.id, d.title, d.extension, d.kind, d.platform_id, d.source_document_key, d.status,
       coalesce(d.unprocessable_reason, d.last_error) AS error, d.parent_document_id,
       d.archive_depth, d.current_version_id, d.declared_size_bytes, e.estimate_count,
       e.row_mismatch, e.empty_estimate, coalesce(e.validation_statuses, '{{}}') AS validation_statuses,
       coalesce(s.screening_dispositions, '{{}}') AS screening_dispositions,
       coalesce(f.work_errors, '{{}}') AS work_errors,
       coalesce(p.procurements, '[]') AS procurements, coalesce(v.versions, '[]') AS versions,
       coalesce(t.downloads, '[]') AS downloads
FROM prc_documents d LEFT JOIN packs p ON p.document_id = d.id
LEFT JOIN versions v ON v.document_id = d.id LEFT JOIN downloads t ON t.document_id = d.id
LEFT JOIN errors f ON f.document_id = d.id
LEFT JOIN prc_document_versions head ON head.id = d.current_version_id AND head.document_id = d.id
LEFT JOIN estimates e ON e.document_version_id = head.id
LEFT JOIN screening s ON s.document_version_id = head.id
ORDER BY d.id
) entry;
"""


def digest(value):
    if value and re.fullmatch('[0-9a-fA-F]{64}', value):
        return value.lower()


def normalize(row, versions_available, counts):
    versions = row['versions']
    row['version_count'] = len(versions) if versions_available else None
    counts['versions'] += len(versions)
    current = {}
    for version in versions:
        sha, blob = digest(version['sha256']), digest(version.pop('blob_sha256'))
        size, blob_size = version['size_bytes'], version.pop('blob_size_bytes')
        counts['versions_with_blob_hash'] += blob is not None
        counts['versions_with_blob_size'] += blob_size is not None
        if (sha and blob and sha != blob) or (None not in (size, blob_size) and size != blob_size):
            counts['blob_conflicts'] += 1
            version['blob_conflict'] = True
            blob = blob_size = None
        version['sha256'] = sha or blob
        version['size_source'] = 'version' if size is not None else 'blob'
        if size is None:
            size = blob_size
        if size is None or size < 0:
            size, version['size_source'] = None, 'unknown'
        version['size_bytes'] = size
        if version['id'] is not None and version['id'] == row['current_version_id']:
            current = version
    if current:
        counts['with_current_version'] += 1
        if row['parent_document_id'] is None:
            counts['roots_with_current_version'] += 1
            if current['size_source'] == 'version':
                counts['roots_with_version_size'] += 1
                counts['root_logical_bytes'] += current['size_bytes']
    elif row['current_version_id'] is not None:
        counts['unresolved_current_version'] += 1
    downloads = {(digest(d['sha256']), d['size_bytes']) for d in row.pop('downloads') if digest(d['sha256'])}
    counts['documents_with_downloads'] += bool(downloads)
    if len(downloads) == 1 and not versions and row['current_version_id'] is None:
        sha, size = downloads.pop()
        current = {'sha256': sha, 'size_bytes': size, 'size_source': 'browsehub'}
    elif len(downloads) > 1:
        counts['ambiguous_downloads'] += 1
    for key in ('sha256', 'size_bytes', 'page_count', 'token_estimate'):
        row[key] = current.get(key)
    row['size_source'] = current.get('size_source', 'unknown')
    row['size_confidence'] = {'unknown': 'unknown', 'browsehub': 'historical'}.get(row['size_source'], 'high')
    counts['size_' + row['size_source']] += 1
    counts['documents'] += 1
    for field, value in row.items():
        if value is not None and value != []:
            counts['with_' + field] += 1


def records(command, sql):
    # Use a file descriptor for stdin so psql never waits for another command.
    with tempfile.TemporaryFile(mode='w+') as stream:
        stream.write('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY;\n'
                     'SET LOCAL search_path = pg_catalog;\n' + sql + '\nCOMMIT;\n')
        stream.seek(0)
        with subprocess.Popen(command, stdin=stream, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                              encoding='utf-8') as process:
            for line in process.stdout:
                yield json.loads(line)
            if process.wait():
                raise SystemExit('Ошибка psql. Проверьте доступ к копии и совместимость схемы.')


def export(args):
    container = subprocess.check_output([
        'docker', 'inspect', '--type', 'container', '--format',
        '{{.Id}} {{.HostConfig.NetworkMode}}', '--', args.container
    ], text=True).split()
    if len(container) != 2 or container[1] != 'none':
        raise SystemExit('Требуется изолированная копия PostgreSQL с --network none.')
    command = ['docker', 'exec', '-i', '-e', 'PGOPTIONS=-cdefault_transaction_read_only=on',
               '-e', 'PGCLIENTENCODING=UTF8', container[0],
               'psql', '-XqAtw', '-h', '/var/run/postgresql', '-U', args.user, '-d', args.database,
               '-v', 'ON_ERROR_STOP=1', '-v', 'FETCH_COUNT=500']
    tables = ','.join(f"'{table}'" for table in FIELDS)
    schema = collections.defaultdict(dict)
    for table, field, kind in records(command, f"""
        SELECT json_build_array(table_name, column_name, udt_name)
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name IN ({tables});
    """):
        if field in FIELDS[table].split():
            schema[table][field] = kind
    if 'id' not in schema['prc_documents']:
        raise SystemExit('Нет доступа к prc_documents.id.')
    available = 'document_id' in schema['prc_document_versions']
    counts = collections.Counter()
    coverage = Path(str(args.output) + '.coverage.json')
    if coverage.exists() or args.output.exists():
        raise SystemExit('Нужен новый путь для выгрузки.')
    with tempfile.TemporaryDirectory(dir=args.output.parent) as private:
        data = Path(private) / 'rows'
        report = Path(private) / 'coverage'
        previous = None
        with data.open('w', encoding='utf-8') as output:
            for row in records(command, query(schema)):
                if row['id'] is None or previous is not None and previous >= row['id']:
                    raise SystemExit('Нарушен уникальный порядок документов.')
                previous = row['id']
                normalize(row, available, counts)
                output.write(json.dumps(row, ensure_ascii=False, separators=(',', ':')) + '\n')
        report.write_text(json.dumps({'columns': schema, 'counts': counts}, sort_keys=True, indent=2) + '\n')
        os.link(report, coverage)
        os.link(data, args.output)


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--container', required=True)
    parser.add_argument('--user', required=True)
    parser.add_argument('--database', required=True, type=lambda s: s if re.fullmatch(r'[\w-]+', s) else parser.error('database'))
    parser.add_argument('output', type=Path)
    export(parser.parse_args())
