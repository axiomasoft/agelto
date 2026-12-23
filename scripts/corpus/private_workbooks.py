"""One-off, networkless restore drill for the closed allocation. No host dumps."""
from base64 import b64encode
from contextlib import contextmanager
import os
from pathlib import Path
import subprocess
import time


def docker(*args, **options):
    return subprocess.run(['docker', *args], capture_output=True, check=True, timeout=120, **options).stdout


@contextmanager
def fixture():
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
        docker(*cmd, *source, *php, 'init')
        yield args + source
        dump = docker('exec', db, 'pg_dump', '-U', 'trial', '-Fc', 'books_fixture')
        docker('exec', '-i', db, 'pg_restore', '--exit-on-error', '-U', 'trial', '-d', 'books_restored', input=dump)
        docker('exec', db, 'dropdb', '-U', 'trial', 'books_fixture')
        result = docker(*cmd, '-e', 'INTEL_DB_DATABASE=books_restored', '-e', 'PGOPTIONS=-cdefault_transaction_read_only=on',
                        *php, 'restore')
        import json
        summary = json.loads(result)
        if set(summary) != {'books', 'cells', 'formulas', 'parts', 'bytes', 'blocks', 'storage', 'indexes', 'peak'} or not all(
                type(v) is int and v > 0 for v in summary.values()):
            raise ValueError('unexpected restore result')
        print(json.dumps(summary))
    finally:
        if db:
            docker('rm', '-fv', db)
        docker('volume', 'rm', socket)
