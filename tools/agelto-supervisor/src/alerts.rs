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
}

#[derive(Default)]
struct AlertState {
    active_faults: HashSet<String>,
    last_sent: HashMap<String, Instant>,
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
        let client = reqwest::Client::builder()
            .timeout(Duration::from_millis(cfg.timeout_ms.max(100)))
            .build()?;
        let inner = Arc::new(Mutex::new(AlertState::default()));
        let (tx, mut rx) = mpsc::channel::<QueuedAlert>(ALERT_QUEUE_CAPACITY);
        let worker_cfg = cfg.clone();
        let worker_inner = inner.clone();

        tokio::spawn(async move {
            while let Some(msg) = rx.recv().await {
                let delivered =
                    deliver(&client, &worker_cfg, msg.status, &msg.key, &msg.summary).await;
                if msg.status == "firing" && !delivered {
                    // Allow retry after failure instead of suppressing for the entire cooldown.
                    let mut guard = worker_inner.lock().await;
                    guard.last_sent.remove(&msg.key);
                }
            }
        });

        Ok(Self { cfg, inner, tx })
    }

    pub async fn notify_fault(&self, key: &str, summary: &str) {
        let should_send = {
            let mut guard = self.inner.lock().await;
            guard.active_faults.insert(key.to_string());
            let cooldown = Duration::from_secs(self.cfg.cooldown_secs);
            match guard.last_sent.get(key) {
                Some(prev) if prev.elapsed() < cooldown => false,
                _ => {
                    guard.last_sent.insert(key.to_string(), Instant::now());
                    true
                }
            }
        };

        if should_send {
            warn!(alert_key = %key, %summary, "firing supervisor fault alert");
            self.enqueue("firing", key, summary);
        }
    }

    pub async fn notify_resolved(&self, key: &str, summary: &str) {
        let was_active = {
            let mut guard = self.inner.lock().await;
            let removed = guard.active_faults.remove(key);
            if removed {
                guard.last_sent.remove(key);
            }
            removed
        };

        if was_active {
            info!(alert_key = %key, %summary, "firing supervisor resolved alert");
            self.enqueue("resolved", key, summary);
        }
    }

    fn enqueue(&self, status: &'static str, key: &str, summary: &str) {
        let msg = QueuedAlert {
            status,
            key: key.to_string(),
            summary: summary.to_string(),
        };
        if self.tx.try_send(msg).is_err() {
            warn!(alert_key = %key, %status, "alert dispatch queue full; dropping alert");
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
