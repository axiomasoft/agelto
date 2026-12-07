use std::collections::BTreeMap;
use std::time::{Duration, Instant};

use serde_json::Value;
use tokio::io::AsyncReadExt;
use tokio::sync::watch;
use tokio::task::JoinHandle;
use tracing::warn;

use crate::alerts::AlertManager;
use crate::config::{CheckConfig, CheckKind};
use crate::process::{kill_process_group_now, read_disk_free_percent, spawn_isolated};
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
            tokio::spawn(async move {
                let interval = Duration::from_secs(chk.interval_secs);
                loop {
                    run_single_check(&chk, &client, &state, &alerts).await;
                    tokio::select! {
                        _ = tokio::time::sleep(interval) => {}
                        _ = shutdown.changed() => {
                            if *shutdown.borrow() {
                                break;
                            }
                        }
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
        } => match read_disk_free_percent(path) {
            Ok((free_pct, avail, total)) => {
                let details = serde_json::json!({
                    "free_percent": (free_pct * 100.0).round() / 100.0,
                    "available_bytes": avail,
                    "total_bytes": total,
                });
                if free_pct >= *min_free_percent {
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
            Err(err) => Err(format!("disk check error: {err}")),
        },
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
            alerts
                .notify_resolved(&alert_key, "check recovered")
                .await;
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
                }
            }
            alerts.notify_fault(&alert_key, &err).await;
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

    let wait_res = tokio::time::timeout(timeout, managed.child.wait()).await;
    let status = match wait_res {
        Ok(Ok(status)) => status,
        Ok(Err(err)) => {
            kill_process_group_now(pid);
            return Err(format!("wait failed: {err}"));
        }
        Err(_) => {
            kill_process_group_now(pid);
            let _ = tokio::time::timeout(Duration::from_secs(1), managed.child.wait()).await;
            return Err(format!("command timed out after {}ms", timeout.as_millis()));
        }
    };

    let stdout = stdout_task.await.unwrap_or_default();
    let stderr = stderr_task.await.unwrap_or_default();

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
