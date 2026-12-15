use std::collections::VecDeque;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};

use tokio::sync::{Semaphore, mpsc, watch};
use tokio::task::JoinHandle;
use tracing::{debug, error, info, warn};

use crate::alerts::AlertManager;
use crate::config::{HeartbeatConfig, ReadyMode, ServiceConfig};
use crate::dgram::DaemonEvent;
use crate::process::{
    ManagedChild, kill_process_group_now, read_proc_rss_bytes_async, reap_orphan_zombies_async,
    spawn_isolated, terminate_process_group,
};
use crate::state::{ServiceHealth, SharedState, now_epoch_ms};

static JITTER_SEED: AtomicU64 = AtomicU64::new(0);

fn next_rand_u64() -> u64 {
    let prev = JITTER_SEED.load(Ordering::Relaxed);
    let base = if prev == 0 {
        let nanos = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_nanos() as u64)
            .unwrap_or(0x9e37_79b9_7f4a_7c15);
        nanos ^ (std::process::id() as u64).wrapping_mul(0xbf58_476d_1ce4_e5b9)
    } else {
        prev
    };
    let mut x = base.wrapping_add(0x9e37_79b9_7f4a_7c15);
    x = (x ^ (x >> 30)).wrapping_mul(0xbf58_476d_1ce4_e5b9);
    x = (x ^ (x >> 27)).wrapping_mul(0x94d0_49bb_1331_11eb);
    x ^= x >> 31;
    JITTER_SEED.store(x, Ordering::Relaxed);
    x
}

fn rand_range_u64(min: u64, max: u64) -> u64 {
    if max <= min {
        return min;
    }
    let span = max - min + 1;
    min + (next_rand_u64() % span)
}

fn equal_jitter_backoff(cfg: &ServiceConfig, failures: u32) -> Duration {
    let shift = failures.saturating_sub(1).min(16);
    let cap = cfg
        .backoff_min_ms
        .saturating_mul(1u64 << shift)
        .min(cfg.backoff_max_ms);
    let half = (cap / 2).max(1);
    Duration::from_millis(rand_range_u64(half, cap))
}

fn jittered_max_runtime(cfg: &ServiceConfig) -> Option<Duration> {
    let base = cfg.max_runtime_secs?;
    let pct = u64::from(cfg.runtime_jitter_pct);
    let spread = (base.saturating_mul(pct)) / 100;
    let min = base.saturating_sub(spread).max(1);
    let max = base.saturating_add(spread).max(min);
    Some(Duration::from_secs(rand_range_u64(min, max)))
}

struct ActiveInstance {
    managed: ManagedChild,
    last_progress: Instant,
    tick_started_at: Option<Instant>,
    next_rotation_at: Option<Instant>,
}

enum ReadyOutcome {
    Ready(Box<ManagedChild>, ServiceHealth, Option<String>),
    Failed(String),
    Shutdown,
}

enum RotationResult {
    Promoted {
        green: ActiveInstance,
        blue: ManagedChild,
        health: ServiceHealth,
        error_code: Option<String>,
    },
    GreenFailed {
        blue: ActiveInstance,
        reason: String,
    },
    BlueDiedWhileGreenBooting {
        green: Option<ManagedChild>,
        reason: String,
    },
    Shutdown {
        blue: ManagedChild,
        green: Option<ManagedChild>,
    },
}

pub struct SupervisorContext {
    pub socket_path: PathBuf,
    pub rss_poll_ms: u64,
    pub rotation_semaphore: Arc<Semaphore>,
    pub state: SharedState,
    pub alerts: AlertManager,
    pub shutdown: watch::Receiver<bool>,
}

pub fn spawn_service_supervisors(
    services: Vec<ServiceConfig>,
    ctx: SupervisorContext,
    mut rxs: std::collections::HashMap<String, mpsc::Receiver<DaemonEvent>>,
) -> Vec<JoinHandle<()>> {
    services
        .into_iter()
        .map(|svc| {
            let rx = rxs
                .remove(&svc.name)
                .expect("service event receiver must exist");
            let sock = ctx.socket_path.clone();
            let rss_poll_ms = ctx.rss_poll_ms;
            let sem = ctx.rotation_semaphore.clone();
            let state = ctx.state.clone();
            let alerts = ctx.alerts.clone();
            let shutdown = ctx.shutdown.clone();
            tokio::spawn(async move {
                run_service_loop(svc, sock, rss_poll_ms, sem, state, alerts, rx, shutdown).await;
            })
        })
        .collect()
}

