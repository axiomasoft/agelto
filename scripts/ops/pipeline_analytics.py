"""Host measurements and presentation for the read-only Ops snapshot."""

import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

STAGES = ("listing", "detail", "download", "prepare", "screening", "extraction", "publication")
PROJECT = os.environ.get("PIPELINE_PROJECT", "agelto_dev")


def docker(service, *args, top=False):
    return subprocess.check_output(
        ["docker", "top" if top else "exec", f"{PROJECT}-{service}-1", *args],
        text=True, timeout=15,
    ).strip()


def host_metrics(documents, prepare, alarms, unknown):
    total, _, free = shutil.disk_usage(".")
    values = {"disk_used": total - free}
    try:
        values["logs"] = sum(p.stat().st_size for p in Path("storage/logs").iterdir()
                             if ".log" in p.name and not p.is_symlink() and p.is_file())
    except OSError as error:
        unknown.append(f"logs {error}")
    if documents:
        try:
            values["minio"] = int(docker("minio", "du", "-sk", "/data").split()[0]) * 1024
        except (OSError, ValueError, IndexError, subprocess.SubprocessError) as error:
            unknown.append(f"minio {error}")
    pct = 100 * values["disk_used"] / total
    print(f"disk={pct:.1f}% free_bytes={free}")
    if pct >= 85:
        alarms.append("disk_critical_ge_90pct" if pct >= 90 else "disk_warning_ge_85pct")
    # Inspect worker processes themselves. A container can outlive several Horizon restarts.
    changed = max(p.stat().st_mtime for root in ("app", "config") for p in Path(root).rglob("*.php"))
    now = time.time()
    for service in (["horizon", "horizon-prepare"] if prepare else ["horizon"]):
        try:
            processes = docker(service, "-eo", "etimes,args", top=True)
        except (OSError, subprocess.SubprocessError) as error:
            unknown.append(f"{service} {error}")
            continue
        workers = [line.split()[0] for line in processes.splitlines()
                   if "horizon:work" in line or "queue:work" in line]
        if not workers:
            alarms.append(f"{service} no_workers")
        elif any(now - int(age) < changed - 1 for age in workers):
            alarms.append(f"{service} worker_predates_code (check reload/OPcache)")
        print(f"{service} workers={len(workers)}")
    return values, total


def trends(path, timestamp, values, limits, alarms):
    path.parent.mkdir(parents=True, exist_ok=True)
    previous = json.loads(path.read_text()) if path.exists() else {}
    elapsed = timestamp - previous.get("timestamp", timestamp)
    if previous and 0 <= elapsed < 60:
        return
    if 60 <= elapsed <= 3600:
        for key, value in values.items():
            if key not in previous["values"]:
                continue
            rate = (value - previous["values"][key]) * 3600 / elapsed
            print(f"{key} delta_per_hour={rate:+.1f} sample_s={elapsed}")
            limit = limits.get(key)
            if limit and value < limit <= value + rate:
                alarms.append(f"{key} projected_limit_in_1h={limit:.0f}")
    with tempfile.NamedTemporaryFile(mode="w", dir=path.parent, delete=False) as tmp:
        json.dump({"timestamp": timestamp, "values": values}, tmp)
    os.replace(tmp.name, path)


def report(snapshot):
    checks = snapshot["checks"]
    rows = {r["scope"].removeprefix("balance:"): r["metrics"] for r in checks if r["check_id"] == "T14"}
    if not rows:
        return 0
    alarms = [f'{r["scope"]} {r["diagnostic_code"] or r["status"]}' for r in checks if r["status"] != "ok"]
    print("handler_holds=" + str(sum(r["check_id"] == "T05" and r["status"] == "breach" for r in checks)))
    for stage in STAGES:
        if stage not in rows:
            continue
        m = rows[stage]
        print(f"{stage} ok_30m/1h/24h={m['m30']}/{m['h1']}/{m['h24']} "
              f"running={m['leased']}/{m['max_running']} util={m['util_pct']}% "
              f"outstanding={m['leased'] + m['admitted']}/{m['max_outstanding']} "
              f"errors={m['error_pct']}% retries={m['retry_pct']}% waits={m['waits']}/{m['attempts']}")
        print("  depth/oldest_s", *(f"{k}={m[k]}/{m[k + '_s']}" for k in
              ("ready", "admitted", "leased", "blocked", "deferred")), f"due={m['due']}/{m['overdue_s']}")
        details = ("oldest_active_s", "blocked_m30", "blocked_reason", "expired", "profiles",
                   "procurements", "links", "pending_download", "source_limit", "slots_download",
                   "slots_prepare", "slots_screening", "bh_failed", "bh_terminal", "versions", "expected")
        print(" ", *(f"{key}={m[key]}" for key in details if m.get(key) is not None))
        if m["parent_running_limit"]:
            print(f"  parent running={m['parent_running']}/{m['parent_running_limit']} "
                  f"outstanding={m['parent_outstanding']}/{m['parent_outstanding_limit']}")
    if "estimates" in rows:
        print("estimates", *[f"{k}={v}" for k, v in rows["estimates"].items()])
    chain = (*STAGES, "estimates")
    for window in ("m30", "h1", "h24"):
        counts = {k: v[window if k != "estimates" else "estimates_" + window]
                  for k, v in rows.items() if k in chain}
        for left, right in [*zip(chain, chain[1:]), ("extraction", "estimates")]:
            if left in counts and right in counts:
                ratio = f"{counts[right] / counts[left]:.3f}" if counts[left] else "n/a"
                print(f"{window} {right}/{left}={ratio}", end="  ")
        print()
    documents = any(k in rows for k in STAGES[2:])
    unknown = []
    if "buffers" in rows:
        print("buffers/GC", *(f"{k}={v}" for k, v in rows["buffers"].items()))
    try:
        values, total = host_metrics(documents, "prepare" in rows, alarms, unknown)
        print("host_bytes", *(f"{k}={v}" for k, v in values.items()))
        limits = {"disk_used": total * .90}
        if "buffers" in rows:
            b = rows["buffers"]
            values.update({k: b[k] for k in ("downloaded", "prepared", "durable_reserved_bytes", "runs")})
            limits["prepared"] = b["max_prepared"]
            if "download" in rows:
                limits["downloaded"] = b["max_downloaded"]
            caps = [b[key] for stage, key in (("download", "download_bytes"), ("prepare", "prepare_bytes"))
                    if stage in rows and b[key] > values["durable_reserved_bytes"]]
            if caps:
                limits["durable_reserved_bytes"] = min(caps)
        state = Path(os.environ.get("PIPELINE_STATE", Path.home() / ".cache/agelto" / f"{PROJECT}-pipeline.json"))
        trends(state, snapshot["timestamp"], values, limits, alarms)
    except (OSError, ValueError, KeyError, IndexError, subprocess.SubprocessError) as error:
        unknown.append(str(error))
    for failure in unknown:
        print(f"UNKNOWN {failure}", file=sys.stderr)
    for alarm in alarms:
        print("!!! ALARM", alarm)
    return 2 if alarms else int(bool(unknown))


if __name__ == "__main__":
    sys.exit(report(json.load(sys.stdin)))
