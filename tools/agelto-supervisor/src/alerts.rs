use std::collections::{HashMap, HashSet};
use std::sync::Arc;
use std::time::{Duration, Instant};

use serde::Serialize;
use tokio::sync::Mutex;
use tracing::{error, info, warn};

use crate::config::AlertsConfig;
use crate::state::now_epoch_ms;

#[derive(Clone)]
pub struct AlertManager {
    cfg: AlertsConfig,
    client: reqwest::Client,
    inner: Arc<Mutex<AlertState>>,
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

impl AlertManager {
    pub fn new(cfg: AlertsConfig) -> anyhow::Result<Self> {
        let client = reqwest::Client::builder()
            .timeout(Duration::from_millis(cfg.timeout_ms.max(100)))
            .build()?;
        Ok(Self {
            cfg,
            client,
            inner: Arc::new(Mutex::new(AlertState::default())),
        })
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
            self.dispatch("firing", key, summary).await;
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
            self.dispatch("resolved", key, summary).await;
        }
    }

    async fn dispatch(&self, status: &str, key: &str, summary: &str) {
        if let Some(url) = &self.cfg.webhook_url {
            let payload = WebhookPayload {
                status,
                key,
                summary,
                ts_ms: now_epoch_ms(),
            };
            if let Err(err) = self.client.post(url).json(&payload).send().await {
                error!(alert_key = %key, error = %err, "failed to deliver alert webhook");
            }
        }

        if let (Some(token_env), Some(chat_id)) = (
            &self.cfg.telegram_bot_token_env,
            &self.cfg.telegram_chat_id,
        ) && let Ok(token) = std::env::var(token_env)
        {
            let token = token.trim();
            if !token.is_empty() {
                let prefix = if status == "resolved" {
                    "[RESOLVED]"
                } else {
                    "[ALERT]"
                };
                let text = format!("{prefix} {key}: {summary}");
                let url = format!("https://api.telegram.org/bot{token}/sendMessage");
                let body = serde_json::json!({
                    "chat_id": chat_id,
                    "text": text,
                });
                if let Err(err) = self.client.post(&url).json(&body).send().await {
                    error!(alert_key = %key, error = %err, "failed to deliver Telegram alert");
                }
            }
        }
    }
}