fn spawn_service_process(svc: &ServiceConfig, socket_path: &Path) -> anyhow::Result<ManagedChild> {
    let mut env = svc.env.clone();
    env.insert(
        "AGELTO_SUPERVISOR_SOCK".to_string(),
        socket_path.to_string_lossy().to_string(),
    );
    env.insert("AGELTO_SUPERVISOR_ROLE".to_string(), svc.name.clone());
    spawn_isolated(&svc.command, svc.working_dir.as_deref(), &env, false)
}

fn health_from_event(evt: &DaemonEvent) -> (ServiceHealth, Option<String>) {
    let health = if evt.error_code.is_some() {
        ServiceHealth::Degraded
    } else {
        ServiceHealth::Healthy
    };
    (health, evt.error_code.clone())
}

async fn apply_event_for_pid(
    svc_name: &str,
    inst: &mut ActiveInstance,
    evt: &DaemonEvent,
    state: &SharedState,
) {
    if evt.pid != inst.managed.pid {
        return;
    }
    let now = Instant::now();
    inst.last_progress = now;
    let epoch_ms = now_epoch_ms();

    let mut new_health = None;
    let mut new_err: Option<Option<String>> = None;

    match evt.event.as_str() {
        "ready" | "tick_done" => {
            inst.tick_started_at = None;
            let (health, err) = health_from_event(evt);
            new_health = Some(health);
            new_err = Some(err);
        }
        "tick_start" => {
            inst.tick_started_at = Some(now);
        }
        "heartbeat" => {
            // Update liveness (last_progress / last_progress_epoch_ms) without clearing
            // tick_started_at so an in-flight stalled tick still hits stall_timeout_secs.
            let (health, err) = health_from_event(evt);
            new_health = Some(health);
            new_err = Some(err);
        }
        "stopping" => {}
        _ => {}
    }

    let mut guard = state.write().await;
    if let Some(entry) = guard.services.get_mut(svc_name) {
        entry.last_event = Some(evt.event.clone());
        entry.last_progress_epoch_ms = Some(epoch_ms);
        if let Some(h) = new_health {
            entry.health = h;
        }
        if let Some(err) = new_err {
            entry.last_error_code = err;
        }
    }
}

async fn wait_initial_ready(
    svc: &ServiceConfig,
    mut managed: ManagedChild,
    rx: &mut mpsc::Receiver<DaemonEvent>,
    shutdown: &mut watch::Receiver<bool>,
) -> ReadyOutcome {
    let target_pid = managed.pid;
    let ready_timeout = Duration::from_millis(svc.ready_timeout_ms);

    match svc.ready_mode {
        ReadyMode::Process => {
            let min_up = Duration::from_millis(svc.ready_min_uptime_ms);
            tokio::select! {
                biased;
                _ = crate::wait_shutdown(shutdown) => {
                    terminate_process_group(&mut managed, Duration::from_millis(svc.stop_grace_ms)).await;
                    ReadyOutcome::Shutdown
                }
                status = managed.child.wait() => {
                    kill_process_group_now(target_pid);
                    reap_orphan_zombies_async().await;
                    if *shutdown.borrow() {
                        ReadyOutcome::Shutdown
                    } else {
                        ReadyOutcome::Failed(format!("exited before min uptime: {status:?}"))
                    }
                }
                _ = tokio::time::sleep(min_up) => {
                    ReadyOutcome::Ready(Box::new(managed), ServiceHealth::Healthy, None)
                }
            }
        }
        ReadyMode::Datagram => {
            let deadline = tokio::time::sleep(ready_timeout);
            tokio::pin!(deadline);

            loop {
                tokio::select! {
                    biased;
                    _ = crate::wait_shutdown(shutdown) => {
                        terminate_process_group(&mut managed, Duration::from_millis(svc.stop_grace_ms)).await;
                        return ReadyOutcome::Shutdown;
                    }
                    _ = &mut deadline => {
                        terminate_process_group(&mut managed, Duration::from_secs(2)).await;
                        return ReadyOutcome::Failed(format!("ready timeout after {}ms", svc.ready_timeout_ms));
                    }
                    status = managed.child.wait() => {
                        kill_process_group_now(target_pid);
                        reap_orphan_zombies_async().await;
                        if *shutdown.borrow() {
                            return ReadyOutcome::Shutdown;
                        }
                        return ReadyOutcome::Failed(format!("exited during boot: {status:?}"));
                    }
                    maybe_evt = rx.recv() => {
                        let Some(evt) = maybe_evt else {
                            if *shutdown.borrow() {
                                terminate_process_group(&mut managed, Duration::from_millis(svc.stop_grace_ms)).await;
                                return ReadyOutcome::Shutdown;
                            }
                            terminate_process_group(&mut managed, Duration::from_secs(2)).await;
                            return ReadyOutcome::Failed("datagram channel closed".to_string());
                        };
                        if evt.pid == target_pid && (evt.event == "ready" || evt.event == "tick_done") {
                            let health = if evt.error_code.is_some() {
                                ServiceHealth::Degraded
                            } else {
                                ServiceHealth::Healthy
                            };
                            return ReadyOutcome::Ready(Box::new(managed), health, evt.error_code);
                        }
                    }
                }
            }
        }
    }
}

