"""One-off, networkless restore drill for the closed allocation. No host dumps."""
from base64 import b64encode
from contextlib import contextmanager
import json
import os
from pathlib import Path
import subprocess
import time


def docker(*args, **options):
    return subprocess.run(['docker', *args], capture_output=True, check=True, timeout=120, **options).stdout


def sql(db, query, database='books_fixture'):
    return docker('exec', db, 'psql', '-XAtq', '-v', 'ON_ERROR_STOP=1', '-U', 'trial',
                  '-d', database, '-c', query).strip()


def volume(db):
    line = docker('exec', db, 'df', '-B1', '--output=size,avail,itotal,iavail', '/var/lib/postgresql').splitlines()[-1]
    size, available, inodes, free = map(int, line.split())
    return dict(size=size, available=available, inodes=inodes, free_inodes=free)


def write_metrics(db):
    values = json.loads(sql(db, """
        SELECT json_build_object(
            'replays', count(*), 'reused', sum(reused), 'write_wal', sum(write_wal),
            'replay_wal', sum(replay_wal), 'staging_max_before_publish', max(staging),
            'staging_rows', (SELECT count(*) FROM intel_workbook_staging),
            'staging', pg_total_relation_size('intel_workbook_staging'),
            'staging_indexes', pg_indexes_size('intel_workbook_staging'),
            'published', (SELECT count(*) FROM intel_workbook_blocks),
            'blocks', pg_total_relation_size('intel_workbook_blocks'),
            'indexes', pg_indexes_size('intel_workbook_blocks'),
            'envelopes', pg_total_relation_size('intel_document_ir'),
            'database', pg_database_size(current_database()))
        FROM write_metrics
    """))
    if (not all(type(v) is int and v >= 0 for v in values.values()) or values['staging_rows']
            or not values['published'] or values['reused'] != values['published']):
        raise ValueError('inconsistent storage metrics')
    sql(db, 'DROP TABLE write_metrics')
    return values


@contextmanager
def fixture(*, restart_trial=False, legacy=False):
    root = Path(__file__).resolve().parents[2]
    socket = docker('volume', 'create').decode().strip()
    db = None
    try:
        db = docker('run', '--pull', 'never', '-d', '--network', 'none', '--log-driver', 'none',
                    '--tmpfs', '/var/lib/postgresql:size=1g', '-v', socket + ':/var/run/postgresql',
                    '-e', 'POSTGRES_DB=books_fixture', '-e', 'POSTGRES_USER=trial', '-e', 'POSTGRES_PASSWORD=trial',
                    'agelto_postgres:19-partman').decode().strip()
        for _ in range(60):
            try:
                docker('exec', db, 'pg_isready', '-h', '127.0.0.1', '-U', 'trial', '-d', 'books_fixture')
                break
            except subprocess.CalledProcessError:
                time.sleep(1)
        docker('exec', db, 'createdb', '-U', 'trial', 'books_restored')
        args = ['-v', socket + ':/var/run/postgresql:ro', '-w', '/var/www/html',
                '-e', 'APP_ENV=testing', '-e', 'APP_KEY=base64:' + b64encode(os.urandom(32)).decode(),
                '-e', 'INTEL_DB_USERNAME=trial', '-e', 'INTEL_DB_PASSWORD=trial',
                '-e', 'INTEL_DB_HOST=/var/run/postgresql', '-e', 'LOG_CHANNEL=null',
                '-e', 'CACHE_STORE=array', '-e', 'SESSION_DRIVER=array', '-e', 'QUEUE_CONNECTION=sync']
        for name in ('app', 'config', 'database', 'vendor', 'routes', 'scripts/corpus/private_workbooks.php'):
            args.extend(['-v', str(root / name) + ':/var/www/html/' + name + ':ro'])
        cmd = ['run', '--rm', '--pull', 'never', '--network', 'none', '--log-driver', 'none',
               '--cap-drop', 'ALL', '--read-only', '--user', '65534:65534', '--memory', '512m', '--cpus', '1',
               '--pids-limit', '24', '--security-opt', 'no-new-privileges',
               '--tmpfs', '/tmp:rw,noexec,nosuid,nodev,size=16m,nr_inodes=64,mode=1777', *args, '--entrypoint', 'php']
        php = ['agelto/worker-prepare:local-dba6a3545-p4', '-d', 'memory_limit=192M',
               '-d', 'disable_functions=exec,proc_open,shell_exec,passthru,system,popen', 'scripts/corpus/private_workbooks.php']
        source = ['-e', 'INTEL_DB_DATABASE=books_fixture']
        measure = not restart_trial and os.environ.get('WORKBOOK_STORAGE_METRICS') == '1'
        if measure:
            source.extend(['-e', 'WORKBOOK_STORAGE_METRICS=1'])
        docker(*cmd, *source, *php, 'init')
        if restart_trial:
            yield cmd + source + ['-i', '--init'] + php
            return
        if measure:
            baseline = int(sql(db, 'SELECT pg_database_size(current_database())'))
            initial_volume = volume(db)
        yield args + source
        if measure:
            metrics = write_metrics(db)
            metrics.update(initial_database=baseline, volume_start=initial_volume, volume_written=volume(db))
        dump = docker('exec', db, 'pg_dump', '-U', 'trial', '-Fc', 'books_fixture')
        docker('exec', '-i', db, 'pg_restore', '--exit-on-error', '-U', 'trial', '-d', 'books_restored', input=dump)
        if measure:
            metrics.update(dump=len(dump), volume_both=volume(db),
                           restored_database=int(sql(db, 'SELECT pg_database_size(current_database())', 'books_restored')))
        docker('exec', db, 'dropdb', '-U', 'trial', 'books_fixture')
        result = docker(*cmd, '-e', 'INTEL_DB_DATABASE=books_restored', '-e', 'PGOPTIONS=-cdefault_transaction_read_only=on',
                        *php, 'restore-legacy' if legacy else 'restore')
        summary = json.loads(result)
        checks = {'dictionary', 'references', 'cached', 'uncached', 'cached_errors', 'uncached_errors', 'literal_errors'}
        if set(summary) != {'books', 'cells', 'formulas', 'parts', 'bytes', 'blocks', 'storage', 'indexes', 'peak'} | checks or not all(
                type(v) is int and (v >= 0 if k in checks else v > 0) for k, v in summary.items()):
            raise ValueError('unexpected restore result')
        if measure and metrics['replays'] != summary['books']:
            raise ValueError('incomplete replay metrics')
        print(json.dumps(summary))
        if measure:
            print(json.dumps({'workbook_storage': metrics}))
    finally:
        if db:
            docker('rm', '-fv', db)
        docker('volume', 'rm', socket)


