use std::collections::BTreeMap;
use std::path::Path;
use std::sync::Arc;
use std::time::{Duration, Instant};

use serde_json::Value;
use tokio::io::AsyncReadExt;
use tokio::sync::{Semaphore, watch};
use tokio::task::{AbortHandle, JoinHandle};
use tracing::warn;

use crate::alerts::AlertManager;
use crate::config::{CheckConfig, CheckKind};
use crate::process::{
    kill_process_group_now, read_disk_free_percent, reap_orphan_zombies_async, spawn_isolated,
};
use crate::state::{SharedState, now_epoch_ms};

const MAX_CAPTURE_BYTES: u64 = 262_144;

pub fn spawn_watchdog_tasks(
    checks: Vec<CheckConfig>,
    state: SharedState,
    alerts: AlertManager,
    shutdown: watch::Receiver<bool>,
) -> Vec<JoinHandle<()>> {
    let client = reqwest::Client::builder()
        .build()
        .unwrap_or_else(|_| reqwest::Client::new());

    checks
        .into_iter()
        .map(|chk| {
            let state = state.clone();
            let alerts = alerts.clone();
            let client = client.clone();
            let mut shutdown = shutdown.clone();
            let disk_sem = Arc::new(Semaphore::new(1));
            tokio::spawn(async move {
                let interval = Duration::from_secs(chk.interval_secs);
                loop {
                    tokio::select! {
                        biased;
                        _ = crate::wait_shutdown(&mut shutdown) => {
                            if matches!(chk.kind, CheckKind::Command { .. }) {
                                reap_orphan_zombies_async().await;
                            }
                            break;
                        }
                        _ = run_single_check(&chk, &client, &state, &alerts, &disk_sem) => {}
                    }
                    tokio::select! {
                        biased;
                        _ = crate::wait_shutdown(&mut shutdown) => {
                            break;
                        }
                        _ = tokio::time::sleep(interval) => {}
                    }
                }
            })
        })
        .collect()
}

async fn run_single_check(
    chk: &CheckConfig,
    client: &reqwest::Client,
    state: &SharedState,
    alerts: &AlertManager,
    disk_sem: &Arc<Semaphore>,
) {
    let started = Instant::now();
    let timeout = Duration::from_millis(chk.timeout_ms);

    let outcome: Result<Option<Value>, String> = match &chk.kind {
        CheckKind::Http {
            url,
            expected_status,
        } => match client.get(url).timeout(timeout).send().await {
            Ok(resp) if resp.status().as_u16() == *expected_status => Ok(None),
            Ok(resp) => Err(format!(
                "unexpected HTTP status {} (expected {})",
                resp.status().as_u16(),
                expected_status
            )),
            Err(err) => Err(format!("HTTP check failed: {err}")),
        },
        CheckKind::Command {
            command,
            working_dir,
            parse_json,
        } => run_command_check(command, working_dir.as_deref(), *parse_json, timeout).await,
        CheckKind::Disk {
            path,
            min_free_percent,
        } => run_disk_check(path, *min_free_percent, timeout, disk_sem).await,
    };

    let elapsed_ms = started.elapsed().as_millis() as u64;
    let checked_at = now_epoch_ms();
    let alert_key = format!("check:{}", chk.name);

    match outcome {
        Ok(details) => {
            {
                let mut guard = state.write().await;
                if let Some(entry) = guard.checks.get_mut(&chk.name) {
                    entry.ok = Some(true);
                    entry.duration_ms = elapsed_ms;
                    entry.last_checked_epoch_ms = Some(checked_at);
                    entry.last_error = None;
                    entry.details = details;
                }
            }
            alerts.notify_resolved(&alert_key, "check recovered").await;
        }
        Err(err) => {
            warn!(check = %chk.name, error = %err, "watchdog check failed");
            {
                let mut guard = state.write().await;
                if let Some(entry) = guard.checks.get_mut(&chk.name) {
                    entry.ok = Some(false);
                    entry.duration_ms = elapsed_ms;
                    entry.last_checked_epoch_ms = Some(checked_at);
                    entry.last_error = Some(err.clone());
                    entry.details = None;
                }
            }
            alerts.notify_fault(&alert_key, &err).await;
        }
    }
}

async fn run_disk_check(
    path: &Path,
    min_free_percent: f64,
    timeout: Duration,
    disk_sem: &Arc<Semaphore>,
) -> Result<Option<Value>, String> {
    let Ok(permit) = disk_sem.clone().try_acquire_owned() else {
        return Err(format!(
            "disk check still blocked from previous run on {}",
            path.display()
        ));
    };

    let path_owned = path.to_path_buf();
    let handle = tokio::task::spawn_blocking(move || {
        let _permit = permit;
        read_disk_free_percent(&path_owned)
    });

    match tokio::time::timeout(timeout, handle).await {
        Ok(Ok(Ok((free_pct, avail, total)))) => {
            let details = serde_json::json!({
                "free_percent": (free_pct * 100.0).round() / 100.0,
                "available_bytes": avail,
                "total_bytes": total,
            });
            if free_pct >= min_free_percent {
                Ok(Some(details))
            } else {
                Err(format!(
                    "disk free {:.2}% below threshold {:.2}% on {}",
                    free_pct,
                    min_free_percent,
                    path.display()
                ))
            }
        }
        Ok(Ok(Err(err))) => Err(format!("disk check error: {err}")),
        Ok(Err(err)) => Err(format!("disk check task failed: {err}")),
        Err(_) => Err(format!(
            "disk check timed out after {}ms on {}",
            timeout.as_millis(),
            path.display()
        )),
    }
}

