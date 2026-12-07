# `agelto-supervisor`

Lightweight Rust PID-1 subreaper, zero-gap Blue-Green process supervisor, and out-of-band watchdog for Agelto.

## Features
- **Zero-Gap Blue-Green Rotation (`1 -> 2 -> 1`)**: Rotates long-running PHP daemons on jittered `max_runtime_secs` or external `/proc/<pid>/status` `VmRSS` ceiling (`max_rss_mb`). Launches `Green`, waits for `ready` datagram (or process uptime), and only then terminates `Blue`. Failed `Green` instances are killed and rolled back with cooldown, keeping `Blue` alive.
- **Process Group Isolation (`setpgid`) + Keepalive Pipe + `PR_SET_CHILD_SUBREAPER`**: Prevents orphan PHP processes if the supervisor or a daemon dies.
- **Out-of-Band Stall Watchdog (`SOCK_DGRAM`)**: Receives non-blocking JSON datagrams (`ready`, `tick_start`, `tick_done`, `stopping`) from `DaemonLoop` (`AGELTO_SUPERVISOR_SOCK`) and kills hung process groups if `stall_timeout_secs` is exceeded.
- **Degraded vs Down Distinction**: `Degraded` daemons (e.g. `outbox_quarantined`) keep `/readyz` returning `200`, while exposing `agelto_supervisor_service_degraded{...} 1` on `/metrics` and `/healthz`.
- **Out-of-Band Watchdog & Alerts**: Runs HTTP, command JSON (`app:readiness`, `process:health-report`, `process:diagnostics`), and `statvfs` disk checks with cooldown-deduplicated webhook / Telegram fault & `[RESOLVED]` alerts.

## Usage
```bash
cargo test --locked
cargo build --release --locked
./target/release/agelto-supervisor validate --config supervisor.example.toml
./target/release/agelto-supervisor run --config supervisor.example.toml
./target/release/agelto-supervisor probe --url http://127.0.0.1:9191 --ready
```