async fn rotate_blue_green(
    svc: &ServiceConfig,
    socket_path: &Path,
    mut blue: ActiveInstance,
    state: &SharedState,
    rx: &mut mpsc::Receiver<DaemonEvent>,
    shutdown: &mut watch::Receiver<bool>,
) -> RotationResult {
    let mut green = match spawn_service_process(svc, socket_path) {
        Ok(child) => child,
        Err(err) => {
            return RotationResult::GreenFailed {
                blue,
                reason: format!("spawn green failed: {err}"),
            };
        }
    };
    let blue_pid = blue.managed.pid;
    let green_pid = green.pid;
    let ready_timeout = Duration::from_millis(svc.ready_timeout_ms);

    match svc.ready_mode {
        ReadyMode::Process => {
            let min_up = Duration::from_millis(svc.ready_min_uptime_ms);
            let sleep = tokio::time::sleep(min_up);
            tokio::pin!(sleep);
            let mut rx_closed = false;
            loop {
                tokio::select! {
                    biased;
                    _ = crate::wait_shutdown(shutdown) => {
                        return RotationResult::Shutdown { blue: blue.managed, green: Some(green) };
                    }
                    _ = &mut sleep => {
                        let next_rot = jittered_max_runtime(svc).map(|d| Instant::now() + d);
                        return RotationResult::Promoted {
                            green: ActiveInstance {
                                managed: green,
                                last_progress: Instant::now(),
                                tick_started_at: None,
                                next_rotation_at: next_rot,
                            },
                            blue: blue.managed,
                            health: ServiceHealth::Healthy,
                            error_code: None,
                        };
                    }
                    status = green.child.wait() => {
                        kill_process_group_now(green_pid);
                        reap_orphan_zombies_async().await;
                        if *shutdown.borrow() {
                            return RotationResult::Shutdown { blue: blue.managed, green: None };
                        }
                        return RotationResult::GreenFailed {
                            blue,
                            reason: format!("green exited early: {status:?}"),
                        };
                    }
                    status = blue.managed.child.wait() => {
                        kill_process_group_now(blue_pid);
                        reap_orphan_zombies_async().await;
                        if *shutdown.borrow() {
                            return RotationResult::Shutdown { blue: blue.managed, green: Some(green) };
                        }
                        return RotationResult::BlueDiedWhileGreenBooting {
                            green: Some(green),
                            reason: format!("blue exited during rotation: {status:?}"),
                        };
                    }
                    maybe_evt = rx.recv(), if !rx_closed => {
                        match maybe_evt {
                            Some(evt) => apply_event_for_pid(&svc.name, &mut blue, &evt, state).await,
                            None if *shutdown.borrow() => {
                                return RotationResult::Shutdown { blue: blue.managed, green: Some(green) };
                            }
                            None => {
                                rx_closed = true;
                            }
                        }
                    }
                }
            }
        }
        ReadyMode::Datagram => {
            let deadline = tokio::time::sleep(ready_timeout);
            tokio::pin!(deadline);

            loop {
                tokio::select! {
                    biased;
                    _ = crate::wait_shutdown(shutdown) => {
                        return RotationResult::Shutdown { blue: blue.managed, green: Some(green) };
                    }
                    _ = &mut deadline => {
                        terminate_process_group(&mut green, Duration::from_secs(2)).await;
                        return RotationResult::GreenFailed {
                            blue,
                            reason: format!("green ready timeout after {}ms", svc.ready_timeout_ms),
                        };
                    }
                    status = green.child.wait() => {
                        kill_process_group_now(green_pid);
                        reap_orphan_zombies_async().await;
                        if *shutdown.borrow() {
                            return RotationResult::Shutdown { blue: blue.managed, green: None };
                        }
                        return RotationResult::GreenFailed {
                            blue,
                            reason: format!("green exited before ready: {status:?}"),
                        };
                    }
                    status = blue.managed.child.wait() => {
                        kill_process_group_now(blue_pid);
                        reap_orphan_zombies_async().await;
                        if *shutdown.borrow() {
                            return RotationResult::Shutdown { blue: blue.managed, green: Some(green) };
                        }
                        return RotationResult::BlueDiedWhileGreenBooting {
                            green: Some(green),
                            reason: format!("blue exited during rotation: {status:?}"),
                        };
                    }
                    maybe_evt = rx.recv() => {
                        let Some(evt) = maybe_evt else {
                            if *shutdown.borrow() {
                                return RotationResult::Shutdown { blue: blue.managed, green: Some(green) };
                            }
                            terminate_process_group(&mut green, Duration::from_secs(2)).await;
                            return RotationResult::GreenFailed {
                                blue,
                                reason: "datagram channel closed".to_string(),
                            };
                        };
                        if evt.pid == green_pid && (evt.event == "ready" || evt.event == "tick_done") {
                            let health = if evt.error_code.is_some() {
                                ServiceHealth::Degraded
                            } else {
                                ServiceHealth::Healthy
                            };
                            let next_rot = jittered_max_runtime(svc).map(|d| Instant::now() + d);
                            return RotationResult::Promoted {
                                green: ActiveInstance {
                                    managed: green,
                                    last_progress: Instant::now(),
                                    tick_started_at: None,
                                    next_rotation_at: next_rot,
                                },
                                blue: blue.managed,
                                health,
                                error_code: evt.error_code,
                            };
                        }
                        apply_event_for_pid(&svc.name, &mut blue, &evt, state).await;
                    }
                }
            }
        }
    }
}

