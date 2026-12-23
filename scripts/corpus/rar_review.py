"""Inspect a closed RAR selection. No member names or workbook text leave the sandbox."""
import argparse
from collections import Counter
import fcntl
import hashlib
import io
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import zipfile
import zlib

CAP = 128 * 1024**2
COUNT = 32


def members(raw):
    rows = []
    for block in raw.decode('utf-8', 'strict').strip('\n').split('\n\n'):
        fields = {}
        for line in block.splitlines():
            key, delim, value = line.partition(' = ')
            if not delim or key in fields:
                raise ValueError('ambiguous listing')
            fields[key] = value
        name = fields['Path'].replace('\\', '/')
        if ('..' in name.split('/') or name.startswith('/') or ':' in name
                or any(fields.get(k) != '-' for k in ('Encrypted', 'Split Before', 'Split After', 'Solid'))
                or any(fields.get(k, '') not in ('', '-') for k in ('Symbolic Link', 'Hard Link', 'Copy Link', 'Alternate Stream'))):
            raise ValueError('unsafe member')
        if fields['Folder'] == '+' and fields['Size'] == '0':
            continue
        if (fields['Folder'] != '-' or not name.lower().endswith('.xlsx')
                or not re.fullmatch('[A-Fa-f0-9]{8}', fields['CRC']) or not 0 < int(fields['Size']) <= CAP):
            raise ValueError('unexpected member')
        rows.append((int(fields['Size']), int(fields['CRC'], 16)))
    if not rows or len(rows) > 10000:
        raise ValueError('member count')
    return rows


