#!/usr/bin/env python3
"""Resolve selected roots offline. Private descriptors travel by pipe only."""
import argparse
import csv
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
QUERY = """
WITH selected AS (SELECT * FROM unnest(ARRAY[{ids}]::bigint[]) WITH ORDINALITY AS s(id, ord)),
docs AS (
    SELECT s.id, d.title, d.platform_id, d.access_descriptor::text AS descriptor,
           d.access_schema_version, d.access_descriptor_version, d.head_generation,
           pl.code AS platform_code, p.detail_url AS procurement_detail_url,
           p.source_identity_value AS procurement_identity_value,
           p.procedure_type AS procurement_procedure_type,
           p.procedure_type_raw AS procurement_procedure_type_raw,
           i.id AS intent_id, encode(i.access_policy_hash,'hex') AS access_hash,
           s.ord
    FROM selected s
    LEFT JOIN public.prc_documents d ON d.id=s.id AND d.parent_document_id IS NULL AND d.removed_at IS NULL
    LEFT JOIN public.prc_platforms pl ON pl.id=d.platform_id AND pl.is_active
    LEFT JOIN public.prc_procurements p ON p.id=d.procurement_id AND p.platform_id=d.platform_id
    LEFT JOIN public.prc_operation_intents i ON i.subject_kind='prc_documents'
         AND i.subject_id=d.id::text AND i.stage='download' AND i.cycle_seq=d.acquisition_cycle_seq
         AND i.expected_head_generation IN (d.head_generation-1, d.head_generation)
),
targets AS (
    SELECT platform_id, id, canonical_origin, endpoint_policy::text AS endpoint_policy,
           endpoint_policy_schema_version
    FROM public.prc_source_targets
    WHERE provider_key IS NULL AND capability='download' AND retired_at IS NULL
          AND platform_id IN (SELECT platform_id FROM docs)
)
SELECT json_build_object('documents',(SELECT json_agg(docs ORDER BY ord) FROM docs),
                         'targets',coalesce((SELECT json_agg(targets) FROM targets),'[]'));
"""


def selected(path):
    ids = []
    with path.open(encoding='utf-8', newline='') as source:
        rows = csv.DictReader(source)
        if not rows.fieldnames or rows.fieldnames.count('id') != 1:
            raise ValueError('missing or ambiguous id column')
        for row in rows:
            value = row.get('id') or ''
            if (not re.fullmatch('[1-9][0-9]{0,18}', value) or int(value) >= 2**63
                    or value in ids or len(ids) >= 200):
                raise ValueError('expected up to 200 distinct positive bigint ids')
            ids.append(value)
    if not ids:
        raise ValueError('empty selection')
    return ids


def run(args, data=None):
    result = subprocess.run(args, input=data, capture_output=True, timeout=90)
    if result.returncode:
        raise ValueError('offline command failed, private diagnostics suppressed')
    return result.stdout


def preflight(args):
    ids = selected(args.candidates)
    return resolve(ids, args.image, read_snapshot(args, ids))


def read_snapshot(args, ids):
    if run(['docker', 'inspect', '-f', '{{.HostConfig.NetworkMode}}', args.container]).strip() != b'none':
        raise ValueError('only an isolated PostgreSQL copy with --network none is allowed')
    return run(['docker', 'exec', '-i', '-e', 'PGOPTIONS=-cdefault_transaction_read_only=on',
                    args.container, 'psql', '-XqAt', '-v', 'ON_ERROR_STOP=1', '-U', args.user, '-d', args.database],
                   QUERY.format(ids=','.join(ids)).encode())


def resolve(ids, image, snapshot):
    out = run(['docker', 'run', '-i', '--rm', '--pull', 'never', '--network', 'none',
               '--memory', '512m', '--pids-limit', '32', '--log-driver', 'none',
               '-e', 'APP_ENV=local', '-e', 'APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
               '-e', 'DB_CONNECTION=pgsql', '-e', 'DB_DATABASE=:memory:', '-e', 'LOG_CHANNEL=null',
               '-e', 'CACHE_STORE=array', '-e', 'SESSION_DRIVER=array', '-e', 'QUEUE_CONNECTION=sync',
               '-e', 'PROXYMA_WIRE_DIGEST_KEY=core-test-only-deterministic-wire-digest-key',
               '-v', f'{ROOT}/app:/var/www/html/app:ro', '-v', f'{ROOT}/config:/var/www/html/config:ro',
               '-v', f'{ROOT}/scripts/corpus/preflight.php:/preflight.php:ro',
               '--entrypoint', 'php', image, '-d', 'memory_limit=256M', '/preflight.php'], snapshot)
    rows = out.splitlines()
    if len(rows) != len(ids) or not all(re.fullmatch(key.encode() + rb',[a-z_]+,[0-9]*', row)
                                         for key, row in zip(ids, rows)):
        raise ValueError('incomplete or ambiguous resolution, private diagnostics suppressed')
    return b'id,status,max_bytes\n' + out


def parse_args(parser, *, with_output=False):
    parser.add_argument('candidates', type=Path)
    if with_output:
        parser.add_argument('output', type=Path)
    parser.add_argument('--container', required=True)
    parser.add_argument('--user', required=True)
    parser.add_argument('--database', required=True)
    parser.add_argument('--image', required=True)
    options = parser.parse_args()
    if not all(re.fullmatch(r'[a-zA-Z0-9_][a-zA-Z0-9_.-]*', name)
               for name in (options.container, options.user, options.database)):
        parser.error('use simple local names')
    if not re.fullmatch(r'agelto/(?:app|worker-prepare):local-[a-zA-Z0-9_.-]+', options.image):
        parser.error('use local Agelto image')
    return options


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    options = parse_args(parser)
    try:
        sys.stdout.buffer.write(preflight(options))
    except (ValueError, csv.Error, OSError, subprocess.TimeoutExpired):
        parser.error('check selection, isolated copy, catalog schema and image')
