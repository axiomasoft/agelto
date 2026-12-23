"""One-shot bounded corpus fetch, isolated catalog and writable private output."""
import argparse
import base64
from contextlib import contextmanager
import csv
import fcntl
import hashlib
import shutil
import tempfile
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import time

import wave_guard
from preflight import ROOT, selected, resolve, run, read_snapshot, parse_args


@contextmanager
def catalog(image, proxy_path):
    socket = run(['docker', 'volume', 'create']).decode().strip()
    pg = None
    common = ['--pull', 'never', '--log-driver', 'none', '-v', socket + ':/var/run/postgresql']
    try:
        pg = run(['docker', 'run', '-d', '--network', 'none', *common, '--tmpfs',
                  '/var/lib/postgresql:size=2g', '-e', 'POSTGRES_DB=corpus_fetch',
                  '-e', 'POSTGRES_USER=fixture', '-e', 'POSTGRES_PASSWORD=fixture',
                  'agelto_postgres:19-partman']).decode().strip()
        run(['docker', 'exec', pg, 'sh', '-ec',
             'until pg_isready -U fixture -d corpus_fetch -h 127.0.0.1 >/dev/null; do sleep 1; done'])
        env = dict(os.environ, APP_KEY='base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
                   PROXYMA_WIRE_DIGEST_KEY=secrets.token_hex(32))
        php = ['docker', 'run', '--rm', '-i', *common, '--pids-limit', '64', '--memory', '1g',
               '--tmpfs', '/var/www/html/storage/app/private:size=600m,mode=1777',
               '-e', 'APP_KEY', '-e', 'PROXYMA_WIRE_DIGEST_KEY', '-e', 'APP_ENV=local',
               '-e', 'DB_HOST=/var/run/postgresql', '-e', 'DB_USERNAME=fixture', '-e', 'DB_PASSWORD=fixture',
               '-e', 'DB_DATABASE=corpus_fetch', '-e', 'CACHE_STORE=array', '-e', 'LOG_CHANNEL=null',
               '-e', 'SESSION_DRIVER=array', '-e', 'QUEUE_CONNECTION=sync', '--entrypoint', 'php']
        for path in ('app', 'config', 'database', 'scripts/corpus'):
            php.extend(['-v', f'{ROOT}/{path}:/var/www/html/{path}:ro'])
        steps = [
            ['migrate', '--force'],
            ['admin'],
            *[['db:seed', '--force', '--class=Database\\Seeders\\Platforms\\Eis\\' + cls]
              for cls in ['EisPlatformSeeder', 'EisCrawlerProfileSeeder', 'EisCrawlerProxySeeder']],
            ['platform:sync-catalog', '--platform=eis'],
            ['process:sync-documents'],
            ['ops:budget', 'audit'],
        ]
        for step in steps:
            mount = []
            if step[-1].endswith('EisCrawlerProxySeeder'):
                mount = ['-e', 'EIS_PROXY_SEED_OPERATOR=' + operator, '-v',
                         f'{proxy_path}:/var/www/html/resources/proxies/list.json:ro']
            cmd = ['artisan', *step, '-n']
            if step[0] == 'admin':
                cmd = ['-r', r'''require "vendor/autoload.php";
                    (require "bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                    echo app(App\Actions\Admin\CreateInitialAdminAction::class)
                        ->run("offline@example.invalid", bin2hex(random_bytes(24)))->id;''']
            result = subprocess.run([*php, '--network', 'none', *mount, image, *cmd],
                                    input=b'', env=env, capture_output=True, timeout=180)
            if step[0] == 'admin':
                if not result.stdout.isdigit():
                    raise ValueError('offline operator creation failed')
                operator = result.stdout.decode()
            if result.returncode:
                raise ValueError('offline setup failed at ' + ' '.join(step))
        yield php, env
    finally:
        if pg:
            subprocess.run(['docker', 'rm', '-fv', pg], stdout=subprocess.DEVNULL)
        subprocess.run(['docker', 'volume', 'rm', socket], stdout=subprocess.DEVNULL)


@contextmanager
def isolated_network(send):
    if not send:
        yield 'none'
        return
    network = 'agelto-corpus-' + secrets.token_hex(8)
    run(['docker', 'network', 'create', network])
    try:
        yield network
    finally:
        subprocess.run(['docker', 'network', 'rm', network], stdout=subprocess.DEVNULL)


def worker(php, env, image, network, doc, objects):
    with tempfile.TemporaryDirectory(dir=objects) as stage:
        result = subprocess.run([*php, '--network', network, '-v', stage + ':/output', image,
                                 'scripts/corpus/fetch.php'], input=json.dumps(doc).encode(),
                                env=env, capture_output=True, timeout=120)
        if result.returncode:
            raise ValueError('worker failed')
        detail = json.loads(result.stdout)
        if not re.fullmatch('[a-z_]+', detail['status']) or detail['attempts'] not in (0, 1):
            raise ValueError('invalid receipt')
        if detail['status'] == 'received':
            path = Path(stage) / str(doc['id'])
            with path.open('rb') as stream:
                sha = hashlib.file_digest(stream, 'sha256').hexdigest()
            if path.stat().st_size != detail['bytes'] or sha != detail['sha256']:
                raise ValueError('invalid object')
            if not (objects / sha).exists():
                path.rename(objects / sha)
        return detail


def deferred(row):
    return row['status'] == 'rate_limit' and row.get('attempts') == 0 and not row.get('http')


