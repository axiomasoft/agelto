//! Эталонные Rust-типы для Фазы 2 (axiomasoft/agenthub).
//! Справочный файл в plan/examples — ориентир для crates/agenthub-core и agenthub-server.

use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use uuid::Uuid;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum FailoverPolicy {
    /// Строгий pin: никогда не менять аккаунт и не уходить в платный HTTP-фолбэк.
    None,
    /// Перебор допустимых аккаунтов внутри CLI-пула (с проверкой EligibilityMatrix).
    Pool,
    /// CLI-пул, затем платный HTTP только при явном allow_paid_fallback && allow_external_egress.
    PoolThenHttp,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum SchemaMode {
    NativeFile,
    NativeInline,
    PostValidate,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct TargetRequest {
    pub account_id: Option<Uuid>,
    pub route_id: Option<String>,
    pub pool_id: Option<String>,
    pub model: String,
    pub reasoning_effort: Option<String>,
    #[serde(default = "default_failover_none")]
    pub failover_policy: FailoverPolicy,
}

fn default_failover_none() -> FailoverPolicy {
    FailoverPolicy::None
}

impl TargetRequest {
    /// Гарантирует, что задано ровно одно из account_id / route_id / pool_id.
    pub fn validate_selector(&self) -> Result<(), &'static str> {
        let count = usize::from(self.account_id.is_some())
            + usize::from(self.route_id.is_some())
            + usize::from(self.pool_id.is_some());
        if count != 1 {
            return Err("exactly one of account_id, route_id, or pool_id must be specified");
        }
        if self.account_id.is_some() && self.failover_policy != FailoverPolicy::None {
            return Err("explicit account_id requires failover_policy=none");
        }
        Ok(())
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct JobAttachmentRef {
    pub file_id: Uuid,
    #[serde(default = "default_attachment_role")]
    pub role: String,
}

fn default_attachment_role() -> String {
    "document".to_owned()
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CatalogTargetDto {
    pub account_id: Uuid,
    pub kind: String, // "cli" | "api"
    pub provider: String,
    pub label: String,
    pub model_id: String,
    pub display_name: String,
    pub allowed_efforts: Vec<String>,
    pub default_effort: Option<String>,
    pub capabilities: Value,
    pub pricing: Option<Value>,
    pub quota_group: String,
    pub billing_mode: String, // "subscription_quota" | "metered_api"
    pub availability: String, // "ready" | "cooldown" | "auth_expired" | "disabled" | "busy"
    pub cooldown_until: Option<DateTime<Utc>>,
}
