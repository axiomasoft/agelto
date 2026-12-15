use std::collections::{HashMap, HashSet};
use std::sync::Arc;
use std::time::{Duration, Instant};

use serde::Serialize;
use tokio::sync::{Mutex, mpsc};
use tracing::{error, info, warn};

use crate::config::AlertsConfig;
use crate::state::now_epoch_ms;

const ALERT_QUEUE_CAPACITY: usize = 64;
const TELEGRAM_MAX_CHARS: usize = 4096;
const RESOLVED_RETRY_ATTEMPTS: u8 = 5;
const RESOLVED_RETRY_BASE_MS: u64 = 200;

#[derive(Clone)]
pub struct AlertManager {
    cfg: AlertsConfig,
    inner: Arc<Mutex<AlertState>>,
    tx: mpsc::Sender<QueuedAlert>,
}

struct QueuedAlert {
    status: &'static str,
    key: String,
    summary: String,
    generation: u64,
    retries_left: u8,
}

#[derive(Default)]
struct AlertState {
    active_faults: HashSet<String>,
    last_sent: HashMap<String, Instant>,
    generations: HashMap<String, u64>,
}

#[derive(Serialize)]
struct WebhookPayload<'a> {
    status: &'a str,
    key: &'a str,
    summary: &'a str,
    ts_ms: u64,
}

fn truncate_chars(text: &str, max_chars: usize) -> String {
    if text.chars().count() <= max_chars {
        return text.to_string();
    }
    let keep = max_chars.saturating_sub(3);
    let mut out: String = text.chars().take(keep).collect();
    out.push_str("...");
    out
}

impl AlertManager {
    pub fn new(cfg: AlertsConfig) -> anyhow::Result<Self> {
        Self::with_capacity(cfg, ALERT_QUEUE_CAPACITY)
    }

    fn with_capacity(cfg: AlertsConfig, capacity: usize) -> anyhow::Result<Self> {
        let client = reqwest::Client::builder()
            .timeout(Duration::from_millis(cfg.timeout_ms.max(100)))
            .build()?;
        let inner = Arc::new(Mutex::new(AlertState::default()));
        let (tx, mut rx) = mpsc::channel::<QueuedAlert>(capacity.max(1));
        let worker_cfg = cfg.clone();
        let worker_inner = inner.clone();
        let worker_tx = tx.downgrade();

        tokio::spawn(async move {
            while let Some(msg) = rx.recv().await {
                let delivered =
                    deliver(&client, &worker_cfg, msg.status, &msg.key, &msg.summary).await;
                if delivered {
                    continue;
                }
                if msg.status == "firing" {
                    // Allow retry after failure instead of suppressing for the entire cooldown.
                    let mut guard = worker_inner.lock().await;
                    if guard.generations.get(&msg.key).copied() == Some(msg.generation) {
                        guard.last_sent.remove(&msg.key);
                    }
                } else if msg.status == "resolved" {
                    let still_latest = {
                        let guard = worker_inner.lock().await;
                        guard.generations.get(&msg.key).copied() == Some(msg.generation)
                    };
                    if !still_latest {
                        continue;
                    }
                    if msg.retries_left > 0
                        && let Some(retry_tx) = worker_tx.upgrade()
                    {
                        let attempt = RESOLVED_RETRY_ATTEMPTS.saturating_sub(msg.retries_left);
                        let delay_ms =
                            RESOLVED_RETRY_BASE_MS.saturating_mul(1u64 << attempt.min(5));
                        let retry_inner = worker_inner.clone();
                        let next_msg = QueuedAlert {
                            status: "resolved",
                            key: msg.key,
                            summary: msg.summary,
                            generation: msg.generation,
                            retries_left: msg.retries_left - 1,
                        };
                        tokio::spawn(async move {
                            tokio::time::sleep(Duration::from_millis(delay_ms)).await;
                            let mut guard = retry_inner.lock().await;
                            if guard.generations.get(&next_msg.key).copied()
                                != Some(next_msg.generation)
                            {
                                return;
                            }
                            let key = next_msg.key.clone();
                            if retry_tx.try_send(next_msg).is_err() {
                                warn!(alert_key = %key, status = "resolved", "alert dispatch queue full; keeping fault active for retry");
                                guard.active_faults.insert(key);
                            }
                        });
                    } else {
                        let mut guard = worker_inner.lock().await;
                        if guard.generations.get(&msg.key).copied() == Some(msg.generation) {
                            guard.active_faults.insert(msg.key);
                        }
                    }
                }
            }
        });

        Ok(Self { cfg, inner, tx })
    }