#[allow(clippy::too_many_arguments)]
async fn run_service_loop(
    svc: ServiceConfig,
    socket_path: PathBuf,
    rss_poll_ms: u64,
    rotation_semaphore: Arc<Semaphore>,
    state: SharedState,
    alerts: AlertManager,
    mut rx: mpsc::Receiver<DaemonEvent>,
    mut shutdown: watch::Receiver<bool>,
) {
    let mut consecutive_failures: u32 = 0;
    let poll_interval = Duration::from_millis(rss_poll_ms);
    let stall_dur = svc.stall_timeout_secs.map(Duration::from_secs);
    let max_rss_bytes = svc.max_rss_mb.map(|mb| mb.saturating_mul(1024 * 1024));
    let alert_key = format!("service:{}", svc.name);
    let mut drain_tasks: Vec<JoinHandle<()>> = Vec::new();

    'outer: loop {
        drain_tasks.retain(|h| !h.is_finished());
        if *shutdown.borrow() {
            break 'outer;
        }

        // Drain stale datagrams before spawning new instance.
        while rx.try_recv().is_ok() {}

        let managed = match spawn_service_process(&svc, &socket_path) {
            Ok(child) => child,
            Err(err) => {
                consecutive_failures = consecutive_failures.saturating_add(1);
                let msg = format!("failed to spawn: {err}");
                error!(service = %svc.name, error = %msg);
                {
                    let mut guard = state.write().await;
                    if let Some(entry) = guard.services.get_mut(&svc.name) {
                        entry.health = ServiceHealth::Down;
                        entry.active_pid = None;
                        entry.restarts_total += 1;
                        entry.last_error_code = Some("spawn_failed".to_string());
                    }
                }
                alerts.notify_fault(&alert_key, &msg).await;
                let backoff = equal_jitter_backoff(&svc, consecutive_failures);
                tokio::select! {
                    biased;
                    _ = crate::wait_shutdown(&mut shutdown) => break 'outer,
                    _ = tokio::time::sleep(backoff) => continue,
                }
            }
        };

        {
            let mut guard = state.write().await;
            if let Some(entry) = guard.services.get_mut(&svc.name) {
                entry.active_pid = Some(managed.pid);
                entry.health = ServiceHealth::Starting;
                entry.uptime_secs = 0;
            }
        }

        let (mut active, initial_health, initial_err) =
            match wait_initial_ready(&svc, managed, &mut rx, &mut shutdown).await {
                ReadyOutcome::Shutdown => break 'outer,
                ReadyOutcome::Failed(reason) => {
                    consecutive_failures = consecutive_failures.saturating_add(1);
                    warn!(service = %svc.name, %reason, "service failed before becoming ready");
                    {
                        let mut guard = state.write().await;
                        if let Some(entry) = guard.services.get_mut(&svc.name) {
                            entry.health = ServiceHealth::Down;
                            entry.active_pid = None;
                            entry.restarts_total += 1;
                            entry.last_error_code = Some("boot_failed".to_string());
                        }
                    }
                    alerts.notify_fault(&alert_key, &reason).await;
                    let backoff = equal_jitter_backoff(&svc, consecutive_failures);
                    tokio::select! {
                        biased;
                        _ = crate::wait_shutdown(&mut shutdown) => break 'outer,
                        _ = tokio::time::sleep(backoff) => continue,
                    }
                }
                ReadyOutcome::Ready(child, health, err) => {
                    let now = Instant::now();
                    let next_rot = jittered_max_runtime(&svc).map(|d| now + d);
                    (
                        ActiveInstance {
                            managed: *child,
                            last_progress: now,
                            tick_started_at: None,
                            next_rotation_at: next_rot,
                        },
                        health,
                        err,
                    )
                }
            };

        let initial_rss = read_proc_rss_bytes_async(active.managed.pid)
            .await
            .unwrap_or(0);
        {
            let mut guard = state.write().await;
            if let Some(entry) = guard.services.get_mut(&svc.name) {
                entry.health = initial_health;
                entry.active_pid = Some(active.managed.pid);
                entry.last_error_code = initial_err;
                entry.last_progress_epoch_ms = Some(now_epoch_ms());
                entry.rss_bytes = initial_rss;
            }
        }
        alerts
            .notify_resolved(&alert_key, "service became ready")
            .await;

        let mut rotation_cooldown_until: Option<Instant> = None;
        let mut poll_ticker = tokio::time::interval(poll_interval);
        poll_ticker.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);

        'monitor: loop {
            tokio::select! {
                biased;
                _ = crate::wait_shutdown(&mut shutdown) => {
                    terminate_process_group(&mut active.managed, Duration::from_millis(svc.stop_grace_ms)).await;
                    break 'outer;
                }
                status = active.managed.child.wait() => {
                    kill_process_group_now(active.managed.pid);
                    reap_orphan_zombies_async().await;
                    if *shutdown.borrow() {
                        break 'outer;
                    }
                    let lived = active.managed.started_at.elapsed();
                    if lived >= Duration::from_secs(svc.stable_secs) {
                        consecutive_failures = 0;
                    } else {
                        consecutive_failures = consecutive_failures.saturating_add(1);
                    }
                    let msg = format!("service exited unexpectedly after {}s: {:?}", lived.as_secs(), status);
                    warn!(service = %svc.name, %msg);
                    {
                        let mut guard = state.write().await;
                        if let Some(entry) = guard.services.get_mut(&svc.name) {
                            entry.health = ServiceHealth::Down;
                            entry.active_pid = None;
                            entry.rss_bytes = 0;
                            entry.uptime_secs = 0;
                            entry.restarts_total += 1;
                            entry.last_error_code = Some("unexpected_exit".to_string());
                        }
                    }
                    alerts.notify_fault(&alert_key, &msg).await;
                    let backoff = equal_jitter_backoff(&svc, consecutive_failures);
                    tokio::select! {
                        biased;
                        _ = crate::wait_shutdown(&mut shutdown) => break 'outer,
                        _ = tokio::time::sleep(backoff) => break 'monitor,
                    }
                }
                maybe_evt = rx.recv() => {
                    let Some(evt) = maybe_evt else {
                        terminate_process_group(&mut active.managed, Duration::from_millis(svc.stop_grace_ms)).await;
                        break 'outer;
                    };
                    apply_event_for_pid(&svc.name, &mut active, &evt, &state).await;
                }
                _ = poll_ticker.tick() => {
                    drain_tasks.retain(|h| !h.is_finished());
                    reap_orphan_zombies_async().await;
                    let pid = active.managed.pid;
                    let rss = read_proc_rss_bytes_async(pid).await.unwrap_or(0);
                    let uptime = active.managed.started_at.elapsed().as_secs();
                    if uptime >= svc.stable_secs && consecutive_failures > 0 {
                        consecutive_failures = 0;
                    }
                    {
                        let mut guard = state.write().await;
                        if let Some(entry) = guard.services.get_mut(&svc.name) {
                            entry.rss_bytes = rss;
                            entry.uptime_secs = uptime;
                        }
                    }

                    // 1. Out-of-band stall detection
                    if let Some(stall) = stall_dur {
                        let stalled = match active.tick_started_at {
                            Some(t) => t.elapsed() > stall,
                            None => active.last_progress.elapsed() > stall,
                        };
                        if stalled {
                            consecutive_failures = consecutive_failures.saturating_add(1);
                            let msg = format!("stall timeout ({}s) exceeded for pid {}", stall.as_secs(), pid);
                            warn!(service = %svc.name, %msg);
                            {
                                let mut guard = state.write().await;
                                if let Some(entry) = guard.services.get_mut(&svc.name) {
                                    entry.stalls_total += 1;
                                    entry.restarts_total += 1;
                                    entry.health = ServiceHealth::Down;
                                    entry.last_error_code = Some("stall_timeout".to_string());
                                }
                            }
                            alerts.notify_fault(&alert_key, &msg).await;
                            terminate_process_group(&mut active.managed, Duration::from_secs(3)).await;
                            {
                                let mut guard = state.write().await;
                                if let Some(entry) = guard.services.get_mut(&svc.name) {
                                    entry.active_pid = None;
                                    entry.rss_bytes = 0;
                                    entry.uptime_secs = 0;
                                }
                            }
                            let backoff = equal_jitter_backoff(&svc, consecutive_failures);
                            tokio::select! {
                                biased;
                                _ = crate::wait_shutdown(&mut shutdown) => break 'outer,
                                _ = tokio::time::sleep(backoff) => break 'monitor,
                            }
                        }
                    }

                    // 2. Zero-gap Blue-Green rotation check (max_runtime or max_rss)
                    let cooldown_active = rotation_cooldown_until.is_some_and(|until| Instant::now() < until);
                    let runtime_due = active.next_rotation_at.is_some_and(|at| Instant::now() >= at);
                    let rss_due = max_rss_bytes.is_some_and(|limit| rss >= limit);

                    if !cooldown_active && (runtime_due || rss_due) {
                        // Use non-blocking try_acquire so monitoring/events continue while another service rotates.
                        let Ok(permit) = rotation_semaphore.try_acquire() else {
                            continue;
                        };
                        info!(service = %svc.name, blue_pid = pid, runtime_due, rss_due, rss, "starting zero-gap blue-green rotation");
                        match rotate_blue_green(&svc, &socket_path, active, &state, &mut rx, &mut shutdown).await {
                            RotationResult::Promoted { green, mut blue, health, error_code } => {
                                let new_pid = green.managed.pid;
                                active = green;
                                consecutive_failures = 0;
                                let new_rss = read_proc_rss_bytes_async(new_pid).await.unwrap_or(0);
                                {
                                    let mut guard = state.write().await;
                                    if let Some(entry) = guard.services.get_mut(&svc.name) {
                                        entry.active_pid = Some(new_pid);
                                        entry.health = health;
                                        entry.last_error_code = error_code;
                                        entry.rotations_total += 1;
                                        entry.uptime_secs = 0;
                                        entry.rss_bytes = new_rss;
                                        entry.last_progress_epoch_ms = Some(now_epoch_ms());
                                    }
                                }
                                // Release rotation slot once green is live; drain blue in background so green
                                // keeps receiving heartbeats, stall checks, and shutdown handling.
                                drop(permit);
                                let grace = Duration::from_millis(svc.stop_grace_ms);
                                let drain_svc = svc.name.clone();
                                let blue_pid = blue.pid;
                                drain_tasks.push(tokio::spawn(async move {
                                    terminate_process_group(&mut blue, grace).await;
                                    info!(service = %drain_svc, blue_pid, "previous blue instance drained");
                                }));
                                alerts
                                    .notify_resolved(&format!("rotation:{}", svc.name), "blue-green rotation succeeded")
                                    .await;
                                info!(service = %svc.name, new_pid, "blue-green rotation promoted green");
                            }
                            RotationResult::GreenFailed { blue, reason } => {
                                drop(permit);
                                active = blue;
                                rotation_cooldown_until = Some(Instant::now() + Duration::from_secs(svc.rotation_failure_cooldown_secs));
                                warn!(service = %svc.name, %reason, "green instance failed rotation; keeping live blue instance");
                                {
                                    let mut guard = state.write().await;
                                    if let Some(entry) = guard.services.get_mut(&svc.name) {
                                        entry.rotation_failures_total += 1;
                                    }
                                }
                                alerts.notify_fault(&format!("rotation:{}", svc.name), &reason).await;
                            }
                            RotationResult::BlueDiedWhileGreenBooting { green, reason } => {
                                drop(permit);
                                consecutive_failures = consecutive_failures.saturating_add(1);
                                warn!(service = %svc.name, %reason, "blue died during rotation");
                                if let Some(mut g) = green {
                                    terminate_process_group(&mut g, Duration::from_secs(2)).await;
                                }
                                {
                                    let mut guard = state.write().await;
                                    if let Some(entry) = guard.services.get_mut(&svc.name) {
                                        entry.health = ServiceHealth::Down;
                                        entry.active_pid = None;
                                        entry.rss_bytes = 0;
                                        entry.uptime_secs = 0;
                                        entry.restarts_total += 1;
                                        entry.last_error_code = Some("unexpected_exit".to_string());
                                    }
                                }
                                alerts.notify_fault(&alert_key, &reason).await;
                                let backoff = equal_jitter_backoff(&svc, consecutive_failures);
                                tokio::select! {
                                    biased;
                                    _ = crate::wait_shutdown(&mut shutdown) => break 'outer,
                                    _ = tokio::time::sleep(backoff) => break 'monitor,
                                }
                            }
                            RotationResult::Shutdown { mut blue, green } => {
                                drop(permit);
                                let grace = Duration::from_millis(svc.stop_grace_ms);
                                if let Some(mut g) = green {
                                    tokio::join!(
                                        terminate_process_group(&mut g, grace),
                                        terminate_process_group(&mut blue, grace),
                                    );
                                } else {
                                    terminate_process_group(&mut blue, grace).await;
                                }
                                break 'outer;
                            }
                        }
                    }
                }
            }
        }
    }

    for handle in drain_tasks {
        let _ = handle.await;
    }
}

