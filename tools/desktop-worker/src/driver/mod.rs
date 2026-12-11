pub mod cdp_pipe;
pub mod chips;
pub mod chromium_cdp;
pub mod yandex_mv3;

use anyhow::{Result, bail};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::HashMap;
use std::fmt;
use std::future::Future;
use std::path::{Path, PathBuf};
use std::pin::Pin;
use std::str::FromStr;
use std::sync::Arc;
use tokio_util::sync::CancellationToken;

use self::chips::ChipsCookieJar;

pub type BoxFuture<'a, T> = Pin<Box<dyn Future<Output = T> + Send + 'a>>;

/// Supported browser execution drivers behind the unified `BrowserDriver` trait.
/// Adding a new browser backend only requires adding a variant here and registering
/// its `BrowserDriver` implementation in `DriverRegistry`.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Default, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum DriverKind {
    #[default]
    YandexMv3,
    ChromiumCdp,
}

impl DriverKind {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::YandexMv3 => "yandex_mv3",
            Self::ChromiumCdp => "chromium_cdp",
        }
    }

    pub fn from_env_or_default() -> Self {
        std::env::var("AGELTO_BROWSER_DRIVER")
            .ok()
            .and_then(|raw| raw.parse::<Self>().ok())
            .unwrap_or_default()
    }
}

impl fmt::Display for DriverKind {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.as_str())
    }
}

impl FromStr for DriverKind {
    type Err = anyhow::Error;

    fn from_str(raw: &str) -> Result<Self> {
        match raw.trim().to_ascii_lowercase().as_str() {
            "yandex_mv3" | "yandex" | "mv3" => Ok(Self::YandexMv3),
            "chromium_cdp" | "chromium" | "cdp" => Ok(Self::ChromiumCdp),
            other => bail!(
                "unsupported browser driver '{other}'; expected 'yandex_mv3' or 'chromium_cdp'"
            ),
        }
    }
}

/// Profile context passed from the core daemon into driver lifecycle methods.
#[derive(Debug, Clone)]
pub struct DriverProfileContext {
    pub db_path: PathBuf,
    pub profile: String,
    pub managed: bool,
}

/// Live health snapshot reported by a driver for a single profile.
#[derive(Debug, Clone)]
#[allow(dead_code)]
pub struct DriverProfileHealth {
    pub driver_kind: DriverKind,
    pub running: bool,
    pub connected: bool,
    pub pid: Option<u32>,
    pub detail: Option<String>,
}

/// Outcome of applying a profile's desired proxy/mode state on a driver.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum ProxyApplyOutcome {
    /// Driver applied the proxy/mode immediately inside the daemon (no extension round-trip).
    AppliedImmediately {
        apply_status: String,
        apply_error: Option<String>,
    },
    /// Driver delegates proxy acknowledgement to an out-of-band browser extension (`sync.sock`).
    DeferredToExtension,
}

/// Download/fetch job passed from the core daemon to a driver.
#[derive(Debug, Clone)]
#[allow(dead_code)]
pub struct DriverDownloadRequest {
    pub job_id: String,
    pub profile: String,
    pub task_kind: String,
    pub source_url: String,
    pub referer_url: Option<String>,
    pub expected_filename: Option<String>,
    pub max_bytes: u64,
    pub proxy_mode: String,
    pub local_proxy_port: Option<u16>,
    pub proxy_generation: Option<String>,
    pub staging_dir: PathBuf,
    pub cancel: CancellationToken,
}

/// File staged on disk by a driver, ready for the daemon's common upload pipeline.
#[derive(Debug, Clone)]
pub struct DriverStagedDownload {
    pub staging_path: PathBuf,
    pub sha256: String,
    pub size_bytes: u64,
    pub filename: Option<String>,
    pub content_type: Option<String>,
    pub transfer_mode: String,
    pub exported_cookies: Option<ChipsCookieJar>,
    pub exported_domain: Option<String>,
    pub exported_user_agent: Option<String>,
}

/// Result of invoking `BrowserDriver::execute_download`.
#[derive(Debug, Clone)]
pub enum DriverDownloadOutcome {
    /// Driver produced a verified local staging file ready for `/downloads/{id}/upload`.
    Staged(Box<DriverStagedDownload>),
    /// Driver delegates execution to an attached browser extension (`download_poll` / `ingest.rs`).
    DeferredToExtension,
}

/// Card capture job passed from the core daemon to a driver.
#[derive(Debug, Clone)]
#[allow(dead_code)]
pub struct DriverCardCaptureRequest {
    pub work: String,
    pub url: String,
    pub profile: String,
    pub proxy_mode: String,
    pub local_proxy_port: Option<u16>,
    pub cancel: CancellationToken,
}