    pub async fn notify_fault(&self, key: &str, summary: &str) {
        let queued = {
            let mut guard = self.inner.lock().await;
            guard.active_faults.insert(key.to_string());
            let cooldown = Duration::from_secs(self.cfg.cooldown_secs);
            if matches!(guard.last_sent.get(key), Some(prev) if prev.elapsed() < cooldown) {
                return;
            }
            let generation = {
                let entry = guard.generations.entry(key.to_string()).or_insert(0);
                *entry = entry.wrapping_add(1);
                *entry
            };
            let msg = QueuedAlert {
                status: "firing",
                key: key.to_string(),
                summary: summary.to_string(),
                generation,
                retries_left: 0,
            };
            if self.tx.try_send(msg).is_ok() {
                guard.last_sent.insert(key.to_string(), Instant::now());
                true
            } else {
                // Roll back last_sent so a full queue never suppresses a subsequent fault retry.
                guard.last_sent.remove(key);
                false
            }
        };

        if queued {
            warn!(alert_key = %key, %summary, "firing supervisor fault alert");
        } else {
            warn!(alert_key = %key, status = "firing", "alert dispatch queue full; dropping alert");
        }
    }

    pub async fn notify_resolved(&self, key: &str, summary: &str) {
        let queued = {
            let mut guard = self.inner.lock().await;
            if !guard.active_faults.contains(key) {
                return;
            }
            let generation = {
                let entry = guard.generations.entry(key.to_string()).or_insert(0);
                *entry = entry.wrapping_add(1);
                *entry
            };
            let msg = QueuedAlert {
                status: "resolved",
                key: key.to_string(),
                summary: summary.to_string(),
                generation,
                retries_left: RESOLVED_RETRY_ATTEMPTS,
            };
            if self.tx.try_send(msg).is_ok() {
                guard.active_faults.remove(key);
                guard.last_sent.remove(key);
                true
            } else {
                // Keep key in active_faults when queue is full so resolved can be retried.
                false
            }
        };

        if queued {
            info!(alert_key = %key, %summary, "firing supervisor resolved alert");
        } else {
            warn!(alert_key = %key, status = "resolved", "alert dispatch queue full; dropping alert");
        }
    }
}

async fn deliver(
    client: &reqwest::Client,
    cfg: &AlertsConfig,
    status: &str,
    key: &str,
    summary: &str,
) -> bool {
    let mut any_target = false;
    let mut all_ok = true;

    if let Some(url) = &cfg.webhook_url {
        any_target = true;
        let payload = WebhookPayload {
            status,
            key,
            summary,
            ts_ms: now_epoch_ms(),
        };
        match client.post(url).json(&payload).send().await {
            Ok(resp) if resp.status().is_success() => {}
            Ok(resp) => {
                all_ok = false;
                error!(
                    alert_key = %key,
                    http_status = resp.status().as_u16(),
                    "alert webhook returned non-success status"
                );
            }
            Err(err) => {
                all_ok = false;
                error!(
                    alert_key = %key,
                    error = %err.without_url(),
                    "failed to deliver alert webhook"
                );
            }
        }
    }

    if let (Some(token_env), Some(chat_id)) = (&cfg.telegram_bot_token_env, &cfg.telegram_chat_id)
        && let Ok(token) = std::env::var(token_env)
    {
        let token = token.trim();
        if !token.is_empty() {
            any_target = true;
            let prefix = if status == "resolved" {
                "[RESOLVED]"
            } else {
                "[ALERT]"
            };
            let text = truncate_chars(&format!("{prefix} {key}: {summary}"), TELEGRAM_MAX_CHARS);
            let url = format!("https://api.telegram.org/bot{token}/sendMessage");
            let body = serde_json::json!({
                "chat_id": chat_id,
                "text": text,
            });
            match client.post(&url).json(&body).send().await {
                Ok(resp) if resp.status().is_success() => {}
                Ok(resp) => {
                    all_ok = false;
                    error!(
                        alert_key = %key,
                        http_status = resp.status().as_u16(),
                        "Telegram alert API returned non-success status"
                    );
                }
                Err(err) => {
                    all_ok = false;
                    error!(
                        alert_key = %key,
                        error = %err.without_url(),
                        "failed to deliver Telegram alert"
                    );
                }
            }
        }
    }

    !any_target || all_ok
}