pub fn spawn_external_heartbeat_monitors(
    heartbeats: Vec<HeartbeatConfig>,
    rss_poll_ms: u64,
    state: SharedState,
    alerts: AlertManager,
    shutdown: watch::Receiver<bool>,
    mut rxs: std::collections::HashMap<String, mpsc::Receiver<DaemonEvent>>,
) -> Vec<JoinHandle<()>> {
    heartbeats
        .into_iter()
        .map(|hb| {
            let rx = rxs
                .remove(&hb.name)
                .expect("heartbeat event receiver must exist");
            let state = state.clone();
            let alerts = alerts.clone();
            let shutdown = shutdown.clone();
            tokio::spawn(async move {
                run_external_heartbeat_loop(hb, rss_poll_ms, state, alerts, rx, shutdown).await;
            })
        })
        .collect()
}

#[derive(Clone, Debug)]
struct ExternalInstance {
    pid: u32,
    instance_id: Option<String>,
}

fn normalize_instance_id(id: Option<&str>) -> Option<String> {
    id.map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string)
}

fn matches_external_instance(active: &ExternalInstance, evt: &DaemonEvent) -> bool {
    let evt_id = normalize_instance_id(evt.instance_id.as_deref());
    match (active.instance_id.as_deref(), evt_id.as_deref()) {
        (Some(cur_id), Some(ev_id)) => cur_id == ev_id,
        (Some(_), None) => false,
        (None, _) => active.pid == evt.pid,
    }
}