/// Result of invoking `BrowserDriver::capture_card`.
#[derive(Debug, Clone)]
pub enum DriverCardCaptureOutcome {
    /// Driver navigated to the card URL and parsed `eis.common_info_fields.v1` JSON.
    Captured {
        card: Value,
        exported_cookies: Option<ChipsCookieJar>,
        exported_domain: Option<String>,
        exported_user_agent: Option<String>,
    },
    /// Driver delegates card capture to an attached browser extension.
    DeferredToExtension,
}

/// Unified browser backend interface implemented by every supported browser method.
pub trait BrowserDriver: Send + Sync {
    fn kind(&self) -> DriverKind;

    /// Whether this driver relies on an external MV3 extension + Native Messaging host.
    fn requires_mv3_extension(&self) -> bool;

    /// Ensure profile directories / preferences / local host files exist on disk.
    #[allow(dead_code)]
    fn provision_profile<'a>(
        &'a self,
        ctx: &'a DriverProfileContext,
    ) -> BoxFuture<'a, Result<Value>>;

    /// Start the managed browser or virtual profile instance (idempotent).
    fn start_profile<'a>(
        &'a self,
        ctx: &'a DriverProfileContext,
        local_proxy: std::result::Result<Option<u16>, String>,
        max_open: usize,
    ) -> BoxFuture<'a, Result<Value>>;

    /// Stop a managed profile instance (idempotent).
    fn stop_profile<'a>(
        &'a self,
        db_path: &'a Path,
        profile: &'a str,
    ) -> BoxFuture<'a, Result<Value>>;

    /// Inspect current process/session readiness of a profile.
    fn inspect_profile<'a>(
        &'a self,
        db_path: &'a Path,
        profile: &'a str,
    ) -> BoxFuture<'a, DriverProfileHealth>;

    /// Apply desired proxy state (loopback forwarder port / direct / blocked) to the profile.
    fn apply_proxy_state<'a>(
        &'a self,
        profile: &'a str,
        generation: &'a str,
        mode: &'a str,
        local_proxy_port: Option<u16>,
    ) -> BoxFuture<'a, Result<ProxyApplyOutcome>>;

    /// Execute a download/fetch job (or defer to the MV3 extension loop).
    fn execute_download<'a>(
        &'a self,
        req: DriverDownloadRequest,
    ) -> BoxFuture<'a, Result<DriverDownloadOutcome>>;

    /// Capture and parse a procurement card page (or defer to the MV3 extension loop).
    fn capture_card<'a>(
        &'a self,
        req: DriverCardCaptureRequest,
    ) -> BoxFuture<'a, Result<DriverCardCaptureOutcome>>;

    /// Driver-specific readiness diagnostics for `agelto-desktop-worker doctor`.
    fn doctor_checks<'a>(&'a self, db_path: &'a Path) -> BoxFuture<'a, Value>;

    /// Graceful shutdown hook when the daemon exits.
    fn shutdown<'a>(&'a self) -> BoxFuture<'a, ()> {
        Box::pin(async {})
    }
}

/// Registry holding all configured browser drivers for simultaneous multi-driver operation.
pub struct DriverRegistry {
    default_kind: DriverKind,
    drivers: HashMap<DriverKind, Arc<dyn BrowserDriver>>,
}

impl DriverRegistry {
    pub fn new(default_kind: DriverKind) -> Self {
        Self {
            default_kind,
            drivers: HashMap::new(),
        }
    }

    pub fn register(&mut self, driver: Arc<dyn BrowserDriver>) {
        self.drivers.insert(driver.kind(), driver);
    }

    pub fn default_kind(&self) -> DriverKind {
        self.default_kind
    }

    #[allow(dead_code)]
    pub fn get(&self, kind: DriverKind) -> Option<Arc<dyn BrowserDriver>> {
        self.drivers.get(&kind).cloned()
    }

    pub fn resolve(&self, requested: Option<DriverKind>) -> Arc<dyn BrowserDriver> {
        let kind = requested.unwrap_or(self.default_kind);
        self.drivers
            .get(&kind)
            .or_else(|| self.drivers.get(&self.default_kind))
            .expect("DriverRegistry must have at least the default driver registered")
            .clone()
    }

    pub async fn shutdown_all(&self) {
        for driver in self.drivers.values() {
            driver.shutdown().await;
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn driver_kind_roundtrip_and_aliases() {
        assert_eq!(DriverKind::YandexMv3.as_str(), "yandex_mv3");
        assert_eq!(DriverKind::ChromiumCdp.as_str(), "chromium_cdp");
        assert_eq!(
            "yandex_mv3".parse::<DriverKind>().unwrap(),
            DriverKind::YandexMv3
        );
        assert_eq!(
            "chromium_cdp".parse::<DriverKind>().unwrap(),
            DriverKind::ChromiumCdp
        );
        assert_eq!(
            "cdp".parse::<DriverKind>().unwrap(),
            DriverKind::ChromiumCdp
        );
        assert!("unknown_driver".parse::<DriverKind>().is_err());
    }
}