#[cfg(test)]
mod tests {
    use std::sync::atomic::{AtomicUsize, Ordering};

    use axum::extract::State;
    use axum::http::StatusCode;
    use axum::routing::post;
    use axum::{Json, Router};
    use tokio::net::TcpListener;

    use super::*;

    #[tokio::test]
    async fn queue_overflow_rolls_back_last_sent_and_keeps_active_faults() {
        let (tx, mut rx) = mpsc::channel::<QueuedAlert>(1);
        let mgr = AlertManager {
            cfg: AlertsConfig {
                cooldown_secs: 300,
                ..AlertsConfig::default()
            },
            inner: Arc::new(Mutex::new(AlertState::default())),
            tx,
        };

        // First fault fills the 1-slot queue.
        mgr.notify_fault("k1", "first").await;
        {
            let guard = mgr.inner.lock().await;
            assert!(guard.active_faults.contains("k1"));
            assert!(guard.last_sent.contains_key("k1"));
        }

        // Second fault overflows the queue: last_sent must stay absent (rolled back).
        mgr.notify_fault("k2", "overflow").await;
        {
            let guard = mgr.inner.lock().await;
            assert!(guard.active_faults.contains("k2"));
            assert!(!guard.last_sent.contains_key("k2"));
        }

        // Trying to resolve k1 while queue is still full must keep k1 in active_faults.
        mgr.notify_resolved("k1", "resolved while full").await;
        {
            let guard = mgr.inner.lock().await;
            assert!(guard.active_faults.contains("k1"));
        }

        // Drain the queue and verify both k2 fault and k1 resolved can now be sent.
        let first = rx.recv().await.unwrap();
        assert_eq!(first.key, "k1");
        assert_eq!(first.status, "firing");

        mgr.notify_fault("k2", "retry after drain").await;
        let second = rx.recv().await.unwrap();
        assert_eq!(second.key, "k2");
        assert_eq!(second.status, "firing");

        mgr.notify_resolved("k1", "retry resolved").await;
        let third = rx.recv().await.unwrap();
        assert_eq!(third.key, "k1");
        assert_eq!(third.status, "resolved");
        {
            let guard = mgr.inner.lock().await;
            assert!(!guard.active_faults.contains("k1"));
        }
    }

    #[tokio::test]
    async fn resolved_alert_retries_after_delivery_failure() {
        #[derive(Clone)]
        struct HookState {
            resolved_attempts: Arc<AtomicUsize>,
            delivered_statuses: Arc<Mutex<Vec<String>>>,
        }

        let state = HookState {
            resolved_attempts: Arc::new(AtomicUsize::new(0)),
            delivered_statuses: Arc::new(Mutex::new(Vec::new())),
        };
        let app = Router::new()
            .route(
                "/hook",
                post(
                    |State(st): State<HookState>, Json(body): Json<serde_json::Value>| async move {
                        let status = body["status"].as_str().unwrap_or("").to_string();
                        if status == "resolved" {
                            let n = st.resolved_attempts.fetch_add(1, Ordering::SeqCst);
                            if n == 0 {
                                return StatusCode::INTERNAL_SERVER_ERROR;
                            }
                        }
                        st.delivered_statuses.lock().await.push(status);
                        StatusCode::OK
                    },
                ),
            )
            .with_state(state.clone());

        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let server = tokio::spawn(async move {
            let _ = axum::serve(listener, app).await;
        });

        let mgr = AlertManager::with_capacity(
            AlertsConfig {
                webhook_url: Some(format!("http://{addr}/hook")),
                cooldown_secs: 60,
                timeout_ms: 1000,
                ..AlertsConfig::default()
            },
            16,
        )
        .unwrap();

        mgr.notify_fault("svc:relay", "down").await;
        mgr.notify_resolved("svc:relay", "up").await;

        let start = Instant::now();
        while start.elapsed() < Duration::from_secs(3) {
            if state
                .delivered_statuses
                .lock()
                .await
                .iter()
                .any(|s| s == "resolved")
            {
                break;
            }
            tokio::time::sleep(Duration::from_millis(50)).await;
        }

        assert!(state.resolved_attempts.load(Ordering::SeqCst) >= 2);
        let statuses = state.delivered_statuses.lock().await.clone();
        assert_eq!(statuses, vec!["firing", "resolved"]);

        server.abort();
    }
}