struct ProcessGroupGuard {
    pid: u32,
    stdout_abort: Option<AbortHandle>,
    stderr_abort: Option<AbortHandle>,
}

impl Drop for ProcessGroupGuard {
    fn drop(&mut self) {
        kill_process_group_now(self.pid);
        if let Some(h) = self.stdout_abort.take() {
            h.abort();
        }
        if let Some(h) = self.stderr_abort.take() {
            h.abort();
        }
    }
}

async fn run_command_check(
    command: &[String],
    working_dir: Option<&std::path::Path>,
    parse_json: bool,
    timeout: Duration,
) -> Result<Option<Value>, String> {
    let mut managed = spawn_isolated(command, working_dir, &BTreeMap::new(), true)
        .map_err(|e| format!("spawn failed: {e}"))?;
    let pid = managed.pid;

    let stdout_pipe = managed.child.stdout.take();
    let stderr_pipe = managed.child.stderr.take();

    let stdout_task = tokio::spawn(async move {
        let mut buf = Vec::new();
        if let Some(out) = stdout_pipe {
            let _ = out.take(MAX_CAPTURE_BYTES).read_to_end(&mut buf).await;
        }
        buf
    });
    let stderr_task = tokio::spawn(async move {
        let mut buf = Vec::new();
        if let Some(err) = stderr_pipe {
            let _ = err.take(MAX_CAPTURE_BYTES).read_to_end(&mut buf).await;
        }
        buf
    });

    let _pg_guard = ProcessGroupGuard {
        pid,
        stdout_abort: Some(stdout_task.abort_handle()),
        stderr_abort: Some(stderr_task.abort_handle()),
    };

    let deadline = Instant::now() + timeout;
    let wait_res = tokio::time::timeout(timeout, managed.child.wait()).await;
    let status = match wait_res {
        Ok(Ok(status)) => {
            // Reap any surviving grandchildren before reading pipes so inherited FDs hit EOF.
            kill_process_group_now(pid);
            status
        }
        Ok(Err(err)) => {
            kill_process_group_now(pid);
            stdout_task.abort();
            stderr_task.abort();
            reap_orphan_zombies_async().await;
            return Err(format!("wait failed: {err}"));
        }
        Err(_) => {
            kill_process_group_now(pid);
            let _ = tokio::time::timeout(Duration::from_secs(1), managed.child.wait()).await;
            stdout_task.abort();
            stderr_task.abort();
            reap_orphan_zombies_async().await;
            return Err(format!("command timed out after {}ms", timeout.as_millis()));
        }
    };

    let io_grace = deadline
        .saturating_duration_since(Instant::now())
        .clamp(Duration::from_millis(200), Duration::from_secs(2));
    let mut stdout_task = stdout_task;
    let mut stderr_task = stderr_task;
    let stdout = match tokio::time::timeout(io_grace, &mut stdout_task).await {
        Ok(Ok(buf)) => buf,
        _ => {
            stdout_task.abort();
            kill_process_group_now(pid);
            Vec::new()
        }
    };
    let stderr = match tokio::time::timeout(io_grace, &mut stderr_task).await {
        Ok(Ok(buf)) => buf,
        _ => {
            stderr_task.abort();
            kill_process_group_now(pid);
            Vec::new()
        }
    };
    reap_orphan_zombies_async().await;

    if !status.success() {
        let stderr_text = String::from_utf8_lossy(&stderr).trim().to_string();
        let detail = if stderr_text.is_empty() {
            format!("exit code {:?}", status.code())
        } else {
            format!("exit code {:?}: {}", status.code(), stderr_text)
        };
        return Err(detail);
    }

    if parse_json {
        let trimmed = String::from_utf8_lossy(&stdout);
        let trimmed = trimmed.trim();
        if trimmed.is_empty() {
            return Ok(None);
        }
        match serde_json::from_str::<Value>(trimmed) {
            Ok(val) => Ok(Some(val)),
            Err(err) => Err(format!("invalid JSON output: {err}")),
        }
    } else {
        Ok(None)
    }
}

#[test]
fn disk_timeout_keeps_permit_until_blocking_work_finishes() {
    let runtime = tokio::runtime::Builder::new_current_thread()
        .max_blocking_threads(1)
        .enable_time()
        .build()
        .unwrap();
    runtime.block_on(async {
        // Occupy the only worker so the disk read stays queued past its timeout.
        let (release, wait) = std::sync::mpsc::channel::<()>();
        let worker = tokio::task::spawn_blocking(move || wait.recv());
        let sem = Arc::new(Semaphore::new(1));
        let check = |timeout| run_disk_check(Path::new("/tmp"), 0.0, timeout, &sem);
        let short = Duration::from_millis(5);
        assert!(check(short).await.unwrap_err().contains("timed out"));
        assert!(check(short).await.unwrap_err().contains("still blocked"));

        release.send(()).unwrap();
        worker.await.unwrap().unwrap();
        let limit = Duration::from_secs(2);
        drop(
            tokio::time::timeout(limit, sem.acquire())
                .await
                .unwrap()
                .unwrap(),
        );
        check(limit).await.unwrap();
    });
}
