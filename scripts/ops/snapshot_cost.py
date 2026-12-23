"""Measure the disposable corpus databases and sample the preparation tmpfs.

The supplied container is created by the offline runner. Do not query host or
application databases. Child stdin/stdout are reserved for the existing verifier.
"""
import json
from pathlib import Path
import re
import subprocess
import sys
import time


def measure(container, database):
    if not re.fullmatch('[a-f0-9]{64}', container) or not re.fullmatch(
            r'intel_(synthesis|universal)_(source|restored)', database):
        raise ValueError('Expected an isolated corpus fixture')
    sql = """
    SELECT json_build_object(
        'lsn', pg_wal_lsn_diff(pg_current_wal_insert_lsn(), '0/0'),
        'database', pg_database_size(current_database()),
        'tables', json_object_agg(c.relname, json_build_object(
            'table', pg_table_size(c.oid), 'indexes', pg_indexes_size(c.oid),
            'total', pg_total_relation_size(c.oid))))
    FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
    WHERE n.nspname='public' AND c.relkind='r' AND c.relname LIKE 'intel_%'
    """
    args = ['docker', 'exec', container, 'psql', '-XAtq', '-v', 'ON_ERROR_STOP=1', '-U', 'fixture',
            '-d', database, '-c', sql]
    return json.loads(subprocess.run(args, check=True, capture_output=True, timeout=15).stdout)


def sample(container):
    if not re.fullmatch('[a-f0-9]{64}', container):
        return None
    # statfs of the private mount, no directory listings or file names.
    args = ['docker', 'exec', container, 'stat', '-f', '-c', '%S %b %f %c %d',
            '/var/www/html/storage/app/private']
    result = subprocess.run(args, capture_output=True, timeout=10)
    if result.returncode:
        return None  # The worker may have finished between poll and exec.
    size, total, free, nodes, available = map(int, result.stdout.split())
    return size * (total - free), nodes - available


def record(path, data):
    with path.open('x') as out:
        json.dump(data, out, sort_keys=True, indent=2)
        out.write('\n')


def main(pg, database, folder, *args):
    directory = Path(folder)
    if database.endswith('_restored') and not args:
        result = measure(pg, database)
        result.pop('lsn')
        result['dump'] = int((directory / 'dump-size.txt').read_text())
        record(directory / 'storage-restored.json', result)
        return 0
    if not database.endswith('_source') or not args or '--rm' not in args or '--pull' not in args:
        raise ValueError('Expected the disposable preparation command')
    before = measure(pg, database)
    cid = directory / 'worker-id'
    points = []
    with subprocess.Popen(['docker', 'run', '--cidfile', str(cid), *args]) as process:
        while process.poll() is None:
            try:
                worker = cid.read_text().strip()
            except FileNotFoundError:
                worker = ''  # Docker creates and removes this file asynchronously.
            point = sample(worker)
            if point:
                points.append(point)
            time.sleep(.2)
    after = measure(pg, database)
    if not points or process.returncode not in (0, 1):
        raise RuntimeError('No samples or worker failed')
    wal = after.pop('lsn') - before.pop('lsn')
    record(directory / 'storage-source.json', dict(before=before, after=after, wal=wal, samples=len(points),
                                                   tmpfs_bytes=max(x for x, _ in points),
                                                   tmpfs_inodes=max(y for _, y in points)))
    return process.returncode


if __name__ == '__main__':
    try:
        sys.exit(main(*sys.argv[1:]))
    except Exception as error:
        # The runner's exit 1 is reserved for quality mismatches. Never log argv.
        print('Storage measurement failed:', type(error).__name__, file=sys.stderr)
        sys.exit(2)
