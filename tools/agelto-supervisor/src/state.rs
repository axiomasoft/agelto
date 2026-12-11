use std::collections::BTreeMap;
use std::fmt::Write as _;
use std::sync::Arc;
use std::time::{Instant, SystemTime, UNIX_EPOCH};

use serde::Serialize;
use serde_json::Value;
use tokio::sync::RwLock;

use crate::config::Config;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ServiceHealth {
    Starting,
    Healthy,
    Degraded,
    Down,
}

#[derive(Debug, Clone, Serialize)]
pub struct ServiceStatus {
    pub name: String,
    pub critical: bool,
    pub health: ServiceHealth,
    pub active_pid: Option<u32>,
    pub rss_bytes: u64,
    pub uptime_secs: u64,
    pub last_event: Option<String>,
    pub last_error_code: Option<String>,
    pub last_progress_epoch_ms: Option<u64>,
    pub restarts_total: u64,
    pub rotations_total: u64,
    pub rotation_failures_total: u64,
    pub stalls_total: u64,
}

#[derive(Debug, Clone, Serialize)]
pub struct CheckStatus {
    pub name: String,
    pub critical: bool,
    pub ok: Option<bool>,
    pub duration_ms: u64,
    pub last_checked_epoch_ms: Option<u64>,
    pub last_error: Option<String>,
    pub details: Option<Value>,
}

#[derive(Debug, Serialize)]
pub struct HealthSnapshot {
    pub ready: bool,
    pub uptime_secs: u64,
    pub services: BTreeMap<String, ServiceStatus>,
    pub checks: BTreeMap<String, CheckStatus>,
}

#[derive(Debug)]
pub struct SupervisorState {
    pub started_at: Instant,
    pub services: BTreeMap<String, ServiceStatus>,
    pub checks: BTreeMap<String, CheckStatus>,
}

pub type SharedState = Arc<RwLock<SupervisorState>>;

impl SupervisorState {
    pub fn from_config(cfg: &Config) -> SharedState {
        let mut services = BTreeMap::new();
        for svc in &cfg.services {
            services.insert(
                svc.name.clone(),
                ServiceStatus {
                    name: svc.name.clone(),
                    critical: svc.critical,
                    health: ServiceHealth::Starting,
                    active_pid: None,
                    rss_bytes: 0,
                    uptime_secs: 0,
                    last_event: None,
                    last_error_code: None,
                    last_progress_epoch_ms: None,
                    restarts_total: 0,
                    rotations_total: 0,
                    rotation_failures_total: 0,
                    stalls_total: 0,
                },
            );
        }
        for hb in &cfg.heartbeats {
            let display_name = hb.display_name().to_string();
            services.insert(
                display_name.clone(),
                ServiceStatus {
                    name: display_name,
                    critical: hb.critical,
                    health: ServiceHealth::Starting,
                    active_pid: None,
                    rss_bytes: 0,
                    uptime_secs: 0,
                    last_event: None,
                    last_error_code: None,
                    last_progress_epoch_ms: None,
                    restarts_total: 0,
                    rotations_total: 0,
                    rotation_failures_total: 0,
                    stalls_total: 0,
                },
            );
        }
        let mut checks = BTreeMap::new();
        for chk in &cfg.checks {
            checks.insert(
                chk.name.clone(),
                CheckStatus {
                    name: chk.name.clone(),
                    critical: chk.critical,
                    ok: None,
                    duration_ms: 0,
                    last_checked_epoch_ms: None,
                    last_error: None,
                    details: None,
                },
            );
        }
        Arc::new(RwLock::new(Self {
            started_at: Instant::now(),
            services,
            checks,
        }))
    }

    pub fn is_ready(&self) -> bool {
        let services_ok = self.services.values().all(|svc| {
            if !svc.critical {
                return true;
            }
            matches!(svc.health, ServiceHealth::Healthy | ServiceHealth::Degraded)
        });
        let checks_ok = self.checks.values().all(|chk| {
            if !chk.critical {
                return true;
            }
            chk.ok == Some(true)
        });
        services_ok && checks_ok
    }