async fn run_external_heartbeat_loop(
    hb: HeartbeatConfig,
    rss_poll_ms: u64,
    state: SharedState,
    alerts: AlertManager,
    mut rx: mpsc::Receiver<DaemonEvent>,
    mut shutdown: watch::Receiver<bool>,
) {
    let display_name = hb.display_name().to_string();
    let alert_key = format!("heartbeat:{display_name}");
    let expiry = Duration::from_secs(hb.expiry_secs);
    let grace = Duration::from_secs(hb.startup_grace_secs.unwrap_or(hb.expiry_secs));
    let poll_interval = Duration::from_millis(rss_poll_ms.clamp(50, 1000));
    let started_at = Instant::now();
    let mut last_seen: Option<Instant> = None;
    let mut active_instance: Option<ExternalInstance> = None;
    let mut stopped_instance_ids: VecDeque<String> = VecDeque::with_capacity(16);
    let mut fault_active = false;
    let mut poll_ticker = tokio::time::interval(poll_interval);
    poll_ticker.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);

    loop {
        tokio::select! {
            biased;
            _ = crate::wait_shutdown(&mut shutdown) => {
                return;
            }
            maybe_evt = rx.recv() => {
                let Some(evt) = maybe_evt else {
                    return;
                };
                let now = Instant::now();
                let epoch_ms = now_epoch_ms();
                let evt_id = normalize_instance_id(evt.instance_id.as_deref());

                if evt.event == "stopping" {
                    if let Some(ref cur) = active_instance
                        && !matches_external_instance(cur, &evt)
                    {
                        debug!(
                            daemon = %display_name,
                            evt_pid = evt.pid,
                            active_pid = cur.pid,
                            "ignored stale stopping event from inactive external instance"
                        );
                        continue;
                    }
                    if let Some(id) = evt_id
                        && !stopped_instance_ids.iter().any(|s| s == &id)
                    {
                        if stopped_instance_ids.len() >= 16 {
                            stopped_instance_ids.pop_front();
                        }
                        stopped_instance_ids.push_back(id);
                    }
                    active_instance = None;
                    last_seen = None;
                    {
                        let mut guard = state.write().await;
                        if let Some(entry) = guard.services.get_mut(&display_name) {
                            entry.health = ServiceHealth::Down;
                            entry.active_pid = None;
                            entry.last_event = Some(evt.event);
                            entry.last_error_code = Some("stopping".to_string());
                            entry.last_progress_epoch_ms = Some(epoch_ms);
                        }
                    }
                    fault_active = true;
                    alerts.notify_fault(&alert_key, "external daemon reported stopping").await;
                    continue;
                }

                if evt.event != "ready" {
                    if let Some(ref id) = evt_id
                        && stopped_instance_ids.iter().any(|s| s == id)
                    {
                        debug!(
                            daemon = %display_name,
                            instance_id = %id,
                            event = %evt.event,
                            "ignored late event from stopped external instance"
                        );
                        continue;
                    }
                    if let Some(ref cur) = active_instance
                        && !matches_external_instance(cur, &evt)
                    {
                        debug!(
                            daemon = %display_name,
                            evt_pid = evt.pid,
                            active_pid = cur.pid,
                            event = %evt.event,
                            "ignored late event from non-active external instance"
                        );
                        continue;
                    }
                }

                let recovered = if matches!(evt.event.as_str(), "ready" | "tick_done" | "heartbeat") {
                    if evt.event == "ready"
                        && let Some(ref id) = evt_id
                    {
                        stopped_instance_ids.retain(|s| s != id);
                    }
                    active_instance = Some(ExternalInstance {
                        pid: evt.pid,
                        instance_id: evt_id,
                    });
                    last_seen = Some(now);
                    let next_health = if evt.error_code.is_some() {
                        ServiceHealth::Degraded
                    } else {
                        ServiceHealth::Healthy
                    };
                    let mut guard = state.write().await;
                    if let Some(entry) = guard.services.get_mut(&display_name) {
                        entry.health = next_health;
                        entry.active_pid = Some(evt.pid);
                        entry.last_event = Some(evt.event);
                        entry.last_error_code = evt.error_code;
                        entry.last_progress_epoch_ms = Some(epoch_ms);
                    }
                    true
                } else {
                    let mut guard = state.write().await;
                    if let Some(entry) = guard.services.get_mut(&display_name) {
                        if matches!(entry.health, ServiceHealth::Healthy | ServiceHealth::Degraded) {
                            last_seen = Some(now);
                        }
                        entry.active_pid = Some(evt.pid);
                        entry.last_event = Some(evt.event);
                        entry.last_progress_epoch_ms = Some(epoch_ms);
                    }
                    false
                };

                if recovered && fault_active {
                    fault_active = false;
                    alerts.notify_resolved(&alert_key, "external daemon heartbeat resumed").await;
                }
            }
            _ = poll_ticker.tick() => {
                match last_seen {
                    Some(ts) if ts.elapsed() > expiry => {
                        active_instance = None;
                        {
                            let mut guard = state.write().await;
                            if let Some(entry) = guard.services.get_mut(&display_name)
                                && entry.health != ServiceHealth::Down
                            {
                                entry.health = ServiceHealth::Down;
                                entry.last_error_code = Some("heartbeat_expired".to_string());
                                entry.stalls_total += 1;
                            }
                        }
                        fault_active = true;
                        alerts
                            .notify_fault(&alert_key, &format!("heartbeat expired after {}s", hb.expiry_secs))
                            .await;
                    }
                    None if fault_active => {
                        let summary = {
                            let guard = state.read().await;
                            match guard
                                .services
                                .get(&display_name)
                                .and_then(|entry| entry.last_error_code.as_deref())
                            {
                                Some("stopping") => "external daemon reported stopping".to_string(),
                                _ => format!("no heartbeat within {}s", grace.as_secs()),
                            }
                        };
                        alerts.notify_fault(&alert_key, &summary).await;
                    }
                    None if started_at.elapsed() > grace => {
                        {
                            let mut guard = state.write().await;
                            if let Some(entry) = guard.services.get_mut(&display_name)
                                && entry.health != ServiceHealth::Down
                            {
                                entry.health = ServiceHealth::Down;
                                entry.last_error_code = Some("heartbeat_missing".to_string());
                            }
                        }
                        fault_active = true;
                        alerts
                            .notify_fault(&alert_key, &format!("no heartbeat within {}s", grace.as_secs()))
                            .await;
                    }
                    _ => {}
                }
            }
        }
    }
}
