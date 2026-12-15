#!/usr/bin/env python3
"""Poll process:run-status and atomically replace a local checkpoint until the run ends."""

import argparse
import fcntl
import json
import os
import shutil
import signal
import subprocess
import time
from datetime import datetime, timezone
from pathlib import Path
from uuid import UUID
from zoneinfo import ZoneInfo


def _kill_process_group(pid: int) -> None:
    try:
        os.killpg(pid, signal.SIGKILL)
    except ProcessLookupError:
        pass


def read_snapshot(command, run_id):
    process = None
    try:
        process = subprocess.Popen(
            command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            start_new_session=True,
        )
        try:
            stdout, _ = process.communicate(timeout=60)
        except subprocess.TimeoutExpired:
            # The dev entry point starts Compose through make and a shell.
            _kill_process_group(process.pid)
            process.communicate()
            return None, "command_timeout"
        if process.returncode:
            return None, f"command_exit_{process.returncode}"
    except OSError as error:
        return None, f"command_os_error_{error.errno}"
    finally:
        if process is not None:
            if process.poll() is None:
                _kill_process_group(process.pid)
                process.wait()
            if process.stdout is not None:
                process.stdout.close()
    try:
        snapshot = json.loads(stdout)
    except ValueError:
        return None, "invalid_json"
    if (not isinstance(snapshot, dict) or snapshot.get("run_id") != run_id
            or type(snapshot.get("terminal")) is not bool):
        return None, "unexpected_snapshot"
    return snapshot, None


def record_daily(directory, zone, current, previous):
    local = datetime.fromisoformat(current["checked_at"]).astimezone(zone)
    report = directory / f"{local.date()}.md"
    prior = previous.get("checked_at")
    if (prior and report.exists() and datetime.fromisoformat(prior).astimezone(zone).date() == local.date()
            and previous.get("snapshot") == current["snapshot"] and previous.get("read_error") == current["read_error"]):
        return
    snapshot = current["snapshot"] or {}
    free = current["disk_free_bytes"] / (1024 ** 3)
    if current["read_error"]:
        summary = f"Ошибка чтения {current['read_error']}. Последний успешный снимок {current['last_success_at']}."
    else:
        counts = ", ".join(f"{key}={value}" for key, value in (snapshot.get("required") or {}).items())
        summary = f"Состояние {snapshot.get('state')}, выдача {snapshot.get('discovery')}. {counts}."
    with report.open("a", encoding="utf-8") as stream:
        stream.write(f"\n{local:%H:%M:%S} Наблюдатель {current['run_id']}. {summary} Свободно {free:.2f} ГиБ.\n")


def _handle_sigterm(_signum, _frame):
    raise SystemExit(143)


def main():
    signal.signal(signal.SIGTERM, _handle_sigterm)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--interval", type=int, default=300, help="seconds between reads (default 300)")
    parser.add_argument("--max-errors", type=int, default=10,
                        help="maximum consecutive read errors before exiting (default 10)")
    parser.add_argument("--report-timezone", type=ZoneInfo, help="append changed snapshots to daily Markdown reports in this time zone")
    parser.add_argument("run_id", type=UUID)
    parser.add_argument("directory", type=Path, help="local checkpoint directory for this operation")
    parser.add_argument("artisan", nargs=argparse.REMAINDER, help="Artisan prefix (default: dev make agent:artisan)")
    args = parser.parse_args()
    if args.interval < 1:
        parser.error("--interval must be positive")
    if args.max_errors < 1:
        parser.error("--max-errors must be positive")

    run_id = str(args.run_id)
    command = [*args.artisan, "process:run-status", run_id] if args.artisan else [
        "make", "-s", "-f", "docker/Makefile", "agent:artisan", f"ARGS=process:run-status {run_id}",
    ]
    args.directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    path = args.directory / "status.json"
    with (args.directory / "observer.lock").open("a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            parser.exit(1, f"An observer already holds {lock.name}\n")
        try:
            previous = json.loads(path.read_text(encoding="utf-8")) if path.exists() else {}
            if not isinstance(previous, dict):
                previous = {}
        except (OSError, ValueError):
            previous = {}
        if previous and previous.get("run_id") != run_id:
            parser.exit(1, "Checkpoint belongs to another run.\n")
        lock.seek(0)
        lock.truncate()
        lock.write(str(os.getpid()) + "\n")
        lock.flush()
        consecutive_errors = 0
        while True:
            snapshot, error = read_snapshot(command, run_id)
            if error is None:
                consecutive_errors = 0
            else:
                consecutive_errors += 1
            now = datetime.now(timezone.utc).isoformat(timespec="seconds")
            changed = snapshot is not None and snapshot != previous.get("snapshot")
            current = {
                "run_id": run_id, "checked_at": now, "read_error": error,
                "disk_free_bytes": shutil.disk_usage(args.directory).free,
                "last_success_at": now if snapshot is not None else previous.get("last_success_at"),
                "changed_at": now if changed else previous.get("changed_at"),
                "snapshot": snapshot if snapshot is not None else previous.get("snapshot"),
            }
            if args.report_timezone:
                record_daily(args.directory, args.report_timezone, current, previous)
            pending = path.with_suffix(".tmp")
            with pending.open("w", encoding="utf-8") as handle:
                handle.write(json.dumps(current, ensure_ascii=False) + "\n")
                handle.flush()
                os.fsync(handle.fileno())
            pending.replace(path)
            if snapshot is not None and snapshot["terminal"]:
                return
            if consecutive_errors >= args.max_errors:
                parser.exit(1, f"Stopping after {consecutive_errors} consecutive read errors ({error}).\n")
            previous = current
            time.sleep(args.interval)


if __name__ == "__main__":
    main()