    pub fn snapshot(&self) -> HealthSnapshot {
        HealthSnapshot {
            ready: self.is_ready(),
            uptime_secs: self.started_at.elapsed().as_secs(),
            services: self.services.clone(),
            checks: self.checks.clone(),
        }
    }

    pub fn render_prometheus(&self) -> String {
        let mut out = String::with_capacity(2048);

        let _ = writeln!(
            out,
            "# HELP agelto_supervisor_ready Whether critical supervised services and checks are ready (1=ready, 0=not ready)"
        );
        let _ = writeln!(out, "# TYPE agelto_supervisor_ready gauge");
        let _ = writeln!(out, "agelto_supervisor_ready {}", u8::from(self.is_ready()));

        let _ = writeln!(
            out,
            "# HELP agelto_supervisor_uptime_seconds Supervisor uptime in seconds"
        );
        let _ = writeln!(out, "# TYPE agelto_supervisor_uptime_seconds counter");
        let _ = writeln!(
            out,
            "agelto_supervisor_uptime_seconds {}",
            self.started_at.elapsed().as_secs()
        );

        let _ = writeln!(out, "# TYPE agelto_supervisor_service_up gauge");
        let _ = writeln!(out, "# TYPE agelto_supervisor_service_degraded gauge");
        let _ = writeln!(out, "# TYPE agelto_supervisor_service_rss_bytes gauge");
        let _ = writeln!(out, "# TYPE agelto_supervisor_service_uptime_seconds gauge");
        let _ = writeln!(
            out,
            "# TYPE agelto_supervisor_service_restarts_total counter"
        );
        let _ = writeln!(
            out,
            "# TYPE agelto_supervisor_service_rotations_total counter"
        );
        let _ = writeln!(
            out,
            "# TYPE agelto_supervisor_service_rotation_failures_total counter"
        );
        let _ = writeln!(out, "# TYPE agelto_supervisor_service_stalls_total counter");

        for svc in self.services.values() {
            let lbl = escape_label(&svc.name);
            let up = u8::from(matches!(
                svc.health,
                ServiceHealth::Healthy | ServiceHealth::Degraded
            ));
            let degraded = u8::from(svc.health == ServiceHealth::Degraded);
            let _ = writeln!(
                out,
                "agelto_supervisor_service_up{{service=\"{lbl}\"}} {up}"
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_degraded{{service=\"{lbl}\"}} {degraded}"
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_rss_bytes{{service=\"{lbl}\"}} {}",
                svc.rss_bytes
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_uptime_seconds{{service=\"{lbl}\"}} {}",
                svc.uptime_secs
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_restarts_total{{service=\"{lbl}\"}} {}",
                svc.restarts_total
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_rotations_total{{service=\"{lbl}\"}} {}",
                svc.rotations_total
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_rotation_failures_total{{service=\"{lbl}\"}} {}",
                svc.rotation_failures_total
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_service_stalls_total{{service=\"{lbl}\"}} {}",
                svc.stalls_total
            );
        }

        let _ = writeln!(out, "# TYPE agelto_supervisor_check_ok gauge");
        let _ = writeln!(out, "# TYPE agelto_supervisor_check_duration_ms gauge");
        for chk in self.checks.values() {
            let lbl = escape_label(&chk.name);
            let ok_val = match chk.ok {
                Some(true) => 1,
                Some(false) | None => 0,
            };
            let _ = writeln!(
                out,
                "agelto_supervisor_check_ok{{check=\"{lbl}\"}} {ok_val}"
            );
            let _ = writeln!(
                out,
                "agelto_supervisor_check_duration_ms{{check=\"{lbl}\"}} {}",
                chk.duration_ms
            );
        }

        out
    }
}

pub fn now_epoch_ms() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_millis() as u64)
        .unwrap_or(0)
}

fn escape_label(value: &str) -> String {
    let mut out = String::with_capacity(value.len());
    for ch in value.chars() {
        match ch {
            '\\' => out.push_str("\\\\"),
            '"' => out.push_str("\\\""),
            '\n' => out.push_str("\\n"),
            _ => out.push(ch),
        }
    }
    out
}