def bounded(cmd, limit):
    with subprocess.Popen(cmd, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as p:
        b = p.stdout.read(limit + 1)
        if len(b) > limit:
            p.kill()
            raise ValueError('limit')
        if p.wait(timeout=10):
            raise ValueError('archive error')
        return b


def inspect_book(data, persist=False):
    from structure import describe
    from worksheet_proof import worksheet_proof
    stats = describe(data, nested=True)['stats']
    allowed = ('sheets', 'worksheet_parts', 'merges', 'hidden', 'cells', 'rows', 'hidden_rows',
               'formulas', 'uncached', 'external_link_parts', 'embeddings')
    if stats['status'] != 'profiled' or stats['format'] != 'xlsx':
        return {'profiled': 0}
    result = {k: int(stats[k]) for k in allowed}
    result['profiled'] = 1
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        names, expected = worksheet_proof(z, formula_check=persist, resolve=persist)
        if persist:
            from worksheet_proof import xml_proof
            reference = xml_proof(z)
            receipt = dict(sha=hashlib.sha256(data).hexdigest(), cells=expected['frames_digest'],
                           xml=reference.pop('xml_digest'), inspection=expected.pop('inspection') | expected.pop('resolved'))
            result.update(reference)
    path = Path('/tmp/checked.xlsx')
    if path.exists() or path.with_name('cells.bin').exists():
        raise ValueError('unclean sandbox')
    try:
        with path.open('xb') as source:
            source.write(data)
        php = ['php', '-d', 'memory_limit=192M', '-d', 'open_basedir=/tmp:/reader:/check.php', '/check.php']
        write = subprocess.run([*php, 'write'], input=json.dumps(names).encode(),
                               capture_output=True, timeout=18, check=True)
        observed = json.loads(write.stdout)
        if persist:
            subprocess.run(['php', '-d', 'memory_limit=192M', '-d',
                            'disable_functions=exec,proc_open,shell_exec,passthru,system,popen',
                            'scripts/corpus/private_workbooks.php', 'write'],
                           input=json.dumps(receipt).encode(), capture_output=True, timeout=30, check=True)
        path.unlink()
        # Reopen the compressed stream in a fresh process, with only the index, source SHA and sheet count.
        payload = dict(index=observed.pop('index'), sha256=hashlib.sha256(data).hexdigest(), sheets=len(names))
        restore = subprocess.run([*php, 'restore'], input=json.dumps(payload).encode(),
                                 capture_output=True, timeout=18, check=True)
        observed.update(json.loads(restore.stdout))
        for k in ('catalog', 'complete', 'observed', 'observed_formulas',
                  'frames_complete', 'frames_cells', 'frames_formulas', 'frames_bytes', 'packed_bytes'):
            result[k] = int(observed[k])
        result['frames_verified'] = int(
            result['frames_complete'] == 1
            and result['frames_formulas'] == result['formulas']
            and all(observed[k] == v for k, v in expected.items())
        )
    finally:
        path.unlink(missing_ok=True)
        path.with_name('cells.bin').unlink(missing_ok=True)
    return result


def inside():
    sys.path.insert(0, '/')
    inventory = members(bounded(['7z', 'l', '-slt', '-ba', '-p-', '/input'], 1048576))
    size = sum(n for n, crc in inventory)
    if sys.argv[1] == 'list':
        return {'members': len(inventory), 'size': size}
    if [len(inventory), size] != list(map(int, sys.argv[2:])) or size > CAP or len(inventory) > COUNT:
        raise ValueError('inventory drift')
    # No archive-controlled filesystem paths. Require exact lengths and CRC for the entire stream.
    stream = io.BytesIO(bounded(['bsdtar', '-xOf', '/input'], size))
    stats = []
    for n, crc in inventory:
        data = stream.read(n)
        if len(data) != n or zlib.crc32(data) != crc:
            raise ValueError('member integrity')
        stats.append(dict(inspect_book(data, sys.argv[1] == "persist"), bytes=n, sha256=hashlib.sha256(data).hexdigest()))
    return stats


class InspectionError(RuntimeError):
    pass


def sandbox(path, *args, trial=()):
    here = Path(__file__).resolve().parent
    mounts = {path: '/input', here / 'rar_review.py': '/review.py', here / 'structure.py': '/structure.py',
              here / 'check_cells.php': '/check.php', here / 'worksheet_proof.py': '/worksheet_proof.py',
              here.parents[1] / 'app/Services/Procurement/Prepare/Spreadsheet': '/reader'}
    cmd = ['docker', 'run', '--rm', '--pull', 'never', '--network', 'none', '--read-only', '--cap-drop', 'ALL',
           '--user', '65534:65534', '--security-opt', 'no-new-privileges', '--log-driver', 'none', '--cpus', '1',
           '--pids-limit', '24', '--memory', '768m', '--memory-swap', '768m', '--ulimit', 'cpu=90:100',
           '--tmpfs', '/tmp:rw,noexec,nosuid,nodev,size=144m,nr_inodes=64,mode=1777']
    for source, target in mounts.items():
        if source.is_symlink() or ',' in str(source):
            raise ValueError('unsafe mount')
        cmd.extend(['--mount', f'type=bind,src={source.resolve()},dst={target},readonly'])
    cmd.extend(trial)
    cmd.extend(['--entrypoint', 'timeout', 'agelto/worker-prepare:local-dba6a3545-p4',
                '110', 'python3', '-IB', '/review.py', *map(str, args)])
    try:
        return json.loads(subprocess.run(cmd, capture_output=True, check=True, timeout=130).stdout)
    except subprocess.CalledProcessError as error:
        # Never stringify the command, environment, paths, input or subprocess output.
        reason = 'deadline' if error.returncode == 124 or b'TimeoutExpired' in error.stderr else 'failed'
        raise InspectionError(f'{args[0]} {reason} (exit {error.returncode})') from None


def validate_proof(observations, reservation):
    if (not isinstance(observations, list) or len(observations) != reservation['members']
            or any(not isinstance(item, dict) or item.get('profiled') != 1
                   or item.get('frames_verified') != 1 or item.get('frames_complete') != 1
                   or item.get('catalog') != item.get('sheets') or item.get('sheets', 0) < 1
                   or type(item.get('bytes')) is not int or item['bytes'] < 1
                   or not re.fullmatch('[0-9a-f]{64}', item.get('sha256', ''))
                   or any(type(v) is not int or v < 0 for k, v in item.items() if k != 'sha256')
                   for item in observations)
            or sum(item['bytes'] for item in observations) != reservation['size']):
        raise ValueError('incomplete or unverified review')


def verify_saved(folder, plan):
    # Pin the existing allocation before reading any members. Never fill an
    # empty reservation from the network journal in read-only mode.
    saved = {}
    for row in plan:
        if not row['allowed']:
            continue
        target = folder / f"review-{row['id']}.json"
        if target.is_symlink() or not target.is_file() or target.stat().st_size > 1024**2:
            raise ValueError('missing saved review')
        items = json.loads(target.read_text())
        validate_proof(items, row)
        saved[row['id']] = [(item['sha256'], item['bytes']) for item in items]
    if sum(map(len, saved.values())) != COUNT:
        raise ValueError('incomplete reserved set')
    return saved


def run(root, verify_existing=False, trial=()):
    if trial and not verify_existing:
        raise ValueError("closed reservation required")
    import wave_guard
    import time
    folder = root / 'fetched'
    with (folder / 'selection').open('r') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        entries = list(map(json.loads, (folder / 'journal.jsonl').read_text().splitlines()))
        if (lock.read() != wave_guard.DIGEST + ' online' or
                wave_guard.available(entries, time.time(), int((folder / 'wave-start').read_text()))):
            raise ValueError('require a closed wave')
        if verify_existing:
            wave_guard.verify_closed_sources(root, entries)
        plan = []
        count, size = COUNT, CAP
        for r in entries:
            if r['status'] != 'received' or not all(r.get('same_' + k) for k in ('name', 'size', 'sha', 'container')):
                continue
            path = folder / 'objects' / r['sha256']
            if (not re.fullmatch('[a-f0-9]{64}', path.name) or path.is_symlink() or path.stat().st_size != r['bytes']
                    or hashlib.sha256(path.read_bytes()).hexdigest() != path.name):
                raise ValueError('bad receipt')
            inv = sandbox(path, 'list')
            allowed = 0 < inv['members'] <= count and 0 < inv['size'] <= size
            if allowed:
                count -= inv['members']
                size -= inv['size']
            plan.append(dict(id=r['id'], sha=path.name, allowed=allowed, **inv))
        allocation = folder / 'rar-allocation.json'
        if allocation.is_symlink() or (verify_existing and not allocation.is_file()):
            raise ValueError('missing saved allocation')
        if not allocation.exists():
            with allocation.open('x') as f:
                json.dump(plan, f)
        if plan != json.loads(allocation.read_text()):
            raise ValueError('reservation drift')
        saved = verify_saved(folder, plan) if verify_existing else {}
        for r in plan:
            summary = Counter()
            if r['allowed']:
                observations = sandbox(folder / 'objects' / r['sha'], 'persist' if trial else 'read', r['members'], r['size'], trial=trial)
                validate_proof(observations, r)
                if verify_existing:
                    if saved[r['id']] != [(item['sha256'], item['bytes']) for item in observations]:
                        raise ValueError('member version or order changed')
                else:
                    target = folder / f"review-{r['id']}.json"
                    temp = target.with_suffix('.tmp')
                    with temp.open('x') as stream:
                        json.dump(observations, stream)
                    temp.replace(target)
                for item in observations:
                    summary.update({k: v for k, v in item.items() if type(v) is int})
            print(json.dumps(dict(id=r['id'], members=r['members'], checked=r['allowed'], **summary)))


if __name__ == '__main__':
    os.umask(0o077)
    if __file__ == '/review.py' and Path('/.dockerenv').exists():
        print(json.dumps(inside()))
    else:
        parser = argparse.ArgumentParser(description=__doc__)
        parser.add_argument('root', type=Path)
        parser.add_argument('--verify-existing', action='store_true',
                            help='require the closed 32-book sample and never write host files')
        parser.add_argument('--verify-storage', action='store_true', help='also restore an encrypted PostgreSQL copy')
        args = parser.parse_args()
        try:
            if args.verify_storage:
                from private_workbooks import fixture
                with fixture() as options:
                    run(args.root, True, options)
            else:
                run(args.root, args.verify_existing)
        except InspectionError as error:
            sys.exit('Private inspection failed: ' + str(error))
        except (OSError, KeyError, ValueError, TypeError, subprocess.SubprocessError) as error:
            sys.exit('Private inspection failed: ' + type(error).__name__)