def check_restart():
    """Kill the isolated writer after two different commits on a generated two-sheet workbook."""
    import hashlib
    import io
    import zipfile
    from worksheet_proof import worksheet_proof, xml_proof

    data = io.BytesIO()
    with zipfile.ZipFile(data, 'w', compression=zipfile.ZIP_DEFLATED) as book:
        book.writestr('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                      '<sheets><sheet name="One" r:id="r1"/><sheet name="Two" r:id="r2"/></sheets></workbook>')
        book.writestr('xl/_rels/workbook.xml.rels', '<Relationships>'
                      '<Relationship Id="r1" Type="test/worksheet" Target="worksheets/sheet1.xml"/>'
                      '<Relationship Id="r2" Type="test/worksheet" Target="worksheets/sheet2.xml"/></Relationships>')
        for sheet in (1, 2):
            rows = ''.join(f'<row r="{n}"><c r="A{n}"><f>{n}*{sheet}</f><v>{n*sheet}</v></c></row>' for n in range(1, 8001))
            book.writestr(f'xl/worksheets/sheet{sheet}.xml', f'<worksheet><sheetData>{rows}</sheetData></worksheet>')
    raw = data.getvalue()
    with zipfile.ZipFile(data) as book:
        _, cells = worksheet_proof(book)
        expected = {'cells': cells['frames_digest'], 'xml': xml_proof(book)['xml_digest'], 'sha': hashlib.sha256(raw).hexdigest()}
    with fixture(restart_trial=True) as command:
        for mode in ('kill-cells', 'kill-xml', 'resume'):
            try:
                output = docker(*command, mode, input=raw)
            except subprocess.CalledProcessError as failure:
                if mode == 'resume' or failure.returncode != 137 or mode.encode() not in failure.stderr:
                    raise RuntimeError('unexpected writer failure') from None
            else:
                if mode != 'resume' or json.loads(output) != expected:
                    raise RuntimeError('unexpected restart result')
    print(json.dumps(dict(interruptions=2, sheets=2, cells=16000, parts=4, verified=True)))


if __name__ == '__main__':
    import argparse
    parser = argparse.ArgumentParser()
    parser.add_argument('--check-restart', action='store_true', required=True)
    parser.parse_args()
    check_restart()