def stopped(rows):
    # A challenge, HTTP refusal or uncertain result stops the whole session.
    failures = 0
    for row in rows:
        if row['status'] == 'received':
            failures = 0
            continue
        if deferred(row):
            continue
        if row['status'] not in ('attempts_exhausted', 'dependency_unavailable') or row.get('http'):
            return True
        failures += 1
        if failures >= 3:
            return True
    return False


def save(output, rows):
    temp = output / 'journal.tmp'
    temp.write_text(''.join(json.dumps(row, sort_keys=True) + '\n' for row in rows))
    temp.replace(output / 'journal.jsonl')


def execute(args):
    ids = selected(args.candidates)
    requested = args.ids.split(',') if args.ids else ids
    if (not 1 <= args.limit <= 200 or not set(requested) <= set(ids)
            or len(set(requested)) != len(requested)):
        raise ValueError('unknown or duplicate selection')
    output = args.output.resolve()
    if output.is_relative_to(ROOT):
        raise ValueError('use an external private directory')
    output.mkdir(mode=0o700, exist_ok=True)
    if output.stat().st_mode & 0o077:
        raise ValueError('directory must be private')
    digest = hashlib.sha256(args.candidates.read_bytes()).hexdigest()
    if (getattr(args, 'version_inventory', None) or args.candidates.name == 'corpus-wave2.csv') and digest != wave_guard.DIGEST:
        raise ValueError('wave digest mismatch')
    with (output / 'selection').open('a+') as lock:
        _execute_locked(args, requested, output, digest, lock)


def _execute_locked(args, requested, output, digest, lock):
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    lock.seek(0)
    marker = digest + (' online' if args.send else ' offline')
    prior = lock.read()
    if not prior:
        lock.write(marker)
        lock.flush()
    elif prior != marker:
        raise ValueError('changed selection or mode')
    journal = output / 'journal.jsonl'
    rows = [json.loads(line) for line in journal.read_text().splitlines()] if journal.exists() else []
    wave = digest == wave_guard.DIGEST and args.send
    if wave:
        if not getattr(args, 'version_inventory', None):
            raise ValueError('historical hashes required')
        started_wave, hashes = wave_guard.guard(output, rows, args.version_inventory, requested)
    done = {str(row['id']) for row in rows if not deferred(row)}
    ids = [key for key in requested if key not in done][:args.limit]
    if not ids or stopped(rows):
        raise ValueError('no pending IDs or journal stopped')
    with args.candidates.open(newline='') as stream:
        historical = {row['id']: row for row in csv.DictReader(stream)}
    if wave and hashlib.sha256(args.candidates.read_bytes()).hexdigest() != wave_guard.DIGEST:
        raise ValueError('changed wave selection')
    snapshot = read_snapshot(args, ids)
    result = resolve(ids, args.image, snapshot)
    if not all(b',planned_offline,' in line for line in result.splitlines()[1:]):
        raise ValueError('selection did not pass the catalog preflight')
    proxy = ROOT / 'resources/proxies' / ('list.json' if args.send else 'list.example.json')
    if not proxy.is_file():
        raise ValueError('missing proxy manifest')
    objects = output / 'objects'
    objects.mkdir(mode=0o700, exist_ok=True)
    with catalog(args.image, proxy) as (php, env), isolated_network(args.send) as network:
        for doc in json.loads(snapshot)['documents']:
            if wave and not wave_guard.available(rows, time.time(), started_wave):
                break
            if stopped(rows) or sum(row.get('bytes', 0) for row in rows) + 268435456 > args.max_bytes:
                break
            if shutil.disk_usage(output).free < 5 * 1024**3:
                break
            previous = historical[str(doc['id'])]
            row = dict(id=doc['id'], family=previous.get('family'), status='unknown', attempts=None, cost=None)
            prior = next((r for r in rows if r['id'] == doc['id']), None)
            if prior:
                row['deferrals'] = prior.get('deferrals', 0) + 1
                rows.remove(prior)
            rows.append(row)
            save(output, rows)
            started = time.monotonic()
            receipt = worker(php, env, args.image, network, doc, objects)
            for delay in (6, 15, 60):
                if not deferred(receipt):
                    break
                if wave and not wave_guard.available(rows[:-1], time.time() + delay, started_wave):
                    break
                row['deferrals'] = row.get('deferrals', 0) + 1
                save(output, rows)
                time.sleep(delay)
                receipt = worker(php, env, args.image, network, doc, objects)
            row.update(receipt)
            row['elapsed_ms'] = round((time.monotonic() - started) * 1000)
            if row['status'] == 'received':
                if wave:
                    row['same_container'] = wave_guard.signature(objects / row['sha256'], previous['fmt'])
                    if str(doc['id']) in hashes:
                        row['same_sha'] = row['sha256'] == hashes[str(doc['id'])]
                if previous.get('sha'):
                    row['same_sha'] = row['sha256'] == previous['sha']
                if previous.get('size'):
                    row['same_size'] = row['bytes'] == int(previous['size'])
            save(output, rows)
            print(row['id'], row['status'], row['attempts'], flush=True)
            if deferred(row):
                break


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ids')
    parser.add_argument('--version-inventory', type=Path)
    parser.add_argument('--limit', type=int, default=1)
    parser.add_argument('--max-bytes', type=int, default=1024**3)
    parser.add_argument('--send', action='store_true')
    options = parse_args(parser, with_output=True)
    try:
        execute(options)
    except (ValueError, OSError, KeyError, subprocess.TimeoutExpired):
        parser.error('check isolated catalog, frozen selection and private journal before proceeding')
