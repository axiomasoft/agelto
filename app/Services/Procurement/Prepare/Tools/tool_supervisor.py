#!/usr/bin/env python3
"""Bounded local converter supervisor. Survives worker death; reaps adopted tool descendants."""
import ctypes
import fcntl
import json
import os
import platform
import re
import resource
import signal
import subprocess
import sys
import time


class LandlockRulesetAttr(ctypes.Structure):
    _fields_ = [
        ('handled_access_fs', ctypes.c_uint64),
        ('handled_access_net', ctypes.c_uint64),
    ]


class LandlockPathBeneathAttr(ctypes.Structure):
    _pack_ = 1
    _fields_ = [
        ('allowed_access', ctypes.c_uint64),
        ('parent_fd', ctypes.c_int32),
    ]


class SockFilter(ctypes.Structure):
    _fields_ = [
        ('code', ctypes.c_uint16),
        ('jt', ctypes.c_uint8),
        ('jf', ctypes.c_uint8),
        ('k', ctypes.c_uint32),
    ]


class SockFprog(ctypes.Structure):
    _fields_ = [
        ('len', ctypes.c_ushort),
        ('filter', ctypes.POINTER(SockFilter)),
    ]


def main():
    proof_token = os.environ.pop('_AGELTO_SUPERVISOR_TOKEN', None)
    test_log_file = os.environ.pop('_AGELTO_TEST_LOG_FILE', None)
    max_procs = 64
    max_output_bytes = None
    max_stderr_bytes = None
    active_marker = None
    lock_file = None
    started_file = None
    stop_receipt = None
    doc_kit = False
    input_files = []
    ro_dirs = []
    args = sys.argv[1:]
    idx = 0
    pos = []
    while idx < len(args):
        arg = args[idx]
        if arg == '--doc-kit':
            doc_kit = True
            idx += 1
            continue
        if arg == '--max-procs':
            if idx + 1 >= len(args):
                raise ValueError('--max-procs requires an integer argument')
            max_procs = int(args[idx + 1])
            idx += 2
            continue
        if arg.startswith('--max-procs='):
            max_procs = int(arg.split('=', 1)[1])
            idx += 1
            continue
        if arg.startswith('--max-output-bytes='):
            max_output_bytes = int(arg.split('=', 1)[1])
            idx += 1
            continue
        if arg.startswith('--max-stderr-bytes='):
            max_stderr_bytes = int(arg.split('=', 1)[1])
            idx += 1
            continue
        if arg.startswith('--active-marker='):
            active_marker = arg.split('=', 1)[1]
            idx += 1
            continue
        if arg.startswith('--lock-file='):
            lock_file = arg.split('=', 1)[1]
            idx += 1
            continue
        if arg.startswith('--started-file='):
            started_file = arg.split('=', 1)[1]
            idx += 1
            continue
        if arg.startswith('--stop-receipt='):
            stop_receipt = arg.split('=', 1)[1]
            idx += 1
            continue
        if arg.startswith('--input-file='):
            input_files.append(arg.split('=', 1)[1])
            idx += 1
            continue
        if arg.startswith('--ro-dir='):
            ro_dirs.append(arg.split('=', 1)[1])
            idx += 1
            continue
        if len(pos) < 5:
            pos.append(arg)
            idx += 1
            continue
        break
    receipt, seconds, ceiling, memory, cpu = pos
    command = args[idx:]
    seconds, ceiling, memory, cpu = float(seconds), int(ceiling), int(memory), int(cpu)
    def current_pid_ns():
        try:
            return os.readlink('/proc/self/ns/pid')
        except OSError:
            return None

    def write_atomic_text(path, text):
        tmp_path = path + '.new'
        try:
            os.unlink(tmp_path)
        except FileNotFoundError:
            pass
        with open(tmp_path, 'w') as f:
            f.write(text)
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp_path, path)

    def write_active_metadata(group_id):
        if active_marker is None:
            return
        payload = {
            'state': 'supervised',
            'supervisor_pid': os.getpid(),
            'pgid': group_id,
            'pid_ns': current_pid_ns(),
        }
        write_atomic_text(active_marker, json.dumps(payload))

    lock_fd = None
    if lock_file is not None:
        lock_fd = os.open(lock_file, os.O_CREAT | os.O_RDWR, 0o600)
        fcntl.flock(lock_fd, fcntl.LOCK_EX)
        os.ftruncate(lock_fd, 0)
        os.lseek(lock_fd, 0, os.SEEK_SET)
        os.write(lock_fd, b'supervised')
        os.fsync(lock_fd)

    write_active_metadata(None)

    if started_file is not None:
        write_atomic_text(started_file, 'started')

    def release_supervisor_lock(unlink_lock):
        nonlocal lock_fd
        if lock_fd is not None:
            try:
                fcntl.flock(lock_fd, fcntl.LOCK_UN)
            except OSError:
                pass
            try:
                os.close(lock_fd)
            finally:
                lock_fd = None
        if unlink_lock and lock_file is not None:
            try:
                os.unlink(lock_file)
            except FileNotFoundError:
                pass

    def sync_active_marker(path, stopped_ok):
        if stopped_ok:
            try:
                os.unlink(path)
            except FileNotFoundError:
                pass
        else:
            write_atomic_text(path, 'unconfirmed')

    started = time.monotonic()
    peak_group_rss = 0

    def write_receipt(stopped_ok, exit_code, stop_reason, group_id):
        payload = {
            'stopped': stopped_ok,
            'exit': exit_code,
            'reason': stop_reason,
            'wall_ms': int((time.monotonic() - started) * 1000),
            'peak_group_rss': peak_group_rss,
            'pgid': group_id,
        }
        if proof_token is not None:
            payload['token'] = proof_token
        write_atomic_text(receipt, json.dumps(payload))
        if stopped_ok and stop_receipt is not None:
            stop_payload = {
                'stopped': True,
                'exit': exit_code,
                'reason': stop_reason,
                'pgid': group_id,
                'supervisor_pid': os.getpid(),
            }
            write_atomic_text(stop_receipt, json.dumps(stop_payload))
        sync_active_marker(receipt + '.active', stopped_ok)
        if active_marker is not None:
            sync_active_marker(active_marker, stopped_ok)
        release_supervisor_lock(stopped_ok)
    machine = platform.machine()
    if platform.system() != 'Linux' or machine != 'x86_64' or ctypes.sizeof(ctypes.c_void_p) != 8:
        print(f'Unsupported sandbox platform: {platform.system()} {machine}', file=sys.stderr)
        write_receipt(True, 126, 'unsupported_sandbox_architecture', None)
        return 0
    libc = ctypes.CDLL(None, use_errno=True)
    libc.prctl.argtypes = [ctypes.c_int, ctypes.c_ulong, ctypes.c_ulong, ctypes.c_ulong, ctypes.c_ulong]
    libc.prctl.restype = ctypes.c_int
    # Linux subreaper: grandchildren are ours to reap, including tools whose leader exited.
    if libc.prctl(36, 1, 0, 0, 0) != 0:
        raise RuntimeError("subreaper unavailable")
    stopped = False
    def stop(signum, frame):
        nonlocal stopped
        stopped = True
    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    real_cwd = os.path.realpath(os.getcwd())
    app_root = os.path.realpath(os.path.join(os.path.dirname(__file__), '..', '..', '..', '..', '..'))
    forbidden_prefixes = (
        '/run',
        '/var/run',
        '/tmp',
        '/var/tmp',
        os.path.join(app_root, 'storage'),
        os.path.join(app_root, 'local', 'secrets'),
        '/var/www/html/storage',
        '/var/www/html/local/secrets',
    )
    def is_within(path, prefix):
        return path == prefix or path.startswith(prefix.rstrip('/') + '/')
    ro_input_files = []
    # Explicit inputs come from the caller's local staging area. Grant access to each file
    # itself so the sandbox need not expose the staging directory or copy large archives.
    validated_input_files = []
    for raw_input in input_files:
        real_input = os.path.realpath(raw_input)
        if raw_input not in command[1:] or not os.path.isfile(real_input):
            write_receipt(True, 126, 'invalid_converter_input', None)
            return 0
        if real_input not in validated_input_files:
            validated_input_files.append(real_input)
    allowed_ro_dir_roots = (
        os.path.join(app_root, 'app'),
        os.path.join(app_root, 'vendor'),
    )
    validated_ro_dirs = []
    for raw_ro_dir in ro_dirs:
        real_ro_dir = os.path.realpath(raw_ro_dir)
        if not os.path.isdir(real_ro_dir) or not any(is_within(real_ro_dir, root) for root in allowed_ro_dir_roots):
            write_receipt(True, 126, 'invalid_ro_dir', None)
            return 0
        if real_ro_dir not in validated_ro_dirs:
            validated_ro_dirs.append(real_ro_dir)
    validated_test_log = None
    if test_log_file is not None:
        real_log = os.path.realpath(test_log_file)
        log_name = os.path.basename(real_log)
        if os.path.isfile(real_log) and log_name.startswith('fake_tools_') and log_name.endswith('.jsonl'):
            validated_test_log = real_log
    # The executable path comes from tool configuration, independently of document metadata.
    if os.path.isabs(command[0]) and os.path.isfile(command[0]):
        ro_input_files.append(os.path.realpath(command[0]))
    for arg in command if not input_files else ():
        if not arg or arg.startswith('-'):
            continue
        try:
            real_arg = os.path.realpath(arg)
        except OSError:
            continue
        if not os.path.isfile(real_arg) or is_within(real_arg, real_cwd):
            continue
        base_name = os.path.basename(real_arg)
        if base_name == '.env' or base_name.startswith('.env.'):
            continue
        if any(is_within(real_arg, prefix) for prefix in forbidden_prefixes):
            continue
        if real_arg not in ro_input_files:
            ro_input_files.append(real_arg)
    def limits():
        resource.setrlimit(resource.RLIMIT_AS, (memory, memory))
        resource.setrlimit(resource.RLIMIT_CPU, (cpu, cpu))
        resource.setrlimit(resource.RLIMIT_FSIZE, (ceiling, ceiling))
        resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
        try:
            _, hard_nofile = resource.getrlimit(resource.RLIMIT_NOFILE)
            target_nofile = 1024 if hard_nofile == resource.RLIM_INFINITY else min(1024, hard_nofile)
            if target_nofile > 0:
                resource.setrlimit(resource.RLIMIT_NOFILE, (target_nofile, target_nofile))
        except (OSError, ValueError):
            pass
        if libc.prctl(4, 0, 0, 0, 0) != 0:
            raise OSError('prctl_set_dumpable_unavailable')
        if libc.prctl(38, 1, 0, 0, 0) != 0:
            raise OSError('no_new_privs_unavailable')
        abi = libc.syscall(444, ctypes.c_void_p(None), ctypes.c_size_t(0), ctypes.c_uint32(1))
        if abi < 1:
            raise OSError('landlock_unavailable')
        fs_mask = (
            (1 << 13) - 1
            if abi == 1
            else ((1 << 14) - 1 if abi == 2 else ((1 << 15) - 1 if abi in (3, 4) else (1 << 16) - 1))
        )
        net_mask = 3 if abi >= 4 else 0
        attr = LandlockRulesetAttr(fs_mask, net_mask)
        attr_size = ctypes.sizeof(attr) if abi >= 4 else 8
        ruleset_fd = libc.syscall(444, ctypes.byref(attr), ctypes.c_size_t(attr_size), ctypes.c_uint32(0))
        if ruleset_fd < 0:
            raise OSError('landlock_ruleset_failed')
        o_path = getattr(os, 'O_PATH', 0o10000000)
        file_mask = ((1 << 0) | (1 << 1) | (1 << 2) | (1 << 14)) & fs_mask
        ro_dir_mask = ((1 << 0) | (1 << 2) | (1 << 3)) & fs_mask
        ro_file_mask = ((1 << 0) | (1 << 2)) & fs_mask
        def add_landlock_path(path, access):
            if not os.path.exists(path):
                return
            try:
                fd = os.open(path, o_path | os.O_CLOEXEC)
            except OSError:
                return
            try:
                eff = access if os.path.isdir(path) else (access & file_mask)
                if eff == 0:
                    return
                rule = LandlockPathBeneathAttr(eff, fd)
                if libc.syscall(445, ctypes.c_int(ruleset_fd), ctypes.c_int(1), ctypes.byref(rule), ctypes.c_uint32(0)) != 0:
                    raise OSError('landlock_rule_failed')
            finally:
                os.close(fd)
        try:
            for rw_path in (real_cwd, '/dev/null', '/dev/zero', '/dev/urandom', '/dev/random'):
                add_landlock_path(rw_path, fs_mask)
            if validated_test_log is not None:
                add_landlock_path(validated_test_log, fs_mask)
            for sys_path in ('/usr', '/bin', '/sbin', '/lib', '/lib32', '/lib64', '/etc', '/proc/self', '/sys', '/var/cache', '/var/lib', '/var/spool/libreoffice'):
                add_landlock_path(sys_path, ro_dir_mask)
            for proc_file in ('/proc/cpuinfo', '/proc/meminfo', '/proc/stat', '/proc/version', '/proc/filesystems', '/proc/sys/vm/overcommit_memory'):
                add_landlock_path(proc_file, ro_file_mask)
            for ro_dir in validated_ro_dirs:
                add_landlock_path(ro_dir, ro_dir_mask)
            for ro_file in ro_input_files:
                add_landlock_path(ro_file, ro_file_mask)
            for real_input in validated_input_files:
                add_landlock_path(real_input, 1 << 2)
            if libc.syscall(446, ctypes.c_int(ruleset_fd), ctypes.c_uint32(0)) != 0:
                raise OSError('landlock_restrict_failed')
        finally:
            os.close(ruleset_fd)
        insns = (SockFilter * 28)(
            SockFilter(0x20, 0, 0, 4),
            SockFilter(0x15, 0, 24, 0xc000003e),
            SockFilter(0x20, 0, 0, 0),
            SockFilter(0x35, 22, 0, 0x40000000),
            SockFilter(0x15, 21, 0, 42),
            SockFilter(0x15, 20, 0, 44),
            SockFilter(0x15, 19, 0, 46),
            SockFilter(0x15, 18, 0, 49),
            SockFilter(0x15, 17, 0, 101),
            SockFilter(0x15, 16, 0, 307),
            SockFilter(0x15, 15, 0, 310),
            SockFilter(0x15, 14, 0, 311),
            SockFilter(0x15, 13, 0, 323),
            SockFilter(0x15, 12, 0, 425),
            SockFilter(0x15, 11, 0, 426),
            SockFilter(0x15, 10, 0, 427),
            SockFilter(0x15, 9, 0, 434),
            SockFilter(0x15, 8, 0, 438),
            SockFilter(0x15, 0, 8, 41),
            SockFilter(0x20, 0, 0, 16),
            SockFilter(0x15, 5, 0, 2),
            SockFilter(0x15, 4, 0, 10),
            SockFilter(0x15, 3, 0, 16),
            SockFilter(0x15, 2, 0, 17),
            SockFilter(0x15, 1, 0, 38),
            SockFilter(0x15, 0, 1, 40),
            SockFilter(0x06, 0, 0, 0x0005000d),
            SockFilter(0x06, 0, 0, 0x7fff0000),
        )
        prog = SockFprog(len(insns), insns)
        if libc.prctl(22, 2, ctypes.addressof(prog), 0, 0) != 0:
            raise OSError('seccomp_unavailable')
    active_marker_abs = os.path.abspath(active_marker) if active_marker is not None else None
    def workspace_size():
        total = 0
        for base, dirs, files in os.walk(os.getcwd()):
            for name in files:
                path = os.path.join(base, name)
                if active_marker_abs is not None and os.path.abspath(path) == active_marker_abs:
                    continue
                if not os.path.islink(path):
                    try:
                        total += os.stat(path).st_size
                    except FileNotFoundError:
                        pass
        return total
    allowed_env = (
        'PATH', 'LANG', 'LC_ALL', 'LC_CTYPE', 'LD_LIBRARY_PATH',
        'TESSDATA_PREFIX', 'FONTCONFIG_PATH', 'SOURCE_DATE_EPOCH', 'TZ',
    )
    child_env = {k: os.environ[k] for k in allowed_env if k in os.environ}
    if doc_kit:
        child_env['DOC_KIT_PDF_TIMEOUT_MS'] = str(max(1, int(seconds * 1000)))
    child_env['LANG'] = 'C.UTF-8'
    child_env['LC_ALL'] = 'C.UTF-8'
    raw_trace_id = os.environ.get('AGELTO_TRACE_ID', '')
    if re.fullmatch(r'[0-9a-f]{32}', raw_trace_id):
        child_env['AGELTO_TRACE_ID'] = raw_trace_id
    os.environ.clear()
    child_env['TMPDIR'] = os.getcwd()
    child_env['HOME'] = os.getcwd()
    child_env['XDG_CONFIG_HOME'] = os.path.join(os.getcwd(), '.config')
    child_env['XDG_CACHE_HOME'] = os.path.join(os.getcwd(), '.cache')
    child_env['SAL_USE_VCLPLUGIN'] = 'svp'
    child_env['OMP_THREAD_LIMIT'] = '1'
    child_env['MALLOC_ARENA_MAX'] = '2'
    child_env['PHP_MEMORY_LIMIT'] = '512M'
    child_env['PHP_DATE_TIMEZONE'] = 'UTC'
    child_env['PHP_DISPLAY_ERRORS'] = 'Off'
    child_env['PHP_DISPLAY_STARTUP_ERRORS'] = 'Off'
    child_env['PHP_ERROR_LOG'] = '/dev/stderr'
    child_env['PHP_OPCACHE_ENABLE'] = '0'
    child_env['PHP_OPCACHE_ENABLE_CLI'] = '0'
    child_env['PHP_OPCACHE_JIT'] = 'off'
    child_env['PHP_OPCACHE_JIT_BUFFER_SIZE'] = '0'
    clk_tck = max(1, os.sysconf('SC_CLK_TCK'))
    page_size = max(4096, os.sysconf('SC_PAGE_SIZE'))
    seen_cpu = {}
    output, errors = receipt + '.out', receipt + '.err'
    started = time.monotonic()
    reason = None
    with open(output, 'xb') as out, open(errors, 'xb') as err:
        try:
            child = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=out, stderr=err, close_fds=True, start_new_session=True, preexec_fn=limits, env=child_env)
        except OSError:
            write_receipt(True, 127, 'converter_unavailable', None)
            return 0
        except subprocess.SubprocessError:
            write_receipt(True, 126, 'sandbox_setup_failed', None)
            return 0
        pgid = child.pid
        write_active_metadata(pgid)
        def group_alive():
            try:
                os.killpg(pgid, 0)
                return True
            except ProcessLookupError:
                return False
        def direct_children(pid):
            found = []
            task_dir = f'/proc/{pid}/task'
            try:
                tids = os.listdir(task_dir)
            except OSError:
                return found
            for tid in tids:
                try:
                    with open(f'{task_dir}/{tid}/children') as f:
                        found.extend(int(p) for p in f.read().split())
                except OSError:
                    pass
            return found
        def descendants():
            self_pid = os.getpid()
            queue = direct_children(self_pid)
            visited = set()
            order = []
            while queue:
                pid = queue.pop(0)
                if pid == self_pid or pid in visited:
                    continue
                visited.add(pid)
                order.append(pid)
                queue.extend(direct_children(pid))
            return order
        def proc_usage(pid):
            try:
                with open(f'/proc/{pid}/stat') as f:
                    data = f.read()
                rparen = data.rfind(')')
                if rparen == -1:
                    return 0.0, 0
                fields = data[rparen + 2:].split()
                utime = int(fields[11])
                stime = int(fields[12])
                rss_pages = int(fields[21])
                return (utime + stime) / clk_tck, max(0, rss_pages) * page_size
            except (OSError, ValueError, IndexError):
                return 0.0, 0
        child_exit = None
        def poll_child():
            nonlocal child_exit
            if child_exit is not None:
                return child_exit
            code = child.poll()
            if code is not None:
                child_exit = code
            return child_exit
        def reap_nonblocking():
            nonlocal child_exit
            try:
                while True:
                    pid, status = os.waitpid(-1, os.WNOHANG)
                    if pid <= 0:
                        break
                    if pid == child.pid:
                        child_exit = os.waitstatus_to_exitcode(status)
                        child.returncode = child_exit
            except ChildProcessError:
                pass
        last_workspace_check = 0.0
        try:
            while poll_child() is None:
                reap_nonblocking()
                if child_exit is not None:
                    break
                if stopped:
                    reason = 'cancelled'
                    break
                now = time.monotonic()
                if now - started >= seconds:
                    reason = 'page_timeout'
                    break
                pids = descendants()
                if max_procs > 0 and len(pids) > max_procs:
                    reason = 'nproc_limit'
                    if group_alive():
                        try:
                            os.killpg(pgid, signal.SIGKILL)
                        except ProcessLookupError:
                            pass
                    for pid in pids:
                        try:
                            os.kill(pid, signal.SIGKILL)
                        except ProcessLookupError:
                            pass
                    break
                live_rss = 0
                live_cpu = 0.0
                for pid in pids:
                    p_cpu, p_rss = proc_usage(pid)
                    if p_cpu > seen_cpu.get(pid, 0.0):
                        seen_cpu[pid] = p_cpu
                    live_cpu += p_cpu
                    live_rss += p_rss
                rusage = resource.getrusage(resource.RUSAGE_CHILDREN)
                reaped_cpu = float(rusage.ru_utime + rusage.ru_stime)
                peak_group_rss = max(peak_group_rss, live_rss)
                if live_rss > memory:
                    reason = 'memory_limit'
                    break
                if max(sum(seen_cpu.values()), reaped_cpu + live_cpu) > cpu:
                    reason = 'cpu_limit'
                    break
                if now - last_workspace_check >= 0.25:
                    last_workspace_check = now
                    if workspace_size() > ceiling:
                        reason = 'tmp_limit'
                        break
                if max_output_bytes is not None and os.fstat(out.fileno()).st_size > max_output_bytes:
                    reason = 'tool_output_limit'
                    break
                if max_stderr_bytes is not None and os.fstat(err.fileno()).st_size > max_stderr_bytes:
                    reason = 'tool_stderr_limit'
                    break
                time.sleep(.02)
        finally:
            if reason is None and max_procs > 0 and len(descendants()) > max_procs:
                reason = 'nproc_limit'
            if group_alive():
                try:
                    os.killpg(pgid, signal.SIGTERM)
                except ProcessLookupError:
                    pass
            for pid in descendants():
                try:
                    os.kill(pid, signal.SIGTERM)
                except ProcessLookupError:
                    pass
            end = time.monotonic() + 1
            while (group_alive() or descendants()) and time.monotonic() < end:
                reap_nonblocking()
                poll_child()
                time.sleep(.02)
            end = time.monotonic() + 2
            while time.monotonic() < end:
                if group_alive():
                    try:
                        os.killpg(pgid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                for pid in descendants():
                    try:
                        os.kill(pid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                reap_nonblocking()
                poll_child()
                if not group_alive() and not descendants() and poll_child() is not None:
                    break
                time.sleep(.02)
            if poll_child() is None:
                try:
                    _, status = os.waitpid(child.pid, 0)
                    child_exit = os.waitstatus_to_exitcode(status)
                    child.returncode = child_exit
                except ChildProcessError:
                    poll_child()
            reap_nonblocking()
            if reason is None and workspace_size() > ceiling:
                reason = 'tmp_limit'
            if reason is None and max_output_bytes is not None and os.fstat(out.fileno()).st_size > max_output_bytes:
                reason = 'tool_output_limit'
            if reason is None and max_stderr_bytes is not None and os.fstat(err.fileno()).st_size > max_stderr_bytes:
                reason = 'tool_stderr_limit'
            clean = not group_alive() and not descendants()
            code = child_exit if child_exit is not None else child.returncode
            if doc_kit:
                # A nested supervisor's negative acknowledgement cannot release disk reservations.
                if code == 22:
                    clean = False
                if reason is None:
                    reason = {4: 'tool_output_limit', 20: 'pdf_timeout', 21: 'pdf_cancelled',
                              22: 'pdf_stop_unconfirmed', 127: 'converter_unavailable'}.get(code)
            write_receipt(clean, code, reason, pgid)
    return 0


if __name__ == '__main__':
    sys.exit(main())
