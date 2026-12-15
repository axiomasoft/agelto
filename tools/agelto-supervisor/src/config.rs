use std::collections::{BTreeMap, HashSet};
use std::fs;
use std::path::{Path, PathBuf};

use anyhow::{Context, bail};
use serde::{Deserialize, Serialize};

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct Config {
    #[serde(default)]
    pub supervisor: SupervisorConfig,
    #[serde(default)]
    pub services: Vec<ServiceConfig>,
    #[serde(default)]
    pub heartbeats: Vec<HeartbeatConfig>,
    #[serde(default)]
    pub checks: Vec<CheckConfig>,
    #[serde(default)]
    pub alerts: AlertsConfig,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct HeartbeatConfig {
    pub name: String,
    #[serde(default)]
    pub service_name: Option<String>,
    #[serde(default = "default_true")]
    pub critical: bool,
    pub expiry_secs: u64,
    #[serde(default)]
    pub startup_grace_secs: Option<u64>,
}

impl HeartbeatConfig {
    pub fn display_name(&self) -> &str {
        self.service_name
            .as_deref()
            .map(str::trim)
            .filter(|s| !s.is_empty())
            .unwrap_or(&self.name)
    }
}

#[derive(Debug, Clone, Deserialize, Serialize)]
#[serde(default)]
pub struct SupervisorConfig {
    pub listen_addr: String,
    pub socket_path: PathBuf,
    pub max_concurrent_rotations: usize,
    pub rss_poll_ms: u64,
}

impl Default for SupervisorConfig {
    fn default() -> Self {
        Self {
            listen_addr: "127.0.0.1:9191".to_string(),
            socket_path: PathBuf::from("/tmp/agelto-supervisor/supervisor.sock"),
            max_concurrent_rotations: 1,
            rss_poll_ms: 2000,
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Deserialize, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ReadyMode {
    #[default]
    Datagram,
    Process,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct ServiceConfig {
    pub name: String,
    pub command: Vec<String>,
    #[serde(default)]
    pub working_dir: Option<PathBuf>,
    #[serde(default)]
    pub env: BTreeMap<String, String>,
    #[serde(default = "default_true")]
    pub critical: bool,
    #[serde(default)]
    pub ready_mode: ReadyMode,
    #[serde(default = "default_ready_timeout_ms")]
    pub ready_timeout_ms: u64,
    #[serde(default = "default_ready_min_uptime_ms")]
    pub ready_min_uptime_ms: u64,
    #[serde(default)]
    pub max_runtime_secs: Option<u64>,
    #[serde(default = "default_runtime_jitter_pct")]
    pub runtime_jitter_pct: u8,
    #[serde(default)]
    pub max_rss_mb: Option<u64>,
    #[serde(default)]
    pub stall_timeout_secs: Option<u64>,
    #[serde(default = "default_stop_grace_ms")]
    pub stop_grace_ms: u64,
    #[serde(default = "default_backoff_min_ms")]
    pub backoff_min_ms: u64,
    #[serde(default = "default_backoff_max_ms")]
    pub backoff_max_ms: u64,
    #[serde(default = "default_stable_secs")]
    pub stable_secs: u64,
    #[serde(default = "default_rotation_failure_cooldown_secs")]
    pub rotation_failure_cooldown_secs: u64,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct CheckConfig {
    pub name: String,
    #[serde(default)]
    pub critical: bool,
    #[serde(default = "default_check_interval_secs")]
    pub interval_secs: u64,
    #[serde(default = "default_timeout_ms")]
    pub timeout_ms: u64,
    #[serde(flatten)]
    pub kind: CheckKind,
}

#[derive(Debug, Clone, Deserialize, Serialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum CheckKind {
    Http {
        url: String,
        #[serde(default = "default_expected_status")]
        expected_status: u16,
    },
    Command {
        command: Vec<String>,
        #[serde(default)]
        working_dir: Option<PathBuf>,
        #[serde(default = "default_true")]
        parse_json: bool,
    },
    Disk {
        path: PathBuf,
        min_free_percent: f64,
    },
}

#[derive(Debug, Clone, Deserialize, Serialize)]
#[serde(default)]
pub struct AlertsConfig {
    pub webhook_url: Option<String>,
    pub telegram_bot_token_env: Option<String>,
    pub telegram_chat_id: Option<String>,
    pub cooldown_secs: u64,
    pub timeout_ms: u64,
}

impl Default for AlertsConfig {
    fn default() -> Self {
        Self {
            webhook_url: None,
            telegram_bot_token_env: None,
            telegram_chat_id: None,
            cooldown_secs: 300,
            timeout_ms: 5000,
        }
    }
}

fn default_true() -> bool {
    true
}
fn default_ready_timeout_ms() -> u64 {
    15_000
}
fn default_ready_min_uptime_ms() -> u64 {
    500
}
fn default_runtime_jitter_pct() -> u8 {
    15
}
fn default_stop_grace_ms() -> u64 {
    15_000
}
fn default_backoff_min_ms() -> u64 {
    500
}
fn default_backoff_max_ms() -> u64 {
    30_000
}
fn default_stable_secs() -> u64 {
    30
}
fn default_rotation_failure_cooldown_secs() -> u64 {
    30
}
fn default_check_interval_secs() -> u64 {
    30
}
fn default_timeout_ms() -> u64 {
    5_000
}
fn default_expected_status() -> u16 {
    200
}

impl Config {
    pub fn from_file(path: &Path) -> anyhow::Result<Self> {
        let raw = fs::read_to_string(path)
            .with_context(|| format!("failed to read config {}", path.display()))?;
        let mut cfg: Self = toml::from_str(&raw)
            .with_context(|| format!("failed to parse TOML config {}", path.display()))?;
        if let Ok(sock) = std::env::var("AGELTO_SUPERVISOR_SOCK") {
            let trimmed = sock.trim();
            if !trimmed.is_empty() {
                cfg.supervisor.socket_path = PathBuf::from(trimmed);
            }
        }
        cfg.validate()?;
        Ok(cfg)
    }

    pub fn validate(&self) -> anyhow::Result<()> {
        if self.supervisor.listen_addr.trim().is_empty() {
            bail!("supervisor.listen_addr must not be empty");
        }
        self.supervisor
            .listen_addr
            .parse::<std::net::SocketAddr>()
            .with_context(|| {
                format!(
                    "supervisor.listen_addr '{}' must be a valid host:port SocketAddr",
                    self.supervisor.listen_addr
                )
            })?;
        if self.supervisor.socket_path.as_os_str().is_empty() {
            bail!("supervisor.socket_path must not be empty");
        }
        let normalized_sock = normalize_lexical(&self.supervisor.socket_path);
        if matches!(
            normalized_sock.to_str(),
            Some("/tmp" | "/run" | "/var/run" | "/")
        ) {
            bail!(
                "supervisor.socket_path '{}' must point to a socket file inside a dedicated subdirectory",
                self.supervisor.socket_path.display()
            );
        }
        if let Some(parent) = normalized_sock.parent()
            && matches!(parent.to_str(), Some("/tmp" | "/run" | "/var/run" | "/"))
        {
            bail!(
                "supervisor.socket_path '{}' must reside in a dedicated subdirectory, not '{}'",
                self.supervisor.socket_path.display(),
                parent.display()
            );
        }
        if self.supervisor.max_concurrent_rotations < 1 {
            bail!("supervisor.max_concurrent_rotations must be >= 1");
        }
        if self.supervisor.rss_poll_ms < 50 {
            bail!("supervisor.rss_poll_ms must be >= 50");
        }
        if let Some(url) = &self.alerts.webhook_url
            && !url.starts_with("http://")
            && !url.starts_with("https://")
        {
            bail!("alerts.webhook_url must start with http:// or https://");
        }

        let mut service_names = HashSet::new();
        for svc in &self.services {
            if svc.name.trim().is_empty() {
                bail!("service.name must not be empty");
            }
            if !service_names.insert(svc.name.clone()) {
                bail!("duplicate service.name '{}'", svc.name);
            }
            if svc.command.is_empty() || svc.command[0].trim().is_empty() {
                bail!("service '{}' command must be non-empty", svc.name);
            }
            if svc.ready_timeout_ms == 0 {
                bail!("service '{}' ready_timeout_ms must be > 0", svc.name);
            }
            if svc.ready_min_uptime_ms == 0 {
                bail!("service '{}' ready_min_uptime_ms must be > 0", svc.name);
            }
            if svc.stop_grace_ms == 0 {
                bail!("service '{}' stop_grace_ms must be > 0", svc.name);
            }
            if svc.runtime_jitter_pct > 50 {
                bail!("service '{}' runtime_jitter_pct must be <= 50", svc.name);
            }
            if svc.backoff_min_ms == 0 || svc.backoff_max_ms < svc.backoff_min_ms {
                bail!(
                    "service '{}' backoff_min_ms/backoff_max_ms are invalid",
                    svc.name
                );
            }
            if let Some(secs) = svc.max_runtime_secs
                && secs == 0
            {
                bail!("service '{}' max_runtime_secs must be > 0", svc.name);
            }
            if let Some(mb) = svc.max_rss_mb
                && mb == 0
            {
                bail!("service '{}' max_rss_mb must be > 0", svc.name);
            }
            if let Some(stall) = svc.stall_timeout_secs
                && stall == 0
            {
                bail!("service '{}' stall_timeout_secs must be > 0", svc.name);
            }
        }

        let mut heartbeat_names = HashSet::new();
        for hb in &self.heartbeats {
            if hb.name.trim().is_empty() {
                bail!("heartbeat.name must not be empty");
            }
            if !heartbeat_names.insert(hb.name.clone()) || service_names.contains(&hb.name) {
                bail!("duplicate service/heartbeat route '{}'", hb.name);
            }
            let display = hb.display_name().to_string();
            if display != hb.name
                && (!heartbeat_names.insert(display.clone()) || service_names.contains(&display))
            {
                bail!("duplicate service/heartbeat name '{}'", display);
            }
            if hb.expiry_secs == 0 {
                bail!("heartbeat '{}' expiry_secs must be > 0", hb.name);
            }
            if let Some(grace) = hb.startup_grace_secs
                && grace == 0
            {
                bail!("heartbeat '{}' startup_grace_secs must be > 0", hb.name);
            }
        }

        let mut check_names = HashSet::new();
        for chk in &self.checks {
            if chk.name.trim().is_empty() {
                bail!("check.name must not be empty");
            }
            if !check_names.insert(chk.name.clone()) {
                bail!("duplicate check.name '{}'", chk.name);
            }
            if chk.interval_secs == 0 {
                bail!("check '{}' interval_secs must be >= 1", chk.name);
            }
            if chk.timeout_ms == 0 {
                bail!("check '{}' timeout_ms must be > 0", chk.name);
            }
            match &chk.kind {
                CheckKind::Http { url, .. } => {
                    if !url.starts_with("http://") && !url.starts_with("https://") {
                        bail!(
                            "check '{}' http url must start with http:// or https://",
                            chk.name
                        );
                    }
                }
                CheckKind::Command { command, .. } => {
                    if command.is_empty() || command[0].trim().is_empty() {
                        bail!("check '{}' command must be non-empty", chk.name);
                    }
                }
                CheckKind::Disk {
                    min_free_percent, ..
                } => {
                    if !(*min_free_percent > 0.0 && *min_free_percent < 100.0) {
                        bail!(
                            "check '{}' min_free_percent must be between 0 and 100",
                            chk.name
                        );
                    }
                }
            }
        }

        Ok(())
    }
}

pub(crate) fn normalize_lexical(path: &Path) -> PathBuf {
    use std::path::Component;

    let mut stack: Vec<Component<'_>> = Vec::new();
    for comp in path.components() {
        match comp {
            Component::CurDir => {}
            Component::ParentDir => match stack.last() {
                Some(Component::Normal(_)) => {
                    stack.pop();
                }
                Some(Component::RootDir | Component::Prefix(_)) => {}
                _ => stack.push(comp),
            },
            Component::RootDir | Component::Prefix(_) | Component::Normal(_) => {
                stack.push(comp);
            }
        }
    }

    if stack.is_empty() {
        PathBuf::from(".")
    } else {
        stack.into_iter().collect()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn socket_path_validation_normalizes_dot_and_parent_segments() {
        let mut cfg = Config {
            supervisor: SupervisorConfig::default(),
            services: vec![],
            heartbeats: vec![],
            checks: vec![],
            alerts: AlertsConfig::default(),
        };

        for bad in [
            "/tmp/sup.sock",
            "/tmp/x/../sup.sock",
            "/tmp/./sup.sock",
            "/tmp/a/b/../../sup.sock",
            "/var/run/sub/../sup.sock",
            "/run/sub/../sup.sock",
            "/tmp/../sup.sock",
            "/tmp/x/..",
        ] {
            cfg.supervisor.socket_path = PathBuf::from(bad);
            assert!(
                cfg.validate().is_err(),
                "expected socket_path '{bad}' to be rejected"
            );
        }

        cfg.supervisor.socket_path = PathBuf::from("/tmp/agelto-supervisor/sub/../sup.sock");
        assert!(cfg.validate().is_ok());
    }
}
