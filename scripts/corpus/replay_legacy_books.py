"""Offline cross-check of manual landmarks and the production workbook store."""
import gzip
import hashlib
import io
import json
import re
from pathlib import Path
import subprocess
import sys
import zipfile

INSIDE = __name__ == '__main__' and sys.argv[1:] == ['--inside']
if INSIDE:
    sys.path.insert(0, '/')

from legacy_landmarks import selection, mismatch, observe, require
from worksheet_proof import worksheet_proof, xml_proof
from structure import IMAGE, MIB


def inspect_books():
    for item, marks in selection(Path('/')):
        if item['source_format'] != 'xlsx':
            continue
        code = item['code']
        path = Path('/estimates/sources') / (code + '.xlsx.gz')
        require(not path.is_symlink() and path.stat().st_size <= 49 * MIB)
        with gzip.open(path, 'rb') as f:
            data = f.read(48 * MIB + 1)
        require(len(data) == item['size_bytes'] and hashlib.sha256(data).hexdigest() == item['sha256'])
        require(not mismatch(marks, observe(data, 'xlsx')))
        with zipfile.ZipFile(io.BytesIO(data)) as book:
            _, independent = worksheet_proof(book, formula_check=True, resolve=True)
            receipt = dict(sha=item['sha256'], cells=independent['frames_digest'],
                           xml=xml_proof(book)['xml_digest'],
                           inspection=independent['inspection'] | independent['resolved'])
        target = Path('/tmp/checked.xlsx')
        with target.open('xb') as f:
            f.write(data)
        try:
            status = subprocess.run(['php', '-d', 'memory_limit=192M', '-d',
                                     'disable_functions=exec,proc_open,shell_exec,passthru,system,popen',
                                     'scripts/corpus/private_workbooks.php', 'write'],
                                    input=json.dumps(receipt).encode(), capture_output=True, timeout=30)
            require(status.returncode == 0)
        finally:
            target.unlink()
        print(json.dumps([code, len(marks)]), flush=True)


def run():
    from private_workbooks import fixture
    here = Path(__file__).resolve().parent
    root = here.parents[1] / 'resources/corpus'
    mounts = {here / name: '/' + name for name in ('replay_legacy_books.py', 'legacy_landmarks.py',
                                                   'legacy.py', 'structure.py', 'worksheet_proof.py')}
    for name in ('estimates/manifest.json', 'common/manifest.json', 'common/legacy-landmarks.json', 'estimates/sources'):
        mounts[root / name] = '/' + name
    cmd = ['docker', 'run', '--rm', '--network', 'none', '--pull', 'never', '--read-only', '--user', '65534:65534',
           '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '--log-driver', 'none', '--cpus', '1',
           '--memory', '768m', '--memory-swap', '768m', '--pids-limit', '24', '--ulimit', 'cpu=120:135',
           '--tmpfs', '/tmp:rw,noexec,nosuid,nodev,size=64m,nr_inodes=128,mode=1777']
    for src, dest in mounts.items():
        require(src.exists() and not src.is_symlink() and ',' not in str(src.resolve()))
        cmd.extend(['--mount', f'type=bind,src={src.resolve()},dst={dest},readonly'])
    expected = [[r['code'], len(marks)] for r, marks in selection(root) if r['source_format'] == 'xlsx']
    require(len(expected) == 18)
    with fixture(legacy=True) as trial:
        result = subprocess.run([*cmd, *trial, '--entrypoint', 'timeout', IMAGE, '150', 'python3', '-IB',
                                 '/replay_legacy_books.py', '--inside'], capture_output=True, timeout=170)
        records = list(map(json.loads, result.stdout.splitlines()))
        if result.returncode or expected != records:
            failure = re.search(rb'Legacy verification failed: ([A-Za-z]+:[0-9]+)', result.stderr)
            if failure:
                print(failure[1].decode())
            sys.exit(f'Incomplete legacy write after {len(records)} books, status {result.returncode}')
    print(f'{len(expected)} workbooks, {sum(n for _, n in expected)} source landmarks')


if __name__ == '__main__':
    try:
        inspect_books() if INSIDE else run()
    except Exception as error:
        sys.exit('Legacy verification failed: ' + type(error).__name__ + ':' + str(error.__traceback__.tb_next.tb_lineno if error.__traceback__.tb_next else 0))
