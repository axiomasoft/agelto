use crate::SCHEMA;
use crate::driver::chromium_cdp::{ChromiumCdpConfig, ChromiumCdpDriver};
use crate::driver::yandex_mv3::YandexMv3Driver;
use crate::driver::{
    BrowserDriver, DriverCardCaptureOutcome, DriverCardCaptureRequest, DriverDownloadOutcome,
    DriverDownloadRequest, DriverKind, DriverProfileContext, DriverRegistry, ProxyApplyOutcome,
};
use crate::ingest::{self, ANUBIS_PREFIX_BYTES, IngestJobRegistration, IngestServer};
use crate::profiles;
use crate::proxy::{AuthFailureEvent, ProxyManager, UpstreamProxyConfig};
use crate::session_broker::{self, BrokerDownloadOutcome, SessionBrokerMode, SessionStore};
use crate::{desktop_os, local_control};
use anyhow::{Context, Result, bail, ensure};
use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use rand::TryRng as _;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use sqlx::sqlite::{SqliteConnectOptions, SqliteSynchronous};
use sqlx::{Connection, Row, SqliteConnection};
use std::collections::{HashMap, HashSet};
use std::fs::{self, File};
use std::io::Write;
use std::path::{Component, Path, PathBuf};
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::{Duration, SystemTime, UNIX_EPOCH};
use tokio::io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader};
use tokio::sync::{RwLock, Semaphore, mpsc};
use tokio_util::sync::CancellationToken;
use zeroize::Zeroizing;

const MAX_SOCKETS: usize = 32;
const SOCK_READ_TIMEOUT: Duration = Duration::from_secs(2);
const SOCK_WRITE_TIMEOUT: Duration = Duration::from_secs(5);
const MAX_RETRY_AFTER: Duration = Duration::from_secs(60);
const PUSH_RECONCILE_INTERVAL: Duration = Duration::from_secs(15);
const DEFAULT_DOWNLOAD_LEASE_SECS: u64 = 180;
const HEARTBEAT_REMAINING_THRESHOLD_MS: u64 = 60_000;
const HEARTBEAT_MIN_INTERVAL_MS: u64 = 20_000;
const DEFAULT_UPLOAD_HEARTBEAT_INTERVAL: Duration = Duration::from_secs(35);
const MIN_UPLOAD_HEARTBEAT_INTERVAL: Duration = Duration::from_secs(2);
const MAX_UPLOAD_HEARTBEAT_FAILURES: u32 = 3;

pub struct DaemonOptions {
    pub db_path: PathBuf,
    pub server_url: String,
    pub token: Zeroizing<String>,
    pub interval_ms: u64,
    pub fetch_timeout_ms: u64,
    pub bypass_list: Vec<String>,
    pub allow_insecure_http: bool,
    pub socket_path: Option<PathBuf>,
    pub once: bool,
    pub browser: PathBuf,
    pub default_driver: DriverKind,
    pub chromium_bin: Option<PathBuf>,
    pub max_open_profiles: usize,
    pub centrifugo: bool,
    pub s3_multipart: bool,
}

#[derive(Clone)]
struct LocalProxyInfo {
    port: u16,
    mode: String,
    generation: Option<String>,
}

struct ActiveDownloadJob {
    job_id: String,
    lease_attempt: u64,
    server_lease_attempt: u64,
    lease_token: String,
    source_url: String,
    referer_url: Option<String>,
    expected_filename: Option<String>,
    allowed_redirect_hosts: Vec<String>,
    max_bytes: u64,
    task_kind: String,
    allow_html: bool,
    mode: String,
    upload: Option<IngestJobRegistration>,
    relative_filename: Option<String>,
    lease_until_ms: u64,
    last_heartbeat_ms: u64,
    uploading: bool,
    upload_cancel: CancellationToken,
    bytes_sent: u64,
    observed_filename: Option<String>,
    observed_content_type: Option<String>,
}

impl ActiveDownloadJob {
    fn to_job_start_json(&self) -> Value {
        let upload_json = match &self.upload {
            Some(reg) if self.mode == "mv3_loopback" => json!({
                "endpoint": reg.endpoint,
                "bearer_token": reg.bearer_token.as_str(),
                "chunk_bytes": reg.chunk_bytes,
                "token_expires_at_ms": reg.token_expires_at_ms,
            }),
            _ => Value::Null,
        };
        let mut obj = json!({
            "v": 1,
            "type": "JOB_START",
            "job_id": self.job_id,
            "lease_attempt": self.lease_attempt,
            "lease_token": self.lease_token,
            "mode": self.mode,
            "target_url": self.source_url,
            "referer_url": self.referer_url,
            "expected_filename": self.expected_filename,
            "allowed_redirect_hosts": self.allowed_redirect_hosts,
            "max_bytes": self.max_bytes,
            "task_kind": self.task_kind,
            "allow_html": self.allow_html,
            "upload": upload_json,
        });
        if self.mode == "downloads_api"
            && let Some(rel) = &self.relative_filename
            && let Some(map) = obj.as_object_mut()
        {
            map.insert("relative_filename".to_string(), json!(rel));
        }
        obj
    }
}

#[derive(Default)]
struct DaemonSharedState {
    live_configs: HashMap<String, Value>,
    local_ports: HashMap<String, LocalProxyInfo>,
    profile_drivers: HashMap<String, DriverKind>,
    active_downloads: HashMap<String, ActiveDownloadJob>,
    pending_tier2_cleanups: HashMap<String, Vec<i64>>,
    tier2_ready_profiles: HashSet<String>,
    session_store: SessionStore,
}

struct DownloadTaskDbUpdate {
    job_id: String,
    status: &'static str,
    sha256: Option<String>,
    size_bytes: Option<i64>,
    filename: Option<String>,
    content_type: Option<String>,
    transport_tier: Option<&'static str>,
}

struct DaemonRuntime {
    shared: Arc<RwLock<DaemonSharedState>>,
    ingest: IngestServer,
    db_path: PathBuf,
    base_url: String,
    token: Zeroizing<String>,
    control_client: reqwest::Client,
    control_rpc: Option<crate::control_rpc::ControlRpc>,
    s3_multipart: bool,
    upload_client: reqwest::Client,
    upload_heartbeat_interval: Duration,
    db_tx: mpsc::UnboundedSender<DownloadTaskDbUpdate>,
    lease_seq: AtomicU64,
    drivers: Arc<DriverRegistry>,
    max_open_profiles: usize,
    profile_ops_lock: tokio::sync::Mutex<()>,
}

impl DaemonRuntime {
    fn next_lease_attempt(&self) -> u64 {
        self.lease_seq.fetch_add(1, Ordering::Relaxed)
    }

    async fn resolve_driver(&self, profile: &str) -> Arc<dyn BrowserDriver> {
        let kind = {
            let guard = self.shared.read().await;
            guard.profile_drivers.get(profile).copied()
        };
        self.drivers.resolve(kind)
    }
}

fn build_driver_registry(
    default_driver: DriverKind,
    yandex_browser: PathBuf,
    chromium_bin: Option<PathBuf>,
    db_path: &Path,
) -> Arc<DriverRegistry> {
    let mut registry = DriverRegistry::new(default_driver);
    registry.register(Arc::new(YandexMv3Driver::new(yandex_browser)));

    let mut cdp_cfg = ChromiumCdpConfig::for_db_path(db_path);
    if let Some(bin) = chromium_bin {
        cdp_cfg.binary = Some(bin);
    }
    registry.register(Arc::new(ChromiumCdpDriver::new(cdp_cfg)));

    Arc::new(registry)
}

fn generate_lease_token() -> String {
    let mut raw = [0u8; 16];
    if rand::rngs::SysRng.try_fill_bytes(&mut raw).is_ok() {
        hex::encode(raw)
    } else {
        format!("{:016x}", now_unix_ms())
    }
}

#[derive(Debug)]
struct SyncHttpError {
    msg: String,
    retry_after: Option<Duration>,
}

impl std::fmt::Display for SyncHttpError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.msg)
    }
}

impl std::error::Error for SyncHttpError {}

pub fn harden_process() {
    #[cfg(target_os = "linux")]
    unsafe {
        let _ = libc::prctl(libc::PR_SET_DUMPABLE, 0, 0, 0, 0);
    }
}

pub fn read_token_from_env(env_name: &str) -> Result<Zeroizing<String>> {
    ensure!(
        !env_name.is_empty()
            && env_name
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || b == b'_'),
        "invalid token environment variable name: {env_name:?}"
    );
    let val = std::env::var(env_name).with_context(|| {
        format!(
            "Sync token environment variable {env_name} is required (never pass tokens in argv)"
        )
    })?;
    ensure!(
        !val.trim().is_empty(),
        "Sync token environment variable {env_name} must not be empty"
    );
    Ok(Zeroizing::new(val))
}

pub fn validate_server_url(raw: &str, allow_insecure_http: bool) -> Result<String> {
    let parsed =
        reqwest::Url::parse(raw).context("Invalid server URL: expected a valid http(s) URL")?;
    ensure!(
        parsed.username().is_empty() && parsed.password().is_none(),
        "Server URL must not contain embedded credentials"
    );
    let host = parsed.host_str().unwrap_or_default().to_ascii_lowercase();
    let is_loopback = matches!(host.as_str(), "127.0.0.1" | "::1" | "[::1]" | "localhost");
    match parsed.scheme() {
        "https" => {}
        "http" if is_loopback || allow_insecure_http => {}
        _ => bail!(
            "Server URL must use https:// for non-loopback host '{host}' (pass --allow-insecure-http only for local tests)"
        ),
    }
    Ok(parsed.as_str().trim_end_matches('/').to_string())
}

/// DW-5 / 03 §3.1: strictly ban `<-loopback>` in proxy mode bypass lists so loopback ingest
/// PUT chunks and one-time Bearer tokens can never leak through an external upstream proxy.
pub fn validate_bypass_list(raw: &[String]) -> Result<Vec<String>> {
    let mut sanitized = Vec::with_capacity(raw.len());
    for entry in raw {
        let trimmed = entry.trim();
        if trimmed.is_empty() {
            continue;
        }
        for part in trimmed.split([',', ';']) {
            if part.trim().eq_ignore_ascii_case("<-loopback>") {
                bail!(
                    "Invalid --bypass rule {entry:?}: '<-loopback>' is strictly forbidden in proxy mode (would route 127.0.0.1 ingest traffic and Bearer tokens through upstream proxy)"
                );
            }
        }
        sanitized.push(trimmed.to_string());
    }
    Ok(sanitized)
}

fn sanitize_error_text(msg: &str) -> String {
    let mut out = String::with_capacity(msg.len());
    let mut rest = msg;
    while let Some(idx) = rest.to_ascii_lowercase().find("bearer ") {
        out.push_str(&rest[..idx + 7]);
        out.push_str("[redacted]");
        let after = &rest[idx + 7..];
        let skip = after
            .find(|c: char| c.is_whitespace())
            .unwrap_or(after.len());
        rest = &after[skip..];
    }
    out.push_str(rest);
    out
}

pub(crate) fn sanitize_fail_detail(msg: &str) -> String {
    let no_bearer = sanitize_error_text(msg);
    let mut out = String::with_capacity(no_bearer.len());
    let bytes = no_bearer.as_bytes();
    let mut i = 0usize;
    while i < bytes.len() {
        let rest = &no_bearer[i..];
        // Preserve http(s):// URLs intact up to whitespace/delimiter.
        if rest.len() >= 7
            && (rest[..7].eq_ignore_ascii_case("http://")
                || (rest.len() >= 8 && rest[..8].eq_ignore_ascii_case("https://")))
        {
            let end = rest
                .find(|c: char| c.is_whitespace() || matches!(c, '\'' | '"' | ')' | ']' | ','))
                .unwrap_or(rest.len());
            out.push_str(&rest[..end]);
            i += end;
            continue;
        }
        let prev_delim = i == 0
            || matches!(
                bytes[i - 1],
                b' ' | b'\t' | b'\r' | b'\n' | b'\'' | b'"' | b'(' | b'[' | b'=' | b':' | b'{'
            );
        // Strip Windows drive paths like C:\... or C:/...
        if prev_delim
            && rest.len() >= 3
            && bytes[i].is_ascii_alphabetic()
            && bytes[i + 1] == b':'
            && matches!(bytes[i + 2], b'\\' | b'/')
        {
            let end = rest
                .find(|c: char| {
                    c.is_whitespace() || matches!(c, '\'' | '"' | ')' | ']' | ',' | ';')
                })
                .unwrap_or(rest.len());
            out.push_str("[path]");
            i += end;
            continue;
        }
        // Strip Unix absolute filesystem paths like /home/... or /tmp/...
        if prev_delim
            && bytes[i] == b'/'
            && rest.len() >= 2
            && !bytes[i + 1].is_ascii_whitespace()
            && !matches!(
                bytes[i + 1],
                b'\'' | b'"' | b')' | b']' | b',' | b';' | b'/'
            )
        {
            let end = rest
                .find(|c: char| {
                    c.is_whitespace() || matches!(c, '\'' | '"' | ')' | ']' | ',' | ';')
                })
                .unwrap_or(rest.len());
            out.push_str("[path]");
            i += end;
            continue;
        }
        let ch = rest.chars().next().unwrap();
        out.push(ch);
        i += ch.len_utf8();
    }
    out.chars().take(1800).collect()
}

fn parse_retry_after(res: &reqwest::Response) -> Option<Duration> {
    let raw = res
        .headers()
        .get(reqwest::header::RETRY_AFTER)?
        .to_str()
        .ok()?;
    let secs = raw.trim().parse::<f64>().ok()?;
    if secs.is_finite() && secs > 0.0 {
        Some(Duration::from_secs_f64(secs).min(MAX_RETRY_AFTER))
    } else {
        None
    }
}

async fn read_safe_error_hint(res: reqwest::Response) -> String {
    let Ok(text) = res.text().await else {
        return String::new();
    };
    let snippet: String = text.chars().take(200).collect();
    if let Ok(parsed) = serde_json::from_str::<Value>(&snippet) {
        if let Some(err) = parsed["error"].as_str() {
            return err.chars().take(160).collect();
        }
        if let Some(msg) = parsed["message"].as_str() {
            return msg.chars().take(160).collect();
        }
    }
    sanitize_error_text(&snippet)
}

fn acquire_sync_lock(lock_path: &Path) -> Result<File> {
    if let Some(parent) = lock_path.parent() {
        desktop_os::create_private_dir(parent)?;
    }
    let mut file = desktop_os::private_open(
        fs::OpenOptions::new()
            .create(true)
            .truncate(false)
            .read(true)
            .write(true),
        lock_path,
    )?;
    desktop_os::set_permissions(lock_path, 0o600)?;
    file.try_lock().with_context(|| {
        format!(
            "Another sync daemon is already holding {}",
            lock_path.display()
        )
    })?;
    let _ = file.set_len(0);
    let _ = writeln!(file, "{}", std::process::id());
    let _ = file.flush();
    Ok(file)
}

async fn connect_db(db_path: PathBuf) -> Result<SqliteConnection> {
    if let Some(parent) = db_path.parent() {
        desktop_os::create_private_dir(parent)?;
    }
    let options = SqliteConnectOptions::new()
        .filename(db_path)
        .create_if_missing(true)
        .journal_mode(sqlx::sqlite::SqliteJournalMode::Wal)
        .busy_timeout(Duration::from_secs(10))
        .synchronous(SqliteSynchronous::Full);
    let mut db = SqliteConnection::connect_with(&options).await?;
    sqlx::raw_sql(SCHEMA).execute(&mut db).await?;
    Ok(db)
}

#[allow(clippy::too_many_arguments)]
async fn upsert_download_task_record(
    db: &mut SqliteConnection,
    job_id: &str,
    profile: &str,
    source_url: &str,
    status: &str,
    staging_path: Option<&str>,
    sha256: Option<&str>,
    size_bytes: Option<i64>,
    filename: Option<&str>,
    content_type: Option<&str>,
    transport_tier: Option<&str>,
) {
    let _ = sqlx::query(
        "INSERT INTO desktop_download_tasks(
            job_id, profile, source_url, status, staging_path, sha256,
            size_bytes, filename, content_type, transport_tier, updated_at
         ) VALUES(?,?,?,?,?,?,?,?,?,?, unixepoch())
         ON CONFLICT(job_id) DO UPDATE SET
            status=excluded.status,
            staging_path=COALESCE(excluded.staging_path, desktop_download_tasks.staging_path),
            sha256=COALESCE(excluded.sha256, desktop_download_tasks.sha256),
            size_bytes=COALESCE(excluded.size_bytes, desktop_download_tasks.size_bytes),
            filename=COALESCE(excluded.filename, desktop_download_tasks.filename),
            content_type=COALESCE(excluded.content_type, desktop_download_tasks.content_type),
            transport_tier=COALESCE(excluded.transport_tier, desktop_download_tasks.transport_tier),
            updated_at=unixepoch()",
    )
    .bind(job_id)
    .bind(profile)
    .bind(source_url)
    .bind(status)
    .bind(staging_path)
    .bind(sha256)
    .bind(size_bytes)
    .bind(filename)
    .bind(content_type)
    .bind(transport_tier)
    .execute(db)
    .await;
}

async fn flush_download_db_updates(
    db: &mut SqliteConnection,
    db_rx: &mut mpsc::UnboundedReceiver<DownloadTaskDbUpdate>,
) {
    while let Ok(upd) = db_rx.try_recv() {
        apply_download_db_update(db, &upd).await;
    }
}

async fn apply_download_db_update(db: &mut SqliteConnection, upd: &DownloadTaskDbUpdate) {
    let _ = sqlx::query(
        "UPDATE desktop_download_tasks
         SET status=?,
             sha256=COALESCE(?, sha256),
             size_bytes=COALESCE(?, size_bytes),
             filename=COALESCE(?, filename),
             content_type=COALESCE(?, content_type),
             transport_tier=COALESCE(?, transport_tier),
             updated_at=unixepoch()
         WHERE job_id=?",
    )
    .bind(upd.status)
    .bind(upd.sha256.as_deref())
    .bind(upd.size_bytes)
    .bind(upd.filename.as_deref())
    .bind(upd.content_type.as_deref())
    .bind(upd.transport_tier)
    .bind(&upd.job_id)
    .execute(db)
    .await;
}

fn spawn_local_server(
    endpoint: &Path,
    runtime: Arc<DaemonRuntime>,
    cancel: CancellationToken,
) -> Result<tokio::task::JoinHandle<()>> {
    let mut listener = local_control::Listener::bind(endpoint)?;
    let sem = Arc::new(Semaphore::new(MAX_SOCKETS));
    Ok(tokio::spawn(async move {
        loop {
            let stream = tokio::select! {
                _ = cancel.cancelled() => break,
                accepted = listener.accept() => match accepted {
                    Ok(stream) => stream,
                    Err(_) => {
                        tokio::time::sleep(Duration::from_millis(25)).await;
                        continue;
                    }
                },
            };
            let Ok(permit) = Arc::clone(&sem).try_acquire_owned() else {
                continue;
            };
            let rt = Arc::clone(&runtime);
            tokio::spawn(async move {
                let _permit = permit;
                handle_local_client(stream, rt).await;
            });
        }
    }))
}

async fn handle_local_client(stream: local_control::ServerStream, runtime: Arc<DaemonRuntime>) {
    let (read_half, mut write_half) = tokio::io::split(stream);
    let mut reader = BufReader::new(read_half).take(local_control::MAX_LINE_BYTES + 1);
    let mut line = String::new();
    let read_res = tokio::time::timeout(SOCK_READ_TIMEOUT, reader.read_line(&mut line)).await;
    let Ok(Ok(n)) = read_res else {
        return;
    };
    if n == 0 || n as u64 > local_control::MAX_LINE_BYTES {
        return;
    }

    let reply = match serde_json::from_str::<Value>(line.trim()) {
        Ok(req) => {
            if req["ping"].as_bool() == Some(true) {
                json!({
                    "ok": true,
                    "daemon": "rust",
                    "pid": std::process::id(),
                    "ingest_port": runtime.ingest.port(),
                })
            } else if let Some(profile) = req["local_proxy"].as_str() {
                let guard = runtime.shared.read().await;
                if let Some(info) = guard.local_ports.get(profile) {
                    json!({
                        "profile": profile,
                        "port": info.port,
                        "mode": info.mode,
                        "generation": info.generation,
                    })
                } else {
                    json!({
                        "profile": profile,
                        "port": Value::Null,
                        "mode": Value::Null,
                        "generation": Value::Null,
                    })
                }
            } else if let Some(profile) = req["profile"].as_str() {
                let guard = runtime.shared.read().await;
                guard
                    .live_configs
                    .get(profile)
                    .cloned()
                    .unwrap_or(Value::Null)
            } else if let Some(profile) = req["download_job"].as_str() {
                let guard = runtime.shared.read().await;
                let now_ms = now_unix_ms();
                match guard.active_downloads.get(profile) {
                    Some(job) if !job.uploading && job.lease_until_ms > now_ms => {
                        job.to_job_start_json()
                    }
                    _ => Value::Null,
                }
            } else if let Some(profile) = req["download_poll"].as_str() {
                let allow_job = req["allow_job"].as_bool().unwrap_or(false);
                let mut guard = runtime.shared.write().await;
                let now_ms = now_unix_ms();
                let download_job = if allow_job {
                    match guard.active_downloads.get(profile) {
                        Some(job) if !job.uploading && job.lease_until_ms > now_ms => {
                            job.to_job_start_json()
                        }
                        _ => Value::Null,
                    }
                } else {
                    Value::Null
                };
                let cleanups = guard
                    .pending_tier2_cleanups
                    .remove(profile)
                    .unwrap_or_default();
                json!({
                    "downloadJob": download_job,
                    "cleanupDownloadIds": cleanups,
                })
            } else if let Some(evt) = req.get("download_event") {
                handle_download_event(Arc::clone(&runtime), evt.clone()).await
            } else if let Some(sc) = req.get("session_cookies") {
                let profile = sc["profile"].as_str().unwrap_or_default();
                let domain = sc["domain"].as_str().unwrap_or("zakupki.gov.ru");
                let cookie_header = sc["cookie_header"]
                    .as_str()
                    .or_else(|| sc["cookieHeader"].as_str())
                    .unwrap_or_default()
                    .to_string();
                let user_agent = sc["user_agent"]
                    .as_str()
                    .or_else(|| sc["userAgent"].as_str())
                    .map(str::to_string);
                let expires_at = sc["expires_at"]
                    .as_u64()
                    .or_else(|| sc["expiresAt"].as_u64());
                if profile.is_empty() {
                    json!({"ok": false, "error": "missing_profile"})
                } else {
                    let mut guard = runtime.shared.write().await;
                    let proxy_gen = guard
                        .local_ports
                        .get(profile)
                        .and_then(|p| p.generation.clone());
                    let meta = guard.session_store.upsert(
                        profile,
                        domain,
                        proxy_gen,
                        cookie_header,
                        user_agent,
                        expires_at,
                    );
                    json!({"ok": true, "session": meta})
                }
            } else if req["sessions_list"].as_bool() == Some(true) {
                let guard = runtime.shared.read().await;
                let active_gens: HashMap<String, Option<String>> = guard
                    .local_ports
                    .iter()
                    .map(|(k, v)| (k.clone(), v.generation.clone()))
                    .collect();
                json!({
                    "mode": SessionBrokerMode::from_env().as_str(),
                    "ca_bundle": session_broker::locate_eis_ca_bundle().map(|p| p.display().to_string()),
                    "sessions": guard.session_store.list_metadata(&active_gens),
                })
            } else if let Some(profile) = req["profile_start"].as_str() {
                handle_profile_start(Arc::clone(&runtime), Some(profile.to_string()), false).await
            } else if req["profile_start_all"].as_bool() == Some(true) {
                handle_profile_start(Arc::clone(&runtime), None, true).await
            } else if let Some(profile) = req["profile_stop"].as_str() {
                handle_profile_stop(Arc::clone(&runtime), Some(profile.to_string()), false).await
            } else if req["profile_stop_all"].as_bool() == Some(true) {
                handle_profile_stop(Arc::clone(&runtime), None, true).await
            } else {
                Value::Null
            }
        }
        Err(_) => Value::Null,
    };

    let mut payload = serde_json::to_vec(&reply).unwrap_or_else(|_| b"null".to_vec());
    payload.push(b'\n');
    let _ = tokio::time::timeout(SOCK_WRITE_TIMEOUT, write_half.write_all(&payload)).await;
    let _ = write_half.shutdown().await;
}

async fn handle_profile_start(
    runtime: Arc<DaemonRuntime>,
    single: Option<String>,
    all: bool,
) -> Value {
    let _op_guard = runtime.profile_ops_lock.lock().await;
    let targets: Vec<(String, Option<LocalProxyInfo>)> = {
        let guard = runtime.shared.read().await;
        if all {
            let mut names: Vec<String> = guard
                .local_ports
                .iter()
                .filter(|(_, info)| matches!(info.mode.as_str(), "proxy" | "direct"))
                .map(|(k, _)| k.clone())
                .collect();
            names.sort();
            names
                .into_iter()
                .map(|n| {
                    let info = guard.local_ports.get(&n).cloned();
                    (n, info)
                })
                .collect()
        } else if let Some(name) = single {
            let info = guard.local_ports.get(&name).cloned();
            vec![(name, info)]
        } else {
            Vec::new()
        }
    };

    let mut results = Vec::new();
    for (name, info) in targets {
        let driver = runtime.resolve_driver(&name).await;
        let max_open = runtime.max_open_profiles;
        let managed = matches!(
            info.as_ref().map(|p| p.mode.as_str()),
            Some("proxy" | "blocked")
        );
        let local_proxy = match info {
            Some(ref p) if p.mode == "proxy" => Ok(Some(p.port)),
            Some(ref p) if p.mode == "direct" => Ok(None),
            Some(ref p) => Err(format!("профиль '{name}' заблокирован (mode={})", p.mode)),
            None => Ok(None),
        };
        let ctx = DriverProfileContext {
            db_path: runtime.db_path.clone(),
            profile: name.clone(),
            managed,
        };
        match driver.start_profile(&ctx, local_proxy, max_open).await {
            Ok(val) => results.push(val),
            Err(err) => results.push(json!({"status": "error", "error": err.to_string()})),
        }
    }

    if all {
        json!({"results": results})
    } else {
        results.into_iter().next().unwrap_or(Value::Null)
    }
}

async fn handle_profile_stop(
    runtime: Arc<DaemonRuntime>,
    single: Option<String>,
    all: bool,
) -> Value {
    let _op_guard = runtime.profile_ops_lock.lock().await;
    let targets: Vec<String> = if all {
        let mut names: HashSet<String> = {
            let guard = runtime.shared.read().await;
            guard.local_ports.keys().cloned().collect()
        };
        let base = runtime.db_path.with_extension("profiles");
        if let Ok(entries) = fs::read_dir(&base) {
            for entry in entries.flatten() {
                if let Some(n) = entry.file_name().to_str() {
                    names.insert(n.to_string());
                }
            }
        }
        let mut sorted: Vec<String> = names.into_iter().collect();
        sorted.sort();
        sorted
    } else if let Some(name) = single {
        vec![name]
    } else {
        Vec::new()
    };

    let mut results = Vec::new();
    for name in targets {
        let driver = runtime.resolve_driver(&name).await;
        match driver.stop_profile(&runtime.db_path, &name).await {
            Ok(val) => results.push(val),
            Err(err) => results.push(json!({"status": "error", "error": err.to_string()})),
        }
    }

    if all {
        json!({"results": results})
    } else {
        results.into_iter().next().unwrap_or(Value::Null)
    }
}

async fn send_download_heartbeat(
    runtime: &DaemonRuntime,
    job_id: &str,
    profile: &str,
    server_lease_attempt: u64,
    bytes_transferred: u64,
) -> std::result::Result<u64, (Option<u16>, String)> {
    let auth_header = Zeroizing::new(format!("Bearer {}", runtime.token.as_str()));
    let resp = runtime
        .control_client
        .post(format!(
            "{}/api/desktop/v1/downloads/{job_id}/heartbeat",
            runtime.base_url
        ))
        .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
        .header(reqwest::header::ACCEPT, "application/json")
        .json(&json!({
            "profile_name": profile,
            "lease_attempt": server_lease_attempt,
            "bytes_transferred": bytes_transferred,
            "lease_seconds": DEFAULT_DOWNLOAD_LEASE_SECS,
        }))
        .send()
        .await
        .map_err(|e| (None, sanitize_error_text(&e.to_string())))?;

    let status = resp.status();
    if status.is_success() {
        let body: Value = resp.json().await.unwrap_or(Value::Null);
        let next_ms = body["lease_until"]
            .as_str()
            .and_then(parse_rfc3339_to_unix_ms)
            .unwrap_or_else(|| now_unix_ms() + DEFAULT_DOWNLOAD_LEASE_SECS * 1000);
        Ok(next_ms)
    } else {
        let hint = read_safe_error_hint(resp).await;
        Err((Some(status.as_u16()), hint))
    }
}

#[allow(clippy::too_many_arguments)]
async fn send_download_fail(
    runtime: Arc<DaemonRuntime>,
    job_id: String,
    profile: String,
    server_lease_attempt: u64,
    error_code: String,
    detail: Option<String>,
    retryable: bool,
    recommend_tier2: bool,
) {
    let auth_header = Zeroizing::new(format!("Bearer {}", runtime.token.as_str()));
    let safe_code = sanitize_error_code(&error_code);
    let safe_detail = detail.map(|d| sanitize_fail_detail(&d));
    let _ = runtime
        .control_client
        .post(format!(
            "{}/api/desktop/v1/downloads/{job_id}/fail",
            runtime.base_url
        ))
        .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
        .header(reqwest::header::ACCEPT, "application/json")
        .json(&json!({
            "profile_name": profile,
            "lease_attempt": server_lease_attempt,
            "error_code": safe_code,
            "detail": safe_detail,
            "retryable": retryable,
            "recommend_tier2": recommend_tier2,
        }))
        .send()
        .await;
}

/// Sanitize a document filename to a pure basename, stripping any workstation path
/// prefixes and rejecting internal `.bin`/`.part` staging filenames.
pub fn sanitize_upload_basename(raw: &str, job_id: &str) -> Option<String> {
    let base = raw
        .rsplit(['/', '\\'])
        .next()
        .unwrap_or("")
        .chars()
        .filter(|&c| !c.is_control())
        .collect::<String>();
    let trimmed = base.trim();
    if trimmed.is_empty() || trimmed == "." || trimmed == ".." {
        return None;
    }
    let lower = trimmed.to_ascii_lowercase();
    let job_lower = job_id.to_ascii_lowercase();
    if !job_lower.is_empty()
        && (lower == format!("{job_lower}.bin")
            || lower == format!("{job_lower}.part")
            || lower == format!("{job_lower}.tier2.part"))
    {
        return None;
    }
    let mut end = trimmed.len().min(255);
    while end > 0 && !trimmed.is_char_boundary(end) {
        end -= 1;
    }
    let out = trimmed[..end].trim();
    if out.is_empty() || out == "." || out == ".." {
        None
    } else {
        Some(out.to_string())
    }
}

pub(crate) fn compute_upload_heartbeat_interval(remaining_ms: u64, cap: Duration) -> Duration {
    let cap_ms = cap.as_millis().max(1) as u64;
    let floor_ms = (MIN_UPLOAD_HEARTBEAT_INTERVAL.as_millis() as u64).min(cap_ms);
    let half_ms = remaining_ms / 2;
    Duration::from_millis(half_ms.clamp(floor_ms, cap_ms))
}

#[allow(clippy::too_many_arguments)]
async fn stream_upload_file_to_agelto(
    runtime: Arc<DaemonRuntime>,
    job_id: String,
    profile: String,
    server_lease_attempt: u64,
    file_path: PathBuf,
    size_bytes: u64,
    sha256_hex: String,
    transfer_mode: &'static str,
    filename: Option<String>,
    content_type: Option<String>,
    job_cancel: CancellationToken,
    initial_lease_until_ms: Option<u64>,
) -> std::result::Result<Value, (Option<u16>, String)> {
    let file = tokio::fs::File::open(&file_path)
        .await
        .map_err(|_| (None, "upload_file_open_failed".to_string()))?;
    let auth_header = Zeroizing::new(format!("Bearer {}", runtime.token.as_str()));
    let safe_filename = filename
        .as_deref()
        .and_then(|f| sanitize_upload_basename(f, &job_id));

    let mut req = runtime
        .upload_client
        .post(format!(
            "{}/api/desktop/v1/downloads/{job_id}/upload",
            runtime.base_url
        ))
        .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
        .header(reqwest::header::CONTENT_TYPE, "application/octet-stream")
        .header(reqwest::header::CONTENT_LENGTH, size_bytes)
        .header("X-Content-SHA256", &sha256_hex)
        .header("X-Transfer-Mode", transfer_mode)
        .header("X-Profile-Name", &profile)
        .header("X-Desktop-Lease-Attempt", server_lease_attempt.to_string());

    if let Some(fname) = safe_filename.as_deref() {
        req = req.header("X-Filename-Base64", STANDARD.encode(fname.as_bytes()));
    }
    if let Some(ct) = content_type.as_deref().filter(|s| !s.trim().is_empty()) {
        req = req.header("X-Http-Content-Type", ct);
    }

    // Spawn continuous background lease-renewal heartbeat while streaming (dynamic interval from remaining lease).
    type UploadErrorSlot = Arc<tokio::sync::Mutex<Option<(Option<u16>, String)>>>;
    let hb_cancel = CancellationToken::new();
    let abort_cancel = CancellationToken::new();
    let lease_err: UploadErrorSlot = Arc::new(tokio::sync::Mutex::new(None));

    let hb_task = {
        let hb_rt = Arc::clone(&runtime);
        let hb_job = job_id.clone();
        let hb_prof = profile.clone();
        let hb_tok = hb_cancel.clone();
        let ab_tok = abort_cancel.clone();
        let jc_tok = job_cancel.clone();
        let err_slot = Arc::clone(&lease_err);
        let cap_interval = runtime.upload_heartbeat_interval;
        let had_active_entry = initial_lease_until_ms.is_some();
        tokio::spawn(async move {
            let mut current_lease_ms = initial_lease_until_ms;
            let mut consecutive_failures: u32 = 0;
            loop {
                if had_active_entry {
                    let active_lease = {
                        let guard = hb_rt.shared.read().await;
                        guard
                            .active_downloads
                            .get(&hb_prof)
                            .filter(|j| j.job_id == hb_job)
                            .map(|j| j.lease_until_ms)
                    };
                    match active_lease {
                        Some(until) => current_lease_ms = Some(until),
                        None => {
                            *err_slot.lock().await = Some((
                                Some(409),
                                "profile or job removed during upload".to_string(),
                            ));
                            ab_tok.cancel();
                            break;
                        }
                    }
                }
                let now_ms = now_unix_ms();
                if let Some(until) = current_lease_ms
                    && until <= now_ms
                {
                    *err_slot.lock().await =
                        Some((Some(409), "lease expired during upload".to_string()));
                    ab_tok.cancel();
                    break;
                }
                let sleep_dur = match current_lease_ms {
                    Some(until) => compute_upload_heartbeat_interval(
                        until.saturating_sub(now_ms),
                        cap_interval,
                    ),
                    None => cap_interval,
                };
                tokio::select! {
                    _ = hb_tok.cancelled() => break,
                    _ = jc_tok.cancelled() => break,
                    _ = tokio::time::sleep(sleep_dur) => {
                        match send_download_heartbeat(&hb_rt, &hb_job, &hb_prof, server_lease_attempt, size_bytes).await {
                            Ok(new_lease_ms) => {
                                consecutive_failures = 0;
                                current_lease_ms = Some(new_lease_ms);
                                let mut guard = hb_rt.shared.write().await;
                                if let Some(job) = guard.active_downloads.get_mut(&hb_prof)
                                    && job.job_id == hb_job
                                {
                                    job.lease_until_ms = new_lease_ms;
                                    job.last_heartbeat_ms = now_unix_ms();
                                } else if had_active_entry {
                                    *err_slot.lock().await = Some((Some(409), "profile or job removed during upload".to_string()));
                                    ab_tok.cancel();
                                    break;
                                }
                            }
                            Err((Some(code @ (401 | 403 | 404 | 409)), hint)) => {
                                *err_slot.lock().await = Some((Some(code), hint));
                                ab_tok.cancel();
                                break;
                            }
                            Err((status_opt, hint)) => {
                                consecutive_failures = consecutive_failures.saturating_add(1);
                                let expired = current_lease_ms.is_some_and(|u| now_unix_ms() >= u);
                                if expired || consecutive_failures >= MAX_UPLOAD_HEARTBEAT_FAILURES {
                                    let code = if expired { Some(409) } else { status_opt };
                                    let msg = if expired {
                                        "lease expired after heartbeat failure".to_string()
                                    } else {
                                        format!("repeated upload heartbeat failure: {hint}")
                                    };
                                    *err_slot.lock().await = Some((code, msg));
                                    ab_tok.cancel();
                                    break;
                                }
                            }
                        }
                    }
                }
            }
        })
    };

    let send = async {
        if runtime.s3_multipart {
            let endpoint = format!(
                "{}/api/desktop/v1/downloads/{job_id}/multipart",
                runtime.base_url
            );
            let multipart = crate::multipart_upload::Upload {
                endpoint: &endpoint,
                authorization: &auth_header,
                path: &file_path,
                profile: &profile,
                lease_attempt: server_lease_attempt,
                bytes: size_bytes,
                sha256: &sha256_hex,
                mode: transfer_mode,
                filename: safe_filename.as_deref(),
                content_type: content_type.as_deref(),
            };
            if let Some(receipt) = multipart.send(&runtime.upload_client).await? {
                return Ok(receipt);
            }
        }

        match req.body(reqwest::Body::from(file)).send().await {
            Ok(response) if response.status().is_success() => Ok(response
                .json()
                .await
                .unwrap_or_else(|_| json!({"ok": true}))),
            Ok(response) => {
                let status = response.status().as_u16();
                Err((Some(status), read_safe_error_hint(response).await))
            }
            Err(error) => Err((None, sanitize_fail_detail(&error.to_string()))),
        }
    };

    let send_result = tokio::select! {
        _ = job_cancel.cancelled() => {
            Err((Some(409), "upload aborted due to lease loss or profile revocation".to_string()))
        }
        _ = abort_cancel.cancelled() => {
            let err = lease_err.lock().await.take().unwrap_or((Some(409), "lease lost during upload".to_string()));
            Err(err)
        }
        result = send => result,
    };

    hb_cancel.cancel();
    let _ = hb_task.await;
    send_result
}

pub fn resolve_tier2_path_contained(downloads_root: &Path, relative_path: &str) -> Result<PathBuf> {
    let rel = Path::new(relative_path);
    ensure!(
        !relative_path.is_empty() && !rel.is_absolute(),
        "tier2 relative_path must be a non-empty relative path"
    );
    for comp in rel.components() {
        match comp {
            Component::Normal(_) => {}
            _ => bail!("tier2 relative_path contains disallowed path component: {relative_path:?}"),
        }
    }
    let canon_root = fs::canonicalize(downloads_root)
        .with_context(|| format!("canonicalize downloads dir {}", downloads_root.display()))?;
    let candidate = downloads_root.join(rel);
    let canon_file = fs::canonicalize(&candidate)
        .with_context(|| format!("canonicalize tier2 download {}", candidate.display()))?;
    ensure!(
        canon_file.starts_with(&canon_root) && canon_file != canon_root,
        "tier2 download path escapes profile downloads directory"
    );
    Ok(canon_file)
}

fn verify_job_lease_match(
    job: &ActiveDownloadJob,
    job_id: &str,
    evt: &Value,
) -> std::result::Result<(), &'static str> {
    if job.job_id != job_id {
        return Err("job_id_mismatch");
    }
    if evt["lease_attempt"].as_u64() != Some(job.lease_attempt) {
        return Err("lease_attempt_mismatch");
    }
    if evt["lease_token"].as_str() != Some(job.lease_token.as_str()) {
        return Err("lease_token_mismatch");
    }
    Ok(())
}

async fn handle_download_event(runtime: Arc<DaemonRuntime>, evt: Value) -> Value {
    let method = evt["method"].as_str().unwrap_or_default();
    let profile = evt["profile"].as_str().unwrap_or_default().to_string();
    let job_id = evt["job_id"].as_str().unwrap_or_default().to_string();
    if profile.is_empty() || job_id.is_empty() {
        return json!({"ok": false, "error": "missing_profile_or_job_id"});
    }

    match method {
        "download_headers" => {
            let mut guard = runtime.shared.write().await;
            let Some(job) = guard.active_downloads.get_mut(&profile) else {
                return json!({"ok": false, "abort": true, "error": "no_active_job"});
            };
            if let Err(err_code) = verify_job_lease_match(job, &job_id, &evt) {
                return json!({"ok": false, "abort": true, "ignored": true, "error": err_code});
            }
            if let Some(f) = evt["filename"].as_str().filter(|s| !s.trim().is_empty()) {
                job.observed_filename = Some(f.to_string());
            }
            if let Some(ct) = evt["content_type"]
                .as_str()
                .filter(|s| !s.trim().is_empty())
            {
                job.observed_content_type = Some(ct.to_string());
            }
            let expired = job.lease_until_ms <= now_unix_ms();
            json!({"ok": !expired, "abort": expired})
        }
        "download_progress" => {
            let bytes_sent = evt["bytes_sent"].as_u64().unwrap_or(0);
            let now_ms = now_unix_ms();
            let (lease_attempt, server_lease_attempt, should_heartbeat) = {
                let mut guard = runtime.shared.write().await;
                let Some(job) = guard.active_downloads.get_mut(&profile) else {
                    return json!({"ok": false, "abort": true});
                };
                if let Err(err_code) = verify_job_lease_match(job, &job_id, &evt) {
                    return json!({"ok": false, "abort": true, "ignored": true, "error": err_code});
                }
                job.bytes_sent = bytes_sent;
                let remaining = job.lease_until_ms.saturating_sub(now_ms);
                let since_last = now_ms.saturating_sub(job.last_heartbeat_ms);
                (
                    job.lease_attempt,
                    job.server_lease_attempt,
                    remaining < HEARTBEAT_REMAINING_THRESHOLD_MS
                        || since_last >= HEARTBEAT_MIN_INTERVAL_MS,
                )
            };

            if should_heartbeat {
                match send_download_heartbeat(
                    &runtime,
                    &job_id,
                    &profile,
                    server_lease_attempt,
                    bytes_sent,
                )
                .await
                {
                    Ok(new_lease_ms) => {
                        runtime
                            .ingest
                            .extend_job_ttl_for_lease(&job_id, lease_attempt, new_lease_ms)
                            .await;
                        let mut guard = runtime.shared.write().await;
                        if let Some(job) = guard.active_downloads.get_mut(&profile)
                            && job.job_id == job_id
                            && job.lease_attempt == lease_attempt
                        {
                            job.lease_until_ms = new_lease_ms;
                            job.last_heartbeat_ms = now_ms;
                        }
                        json!({"ok": true, "abort": false, "lease_until_ms": new_lease_ms})
                    }
                    Err((Some(code @ (401 | 403 | 404 | 409)), hint)) => {
                        runtime
                            .ingest
                            .abort_job_for_lease(&job_id, &profile, lease_attempt)
                            .await;
                        let mut guard = runtime.shared.write().await;
                        if guard
                            .active_downloads
                            .get(&profile)
                            .is_some_and(|j| j.job_id == job_id && j.lease_attempt == lease_attempt)
                            && let Some(removed) = guard.active_downloads.remove(&profile)
                        {
                            removed.upload_cancel.cancel();
                        }
                        let _ = runtime.db_tx.send(DownloadTaskDbUpdate {
                            job_id: job_id.clone(),
                            status: "failed",
                            sha256: None,
                            size_bytes: None,
                            filename: None,
                            content_type: None,
                            transport_tier: None,
                        });
                        json!({"ok": false, "abort": true, "http_status": code, "error": hint})
                    }
                    Err((_, hint)) => {
                        json!({"ok": true, "abort": false, "warning": hint})
                    }
                }
            } else {
                json!({"ok": true, "abort": false})
            }
        }
        "download_need_challenge" => {
            let (lease_attempt, server_lease_attempt, bytes_sent) = {
                let guard = runtime.shared.read().await;
                let Some(job) = guard.active_downloads.get(&profile) else {
                    return json!({"ok": false, "abort": true});
                };
                if let Err(err_code) = verify_job_lease_match(job, &job_id, &evt) {
                    return json!({"ok": false, "abort": true, "ignored": true, "error": err_code});
                }
                (job.lease_attempt, job.server_lease_attempt, job.bytes_sent)
            };
            match send_download_heartbeat(
                &runtime,
                &job_id,
                &profile,
                server_lease_attempt,
                bytes_sent,
            )
            .await
            {
                Ok(new_lease_ms) => {
                    runtime
                        .ingest
                        .extend_job_ttl_for_lease(&job_id, lease_attempt, new_lease_ms)
                        .await;
                    let mut guard = runtime.shared.write().await;
                    if let Some(job) = guard.active_downloads.get_mut(&profile)
                        && job.job_id == job_id
                        && job.lease_attempt == lease_attempt
                    {
                        job.lease_until_ms = new_lease_ms;
                        job.last_heartbeat_ms = now_unix_ms();
                    }
                    json!({"ok": true, "abort": false, "lease_until_ms": new_lease_ms})
                }
                Err((Some(code @ (401 | 403 | 404 | 409)), hint)) => {
                    runtime
                        .ingest
                        .abort_job_for_lease(&job_id, &profile, lease_attempt)
                        .await;
                    let mut guard = runtime.shared.write().await;
                    if guard
                        .active_downloads
                        .get(&profile)
                        .is_some_and(|j| j.job_id == job_id && j.lease_attempt == lease_attempt)
                        && let Some(removed) = guard.active_downloads.remove(&profile)
                    {
                        removed.upload_cancel.cancel();
                    }
                    let _ = runtime.db_tx.send(DownloadTaskDbUpdate {
                        job_id: job_id.clone(),
                        status: "failed",
                        sha256: None,
                        size_bytes: None,
                        filename: None,
                        content_type: None,
                        transport_tier: None,
                    });
                    json!({"ok": false, "abort": true, "http_status": code, "error": hint})
                }
                Err(_) => json!({"ok": true, "abort": false}),
            }
        }
        "download_done" => {
            let now_ms = now_unix_ms();
            let (
                lease_attempt,
                server_lease_attempt,
                upload_cancel,
                lease_until_ms,
                fallback_filename,
                fallback_ct,
            ) = {
                let mut guard = runtime.shared.write().await;
                let Some(job) = guard.active_downloads.get_mut(&profile) else {
                    return json!({"ok": false, "ignored": true, "error": "no_active_job"});
                };
                if let Err(err_code) = verify_job_lease_match(job, &job_id, &evt) {
                    return json!({"ok": false, "ignored": true, "error": err_code});
                }
                if job.uploading {
                    return json!({"ok": false, "ignored": true, "error": "already_uploading"});
                }
                if job.lease_until_ms <= now_ms {
                    return json!({"ok": false, "ignored": true, "error": "lease_expired"});
                }
                job.uploading = true;
                (
                    job.lease_attempt,
                    job.server_lease_attempt,
                    job.upload_cancel.clone(),
                    job.lease_until_ms,
                    job.observed_filename
                        .clone()
                        .or_else(|| job.expected_filename.clone()),
                    job.observed_content_type.clone(),
                )
            };

            let Some(committed) = runtime
                .ingest
                .take_committed_for_lease(&job_id, &profile, lease_attempt)
                .await
            else {
                clear_active_download(&runtime, &profile, &job_id, lease_attempt).await;
                return json!({"ok": false, "error": "committed_ingest_not_found"});
            };
            if committed.profile != profile || committed.job_id != job_id {
                let _ = fs::remove_file(&committed.staging_path);
                clear_active_download(&runtime, &profile, &job_id, lease_attempt).await;
                return json!({"ok": false, "error": "profile_mismatch"});
            }

            let filename = evt["filename"]
                .as_str()
                .and_then(|s| sanitize_upload_basename(s, &job_id))
                .or_else(|| {
                    committed
                        .filename
                        .as_deref()
                        .and_then(|s| sanitize_upload_basename(s, &job_id))
                })
                .or_else(|| {
                    fallback_filename
                        .as_deref()
                        .and_then(|s| sanitize_upload_basename(s, &job_id))
                });
            let content_type = evt["content_type"]
                .as_str()
                .map(str::to_string)
                .or(committed.content_type.clone())
                .or(fallback_ct);
            let sha_out = committed.sha256_hex.clone();
            let size_out = committed.size_bytes;

            let rt = Arc::clone(&runtime);
            tokio::spawn(run_tier1_upload_task(
                rt,
                profile,
                job_id,
                lease_attempt,
                server_lease_attempt,
                committed,
                filename,
                content_type,
                upload_cancel,
                lease_until_ms,
            ));

            json!({
                "ok": true,
                "queued_upload": true,
                "sha256": sha_out,
                "bytes": size_out,
            })
        }
        "download_tier2_complete" => {
            let download_id = evt["download_id"].as_i64().unwrap_or(0);
            let relative_path = evt["relative_path"].as_str().unwrap_or_default();
            let now_ms = now_unix_ms();

            let (
                lease_attempt,
                server_lease_attempt,
                upload_cancel,
                lease_until_ms,
                max_bytes,
                fallback_filename,
            ) = {
                let mut guard = runtime.shared.write().await;
                let Some(job) = guard.active_downloads.get_mut(&profile) else {
                    return json!({"ok": false, "ignored": true, "error": "no_active_job"});
                };
                if let Err(err_code) = verify_job_lease_match(job, &job_id, &evt) {
                    return json!({"ok": false, "ignored": true, "error": err_code});
                }
                if job.uploading {
                    return json!({"ok": false, "ignored": true, "error": "already_uploading"});
                }
                if job.lease_until_ms <= now_ms {
                    return json!({"ok": false, "ignored": true, "error": "lease_expired"});
                }
                job.uploading = true;
                (
                    job.lease_attempt,
                    job.server_lease_attempt,
                    job.upload_cancel.clone(),
                    job.lease_until_ms,
                    job.max_bytes,
                    job.expected_filename.clone(),
                )
            };

            let downloads_root =
                profiles::profile_root(&runtime.db_path, &profile).join("downloads");
            let canon_file = match resolve_tier2_path_contained(&downloads_root, relative_path) {
                Ok(p) => p,
                Err(_) => {
                    send_download_fail(
                        Arc::clone(&runtime),
                        job_id.clone(),
                        profile.clone(),
                        server_lease_attempt,
                        "source_unavailable".to_string(),
                        Some("tier2_path_resolution_failed".to_string()),
                        false,
                        false,
                    )
                    .await;
                    clear_active_download(&runtime, &profile, &job_id, lease_attempt).await;
                    return json!({"ok": false, "error": "tier2_path_resolution_failed"});
                }
            };

            let meta_len = match fs::metadata(&canon_file) {
                Ok(m) if m.is_file() => m.len(),
                _ => {
                    send_download_fail(
                        Arc::clone(&runtime),
                        job_id.clone(),
                        profile.clone(),
                        server_lease_attempt,
                        "source_unavailable".to_string(),
                        Some("tier2_file_missing_or_not_regular".to_string()),
                        true,
                        false,
                    )
                    .await;
                    clear_active_download(&runtime, &profile, &job_id, lease_attempt).await;
                    return json!({"ok": false, "error": "missing_file"});
                }
            };

            if meta_len == 0 || meta_len > max_bytes {
                let (code, retryable) = if meta_len == 0 {
                    ("varnish_empty", true)
                } else {
                    ("max_bytes_exceeded", false)
                };
                send_download_fail(
                    Arc::clone(&runtime),
                    job_id.clone(),
                    profile.clone(),
                    server_lease_attempt,
                    code.to_string(),
                    Some(format!(
                        "tier2 file size {meta_len} out of bounds 1..={max_bytes}"
                    )),
                    retryable,
                    false,
                )
                .await;
                let _ = runtime.db_tx.send(DownloadTaskDbUpdate {
                    job_id: job_id.clone(),
                    status: "failed",
                    sha256: None,
                    size_bytes: Some(meta_len as i64),
                    filename: None,
                    content_type: None,
                    transport_tier: Some("chrome_downloads"),
                });
                clear_active_download(&runtime, &profile, &job_id, lease_attempt).await;
                return json!({"ok": false, "error": code});
            }

            let filename = fallback_filename
                .as_deref()
                .and_then(|s| sanitize_upload_basename(s, &job_id))
                .or_else(|| {
                    evt["filename"]
                        .as_str()
                        .and_then(|s| sanitize_upload_basename(s, &job_id))
                });
            let mime = evt["mime"]
                .as_str()
                .filter(|s| !s.trim().is_empty())
                .map(str::to_string);

            // Atomically claim the Tier-2 file into daemon-owned private staging BEFORE returning
            // cleanup_download_id. If cross-filesystem copy+fsync is needed (EXDEV), spawn it
            // asynchronously so the 10s native-host RPC never times out, and push cleanup_download_id
            // only after staging succeeds.
            let staged_path = runtime
                .ingest
                .staging_dir()
                .join(format!("{job_id}.tier2.part"));
            match try_rename_to_private_staging(&canon_file, &staged_path) {
                Ok(()) => {
                    let rt = Arc::clone(&runtime);
                    tokio::spawn(run_tier2_upload_task(
                        rt,
                        profile,
                        job_id,
                        lease_attempt,
                        server_lease_attempt,
                        staged_path,
                        meta_len,
                        filename,
                        mime,
                        upload_cancel,
                        lease_until_ms,
                    ));
                    let mut reply = json!({
                        "ok": true,
                        "queued_upload": true,
                    });
                    if download_id > 0
                        && let Some(obj) = reply.as_object_mut()
                    {
                        obj.insert("cleanup_download_id".to_string(), json!(download_id));
                    }
                    reply
                }
                Err((true, _exdev)) => {
                    let rt = Arc::clone(&runtime);
                    tokio::spawn(async move {
                        let src_clone = canon_file.clone();
                        let dst_clone = staged_path.clone();
                        let copy_res = tokio::task::spawn_blocking(move || {
                            copy_to_private_staging_blocking(&src_clone, &dst_clone)
                        })
                        .await;
                        match copy_res {
                            Ok(Ok(())) => {
                                if download_id > 0 {
                                    rt.shared
                                        .write()
                                        .await
                                        .pending_tier2_cleanups
                                        .entry(profile.clone())
                                        .or_default()
                                        .push(download_id);
                                }
                                run_tier2_upload_task(
                                    rt,
                                    profile,
                                    job_id,
                                    lease_attempt,
                                    server_lease_attempt,
                                    staged_path,
                                    meta_len,
                                    filename,
                                    mime,
                                    upload_cancel,
                                    lease_until_ms,
                                )
                                .await;
                            }
                            Ok(Err(_)) | Err(_) => {
                                // NEVER delete source or push cleanup_download_id if staging fails!
                                send_download_fail(
                                    Arc::clone(&rt),
                                    job_id.clone(),
                                    profile.clone(),
                                    server_lease_attempt,
                                    "source_unavailable".to_string(),
                                    Some("tier2_staging_copy_failed".to_string()),
                                    true,
                                    false,
                                )
                                .await;
                                let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                                    job_id: job_id.clone(),
                                    status: "failed",
                                    sha256: None,
                                    size_bytes: Some(meta_len as i64),
                                    filename: None,
                                    content_type: None,
                                    transport_tier: Some("chrome_downloads"),
                                });
                                clear_active_download(&rt, &profile, &job_id, lease_attempt).await;
                            }
                        }
                    });
                    json!({
                        "ok": true,
                        "queued_upload": true,
                        "staging_pending": true,
                    })
                }
                Err((false, _move_err)) => {
                    // NEVER delete source or return cleanup_download_id if staging move fails!
                    send_download_fail(
                        Arc::clone(&runtime),
                        job_id.clone(),
                        profile.clone(),
                        server_lease_attempt,
                        "source_unavailable".to_string(),
                        Some("tier2_staging_move_failed".to_string()),
                        true,
                        false,
                    )
                    .await;
                    let _ = runtime.db_tx.send(DownloadTaskDbUpdate {
                        job_id: job_id.clone(),
                        status: "failed",
                        sha256: None,
                        size_bytes: Some(meta_len as i64),
                        filename: None,
                        content_type: None,
                        transport_tier: Some("chrome_downloads"),
                    });
                    clear_active_download(&runtime, &profile, &job_id, lease_attempt).await;
                    json!({"ok": false, "error": "staging_move_failed"})
                }
            }
        }
        "download_failed" => {
            let error_code = evt["error_code"].as_str().unwrap_or("source_unavailable");
            let detail = evt["detail"].as_str();
            let retryable = evt["retryable"].as_bool().unwrap_or(true);
            let fallback_recommended = evt["fallback_to_downloads_recommended"]
                .as_bool()
                .unwrap_or(false);
            let now_ms = now_unix_ms();

            // Verify active profile, lease_attempt/token & lease expiry BEFORE aborting ingest or failing the task.
            let (prev_lease_attempt, server_lease_attempt, escalated) = {
                let mut guard = runtime.shared.write().await;
                let tier2_ready = guard.tier2_ready_profiles.contains(&profile);
                let Some(job) = guard.active_downloads.get_mut(&profile) else {
                    return json!({"ok": false, "ignored": true, "error": "no_active_job"});
                };
                if let Err(err_code) = verify_job_lease_match(job, &job_id, &evt) {
                    return json!({"ok": false, "ignored": true, "error": err_code});
                }
                if job.uploading {
                    return json!({"ok": false, "ignored": true, "error": "already_uploading"});
                }
                if job.lease_until_ms <= now_ms {
                    return json!({"ok": false, "ignored": true, "error": "lease_expired"});
                }
                let prev_attempt = job.lease_attempt;
                let srv_attempt = job.server_lease_attempt;
                if fallback_recommended && job.mode == "mv3_loopback" && tier2_ready {
                    job.mode = "downloads_api".to_string();
                    job.upload = None;
                    job.relative_filename = Some(format!("agelto-jobs/{job_id}.bin"));
                    job.uploading = false;
                    job.lease_attempt = runtime.next_lease_attempt();
                    job.lease_token = generate_lease_token();
                    job.upload_cancel = CancellationToken::new();
                    (prev_attempt, srv_attempt, true)
                } else {
                    if let Some(removed) = guard.active_downloads.remove(&profile) {
                        removed.upload_cancel.cancel();
                    }
                    (prev_attempt, srv_attempt, false)
                }
            };

            runtime
                .ingest
                .abort_job_for_lease(&job_id, &profile, prev_lease_attempt)
                .await;

            if escalated {
                let _ = runtime.db_tx.send(DownloadTaskDbUpdate {
                    job_id: job_id.clone(),
                    status: "escalated_tier2",
                    sha256: None,
                    size_bytes: None,
                    filename: None,
                    content_type: None,
                    transport_tier: Some("chrome_downloads"),
                });
                return json!({"ok": true, "escalated_to_tier2": true});
            }

            send_download_fail(
                Arc::clone(&runtime),
                job_id.clone(),
                profile.clone(),
                server_lease_attempt,
                error_code.to_string(),
                detail.map(str::to_string),
                retryable,
                false,
            )
            .await;
            let _ = runtime.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id.clone(),
                status: "failed",
                sha256: None,
                size_bytes: None,
                filename: None,
                content_type: None,
                transport_tier: None,
            });
            json!({"ok": true})
        }
        other => json!({"ok": false, "error": format!("unknown download event: {other}")}),
    }
}

fn try_rename_to_private_staging(
    src: &Path,
    dst: &Path,
) -> std::result::Result<(), (bool, anyhow::Error)> {
    let parent = dst
        .parent()
        .ok_or_else(|| (false, anyhow::anyhow!("missing staging parent directory")))?;
    if let Err(e) = desktop_os::create_private_dir(parent) {
        return Err((false, e.into()));
    }
    let _ = fs::remove_file(dst);
    match fs::rename(src, dst) {
        Ok(()) => {
            if let Err(e) = desktop_os::set_permissions(dst, 0o600) {
                return Err((false, e.into()));
            }
            let _ = desktop_os::sync_directory(parent);
            Ok(())
        }
        Err(err) => {
            let is_exdev = err.kind() == std::io::ErrorKind::CrossesDevices;
            Err((is_exdev, err.into()))
        }
    }
}

fn copy_to_private_staging_blocking(src: &Path, dst: &Path) -> Result<()> {
    let parent = dst.parent().context("missing staging parent dir")?;
    desktop_os::create_private_dir(parent)?;
    let _ = fs::remove_file(dst);
    let mut tmp = tempfile::NamedTempFile::new_in(parent)?;
    let mut in_f = fs::File::open(src)?;
    std::io::copy(&mut in_f, &mut tmp)?;
    desktop_os::set_permissions(tmp.path(), 0o600)?;
    tmp.as_file().sync_all()?;
    tmp.persist(dst)?;
    desktop_os::sync_directory(parent)?;
    // Remove source ONLY after staging copy+fsync+persist+dir-fsync has completely succeeded.
    let _ = fs::remove_file(src);
    Ok(())
}

#[allow(clippy::too_many_arguments)]
async fn run_tier2_upload_task(
    rt: Arc<DaemonRuntime>,
    profile_bg: String,
    job_id_bg: String,
    lease_attempt_bg: u64,
    server_lease_attempt_bg: u64,
    staged_path: PathBuf,
    size_bytes: u64,
    filename: Option<String>,
    content_type: Option<String>,
    job_cancel: CancellationToken,
    lease_until_ms: u64,
) {
    let scan_res: Result<(String, u64, bool)> = async {
        let mut f = tokio::fs::File::open(&staged_path).await?;
        let mut hasher = Sha256::new();
        let mut prefix = Vec::with_capacity(ANUBIS_PREFIX_BYTES);
        let mut buf = vec![0u8; 64 * 1024];
        let mut total = 0u64;
        loop {
            let n = f.read(&mut buf).await?;
            if n == 0 {
                break;
            }
            if prefix.len() < ANUBIS_PREFIX_BYTES {
                let need = ANUBIS_PREFIX_BYTES - prefix.len();
                let take = need.min(n);
                prefix.extend_from_slice(&buf[..take]);
            }
            hasher.update(&buf[..n]);
            total += n as u64;
        }
        let blocked_html = ingest::is_disallowed_html_or_anubis(&prefix);
        Ok((hex::encode(hasher.finalize()), total, blocked_html))
    }
    .await;

    let (sha256_hex, verified_size, blocked_html) = match scan_res {
        Ok(v) => v,
        Err(_) => {
            let _ = fs::remove_file(&staged_path);
            send_download_fail(
                Arc::clone(&rt),
                job_id_bg.clone(),
                profile_bg.clone(),
                server_lease_attempt_bg,
                "source_unavailable".to_string(),
                Some("tier2_staging_read_failed".to_string()),
                true,
                false,
            )
            .await;
            let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id_bg.clone(),
                status: "failed",
                sha256: None,
                size_bytes: Some(size_bytes as i64),
                filename: None,
                content_type: None,
                transport_tier: Some("chrome_downloads"),
            });
            clear_active_download(&rt, &profile_bg, &job_id_bg, lease_attempt_bg).await;
            return;
        }
    };

    if blocked_html {
        let _ = fs::remove_file(&staged_path);
        send_download_fail(
            Arc::clone(&rt),
            job_id_bg.clone(),
            profile_bg.clone(),
            server_lease_attempt_bg,
            "anubis_blocked".to_string(),
            Some("tier2 payload rejected by 8 KiB Anubis/HTML guard".to_string()),
            true,
            false,
        )
        .await;
        let _ = rt.db_tx.send(DownloadTaskDbUpdate {
            job_id: job_id_bg.clone(),
            status: "failed",
            sha256: None,
            size_bytes: Some(verified_size as i64),
            filename: None,
            content_type: None,
            transport_tier: Some("chrome_downloads"),
        });
        clear_active_download(&rt, &profile_bg, &job_id_bg, lease_attempt_bg).await;
        return;
    }

    let _ = rt.db_tx.send(DownloadTaskDbUpdate {
        job_id: job_id_bg.clone(),
        status: "uploading",
        sha256: Some(sha256_hex.clone()),
        size_bytes: Some(verified_size as i64),
        filename: filename.clone(),
        content_type: content_type.clone(),
        transport_tier: Some("chrome_downloads"),
    });

    let upload_res = stream_upload_file_to_agelto(
        Arc::clone(&rt),
        job_id_bg.clone(),
        profile_bg.clone(),
        server_lease_attempt_bg,
        staged_path.clone(),
        verified_size,
        sha256_hex.clone(),
        "chrome_downloads",
        filename.clone(),
        content_type.clone(),
        job_cancel,
        Some(lease_until_ms),
    )
    .await;

    let _ = fs::remove_file(&staged_path);

    match upload_res {
        Ok(_) => {
            let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id_bg.clone(),
                status: "uploaded",
                sha256: Some(sha256_hex),
                size_bytes: Some(verified_size as i64),
                filename,
                content_type,
                transport_tier: Some("chrome_downloads"),
            });
        }
        Err((status_opt, hint)) => {
            if !matches!(status_opt, Some(401 | 409)) {
                send_download_fail(
                    Arc::clone(&rt),
                    job_id_bg.clone(),
                    profile_bg.clone(),
                    server_lease_attempt_bg,
                    "source_unavailable".to_string(),
                    Some(hint),
                    true,
                    false,
                )
                .await;
            }
            let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id_bg.clone(),
                status: "failed",
                sha256: None,
                size_bytes: None,
                filename: None,
                content_type: None,
                transport_tier: Some("chrome_downloads"),
            });
        }
    }

    clear_active_download(&rt, &profile_bg, &job_id_bg, lease_attempt_bg).await;
}

#[allow(clippy::too_many_arguments)]
async fn run_tier1_upload_task(
    rt: Arc<DaemonRuntime>,
    profile_bg: String,
    job_id_bg: String,
    lease_attempt_bg: u64,
    server_lease_attempt_bg: u64,
    committed: ingest::CommittedUpload,
    filename: Option<String>,
    content_type: Option<String>,
    job_cancel: CancellationToken,
    lease_until_ms: u64,
) {
    run_staged_upload_task(
        rt,
        profile_bg,
        job_id_bg,
        lease_attempt_bg,
        server_lease_attempt_bg,
        committed,
        "mv3_loopback",
        filename,
        content_type,
        job_cancel,
        lease_until_ms,
    )
    .await;
}

#[allow(clippy::too_many_arguments)]
async fn run_staged_upload_task(
    rt: Arc<DaemonRuntime>,
    profile_bg: String,
    job_id_bg: String,
    lease_attempt_bg: u64,
    server_lease_attempt_bg: u64,
    committed: ingest::CommittedUpload,
    transfer_mode: &'static str,
    filename: Option<String>,
    content_type: Option<String>,
    job_cancel: CancellationToken,
    lease_until_ms: u64,
) {
    let _ = rt.db_tx.send(DownloadTaskDbUpdate {
        job_id: job_id_bg.clone(),
        status: "uploading",
        sha256: Some(committed.sha256_hex.clone()),
        size_bytes: Some(committed.size_bytes as i64),
        filename: filename.clone(),
        content_type: content_type.clone(),
        transport_tier: Some(transfer_mode),
    });

    let upload_res = stream_upload_file_to_agelto(
        Arc::clone(&rt),
        job_id_bg.clone(),
        profile_bg.clone(),
        server_lease_attempt_bg,
        committed.staging_path.clone(),
        committed.size_bytes,
        committed.sha256_hex.clone(),
        transfer_mode,
        filename.clone(),
        content_type.clone(),
        job_cancel,
        Some(lease_until_ms),
    )
    .await;

    let _ = fs::remove_file(&committed.staging_path);

    match upload_res {
        Ok(_) => {
            let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id_bg.clone(),
                status: "uploaded",
                sha256: Some(committed.sha256_hex),
                size_bytes: Some(committed.size_bytes as i64),
                filename,
                content_type,
                transport_tier: Some(transfer_mode),
            });
        }
        Err((status_opt, hint)) => {
            let (err_code, retryable) = match status_opt {
                Some(413) => ("max_bytes_exceeded", false),
                Some(422) if hint.contains("anubis") || hint.contains("html") => {
                    ("anubis_blocked", true)
                }
                Some(401 | 403 | 404 | 409) => ("lease_expired", false),
                _ => ("source_unavailable", true),
            };
            if !matches!(status_opt, Some(401 | 409)) {
                send_download_fail(
                    Arc::clone(&rt),
                    job_id_bg.clone(),
                    profile_bg.clone(),
                    server_lease_attempt_bg,
                    err_code.to_string(),
                    Some(hint),
                    retryable,
                    false,
                )
                .await;
            }
            let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id_bg.clone(),
                status: "failed",
                sha256: None,
                size_bytes: None,
                filename: None,
                content_type: None,
                transport_tier: Some(transfer_mode),
            });
        }
    }

    clear_active_download(&rt, &profile_bg, &job_id_bg, lease_attempt_bg).await;
}

fn static_transfer_mode(mode: &str) -> &'static str {
    match mode {
        "browser_fetch" => "browser_fetch",
        "browser_download" => "browser_download",
        "session_broker" => "session_broker",
        "chrome_downloads" => "chrome_downloads",
        _ => "mv3_loopback",
    }
}

#[allow(clippy::too_many_arguments)]
async fn run_driver_download(
    rt: Arc<DaemonRuntime>,
    driver: Arc<dyn BrowserDriver>,
    job_id: String,
    profile: String,
    lease_attempt: u64,
    server_lease_attempt: u64,
    task_kind: String,
    source_url: String,
    referer_url: Option<String>,
    expected_filename: Option<String>,
    max_bytes: u64,
    lease_until_ms: u64,
    proxy_mode: String,
    local_proxy_port: Option<u16>,
    proxy_generation: Option<String>,
    cancel: CancellationToken,
) {
    let req = DriverDownloadRequest {
        job_id: job_id.clone(),
        profile: profile.clone(),
        task_kind,
        source_url,
        referer_url,
        expected_filename: expected_filename.clone(),
        max_bytes,
        proxy_mode,
        local_proxy_port,
        proxy_generation: proxy_generation.clone(),
        staging_dir: rt.ingest.staging_dir().to_path_buf(),
        cancel: cancel.clone(),
    };

    match driver.execute_download(req).await {
        Ok(DriverDownloadOutcome::Staged(staged)) => {
            if let Some(jar) = staged.exported_cookies {
                let domain = staged
                    .exported_domain
                    .clone()
                    .unwrap_or_else(|| "default".to_string());
                let mut guard = rt.shared.write().await;
                guard.session_store.upsert_chips(
                    &profile,
                    &domain,
                    proxy_generation,
                    jar,
                    staged.exported_user_agent.clone(),
                );
            }
            let final_name = staged.filename.or(expected_filename);
            let committed = ingest::CommittedUpload {
                job_id: job_id.clone(),
                profile: profile.clone(),
                staging_path: staged.staging_path,
                size_bytes: staged.size_bytes,
                sha256_hex: staged.sha256,
                filename: final_name.clone(),
                content_type: staged.content_type.clone(),
            };
            let transfer_mode = static_transfer_mode(&staged.transfer_mode);
            run_staged_upload_task(
                rt,
                profile,
                job_id,
                lease_attempt,
                server_lease_attempt,
                committed,
                transfer_mode,
                final_name,
                staged.content_type,
                cancel,
                lease_until_ms,
            )
            .await;
        }
        Ok(DriverDownloadOutcome::DeferredToExtension) => {
            let mut guard = rt.shared.write().await;
            if let Some(job) = guard.active_downloads.get_mut(&profile)
                && job.job_id == job_id
                && job.lease_attempt == lease_attempt
            {
                job.uploading = false;
            }
        }
        Err(err) => {
            let detail = sanitize_error_text(&err.to_string());
            send_download_fail(
                Arc::clone(&rt),
                job_id.clone(),
                profile.clone(),
                server_lease_attempt,
                "source_unavailable".to_string(),
                Some(detail),
                true,
                false,
            )
            .await;
            let _ = rt.db_tx.send(DownloadTaskDbUpdate {
                job_id: job_id.clone(),
                status: "failed",
                sha256: None,
                size_bytes: None,
                filename: None,
                content_type: None,
                transport_tier: Some("browser_download"),
            });
            clear_active_download(&rt, &profile, &job_id, lease_attempt).await;
        }
    }
}

async fn clear_active_download(
    runtime: &DaemonRuntime,
    profile: &str,
    job_id: &str,
    lease_attempt: u64,
) {
    let mut guard = runtime.shared.write().await;
    if guard
        .active_downloads
        .get(profile)
        .is_some_and(|j| j.job_id == job_id && j.lease_attempt == lease_attempt)
    {
        guard.active_downloads.remove(profile);
    }
}

fn sanitize_error_code(raw: &str) -> String {
    let filtered: String = raw
        .chars()
        .filter(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || matches!(c, '_' | '.' | '-'))
        .take(64)
        .collect();
    if filtered.is_empty() {
        "source_unavailable".to_string()
    } else {
        filtered
    }
}

async fn flush_auth_failures(
    db: &mut SqliteConnection,
    auth_rx: &mut mpsc::UnboundedReceiver<AuthFailureEvent>,
    sent_acks: &mut HashMap<String, String>,
) {
    while let Ok(evt) = auth_rx.try_recv() {
        let updated = sqlx::query(
            "UPDATE desktop_profile_proxies
             SET apply_status = 'proxy_auth_failed',
                 apply_error = ?,
                 applied_generation = COALESCE(applied_generation, desired_generation),
                 updated_at = unixepoch()
             WHERE profile = ? AND desired_generation = ?",
        )
        .bind(&evt.detail)
        .bind(&evt.profile)
        .bind(&evt.generation)
        .execute(&mut *db)
        .await;
        if let Ok(res) = updated
            && res.rows_affected() > 0
        {
            sent_acks.remove(&evt.profile);
        }
    }
}

fn append_deadletter(deadletter_path: &Path, entry: &Value) -> Result<()> {
    let parent_dir = deadletter_path
        .parent()
        .filter(|p| !p.as_os_str().is_empty())
        .unwrap_or_else(|| Path::new("."));
    desktop_os::create_private_dir(parent_dir)?;
    let mut file = desktop_os::private_open(
        fs::OpenOptions::new().create(true).append(true),
        deadletter_path,
    )?;
    desktop_os::set_permissions(deadletter_path, 0o600)?;
    writeln!(file, "{entry}")?;
    file.flush()?;
    file.sync_all()?;
    // Always fsync the parent directory before committing delivered=1 in SQLite.
    desktop_os::sync_directory(parent_dir)?;
    Ok(())
}

struct SyncState<'a> {
    db: &'a mut SqliteConnection,
    db_path: &'a Path,
    deadletter_path: &'a Path,
    runtime: &'a Arc<DaemonRuntime>,
    bypass_list: &'a [String],
    proxy_manager: &'a mut ProxyManager,
    auth_rx: &'a mut mpsc::UnboundedReceiver<AuthFailureEvent>,
    db_rx: &'a mut mpsc::UnboundedReceiver<DownloadTaskDbUpdate>,
    sent_acks: &'a mut HashMap<String, String>,
    created_profiles: &'a mut HashSet<String>,
    reconciled_prefs: &'a mut HashSet<String>,
    prefs_blocked_while_running: &'a mut HashSet<String>,
}

async fn abort_all_active_downloads(runtime: &DaemonRuntime) {
    let jobs: Vec<(String, CancellationToken)> = {
        let mut guard = runtime.shared.write().await;
        guard
            .active_downloads
            .drain()
            .map(|(_, job)| (job.job_id, job.upload_cancel))
            .collect()
    };
    for (id, cancel_tok) in jobs {
        cancel_tok.cancel();
        runtime.ingest.abort_job(&id).await;
    }
}

async fn abort_profile_download(runtime: &DaemonRuntime, profile: &str) {
    let maybe_job = {
        let mut guard = runtime.shared.write().await;
        guard
            .active_downloads
            .remove(profile)
            .map(|j| (j.job_id, j.upload_cancel))
    };
    if let Some((id, cancel_tok)) = maybe_job {
        cancel_tok.cancel();
        runtime.ingest.abort_job(&id).await;
    }
}

fn build_desired_proxy_batch(
    workstation_id: &Value,
    incoming_profiles: &[Value],
) -> Result<(Vec<Value>, HashSet<String>)> {
    let mut desired_batch = Vec::with_capacity(incoming_profiles.len());
    let mut incoming_names = HashSet::with_capacity(incoming_profiles.len());
    for item in incoming_profiles {
        let profile_name = item["profile"]
            .as_str()
            .context("missing profile name in config")?;
        incoming_names.insert(profile_name.to_string());
        desired_batch.push(json!({
            "profile": profile_name,
            "workstation_id": workstation_id,
            "route_id": item["route_id"],
            "generation": item["generation"],
            "mode": item["mode"],
            "scheme": item["proxy"]["scheme"],
            "host": item["proxy"]["host"],
            "port": item["proxy"]["port"],
            "credential_version": item["proxy"]["credential_version"],
            "force_revoke": item["force_revoke"].as_bool().unwrap_or(false),
            "block_reason": item["block_reason"],
        }));
    }
    Ok((desired_batch, incoming_names))
}

async fn reconcile_profile_preferences_if_stopped(
    db: &mut SqliteConnection,
    db_path: &Path,
    name: &str,
    reconciled_prefs: &mut HashSet<String>,
    prefs_blocked_while_running: &mut HashSet<String>,
) {
    let running = profiles::is_profile_running(db, db_path, name)
        .await
        .unwrap_or(true);
    if !running {
        prefs_blocked_while_running.remove(name);
        if !reconciled_prefs.contains(name) {
            match profiles::ensure_profile_download_preferences(db_path, name) {
                Ok(()) => {
                    reconciled_prefs.insert(name.to_string());
                }
                Err(err) => {
                    eprintln!(
                        "[daemon] Preferences reconciliation skipped/failed for profile '{name}': {}",
                        sanitize_error_text(&err.to_string())
                    );
                }
            }
        }
    } else if !reconciled_prefs.contains(name)
        && !profiles::is_profile_tier2_download_dir_effective(db_path, name)
    {
        prefs_blocked_while_running.insert(name.to_string());
    }
}

#[allow(clippy::too_many_arguments)]
async fn provision_profiles_fail_closed(
    db: &mut SqliteConnection,
    db_path: &Path,
    workstation_id: &Value,
    incoming_profiles: &[Value],
    created_profiles: &mut HashSet<String>,
    reconciled_prefs: &mut HashSet<String>,
    prefs_blocked_while_running: &mut HashSet<String>,
    simulate_interrupt_before_create: bool,
) -> Result<HashSet<String>> {
    let (desired_batch, incoming_names) =
        build_desired_proxy_batch(workstation_id, incoming_profiles)?;

    profiles::set_proxy_desired_sync(
        db,
        json!({
            "workstation_id": workstation_id,
            "profiles": desired_batch,
            "prune_missing": true,
            "block_reason": "binding_deleted",
        }),
    )
    .await?;

    if simulate_interrupt_before_create {
        bail!("simulated crash after proxy binding persistence and before profile registration");
    }

    for profile_name in &incoming_names {
        if !created_profiles.contains(profile_name) {
            profiles::create(db, db_path, profile_name).await?;
            created_profiles.insert(profile_name.clone());
            reconciled_prefs.insert(profile_name.clone());
            prefs_blocked_while_running.remove(profile_name);
        } else {
            reconcile_profile_preferences_if_stopped(
                db,
                db_path,
                profile_name,
                reconciled_prefs,
                prefs_blocked_while_running,
            )
            .await;
        }
    }

    Ok(incoming_names)
}

async fn record_capture_provenance(
    db: &mut SqliteConnection,
    work: &str,
    revision: i64,
    route_id: Option<&str>,
    applied_generation: Option<&str>,
) {
    let _ = sqlx::query(
        "INSERT INTO desktop_capture_provenance(work, revision, route_id, applied_generation)
         VALUES(?,?,?,?) ON CONFLICT(work, revision) DO NOTHING",
    )
    .bind(work)
    .bind(revision)
    .bind(route_id)
    .bind(applied_generation)
    .execute(db)
    .await;
}

async fn process_driver_card_captures(
    state: &mut SyncState<'_>,
    incoming_profiles: &[Value],
    connected_map: &HashMap<String, bool>,
    status_by_profile: &HashMap<String, Value>,
) -> Result<()> {
    let results_dir = state.db_path.with_extension("results");

    for item in incoming_profiles {
        let Some(profile_name) = item["profile"].as_str() else {
            continue;
        };
        let driver = state.runtime.resolve_driver(profile_name).await;
        if driver.requires_mv3_extension() {
            continue;
        }
        let connected = connected_map.get(profile_name).copied().unwrap_or(false);
        if !connected {
            continue;
        }
        let Some(st) = status_by_profile.get(profile_name) else {
            continue;
        };
        let is_applied = matches!(st["mode"].as_str(), Some("proxy" | "direct"))
            && st["apply_status"].as_str() == Some("applied")
            && st["desired_generation"].is_string()
            && st["applied_generation"] == st["desired_generation"];
        if !is_applied {
            continue;
        }

        let local_proxy_info = {
            let guard = state.runtime.shared.read().await;
            guard.local_ports.get(profile_name).cloned()
        };
        let proxy_mode_str = local_proxy_info
            .as_ref()
            .map(|p| p.mode.clone())
            .unwrap_or_else(|| "blocked".to_string());
        let local_port_opt = local_proxy_info
            .as_ref()
            .filter(|p| p.mode == "proxy" && p.port > 0)
            .map(|p| p.port);
        if proxy_mode_str == "blocked" || (proxy_mode_str == "proxy" && local_port_opt.is_none()) {
            continue;
        }
        let proxy_gen_opt = local_proxy_info.and_then(|p| p.generation);
        let prov_route_id = st["route_id"].as_str().map(str::to_string);
        let prov_applied_gen = st["applied_generation"].as_str().map(str::to_string);

        let pending_cards = sqlx::query(
            "SELECT j.work, j.revision, j.payload
             FROM desktop_events j
             WHERE j.kind = 'started'
               AND json_extract(j.payload, '$.schema') = 'eis.common_info_fields.v1'
               AND json_extract(j.payload, '$.profile') = ?
               AND NOT EXISTS (
                   SELECT 1 FROM desktop_events n
                   WHERE n.work = j.work AND n.revision > j.revision
               )
             ORDER BY j.seq
             LIMIT 8",
        )
        .bind(profile_name)
        .fetch_all(&mut *state.db)
        .await?;

        for row in pending_cards {
            let work: String = row.try_get("work")?;
            let revision: i64 = row.try_get("revision")?;
            let payload_str: String = row.try_get("payload")?;
            let payload: Value = serde_json::from_str(&payload_str).unwrap_or(Value::Null);
            let Some(url) = payload["url"]
                .as_str()
                .map(str::trim)
                .filter(|s| !s.is_empty())
            else {
                if let Ok(out) = crate::browser::request(
                    state.db,
                    json!({
                        "method": "source_error",
                        "work": work,
                        "revision": revision,
                        "reason": "eis_error_page",
                    }),
                    &results_dir,
                )
                .await
                    && let Some(rev) = out["revision"].as_i64()
                {
                    record_capture_provenance(
                        state.db,
                        &work,
                        rev,
                        prov_route_id.as_deref(),
                        prov_applied_gen.as_deref(),
                    )
                    .await;
                }
                continue;
            };

            let req = DriverCardCaptureRequest {
                work: work.clone(),
                url: url.to_string(),
                profile: profile_name.to_string(),
                proxy_mode: proxy_mode_str.clone(),
                local_proxy_port: local_port_opt,
                cancel: CancellationToken::new(),
            };

            match driver.capture_card(req).await {
                Ok(DriverCardCaptureOutcome::Captured {
                    card,
                    exported_cookies,
                    exported_domain,
                    exported_user_agent,
                }) => {
                    if let Some(jar) = exported_cookies {
                        let domain = exported_domain.unwrap_or_else(|| "default".to_string());
                        let mut guard = state.runtime.shared.write().await;
                        guard.session_store.upsert_chips(
                            profile_name,
                            &domain,
                            proxy_gen_opt.clone(),
                            jar,
                            exported_user_agent,
                        );
                    }
                    match crate::browser::request(
                        state.db,
                        json!({
                            "method": "complete",
                            "work": work,
                            "card": card,
                        }),
                        &results_dir,
                    )
                    .await
                    {
                        Ok(out) => {
                            if let Some(rev) = out["revision"].as_i64() {
                                record_capture_provenance(
                                    state.db,
                                    &work,
                                    rev,
                                    prov_route_id.as_deref(),
                                    prov_applied_gen.as_deref(),
                                )
                                .await;
                            }
                        }
                        Err(complete_err) => {
                            eprintln!(
                                "[daemon] Ошибка валидации карточки work={work} на профиле {profile_name}: {}",
                                sanitize_error_text(&complete_err.to_string())
                            );
                            if let Ok(out) = crate::browser::request(
                                state.db,
                                json!({
                                    "method": "source_error",
                                    "work": work,
                                    "revision": revision,
                                    "reason": "verification_failed",
                                }),
                                &results_dir,
                            )
                            .await
                                && let Some(rev) = out["revision"].as_i64()
                            {
                                record_capture_provenance(
                                    state.db,
                                    &work,
                                    rev,
                                    prov_route_id.as_deref(),
                                    prov_applied_gen.as_deref(),
                                )
                                .await;
                            }
                        }
                    }
                }
                Ok(DriverCardCaptureOutcome::DeferredToExtension) => {
                    break;
                }
                Err(err) => {
                    eprintln!(
                        "[daemon] Ошибка захвата карточки work={work} на профиле {profile_name}: {}",
                        sanitize_error_text(&err.to_string())
                    );
                    if let Ok(out) = crate::browser::request(
                        state.db,
                        json!({
                            "method": "source_error",
                            "work": work,
                            "revision": revision,
                            "reason": "eis_error_page",
                        }),
                        &results_dir,
                    )
                    .await
                        && let Some(rev) = out["revision"].as_i64()
                    {
                        record_capture_provenance(
                            state.db,
                            &work,
                            rev,
                            prov_route_id.as_deref(),
                            prov_applied_gen.as_deref(),
                        )
                        .await;
                    }
                }
            }
        }
    }

    Ok(())
}

async fn sync_once(state: &mut SyncState<'_>) -> Result<()> {
    flush_auth_failures(state.db, state.auth_rx, state.sent_acks).await;
    flush_download_db_updates(state.db, state.db_rx).await;

    let auth_header = Zeroizing::new(format!("Bearer {}", state.runtime.token.as_str()));

    // 1. Pull desired configs from server
    let rpc_config = match &state.runtime.control_rpc {
        Some(rpc) => rpc.call("desktop:config", json!({})).await.ok(),
        None => None,
    };
    let using_rpc = rpc_config.is_some();
    let (status, retry_after, config) = if let Some(reply) = rpc_config {
        (
            reply.status(),
            reply
                .retry_after
                .map(|seconds| Duration::from_secs(seconds).min(MAX_RETRY_AFTER)),
            if reply.status().is_success() {
                Ok(reply.body)
            } else {
                Err(reply.body["error"]
                    .as_str()
                    .map(sanitize_error_text)
                    .unwrap_or_default())
            },
        )
    } else {
        let response = state
            .runtime
            .control_client
            .get(format!("{}/api/desktop/v1/config", state.runtime.base_url))
            .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
            .header(reqwest::header::ACCEPT, "application/json")
            .send()
            .await
            .context("config fetch transport error")?;
        let status = response.status();
        let retry_after = parse_retry_after(&response);
        let config = if status.is_success() {
            Ok(response
                .json::<Value>()
                .await
                .context("invalid config JSON from server")?)
        } else if matches!(
            status,
            reqwest::StatusCode::UNAUTHORIZED | reqwest::StatusCode::FORBIDDEN
        ) {
            Err(String::new())
        } else {
            Err(read_safe_error_hint(response).await)
        };
        (status, retry_after, config)
    };
    if status == reqwest::StatusCode::UNAUTHORIZED || status == reqwest::StatusCode::FORBIDDEN {
        state.proxy_manager.revoke_all().await;
        abort_all_active_downloads(state.runtime).await;
        {
            let mut guard = state.runtime.shared.write().await;
            guard.live_configs.clear();
            guard.session_store.invalidate_all();
            for info in guard.local_ports.values_mut() {
                info.mode = "blocked".to_string();
                info.generation = None;
            }
        }
        state.sent_acks.clear();
        let _ = profiles::set_proxy_desired_sync(
            state.db,
            json!({
                "revoke_all": true,
                "block_reason": "workstation_unauthorized",
            }),
        )
        .await;
        return Err(SyncHttpError {
            msg: format!(
                "Сервер отклонил рабочую станцию (HTTP {status}): проверьте токен и статус enabled в desktop:workstation."
            ),
            retry_after,
        }
        .into());
    }
    let cfg = config.map_err(|hint| SyncHttpError {
        msg: if hint.is_empty() {
            format!("config fetch failed: HTTP {status}")
        } else {
            format!("config fetch failed: HTTP {status} ({hint})")
        },
        retry_after,
    })?;
    let workstation_id = cfg["workstation_id"].clone();
    let route_profile_key = cfg["route_profile_key"]
        .as_str()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);
    let incoming_profiles = cfg["profiles"].as_array().cloned().unwrap_or_default();

    let existing_list = profiles::list(state.db, &state.runtime.db_path).await?;
    if let Some(arr) = existing_list.as_array() {
        for p in arr {
            if let Some(name) = p["name"].as_str() {
                state.created_profiles.insert(name.to_string());
                reconcile_profile_preferences_if_stopped(
                    state.db,
                    state.db_path,
                    name,
                    state.reconciled_prefs,
                    state.prefs_blocked_while_running,
                )
                .await;
            }
        }
    }

    let incoming_names = provision_profiles_fail_closed(
        state.db,
        state.db_path,
        &workstation_id,
        &incoming_profiles,
        state.created_profiles,
        state.reconciled_prefs,
        state.prefs_blocked_while_running,
        false,
    )
    .await?;

    let mut next_tier2_ready = HashSet::with_capacity(incoming_names.len());
    for name in &incoming_names {
        if !state.prefs_blocked_while_running.contains(name)
            && profiles::is_profile_tier2_download_dir_effective(state.db_path, name)
        {
            next_tier2_ready.insert(name.clone());
        }
    }
    {
        let mut guard = state.runtime.shared.write().await;
        guard.tier2_ready_profiles = next_tier2_ready;
    }

    // Reconcile per-profile transparent Rust HTTP proxies and live_configs map (NO secrets in live_configs!)
    let mut next_live_configs: HashMap<String, Value> =
        HashMap::with_capacity(incoming_profiles.len());
    let mut next_local_ports: HashMap<String, LocalProxyInfo> =
        HashMap::with_capacity(incoming_profiles.len());

    let stale_profiles: Vec<String> = {
        let guard = state.runtime.shared.read().await;
        guard
            .local_ports
            .keys()
            .filter(|k| !incoming_names.contains(*k))
            .cloned()
            .collect()
    };
    for removed in stale_profiles {
        state.proxy_manager.block_profile(&removed).await;
        abort_profile_download(state.runtime, &removed).await;
        state.sent_acks.remove(&removed);
    }

    // Defense-in-depth: never allow `<-loopback>` into proxy mode bypassList.
    let safe_bypass: Vec<String> = state
        .bypass_list
        .iter()
        .filter(|b| !b.trim().eq_ignore_ascii_case("<-loopback>"))
        .cloned()
        .collect();

    let mut next_profile_drivers: HashMap<String, DriverKind> = HashMap::new();
    for item in &incoming_profiles {
        let profile_name = item["profile"].as_str().unwrap_or_default();
        let generation = item["generation"].as_str().unwrap_or_default().to_string();
        let mode = item["mode"].as_str().unwrap_or("blocked").to_string();
        let force_revoke = item["force_revoke"].as_bool().unwrap_or(false);
        let route_id = item["route_id"].as_str().map(str::to_string);
        let driver_kind = item["driver_kind"]
            .as_str()
            .and_then(|s| s.parse::<DriverKind>().ok())
            .unwrap_or_else(|| state.runtime.drivers.default_kind());
        if !profile_name.is_empty() {
            next_profile_drivers.insert(profile_name.to_string(), driver_kind);
        }

        if mode == "proxy"
            && let Some(proxy_obj) = item["proxy"].as_object()
            && let (Some(scheme), Some(host), Some(port_num)) = (
                proxy_obj.get("scheme").and_then(Value::as_str),
                proxy_obj.get("host").and_then(Value::as_str),
                proxy_obj
                    .get("port")
                    .and_then(Value::as_u64)
                    .and_then(|p| u16::try_from(p).ok()),
            )
        {
            let credential_version = proxy_obj.get("credential_version").and_then(Value::as_i64);
            let username = proxy_obj
                .get("username")
                .and_then(Value::as_str)
                .unwrap_or("");
            let password = proxy_obj
                .get("password")
                .and_then(Value::as_str)
                .unwrap_or("");
            let auth_header_val = if !username.is_empty() || !password.is_empty() {
                Some(UpstreamProxyConfig::build_basic_auth(username, password)?)
            } else {
                None
            };

            let upstream_cfg = UpstreamProxyConfig {
                generation: generation.clone(),
                route_id: route_id.clone(),
                scheme: scheme.to_string(),
                host: host.to_string(),
                port: port_num,
                credential_version,
                proxy_auth_header: auth_header_val,
            };

            let local_port = state
                .proxy_manager
                .set_active(profile_name, upstream_cfg, force_revoke)
                .await?;

            // Expose ONLY secret-free loopback descriptor over sync.sock!
            next_live_configs.insert(
                profile_name.to_string(),
                json!({
                    "profile": profile_name,
                    "route_id": route_id,
                    "generation": generation,
                    "mode": "proxy",
                    "force_revoke": force_revoke,
                    "bypassList": safe_bypass,
                    "local_proxy_port": local_port,
                    "proxy": {
                        "scheme": "http",
                        "host": "127.0.0.1",
                        "port": local_port,
                        "credential_version": credential_version,
                    }
                }),
            );
            next_local_ports.insert(
                profile_name.to_string(),
                LocalProxyInfo {
                    port: local_port,
                    mode: "proxy".to_string(),
                    generation: Some(generation),
                },
            );
        } else if mode == "direct" {
            state.proxy_manager.block_profile(profile_name).await;
            next_live_configs.insert(
                profile_name.to_string(),
                json!({
                    "profile": profile_name,
                    "route_id": route_id,
                    "generation": generation,
                    "mode": "direct",
                    "force_revoke": false,
                }),
            );
            next_local_ports.insert(
                profile_name.to_string(),
                LocalProxyInfo {
                    port: 0,
                    mode: "direct".to_string(),
                    generation: Some(generation),
                },
            );
        } else {
            let local_port = state.proxy_manager.ensure_profile(profile_name).await?;
            state.proxy_manager.block_profile(profile_name).await;
            abort_profile_download(state.runtime, profile_name).await;
            next_live_configs.insert(
                profile_name.to_string(),
                json!({
                    "profile": profile_name,
                    "route_id": route_id,
                    "generation": generation,
                    "mode": "blocked",
                    "block_reason": item["block_reason"],
                    "force_revoke": true,
                    "local_proxy_port": local_port,
                }),
            );
            next_local_ports.insert(
                profile_name.to_string(),
                LocalProxyInfo {
                    port: local_port,
                    mode: "blocked".to_string(),
                    generation: Some(generation),
                },
            );
        }
    }

    {
        let mut guard = state.runtime.shared.write().await;
        for (prof, new_info) in &next_local_ports {
            let prev_gen = guard
                .local_ports
                .get(prof)
                .and_then(|p| p.generation.as_deref());
            if new_info.mode == "blocked" || prev_gen != new_info.generation.as_deref() {
                guard.session_store.invalidate(prof);
            }
        }
        guard.live_configs = next_live_configs;
        guard.local_ports = next_local_ports.clone();
        guard.profile_drivers = next_profile_drivers.clone();
    }

    // Apply proxy state immediately for drivers that do not depend on an MV3 extension.
    for (profile_name, info) in &next_local_ports {
        let driver = state.runtime.resolve_driver(profile_name).await;
        if driver.requires_mv3_extension() {
            continue;
        }
        let gen_str = info.generation.as_deref().unwrap_or_default();
        let port_opt = (info.mode == "proxy" && info.port > 0).then_some(info.port);
        if let Ok(ProxyApplyOutcome::AppliedImmediately {
            apply_status,
            apply_error,
        }) = driver
            .apply_proxy_state(profile_name, gen_str, &info.mode, port_opt)
            .await
        {
            let _ = sqlx::query(
                "UPDATE desktop_profile_proxies
                 SET applied_generation = desired_generation,
                     apply_status = ?,
                     apply_error = ?,
                     applied_at = unixepoch(),
                     updated_at = unixepoch()
                 WHERE profile = ? AND desired_generation = ?",
            )
            .bind(&apply_status)
            .bind(&apply_error)
            .bind(profile_name)
            .bind(gen_str)
            .execute(&mut *state.db)
            .await;
        }
    }

    // Reconcile server-driven desired_running state (if provided by server/admin panel)
    for item in &incoming_profiles {
        let Some(profile_name) = item["profile"].as_str() else {
            continue;
        };
        let Some(desired_running) = item["desired_running"].as_bool() else {
            continue;
        };
        let driver = state.runtime.resolve_driver(profile_name).await;
        let health = driver
            .inspect_profile(&state.runtime.db_path, profile_name)
            .await;
        if desired_running {
            if matches!(item["mode"].as_str(), Some("proxy" | "direct")) && !health.running {
                let res = handle_profile_start(
                    Arc::clone(state.runtime),
                    Some(profile_name.to_string()),
                    false,
                )
                .await;
                if res["status"].as_str() == Some("error") {
                    eprintln!(
                        "[daemon][WARN] desired_running=true start failed for {profile_name}: {}",
                        res["error"].as_str().unwrap_or("unknown")
                    );
                }
            }
        } else if health.running {
            let _ = handle_profile_stop(
                Arc::clone(state.runtime),
                Some(profile_name.to_string()),
                false,
            )
            .await;
        }
    }

    flush_auth_failures(state.db, state.auth_rx, state.sent_acks).await;

    // 2. Push unacknowledged proxy apply states back to server
    let profile_states = profiles::list(state.db, &state.runtime.db_path).await?;
    let mut connected_map: HashMap<String, bool> = HashMap::new();
    if let Some(arr) = profile_states.as_array() {
        for p in arr {
            if let Some(name) = p["name"].as_str() {
                connected_map.insert(name.to_string(), p["connected"].as_bool().unwrap_or(false));
            }
        }
    }
    for profile_name in &incoming_names {
        let driver = state.runtime.resolve_driver(profile_name).await;
        if !driver.requires_mv3_extension() {
            let health = driver
                .inspect_profile(&state.runtime.db_path, profile_name)
                .await;
            connected_map.insert(profile_name.clone(), health.connected);
        }
    }

    let statuses = profiles::proxy_status(state.db).await?;
    let mut status_by_profile: HashMap<String, Value> = HashMap::new();
    if let Some(arr) = statuses.as_array() {
        for st in arr {
            let Some(profile) = st["profile"].as_str() else {
                continue;
            };
            status_by_profile.insert(profile.to_string(), st.clone());
            if !incoming_names.contains(profile) {
                continue;
            }
            let connected = connected_map.get(profile).copied().unwrap_or(false);
            let effective_status = if !connected {
                "browser_disconnected"
            } else {
                st["apply_status"].as_str().unwrap_or("pending_sync")
            };
            let effective_error = if !connected {
                json!("Браузер закрыт или расширение не подключено (connected=false)")
            } else {
                st["apply_error"].clone()
            };
            if effective_status == "pending_sync" && st["applied_generation"].is_null() {
                continue;
            }
            let fingerprint = serde_json::to_string(&json!([
                st["applied_generation"],
                effective_status,
                effective_error
            ]))?;
            if state.sent_acks.get(profile) == Some(&fingerprint) {
                continue;
            }
            let ack_res = state
                .runtime
                .control_client
                .post(format!("{}/api/desktop/v1/ack", state.runtime.base_url))
                .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
                .header(reqwest::header::ACCEPT, "application/json")
                .json(&json!({
                    "profile": profile,
                    "applied_generation": st["applied_generation"],
                    "status": effective_status,
                    "error": effective_error,
                }))
                .send()
                .await;
            match ack_res {
                Ok(resp) if resp.status().is_success() => {
                    state.sent_acks.insert(profile.to_string(), fingerprint);
                }
                Ok(resp) => {
                    let code = resp.status();
                    let hint = read_safe_error_hint(resp).await;
                    eprintln!(
                        "[daemon] Не удалось отправить ACK для профиля {profile} (status={effective_status}, HTTP {code}{})",
                        if hint.is_empty() {
                            String::new()
                        } else {
                            format!(": {hint}")
                        }
                    );
                }
                Err(err) => {
                    eprintln!(
                        "[daemon] Ошибка отправки ACK для профиля {profile}: {}",
                        sanitize_error_text(&err.to_string())
                    );
                }
            }
        }
    }

    // 2.5. Execute queued card captures on non-MV3 drivers before delivering captures
    process_driver_card_captures(
        state,
        &incoming_profiles,
        &connected_map,
        &status_by_profile,
    )
    .await?;

    // 3. Deliver finished / problem events from local journal idempotently
    for _ in 0..16 {
        let next_row =
            sqlx::query("SELECT * FROM desktop_events WHERE delivered=0 ORDER BY seq LIMIT 1")
                .fetch_optional(&mut *state.db)
                .await?;
        let Some(row) = next_row else {
            break;
        };
        let ev = crate::event(row)?;
        let work = ev["work"].as_str().unwrap_or_default().to_string();
        let revision = ev["revision"].as_i64().unwrap_or(0);
        let kind = ev["kind"].as_str().unwrap_or_default();

        if matches!(
            kind,
            "finished" | "verification_failed" | "source_unavailable"
        ) {
            let start_row = sqlx::query(
                "SELECT payload FROM desktop_events WHERE work=? AND revision=1 LIMIT 1",
            )
            .bind(&work)
            .fetch_optional(&mut *state.db)
            .await?;
            let start_payload: Value = match start_row {
                Some(r) => serde_json::from_str(r.try_get("payload")?)?,
                None => Value::Null,
            };
            let profile_name = start_payload["profile"]
                .as_str()
                .map(str::trim)
                .filter(|s| !s.is_empty());
            let reg_number = start_payload["regNumber"]
                .as_str()
                .map(str::trim)
                .filter(|s| !s.is_empty());
            let schema_name = start_payload["schema"]
                .as_str()
                .unwrap_or("eis.common_info_fields.v1");

            if let (Some(profile_name), Some(reg_number)) = (profile_name, reg_number) {
                let prov = sqlx::query(
                    "SELECT route_id, applied_generation FROM desktop_capture_provenance WHERE work=? AND revision=?",
                )
                .bind(&work)
                .bind(revision)
                .fetch_optional(&mut *state.db)
                .await?;
                let prov_route = prov
                    .as_ref()
                    .and_then(|r| r.try_get::<Option<String>, _>("route_id").ok().flatten());
                let prov_gen = prov.as_ref().and_then(|r| {
                    r.try_get::<Option<String>, _>("applied_generation")
                        .ok()
                        .flatten()
                });
                let st = status_by_profile.get(profile_name);
                let route_id = prov_route
                    .map(Value::String)
                    .unwrap_or_else(|| st.map(|s| s["route_id"].clone()).unwrap_or(Value::Null));
                let applied_generation = prov_gen.map(Value::String).unwrap_or_else(|| {
                    st.map(|s| s["applied_generation"].clone())
                        .unwrap_or(Value::Null)
                });

                let capture_body = json!({
                    "work_uuid": work,
                    "work_revision": revision,
                    "profile_name": profile_name,
                    "route_id": route_id,
                    "applied_generation": applied_generation,
                    "schema_name": schema_name,
                    "reg_number": reg_number,
                    "event_kind": kind,
                    "payload": ev["payload"],
                });

                let cap_res = state
                    .runtime
                    .control_client
                    .post(format!(
                        "{}/api/desktop/v1/captures",
                        state.runtime.base_url
                    ))
                    .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
                    .header(reqwest::header::ACCEPT, "application/json")
                    .json(&capture_body)
                    .send()
                    .await;

                match cap_res {
                    Ok(resp) if resp.status().is_success() => {}
                    Ok(resp) => {
                        let code = resp.status();
                        let hint = read_safe_error_hint(resp).await;
                        if code == reqwest::StatusCode::CONFLICT
                            || code == reqwest::StatusCode::UNPROCESSABLE_ENTITY
                        {
                            let mut dl = capture_body.clone();
                            if let Some(obj) = dl.as_object_mut() {
                                obj.insert("http_status".to_string(), json!(code.as_u16()));
                                obj.insert("hint".to_string(), json!(hint));
                                obj.insert(
                                    "recorded_at".to_string(),
                                    json!(chrono_unix_timestamp()),
                                );
                            }
                            if let Err(dl_err) = append_deadletter(state.deadletter_path, &dl) {
                                eprintln!(
                                    "[daemon] Не удалось записать dead-letter для work={work}: {dl_err}"
                                );
                                break;
                            }
                            eprintln!(
                                "[daemon] Сервер отклонил событие capture work={work} rev={revision} (HTTP {code}); сохранено в dead-letter ({}).",
                                state.deadletter_path.display()
                            );
                        } else {
                            eprintln!(
                                "[daemon] Временная ошибка capture work={work} rev={revision} (HTTP {code}: {hint}); повтор на следующем тике."
                            );
                            break;
                        }
                    }
                    Err(err) => {
                        eprintln!(
                            "[daemon] Сетевая ошибка capture work={work} rev={revision}: {}",
                            sanitize_error_text(&err.to_string())
                        );
                        break;
                    }
                }
            } else {
                // DW-4: never silently drop unroutable captures; durably record in deadletter.jsonl first.
                let dl = json!({
                    "work_uuid": work,
                    "work_revision": revision,
                    "profile_name": profile_name,
                    "reg_number": reg_number,
                    "schema_name": schema_name,
                    "event_kind": kind,
                    "payload": ev["payload"],
                    "reason": "unroutable_capture_missing_profile_or_reg_number",
                    "recorded_at": chrono_unix_timestamp(),
                });
                if let Err(dl_err) = append_deadletter(state.deadletter_path, &dl) {
                    eprintln!(
                        "[daemon] Не удалось записать немаршрутизируемый capture work={work} в dead-letter: {dl_err}"
                    );
                    break;
                }
                eprintln!(
                    "[daemon] Событие capture work={work} rev={revision} без profile_name/reg_number сохранено в dead-letter ({}).",
                    state.deadletter_path.display()
                );
            }
        }

        let changed = sqlx::query(
            "UPDATE desktop_events SET delivered=1 WHERE work=? AND revision=? AND (delivered=1 OR seq=(SELECT min(seq) FROM desktop_events WHERE delivered=0))",
        )
        .bind(&work)
        .bind(revision)
        .execute(&mut *state.db)
        .await?
        .rows_affected();
        if changed != 1 {
            bail!("out-of-order acknowledgement for work={work} rev={revision}");
        }
    }

    // 4. Reap expired local download leases (including active uploads) and claim pending download tasks for ready profiles
    let expired_jobs: Vec<(String, String, CancellationToken)> = {
        let now_ms = now_unix_ms();
        let mut guard = state.runtime.shared.write().await;
        let expired_profiles: Vec<String> = guard
            .active_downloads
            .iter()
            .filter(|(_, job)| job.lease_until_ms <= now_ms)
            .map(|(p, _)| p.clone())
            .collect();
        let mut out = Vec::new();
        for p in expired_profiles {
            if let Some(job) = guard.active_downloads.remove(&p) {
                out.push((p, job.job_id, job.upload_cancel));
            }
        }
        out
    };
    for (_, expired_id, cancel_tok) in expired_jobs {
        cancel_tok.cancel();
        state.runtime.ingest.abort_job(&expired_id).await;
        let _ = sqlx::query(
            "UPDATE desktop_download_tasks SET status='expired', updated_at=unixepoch() WHERE job_id=?",
        )
        .bind(&expired_id)
        .execute(&mut *state.db)
        .await;
    }

    let effective_rpk = route_profile_key.as_deref().unwrap_or("direct");
    if route_profile_key.is_some()
        || incoming_profiles
            .iter()
            .any(|item| item["mode"].as_str() == Some("direct"))
    {
        for item in &incoming_profiles {
            let Some(profile_name) = item["profile"].as_str() else {
                continue;
            };
            let connected = connected_map.get(profile_name).copied().unwrap_or(false);
            if !connected {
                continue;
            }
            let Some(st) = status_by_profile.get(profile_name) else {
                continue;
            };
            let is_applied = matches!(st["mode"].as_str(), Some("proxy" | "direct"))
                && st["apply_status"].as_str() == Some("applied")
                && st["desired_generation"].is_string()
                && st["applied_generation"] == st["desired_generation"];
            if !is_applied {
                continue;
            }

            let (has_active, tier2_ready) = {
                let guard = state.runtime.shared.read().await;
                (
                    guard.active_downloads.contains_key(profile_name),
                    guard.tier2_ready_profiles.contains(profile_name),
                )
            };
            if has_active {
                continue;
            }

            let claim = json!({
                "profile_name": profile_name,
                "route_profile_key": effective_rpk,
                "lease_seconds": DEFAULT_DOWNLOAD_LEASE_SECS,
            });
            let body = if let Some(rpc) = state.runtime.control_rpc.as_ref().filter(|_| using_rpc) {
                match rpc.call("desktop:next", claim).await {
                    Ok(reply) if reply.status() == reqwest::StatusCode::OK => reply.body,
                    _ => continue,
                }
            } else {
                let Ok(response) = state
                    .runtime
                    .control_client
                    .post(format!(
                        "{}/api/desktop/v1/downloads/next",
                        state.runtime.base_url
                    ))
                    .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
                    .header(reqwest::header::ACCEPT, "application/json")
                    .json(&claim)
                    .send()
                    .await
                else {
                    continue;
                };
                if response.status() == reqwest::StatusCode::NO_CONTENT
                    || !response.status().is_success()
                {
                    continue;
                }
                let Ok(body) = response.json::<Value>().await else {
                    continue;
                };
                body
            };
            let Some(task) = body.get("task").filter(|t| t.is_object()) else {
                continue;
            };
            let (Some(job_id), Some(source_url)) =
                (task["id"].as_str(), task["source_url"].as_str())
            else {
                continue;
            };
            let server_lease_attempt = task["lease_attempt"]
                .as_u64()
                .filter(|&n| n >= 1)
                .unwrap_or(1);

            let driver = state.runtime.resolve_driver(profile_name).await;
            let uses_mv3 = driver.requires_mv3_extension();

            let preferred_tier = task["preferred_tier"].as_str().unwrap_or("mv3_loopback");
            if uses_mv3
                && matches!(preferred_tier, "chrome_downloads" | "downloads_api")
                && !tier2_ready
            {
                send_download_fail(
                    Arc::clone(state.runtime),
                    job_id.to_string(),
                    profile_name.to_string(),
                    server_lease_attempt,
                    "source_unavailable".to_string(),
                    Some("tier2_download_dir_not_confirmed_restart_required".to_string()),
                    true,
                    false,
                )
                .await;
                continue;
            }

            let max_bytes = task["max_bytes"].as_u64().unwrap_or(268_435_456).max(1);
            let task_kind = task["task_kind"].as_str().unwrap_or("document").to_string();
            let allow_html = task_kind == "detail_part";
            let referer_url = task["referer_url"].as_str().map(str::to_string);
            let expected_filename = task["expected_filename"].as_str().map(str::to_string);
            let allowed_redirect_hosts: Vec<String> = task["allowed_redirect_hosts"]
                .as_array()
                .map(|arr| {
                    arr.iter()
                        .filter_map(|v| v.as_str().map(|s| s.to_ascii_lowercase()))
                        .collect()
                })
                .unwrap_or_default();
            let now_ms = now_unix_ms();
            let lease_until_ms = task["lease_until"]
                .as_str()
                .and_then(parse_rfc3339_to_unix_ms)
                .unwrap_or_else(|| now_ms + DEFAULT_DOWNLOAD_LEASE_SECS * 1000);
            let ttl_ms = lease_until_ms.saturating_sub(now_ms).max(30_000);
            let lease_attempt = state.runtime.next_lease_attempt();
            let lease_token = generate_lease_token();

            let (mode, upload_reg, relative_filename, transport_tier) = if !uses_mv3 {
                ("driver_direct".to_string(), None, None, "browser_download")
            } else if matches!(preferred_tier, "chrome_downloads" | "downloads_api") {
                (
                    "downloads_api".to_string(),
                    None,
                    Some(format!("agelto-jobs/{job_id}.bin")),
                    "chrome_downloads",
                )
            } else {
                match state
                    .runtime
                    .ingest
                    .register_job_with_options(
                        job_id,
                        profile_name,
                        lease_attempt,
                        max_bytes,
                        Duration::from_millis(ttl_ms),
                        allow_html,
                    )
                    .await
                {
                    Ok(reg) => ("mv3_loopback".to_string(), Some(reg), None, "mv3_loopback"),
                    Err(err) => {
                        eprintln!("[daemon] Failed registering ingest job {job_id}: {err}");
                        continue;
                    }
                }
            };

            // Persist non-secret metadata ONLY (never bearer_token!)
            upsert_download_task_record(
                state.db,
                job_id,
                profile_name,
                source_url,
                "leased",
                None,
                None,
                None,
                expected_filename.as_deref(),
                None,
                Some(transport_tier),
            )
            .await;

            let mut guard = state.runtime.shared.write().await;
            let broker_mode = SessionBrokerMode::from_env();
            let local_proxy_info = guard.local_ports.get(profile_name).cloned();
            let broker_session = if broker_mode != SessionBrokerMode::BrowserOnly
                && matches!(mode.as_str(), "mv3_loopback" | "driver_direct")
            {
                let expected_gen = local_proxy_info
                    .as_ref()
                    .and_then(|p| p.generation.as_deref());
                guard.session_store.get_valid(profile_name, expected_gen)
            } else {
                None
            };
            let use_broker = broker_session.is_some();
            let use_direct_driver = !use_broker && !uses_mv3;
            let upload_cancel = CancellationToken::new();
            let bg_cancel = upload_cancel.clone();

            guard.active_downloads.insert(
                profile_name.to_string(),
                ActiveDownloadJob {
                    job_id: job_id.to_string(),
                    lease_attempt,
                    server_lease_attempt,
                    lease_token,
                    source_url: source_url.to_string(),
                    referer_url: referer_url.clone(),
                    expected_filename: expected_filename.clone(),
                    allowed_redirect_hosts: allowed_redirect_hosts.clone(),
                    max_bytes,
                    task_kind: task_kind.clone(),
                    allow_html,
                    mode: mode.clone(),
                    upload: upload_reg,
                    relative_filename,
                    lease_until_ms,
                    last_heartbeat_ms: now_ms,
                    uploading: use_broker || use_direct_driver,
                    upload_cancel,
                    bytes_sent: 0,
                    observed_filename: None,
                    observed_content_type: None,
                },
            );
            drop(guard);

            let local_port_opt = local_proxy_info
                .as_ref()
                .filter(|p| p.mode == "proxy" && p.port > 0)
                .map(|p| p.port);
            let proxy_mode_str = local_proxy_info
                .as_ref()
                .map(|p| p.mode.clone())
                .unwrap_or_else(|| "blocked".to_string());
            let proxy_gen_opt = local_proxy_info.and_then(|p| p.generation);

            if let Some(session) = broker_session {
                let rt_bg = Arc::clone(state.runtime);
                let job_id_bg = job_id.to_string();
                let profile_bg = profile_name.to_string();
                let source_url_bg = source_url.to_string();
                tokio::spawn(async move {
                    run_session_broker_download(
                        rt_bg,
                        driver,
                        job_id_bg,
                        profile_bg,
                        lease_attempt,
                        server_lease_attempt,
                        task_kind,
                        source_url_bg,
                        referer_url,
                        expected_filename,
                        allowed_redirect_hosts,
                        max_bytes,
                        lease_until_ms,
                        proxy_mode_str,
                        local_port_opt,
                        proxy_gen_opt,
                        session,
                        broker_mode,
                        allow_html,
                        bg_cancel,
                    )
                    .await;
                });
            } else if use_direct_driver {
                let rt_bg = Arc::clone(state.runtime);
                let job_id_bg = job_id.to_string();
                let profile_bg = profile_name.to_string();
                let source_url_bg = source_url.to_string();
                tokio::spawn(async move {
                    run_driver_download(
                        rt_bg,
                        driver,
                        job_id_bg,
                        profile_bg,
                        lease_attempt,
                        server_lease_attempt,
                        task_kind,
                        source_url_bg,
                        referer_url,
                        expected_filename,
                        max_bytes,
                        lease_until_ms,
                        proxy_mode_str,
                        local_port_opt,
                        proxy_gen_opt,
                        bg_cancel,
                    )
                    .await;
                });
            }
        }
    }

    Ok(())
}

#[allow(clippy::too_many_arguments)]
async fn run_session_broker_download(
    rt: Arc<DaemonRuntime>,
    driver: Arc<dyn BrowserDriver>,
    job_id: String,
    profile: String,
    lease_attempt: u64,
    server_lease_attempt: u64,
    task_kind: String,
    source_url: String,
    referer_url: Option<String>,
    expected_filename: Option<String>,
    allowed_redirect_hosts: Vec<String>,
    max_bytes: u64,
    lease_until_ms: u64,
    proxy_mode: String,
    local_proxy_port: Option<u16>,
    proxy_generation: Option<String>,
    session: session_broker::ProfileSession,
    broker_mode: SessionBrokerMode,
    allow_html: bool,
    cancel: CancellationToken,
) {
    let staging_path = rt
        .ingest
        .staging_dir()
        .join(format!("{job_id}.{lease_attempt}.broker.part"));
    let ca_bundle = session_broker::locate_eis_ca_bundle();
    let outcome = session_broker::download_to_staging_with_session(
        &source_url,
        referer_url.as_deref(),
        &allowed_redirect_hosts,
        max_bytes,
        local_proxy_port,
        ca_bundle.as_deref(),
        &session,
        &staging_path,
        allow_html,
        &cancel,
    )
    .await;

    let mut fallback_to_direct_driver = false;

    match outcome {
        Ok(BrokerDownloadOutcome::Downloaded {
            bytes_written,
            sha256,
            content_type,
            filename,
        }) => {
            let final_name = filename.or(expected_filename);
            let committed = ingest::CommittedUpload {
                job_id: job_id.clone(),
                profile: profile.clone(),
                staging_path,
                size_bytes: bytes_written,
                sha256_hex: sha256,
                filename: final_name.clone(),
                content_type: content_type.clone(),
            };
            let transfer_mode = if driver.requires_mv3_extension() {
                "mv3_loopback"
            } else {
                "session_broker"
            };
            run_staged_upload_task(
                rt,
                profile,
                job_id,
                lease_attempt,
                server_lease_attempt,
                committed,
                transfer_mode,
                final_name,
                content_type,
                cancel,
                lease_until_ms,
            )
            .await;
            return;
        }
        Ok(BrokerDownloadOutcome::AntibotChallenge) => {
            let _ = fs::remove_file(&staging_path);
            let mut guard = rt.shared.write().await;
            guard.session_store.invalidate(&profile);
            if broker_mode == SessionBrokerMode::BrokerOnly {
                if guard
                    .active_downloads
                    .get(&profile)
                    .is_some_and(|j| j.job_id == job_id && j.lease_attempt == lease_attempt)
                {
                    guard.active_downloads.remove(&profile);
                }
                drop(guard);
                send_download_fail(
                    rt,
                    job_id,
                    profile,
                    server_lease_attempt,
                    "anubis_blocked".to_string(),
                    Some("session_broker_anubis_challenge".to_string()),
                    true,
                    false,
                )
                .await;
                return;
            } else if !driver.requires_mv3_extension() {
                fallback_to_direct_driver = true;
            } else if let Some(job) = guard.active_downloads.get_mut(&profile)
                && job.job_id == job_id
                && job.lease_attempt == lease_attempt
            {
                // Seamless fallback to MV3 browser for the exact same leased job.
                job.uploading = false;
            }
        }
        Ok(BrokerDownloadOutcome::FallbackRecommended(reason)) => {
            let _ = fs::remove_file(&staging_path);
            eprintln!(
                "[session-broker:{profile}] fallback to driver ({}) for {job_id}: {reason}",
                driver.kind()
            );
            let mut guard = rt.shared.write().await;
            if broker_mode == SessionBrokerMode::BrokerOnly {
                if guard
                    .active_downloads
                    .get(&profile)
                    .is_some_and(|j| j.job_id == job_id && j.lease_attempt == lease_attempt)
                {
                    guard.active_downloads.remove(&profile);
                }
                drop(guard);
                send_download_fail(
                    rt,
                    job_id,
                    profile,
                    server_lease_attempt,
                    "source_unavailable".to_string(),
                    Some(reason),
                    true,
                    false,
                )
                .await;
                return;
            } else if !driver.requires_mv3_extension() {
                fallback_to_direct_driver = true;
            } else if let Some(job) = guard.active_downloads.get_mut(&profile)
                && job.job_id == job_id
                && job.lease_attempt == lease_attempt
            {
                job.uploading = false;
            }
        }
        Err(err) => {
            let _ = fs::remove_file(&staging_path);
            eprintln!("[session-broker:{profile}] error for {job_id}: {err}");
            if !driver.requires_mv3_extension() {
                fallback_to_direct_driver = true;
            } else {
                let mut guard = rt.shared.write().await;
                if let Some(job) = guard.active_downloads.get_mut(&profile)
                    && job.job_id == job_id
                    && job.lease_attempt == lease_attempt
                {
                    job.uploading = false;
                }
            }
        }
    }

    if fallback_to_direct_driver {
        run_driver_download(
            rt,
            driver,
            job_id,
            profile,
            lease_attempt,
            server_lease_attempt,
            task_kind,
            source_url,
            referer_url,
            expected_filename,
            max_bytes,
            lease_until_ms,
            proxy_mode,
            local_proxy_port,
            proxy_generation,
            cancel,
        )
        .await;
    }
}

fn chrono_unix_timestamp() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

fn now_unix_ms() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_millis() as u64)
        .unwrap_or(0)
}

/// Minimal strict RFC3339 timestamp parser (`YYYY-MM-DDTHH:MM:SS[.frac](Z|+HH:MM|-HH:MM)`)
/// returning Unix epoch milliseconds without external date crates.
pub fn parse_rfc3339_to_unix_ms(raw: &str) -> Option<u64> {
    let s = raw.trim();
    if s.len() < 20 {
        return None;
    }
    let bytes = s.as_bytes();
    if bytes[4] != b'-'
        || bytes[7] != b'-'
        || !matches!(bytes[10], b'T' | b't' | b' ')
        || bytes[13] != b':'
        || bytes[16] != b':'
    {
        return None;
    }
    let year: i64 = s[0..4].parse().ok()?;
    let month: u32 = s[5..7].parse().ok()?;
    let day: u32 = s[8..10].parse().ok()?;
    let hour: u32 = s[11..13].parse().ok()?;
    let minute: u32 = s[14..16].parse().ok()?;
    let second: u32 = s[17..19].parse().ok()?;
    if !(1..=12).contains(&month)
        || !(1..=31).contains(&day)
        || hour > 23
        || minute > 59
        || second > 60
    {
        return None;
    }

    let mut rest = &s[19..];
    let mut millis: i64 = 0;
    if let Some(after_dot) = rest.strip_prefix('.') {
        let frac_end = after_dot
            .find(|c: char| !c.is_ascii_digit())
            .unwrap_or(after_dot.len());
        let frac = &after_dot[..frac_end];
        if !frac.is_empty() {
            let mut scaled = String::with_capacity(3);
            for ch in frac.chars().take(3) {
                scaled.push(ch);
            }
            while scaled.len() < 3 {
                scaled.push('0');
            }
            millis = scaled.parse().ok()?;
        }
        rest = &after_dot[frac_end..];
    }

    let offset_secs: i64 = if rest == "Z" || rest == "z" {
        0
    } else if rest.len() == 6
        && (rest.starts_with('+') || rest.starts_with('-'))
        && &rest[3..4] == ":"
    {
        let sign = if rest.starts_with('+') { 1 } else { -1 };
        let oh: i64 = rest[1..3].parse().ok()?;
        let om: i64 = rest[4..6].parse().ok()?;
        if oh > 23 || om > 59 {
            return None;
        }
        sign * (oh * 3600 + om * 60)
    } else {
        return None;
    };

    // Howard Hinnant civil-from-days inverse algorithm (days since 1970-01-01)
    let y = year - i64::from(month <= 2);
    let era = if y >= 0 { y } else { y - 399 } / 400;
    let yoe = (y - era * 400) as u64;
    let m = month as u64;
    let d = day as u64;
    let doy = (153 * (if m > 2 { m - 3 } else { m + 9 }) + 2) / 5 + d - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    let days = era * 146_097 + doe as i64 - 719_468;

    let total_secs =
        days * 86_400 + i64::from(hour) * 3600 + i64::from(minute) * 60 + i64::from(second)
            - offset_secs;
    if total_secs < 0 {
        return None;
    }
    Some(
        (total_secs as u64)
            .saturating_mul(1000)
            .saturating_add(millis as u64),
    )
}

async fn shutdown_signal() -> Result<()> {
    #[cfg(unix)]
    {
        let mut sigterm =
            tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())?;
        tokio::select! {
            _ = sigterm.recv() => Ok(()),
            interrupt = tokio::signal::ctrl_c() => interrupt.map_err(Into::into),
        }
    }
    #[cfg(windows)]
    {
        let mut close = tokio::signal::windows::ctrl_close()?;
        tokio::select! {
            _ = close.recv() => Ok(()),
            interrupt = tokio::signal::ctrl_c() => interrupt.map_err(Into::into),
        }
    }
}

pub async fn run(opts: DaemonOptions) -> Result<()> {
    harden_process();
    let base_url = validate_server_url(&opts.server_url, opts.allow_insecure_http)?;
    let validated_bypass = validate_bypass_list(&opts.bypass_list)?;

    let sock_path = local_control::endpoint(&opts.db_path, opts.socket_path);
    #[cfg(windows)]
    ensure!(
        opts.default_driver == DriverKind::YandexMv3 && opts.chromium_bin.is_none(),
        "Windows поддерживает драйвер yandex_mv3"
    );
    let lock_path = opts.db_path.with_extension("sync.lock");
    let deadletter_path = opts.db_path.with_extension("deadletter.jsonl");
    let staging_dir = opts
        .db_path
        .parent()
        .unwrap_or_else(|| Path::new("."))
        .join("downloads");

    // DW-5: hold flock for process lifetime; NEVER unlink `sync.lock` before flock release!
    let _lock = acquire_sync_lock(&lock_path)?;
    if let Some(policy_warn) = crate::profiles::inspect_default_managed_policy().warning_summary() {
        eprintln!("[daemon][WARN] {policy_warn}");
    }
    let mut db = connect_db(opts.db_path.clone()).await?;

    let control_client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .timeout(Duration::from_millis(opts.fetch_timeout_ms.max(500)))
        .build()?;
    let control_rpc = if opts.centrifugo {
        Some(crate::control_rpc::ControlRpc::start(
            &base_url,
            opts.token.clone(),
            Duration::from_millis(opts.fetch_timeout_ms.clamp(500, 3000)),
        )?)
    } else {
        None
    };

    let upload_client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(Duration::from_secs(15))
        .timeout(Duration::from_secs(600))
        .build()?;

    let ingest = IngestServer::start(staging_dir).await?;
    let (auth_tx, mut auth_rx) = mpsc::unbounded_channel();
    let (db_tx, mut db_rx) = mpsc::unbounded_channel();
    let mut proxy_manager = ProxyManager::new(auth_tx);
    let shared = Arc::new(RwLock::new(DaemonSharedState::default()));
    let drivers = build_driver_registry(
        opts.default_driver,
        opts.browser.clone(),
        opts.chromium_bin.clone(),
        &opts.db_path,
    );
    let runtime = Arc::new(DaemonRuntime {
        shared: Arc::clone(&shared),
        ingest,
        db_path: opts.db_path.clone(),
        base_url: base_url.clone(),
        token: opts.token.clone(),
        control_client,
        control_rpc,
        s3_multipart: opts.s3_multipart,
        upload_client,
        upload_heartbeat_interval: DEFAULT_UPLOAD_HEARTBEAT_INTERVAL,
        db_tx,
        lease_seq: AtomicU64::new(1),
        drivers,
        max_open_profiles: opts.max_open_profiles.max(1),
        profile_ops_lock: tokio::sync::Mutex::new(()),
    });

    let sock_cancel = CancellationToken::new();
    let sock_task = spawn_local_server(&sock_path, Arc::clone(&runtime), sock_cancel.clone())?;

    let mut sent_acks = HashMap::new();
    let mut created_profiles = HashSet::new();
    let mut reconciled_prefs = HashSet::new();
    let mut prefs_blocked_while_running = HashSet::new();

    let mut state = SyncState {
        db: &mut db,
        db_path: &opts.db_path,
        deadletter_path: &deadletter_path,
        runtime: &runtime,
        bypass_list: &validated_bypass,
        proxy_manager: &mut proxy_manager,
        auth_rx: &mut auth_rx,
        db_rx: &mut db_rx,
        sent_acks: &mut sent_acks,
        created_profiles: &mut created_profiles,
        reconciled_prefs: &mut reconciled_prefs,
        prefs_blocked_while_running: &mut prefs_blocked_while_running,
    };

    if opts.once {
        let res = sync_once(&mut state).await;
        sock_cancel.cancel();
        let _ = sock_task.await;
        runtime.drivers.shutdown_all().await;
        runtime.ingest.shutdown().await;
        state.proxy_manager.shutdown().await;
        return res;
    }

    let base_interval = Duration::from_millis(opts.interval_ms.max(100));
    let mut current_backoff = base_interval;

    let mut shutdown = std::pin::pin!(shutdown_signal());

    loop {
        let (sleep_dur, sync_healthy) = match sync_once(&mut state).await {
            Ok(()) => {
                current_backoff = base_interval;
                let interval = if runtime
                    .control_rpc
                    .as_ref()
                    .is_some_and(|rpc| rpc.push_active())
                {
                    base_interval.max(PUSH_RECONCILE_INTERVAL)
                } else {
                    base_interval
                };
                (interval, true)
            }
            Err(sync_err) => {
                eprintln!("[daemon] {}", sanitize_error_text(&sync_err.to_string()));
                let retry_after = sync_err
                    .downcast_ref::<SyncHttpError>()
                    .and_then(|e| e.retry_after);
                let doubled = (current_backoff * 2)
                    .max(base_interval)
                    .min(MAX_RETRY_AFTER);
                current_backoff = match retry_after {
                    Some(ra) if ra > Duration::ZERO => doubled.max(ra).min(MAX_RETRY_AFTER),
                    _ => doubled,
                };
                (current_backoff, false)
            }
        };

        let now = tokio::time::Instant::now();
        let mut deadline = now + sleep_dur;
        let earliest_push_sync = now + base_interval.min(Duration::from_secs(1));
        loop {
            tokio::select! {
                result = &mut shutdown => {
                    sock_cancel.cancel();
                    let _ = sock_task.await;
                    runtime.drivers.shutdown_all().await;
                    runtime.ingest.shutdown().await;
                    state.proxy_manager.shutdown().await;
                    return result;
                }
                maybe_auth = state.auth_rx.recv() => {
                    if let Some(evt) = maybe_auth {
                        let _ = sqlx::query(
                            "UPDATE desktop_profile_proxies
                             SET apply_status = 'proxy_auth_failed',
                                 apply_error = ?,
                                 applied_generation = COALESCE(applied_generation, desired_generation),
                                 updated_at = unixepoch()
                             WHERE profile = ? AND desired_generation = ?",
                        )
                        .bind(&evt.detail)
                        .bind(&evt.profile)
                        .bind(&evt.generation)
                        .execute(&mut *state.db)
                        .await;
                        state.sent_acks.remove(&evt.profile);
                        flush_auth_failures(state.db, state.auth_rx, state.sent_acks).await;
                    }
                }
                maybe_db = state.db_rx.recv() => {
                    if let Some(upd) = maybe_db {
                        apply_download_db_update(state.db, &upd).await;
                        flush_download_db_updates(state.db, state.db_rx).await;
                        if sync_healthy && runtime.control_rpc.as_ref().is_some_and(|rpc| rpc.push_active())
                            && matches!(upd.status, "uploaded" | "failed" | "expired") {
                            deadline = deadline.min(earliest_push_sync);
                        }
                    }
                }
                _ = async {
                    if let Some(rpc) = &runtime.control_rpc {
                        rpc.wait_for_push().await;
                    }
                }, if sync_healthy && runtime.control_rpc.is_some() && deadline > earliest_push_sync => {
                    deadline = earliest_push_sync;
                }
                _ = tokio::time::sleep_until(deadline) => break,
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[cfg(unix)]
    use std::os::unix::fs::PermissionsExt;

    #[test]
    fn bypass_validator_strictly_bans_loopback_rule() {
        assert!(validate_bypass_list(&["<-loopback>".to_string()]).is_err());
        assert!(validate_bypass_list(&["  <-LOOPBACK>  ".to_string()]).is_err());
        assert!(validate_bypass_list(&["*.local,<-loopback>".to_string()]).is_err());
        assert!(validate_bypass_list(&["example.local;<-loopback>".to_string()]).is_err());
        assert_eq!(
            validate_bypass_list(&["*.internal.local".to_string(), "  ".to_string()]).unwrap(),
            vec!["*.internal.local".to_string()]
        );
    }

    #[test]
    fn parses_rfc3339_timestamps_accurately() {
        assert_eq!(parse_rfc3339_to_unix_ms("1970-01-01T00:00:00Z"), Some(0));
        assert_eq!(
            parse_rfc3339_to_unix_ms("2026-12-08T12:03:00+00:00"),
            Some(1_796_731_380_000)
        );
        assert_eq!(
            parse_rfc3339_to_unix_ms("2026-12-08T16:03:00.5+04:00"),
            Some(1_796_731_380_500)
        );
        assert_eq!(parse_rfc3339_to_unix_ms("not-a-timestamp"), None);
    }

    #[cfg(unix)]
    #[test]
    fn tier2_path_containment_blocks_traversal_and_symlinks() {
        let dir = tempfile::tempdir().unwrap();
        let downloads = dir.path().join("downloads");
        let jobs_dir = downloads.join("agelto-jobs");
        fs::create_dir_all(&jobs_dir).unwrap();
        let ok_file = jobs_dir.join("task-1.bin");
        fs::write(&ok_file, b"ok").unwrap();

        let outside = dir.path().join("secret.txt");
        fs::write(&outside, b"secret").unwrap();
        std::os::unix::fs::symlink(&outside, jobs_dir.join("escape.bin")).unwrap();

        assert!(resolve_tier2_path_contained(&downloads, "agelto-jobs/task-1.bin").is_ok());
        assert!(resolve_tier2_path_contained(&downloads, "../secret.txt").is_err());
        assert!(resolve_tier2_path_contained(&downloads, "/etc/passwd").is_err());
        assert!(resolve_tier2_path_contained(&downloads, "agelto-jobs/escape.bin").is_err());
    }

    #[test]
    fn job_start_includes_expected_filename_and_sanitizes_basenames_without_leak() {
        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e99";
        let job = ActiveDownloadJob {
            job_id: job_id.to_string(),
            lease_attempt: 1,
            server_lease_attempt: 1,
            lease_token: "tok-1".to_string(),
            source_url: "https://zakupki.gov.ru/file?id=1".to_string(),
            referer_url: Some("https://zakupki.gov.ru/card".to_string()),
            expected_filename: Some("ЛСР_01.zip".to_string()),
            allowed_redirect_hosts: vec!["zakupki.gov.ru".to_string()],
            max_bytes: 1024,
            task_kind: "document".to_string(),
            allow_html: false,
            mode: "mv3_loopback".to_string(),
            upload: None,
            relative_filename: None,
            lease_until_ms: now_unix_ms() + 60_000,
            last_heartbeat_ms: 0,
            uploading: false,
            upload_cancel: CancellationToken::new(),
            bytes_sent: 0,
            observed_filename: None,
            observed_content_type: None,
        };
        let js = job.to_job_start_json();
        assert_eq!(js["expected_filename"], "ЛСР_01.zip");
        assert_eq!(js["lease_attempt"], 1);
        assert_eq!(js["lease_token"], "tok-1");

        assert_eq!(
            sanitize_upload_basename(
                "/home/operator/.local/state/agelto/docs/Смета_2026.pdf",
                job_id
            ),
            Some("Смета_2026.pdf".to_string())
        );
        assert_eq!(
            sanitize_upload_basename(r"C:\Users\op\Downloads\contract.docx", job_id),
            Some("contract.docx".to_string())
        );
        assert_eq!(
            sanitize_upload_basename(
                &format!("/home/operator/jobs.profiles/alpha/downloads/agelto-jobs/{job_id}.bin"),
                job_id
            ),
            None
        );
        assert_eq!(
            sanitize_upload_basename(&format!("{job_id}.part"), job_id),
            None
        );
        assert_eq!(sanitize_upload_basename("..", job_id), None);
    }

    #[cfg(unix)]
    #[tokio::test]
    async fn fail_closed_provisioning_order_blocks_direct_launch_on_interruption() {
        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("jobs.sqlite");
        let mut db = connect_db(db_path.clone()).await.unwrap();
        let mut created = HashSet::new();
        let mut reconciled = HashSet::new();
        let mut blocked_while_running = HashSet::new();
        let workstation_id = json!("aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee");
        let incoming = vec![json!({
            "profile": "pxm-10",
            "route_id": "11111111-2222-4333-8444-555555555555",
            "generation": "b1:r1:e1:c1",
            "mode": "proxy",
            "force_revoke": false,
            "proxy": {
                "scheme": "http",
                "host": "10.0.0.1",
                "port": 3128,
                "credential_version": 1
            }
        })];

        // 1. Simulate crash right after persisting proxy binding and before registering profile.
        let interrupted = provision_profiles_fail_closed(
            &mut db,
            &db_path,
            &workstation_id,
            &incoming,
            &mut created,
            &mut reconciled,
            &mut blocked_while_running,
            true,
        )
        .await;
        assert!(interrupted.is_err());

        // Profile MUST NOT be launchable while interrupted (registered fails -> refuses launch).
        assert!(profiles::registered(&mut db, "pxm-10").await.is_err());
        // Proxy binding IS already persisted as managed!
        assert!(
            profiles::is_managed_proxy_profile(&mut db, "pxm-10")
                .await
                .unwrap()
        );

        // 2. Complete provisioning -> registered succeeds, managed=true, direct launch without proxy fails closed.
        provision_profiles_fail_closed(
            &mut db,
            &db_path,
            &workstation_id,
            &incoming,
            &mut created,
            &mut reconciled,
            &mut blocked_while_running,
            false,
        )
        .await
        .unwrap();
        assert!(profiles::registered(&mut db, "pxm-10").await.is_ok());
        let managed = profiles::is_managed_proxy_profile(&mut db, "pxm-10")
            .await
            .unwrap();
        assert!(managed);
        assert!(profiles::build_launch_args(&db_path, "pxm-10", managed, Ok(None), false).is_err());
    }

    async fn build_test_runtime(
        dir: &Path,
        base_url: String,
        upload_hb_interval: Duration,
    ) -> (
        Arc<DaemonRuntime>,
        mpsc::UnboundedReceiver<DownloadTaskDbUpdate>,
    ) {
        let staging = dir.join("downloads");
        let ingest = IngestServer::start(staging).await.unwrap();
        let (db_tx, db_rx) = mpsc::unbounded_channel();
        let control_client = reqwest::Client::builder()
            .redirect(reqwest::redirect::Policy::none())
            .timeout(Duration::from_secs(5))
            .build()
            .unwrap();
        let upload_client = reqwest::Client::builder()
            .redirect(reqwest::redirect::Policy::none())
            .timeout(Duration::from_secs(10))
            .build()
            .unwrap();
        let db_path = dir.join("jobs.sqlite");
        let drivers = build_driver_registry(
            DriverKind::YandexMv3,
            PathBuf::from("/usr/bin/yandex-browser"),
            None,
            &db_path,
        );
        let rt = Arc::new(DaemonRuntime {
            shared: Arc::new(RwLock::new(DaemonSharedState::default())),
            ingest,
            db_path,
            base_url,
            token: Zeroizing::new("unit-token".to_string()),
            control_client,
            control_rpc: None,
            s3_multipart: false,
            upload_client,
            upload_heartbeat_interval: upload_hb_interval,
            db_tx,
            lease_seq: AtomicU64::new(1),
            drivers,
            max_open_profiles: 10,
            profile_ops_lock: tokio::sync::Mutex::new(()),
        });
        (rt, db_rx)
    }

    #[tokio::test]
    async fn heartbeat_401_aborts_active_download_and_ingest_immediately() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        use tokio::net::TcpListener;

        let dir = tempfile::tempdir().unwrap();
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let srv_task = tokio::spawn(async move {
            if let Ok((mut sock, _)) = listener.accept().await {
                let mut buf = [0u8; 2048];
                let _ = sock.read(&mut buf).await;
                let resp = "HTTP/1.1 401 Unauthorized\r\nContent-Type: application/json\r\nContent-Length: 24\r\nConnection: close\r\n\r\n{\"error\":\"unauthorized\"}";
                let _ = sock.write_all(resp.as_bytes()).await;
            }
        });

        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            format!("http://127.0.0.1:{}", addr.port()),
            Duration::from_secs(30),
        )
        .await;

        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e01";
        let reg = rt
            .ingest
            .register_job_with_attempt(job_id, "alpha", 1, 1024 * 1024, Duration::from_secs(60))
            .await
            .unwrap();
        rt.shared.write().await.active_downloads.insert(
            "alpha".to_string(),
            ActiveDownloadJob {
                job_id: job_id.to_string(),
                lease_attempt: 1,
                server_lease_attempt: 1,
                lease_token: "tok-401".to_string(),
                source_url: "https://zakupki.gov.ru/file?id=1".to_string(),
                referer_url: None,
                expected_filename: None,
                allowed_redirect_hosts: vec![],
                max_bytes: 1024 * 1024,
                task_kind: "document".to_string(),
                allow_html: false,
                mode: "mv3_loopback".to_string(),
                upload: Some(reg),
                relative_filename: None,
                lease_until_ms: now_unix_ms() + 10_000, // remaining < 60s forces heartbeat
                last_heartbeat_ms: 0,
                uploading: false,
                upload_cancel: CancellationToken::new(),
                bytes_sent: 1024,
                observed_filename: None,
                observed_content_type: None,
            },
        );

        let reply = handle_download_event(
            Arc::clone(&rt),
            json!({"method":"download_progress","profile":"alpha","job_id":job_id,"lease_attempt":1,"lease_token":"tok-401","bytes_sent":1024}),
        )
        .await;
        assert_eq!(reply["abort"], true);
        assert_eq!(reply["http_status"], 401);
        assert!(
            !rt.shared
                .read()
                .await
                .active_downloads
                .contains_key("alpha")
        );
        assert!(
            !rt.ingest
                .extend_job_ttl(job_id, now_unix_ms() + 60_000)
                .await
        );

        let _ = srv_task.await;
        rt.ingest.shutdown().await;
    }

    #[tokio::test]
    async fn delayed_download_done_and_failed_do_not_mutate_ingest_for_wrong_profile_or_expired_lease()
     {
        let dir = tempfile::tempdir().unwrap();
        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            "http://127.0.0.1:1".to_string(),
            Duration::from_secs(30),
        )
        .await;

        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e02";
        let reg = rt
            .ingest
            .register_job_with_attempt(job_id, "beta", 2, 1024 * 1024, Duration::from_secs(60))
            .await
            .unwrap();
        let port = rt.ingest.port();

        // Commit valid data for `beta`
        let payload = b"PK\x03\x04valid-zip-bytes";
        let mut conn = tokio::net::TcpStream::connect(("127.0.0.1", port))
            .await
            .unwrap();
        let put_req = format!(
            "PUT /v1/jobs/{job_id}/chunks/0 HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nOrigin: {}\r\nSec-Fetch-Site: none\r\nAuthorization: Bearer {}\r\nContent-Type: application/octet-stream\r\nX-Chunk-Offset: 0\r\nContent-Length: {}\r\n\r\n",
            ingest::EXPECTED_EXTENSION_ORIGIN,
            reg.bearer_token.as_str(),
            payload.len()
        );
        conn.write_all(put_req.as_bytes()).await.unwrap();
        conn.write_all(payload).await.unwrap();
        let mut rbuf = [0u8; 512];
        let _ = conn.read(&mut rbuf).await.unwrap();

        let c_body =
            json!({"total_bytes": payload.len(), "expected_content_length": payload.len()})
                .to_string();
        let c_req = format!(
            "POST /v1/jobs/{job_id}/commit HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nOrigin: {}\r\nSec-Fetch-Site: none\r\nAuthorization: Bearer {}\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{c_body}",
            ingest::EXPECTED_EXTENSION_ORIGIN,
            reg.bearer_token.as_str(),
            c_body.len()
        );
        conn.write_all(c_req.as_bytes()).await.unwrap();
        let mut cout = Vec::new();
        let _ = conn.read_to_end(&mut cout).await;

        rt.shared.write().await.active_downloads.insert(
            "beta".to_string(),
            ActiveDownloadJob {
                job_id: job_id.to_string(),
                lease_attempt: 2,
                server_lease_attempt: 2,
                lease_token: "tok-attempt-2".to_string(),
                source_url: "https://zakupki.gov.ru/file?id=2".to_string(),
                referer_url: None,
                expected_filename: Some("ok.zip".to_string()),
                allowed_redirect_hosts: vec![],
                max_bytes: 1024 * 1024,
                task_kind: "document".to_string(),
                allow_html: false,
                mode: "mv3_loopback".to_string(),
                upload: Some(reg),
                relative_filename: None,
                lease_until_ms: now_unix_ms() + 60_000,
                last_heartbeat_ms: now_unix_ms(),
                uploading: false,
                upload_cancel: CancellationToken::new(),
                bytes_sent: payload.len() as u64,
                observed_filename: None,
                observed_content_type: None,
            },
        );

        // 1. Delayed download_failed from wrong profile `alpha` MUST be ignored and leave ingest intact!
        let bad_fail = handle_download_event(
            Arc::clone(&rt),
            json!({"method":"download_failed","profile":"alpha","job_id":job_id,"lease_attempt":2,"lease_token":"tok-attempt-2","error_code":"browser_timeout"}),
        )
        .await;
        assert_eq!(bad_fail["ok"], false);
        assert_eq!(bad_fail["ignored"], true);

        // 2. Delayed download_done from wrong profile `alpha` MUST NOT consume beta's committed ingest!
        let bad_done = handle_download_event(
            Arc::clone(&rt),
            json!({"method":"download_done","profile":"alpha","job_id":job_id,"lease_attempt":2,"lease_token":"tok-attempt-2"}),
        )
        .await;
        assert_eq!(bad_done["ok"], false);

        // 3. Delayed download_failed & download_done from SAME profile `beta` & SAME job_id
        //    but stale lease_attempt 1 / stale lease_token MUST NEVER abort or consume attempt 2's ingest!
        let stale_attempt_fail = handle_download_event(
            Arc::clone(&rt),
            json!({"method":"download_failed","profile":"beta","job_id":job_id,"lease_attempt":1,"lease_token":"tok-attempt-1","error_code":"browser_timeout"}),
        )
        .await;
        assert_eq!(stale_attempt_fail["ok"], false);
        assert_eq!(stale_attempt_fail["ignored"], true);
        assert_eq!(stale_attempt_fail["error"], "lease_attempt_mismatch");

        let stale_token_done = handle_download_event(
            Arc::clone(&rt),
            json!({"method":"download_done","profile":"beta","job_id":job_id,"lease_attempt":2,"lease_token":"tok-attempt-1"}),
        )
        .await;
        assert_eq!(stale_token_done["ok"], false);
        assert_eq!(stale_token_done["ignored"], true);
        assert_eq!(stale_token_done["error"], "lease_token_mismatch");

        // 4. Expired lease on `beta` MUST NOT consume committed ingest!
        rt.shared
            .write()
            .await
            .active_downloads
            .get_mut("beta")
            .unwrap()
            .lease_until_ms = 1;
        let expired_done = handle_download_event(
            Arc::clone(&rt),
            json!({"method":"download_done","profile":"beta","job_id":job_id,"lease_attempt":2,"lease_token":"tok-attempt-2"}),
        )
        .await;
        assert_eq!(expired_done["ok"], false);
        assert_eq!(expired_done["error"], "lease_expired");

        // 5. Valid active lease on `beta` STILL has committed ingest intact!
        let committed = rt
            .ingest
            .take_committed_for_lease(job_id, "beta", 2)
            .await
            .unwrap();
        assert_eq!(committed.size_bytes, payload.len() as u64);
        assert!(committed.staging_path.is_file());

        rt.ingest.shutdown().await;
    }

    #[tokio::test]
    async fn slow_upload_spawns_background_heartbeat_renewal_and_cancels_on_finish() {
        use std::sync::atomic::{AtomicUsize, Ordering};
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        use tokio::net::TcpListener;

        let dir = tempfile::tempdir().unwrap();
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let hb_count = Arc::new(AtomicUsize::new(0));
        let hb_count_srv = Arc::clone(&hb_count);
        let saw_upload_attempt = Arc::new(std::sync::atomic::AtomicBool::new(false));
        let saw_upload_attempt_srv = Arc::clone(&saw_upload_attempt);
        let cancel_srv = CancellationToken::new();
        let cancel_srv_loop = cancel_srv.clone();

        let srv_task = tokio::spawn(async move {
            loop {
                tokio::select! {
                    _ = cancel_srv_loop.cancelled() => break,
                    acc = listener.accept() => {
                        let Ok((mut sock, _)) = acc else { break; };
                        let hb_c = Arc::clone(&hb_count_srv);
                        let saw_att = Arc::clone(&saw_upload_attempt_srv);
                        tokio::spawn(async move {
                            let mut buf = Vec::new();
                            let mut tmp = [0u8; 2048];
                            let head_end = loop {
                                let Ok(n) = sock.read(&mut tmp).await else { return; };
                                if n == 0 { return; }
                                buf.extend_from_slice(&tmp[..n]);
                                if let Some(p) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
                                    break p + 4;
                                }
                            };
                            let head = String::from_utf8_lossy(&buf[..head_end]).into_owned();
                            let head_lower = head.to_ascii_lowercase();
                            let req_line = head.lines().next().unwrap_or("");
                            let body_size = head_lower
                                .lines()
                                .find_map(|line| line.strip_prefix("content-length:"))
                                .and_then(|value| value.trim().parse::<usize>().ok())
                                .unwrap_or(0);
                            while buf.len() < head_end + body_size {
                                let Ok(n) = sock.read(&mut tmp).await else { return; };
                                if n == 0 { return; }
                                buf.extend_from_slice(&tmp[..n]);
                            }
                            if req_line.contains("/heartbeat") {
                                let body_str = String::from_utf8_lossy(&buf[head_end..head_end + body_size]);
                                if body_str.contains("\"lease_attempt\":4") {
                                    hb_c.fetch_add(1, Ordering::SeqCst);
                                }
                                let body = r#"{"lease_until":"2099-01-01T00:00:00+00:00"}"#;
                                let _ = sock.write_all(format!("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len()).as_bytes()).await;
                            } else if req_line.contains("/upload") {
                                if head_lower.contains("x-desktop-lease-attempt: 4") {
                                    saw_att.store(true, Ordering::SeqCst);
                                }
                                // Simulate a slow Agelto upload (~300ms) while heartbeat ticks every 60ms
                                tokio::time::sleep(Duration::from_millis(300)).await;
                                let body = r#"{"ok":true}"#;
                                let _ = sock.write_all(format!("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len()).as_bytes()).await;
                            }
                        });
                    }
                }
            }
        });

        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            format!("http://127.0.0.1:{}", addr.port()),
            Duration::from_millis(60),
        )
        .await;

        let upload_file = dir.path().join("staged.bin");
        let content = b"%PDF-1.7\nhello slow upload";
        fs::write(&upload_file, content).unwrap();
        let sha = hex::encode(Sha256::digest(content));

        let res = stream_upload_file_to_agelto(
            Arc::clone(&rt),
            "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e03".to_string(),
            "alpha".to_string(),
            4,
            upload_file,
            content.len() as u64,
            sha,
            "mv3_loopback",
            Some("/tmp/local/path/report.pdf".to_string()),
            Some("application/pdf".to_string()),
            CancellationToken::new(),
            None,
        )
        .await;
        assert!(res.is_ok(), "slow upload failed: {:?}", res);
        assert!(
            saw_upload_attempt.load(Ordering::SeqCst),
            "expected X-Desktop-Lease-Attempt: 4 header on upload"
        );
        let count_at_finish = hb_count.load(Ordering::SeqCst);
        assert!(
            count_at_finish >= 2,
            "expected >= 2 heartbeat renewals during slow upload, got {count_at_finish}"
        );

        // Verify background heartbeat task stopped cleanly on finish (no extra heartbeats after finish).
        tokio::time::sleep(Duration::from_millis(150)).await;
        assert_eq!(hb_count.load(Ordering::SeqCst), count_at_finish);

        cancel_srv.cancel();
        let _ = srv_task.await;
        rt.ingest.shutdown().await;
    }

    #[test]
    fn compute_upload_heartbeat_interval_respects_dynamic_bounds() {
        let cap = Duration::from_secs(35);
        assert_eq!(
            compute_upload_heartbeat_interval(180_000, cap),
            Duration::from_secs(35)
        );
        assert_eq!(
            compute_upload_heartbeat_interval(20_000, cap),
            Duration::from_secs(10)
        );
        assert_eq!(
            compute_upload_heartbeat_interval(3_000, cap),
            Duration::from_secs(2)
        );
        assert_eq!(
            compute_upload_heartbeat_interval(500, cap),
            Duration::from_secs(2)
        );
    }

    #[tokio::test]
    async fn active_upload_aborts_immediately_on_profile_revocation_or_lease_loss() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        use tokio::net::TcpListener;

        let dir = tempfile::tempdir().unwrap();
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let cancel_srv = CancellationToken::new();
        let cancel_srv_loop = cancel_srv.clone();

        let srv_task = tokio::spawn(async move {
            loop {
                tokio::select! {
                    _ = cancel_srv_loop.cancelled() => break,
                    acc = listener.accept() => {
                        let Ok((mut sock, _)) = acc else { break; };
                        tokio::spawn(async move {
                            let mut buf = [0u8; 2048];
                            let _ = sock.read(&mut buf).await;
                            // Hold the upload response open for 10s to verify immediate cancellation.
                            tokio::time::sleep(Duration::from_secs(10)).await;
                            let _ = sock.write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\n{}").await;
                        });
                    }
                }
            }
        });

        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            format!("http://127.0.0.1:{}", addr.port()),
            Duration::from_secs(35),
        )
        .await;

        let upload_file = dir.path().join("staged.bin");
        let content = b"%PDF-1.7\ncancel me";
        fs::write(&upload_file, content).unwrap();
        let sha = hex::encode(Sha256::digest(content));
        let cancel_tok = CancellationToken::new();
        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e04";
        rt.shared.write().await.active_downloads.insert(
            "alpha".to_string(),
            ActiveDownloadJob {
                job_id: job_id.to_string(),
                lease_attempt: 1,
                server_lease_attempt: 1,
                lease_token: "tok-cancel".to_string(),
                source_url: "https://zakupki.gov.ru/file?id=4".to_string(),
                referer_url: None,
                expected_filename: None,
                allowed_redirect_hosts: vec![],
                max_bytes: 1024,
                task_kind: "document".to_string(),
                allow_html: false,
                mode: "mv3_loopback".to_string(),
                upload: None,
                relative_filename: None,
                lease_until_ms: now_unix_ms() + 60_000,
                last_heartbeat_ms: now_unix_ms(),
                uploading: true,
                upload_cancel: cancel_tok.clone(),
                bytes_sent: content.len() as u64,
                observed_filename: None,
                observed_content_type: None,
            },
        );

        let rt_abort = Arc::clone(&rt);
        tokio::spawn(async move {
            tokio::time::sleep(Duration::from_millis(80)).await;
            abort_profile_download(&rt_abort, "alpha").await;
        });

        let start = std::time::Instant::now();
        let res = stream_upload_file_to_agelto(
            Arc::clone(&rt),
            job_id.to_string(),
            "alpha".to_string(),
            1,
            upload_file,
            content.len() as u64,
            sha,
            "mv3_loopback",
            None,
            None,
            cancel_tok,
            Some(now_unix_ms() + 60_000),
        )
        .await;
        assert!(res.is_err());
        assert!(
            start.elapsed() < Duration::from_secs(2),
            "upload did not abort immediately on profile removal: {:?}",
            start.elapsed()
        );

        cancel_srv.cancel();
        let _ = srv_task.await;
        rt.ingest.shutdown().await;
    }

    #[tokio::test]
    async fn fail_payload_sanitizes_and_never_leaks_local_workstation_paths() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        use tokio::net::TcpListener;

        let redacted = sanitize_fail_detail(
            "canonicalize tier2 download /home/operator/.local/state/agelto/jobs.profiles/alpha/downloads/f.bin failed (Authorization: Bearer secret123)",
        );
        assert!(!redacted.contains("/home/operator"));
        assert!(!redacted.contains("secret123"));
        assert!(redacted.contains("[path]"));
        assert!(redacted.contains("[redacted]"));

        let win_redacted = sanitize_fail_detail(r"open C:\Users\op\Downloads\a.bin failed");
        assert!(!win_redacted.contains(r"C:\Users"));
        assert!(win_redacted.contains("[path]"));

        let dir = tempfile::tempdir().unwrap();
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        let captured_fails: Arc<std::sync::Mutex<Vec<Value>>> =
            Arc::new(std::sync::Mutex::new(Vec::new()));
        let captured_srv = Arc::clone(&captured_fails);
        let cancel_srv = CancellationToken::new();
        let cancel_srv_loop = cancel_srv.clone();

        let srv_task = tokio::spawn(async move {
            loop {
                tokio::select! {
                    _ = cancel_srv_loop.cancelled() => break,
                    acc = listener.accept() => {
                        let Ok((mut sock, _)) = acc else { break; };
                        let cap = Arc::clone(&captured_srv);
                        tokio::spawn(async move {
                            let mut buf = Vec::new();
                            let mut tmp = [0u8; 2048];
                            let head_end = loop {
                                let Ok(n) = sock.read(&mut tmp).await else { return; };
                                if n == 0 { return; }
                                buf.extend_from_slice(&tmp[..n]);
                                if let Some(p) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
                                    break p + 4;
                                }
                            };
                            let head = String::from_utf8_lossy(&buf[..head_end]).into_owned();
                            let content_len = head
                                .lines()
                                .find_map(|l| l.split_once(':').filter(|(k, _)| k.eq_ignore_ascii_case("content-length")).and_then(|(_, v)| v.trim().parse::<usize>().ok()))
                                .unwrap_or(0);
                            while buf.len() < head_end + content_len {
                                let Ok(n) = sock.read(&mut tmp).await else { break; };
                                if n == 0 { break; }
                                buf.extend_from_slice(&tmp[..n]);
                            }
                            if let Ok(v) = serde_json::from_slice::<Value>(&buf[head_end..head_end + content_len]) {
                                cap.lock().unwrap().push(v);
                            }
                            let _ = sock.write_all(b"HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}").await;
                        });
                    }
                }
            }
        });

        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            format!("http://127.0.0.1:{}", addr.port()),
            Duration::from_secs(30),
        )
        .await;

        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e05";
        rt.shared.write().await.active_downloads.insert(
            "alpha".to_string(),
            ActiveDownloadJob {
                job_id: job_id.to_string(),
                lease_attempt: 1,
                server_lease_attempt: 1,
                lease_token: "tok-fail-path".to_string(),
                source_url: "https://zakupki.gov.ru/file?id=5".to_string(),
                referer_url: None,
                expected_filename: None,
                allowed_redirect_hosts: vec![],
                max_bytes: 1024,
                task_kind: "document".to_string(),
                allow_html: false,
                mode: "downloads_api".to_string(),
                upload: None,
                relative_filename: Some("agelto-jobs/missing.bin".to_string()),
                lease_until_ms: now_unix_ms() + 60_000,
                last_heartbeat_ms: now_unix_ms(),
                uploading: false,
                upload_cancel: CancellationToken::new(),
                bytes_sent: 0,
                observed_filename: None,
                observed_content_type: None,
            },
        );

        let reply = handle_download_event(
            Arc::clone(&rt),
            json!({
                "method": "download_tier2_complete",
                "profile": "alpha",
                "job_id": job_id,
                "lease_attempt": 1,
                "lease_token": "tok-fail-path",
                "download_id": 55,
                "relative_path": "agelto-jobs/missing.bin",
            }),
        )
        .await;
        assert_eq!(reply["ok"], false);
        assert!(reply.get("cleanup_download_id").is_none());

        {
            let fails = captured_fails.lock().unwrap();
            assert_eq!(fails.len(), 1);
            let detail = fails[0]["detail"].as_str().unwrap();
            let dir_str = dir.path().to_string_lossy();
            assert!(
                !detail.contains(dir_str.as_ref()),
                "local path leaked: {detail}"
            );
            assert!(
                !detail.contains("jobs.profiles"),
                "profile path leaked: {detail}"
            );
            assert!(
                !detail.contains('/'),
                "unexpected slash path in fail detail: {detail}"
            );
        }

        cancel_srv.cancel();
        let _ = srv_task.await;
        rt.ingest.shutdown().await;
    }

    #[tokio::test]
    async fn tier2_staging_failure_preserves_source_and_omits_cleanup_download_id() {
        let dir = tempfile::tempdir().unwrap();
        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            "http://127.0.0.1:1".to_string(),
            Duration::from_secs(30),
        )
        .await;

        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e06";
        let downloads_dir = profiles::profile_root(&rt.db_path, "alpha").join("downloads");
        let src_file = downloads_dir.join("agelto-jobs").join("keep-me.bin");
        fs::create_dir_all(src_file.parent().unwrap()).unwrap();
        fs::write(&src_file, b"%PDF-1.7\nkeep").unwrap();

        // Force a non-EXDEV staging failure by placing a non-empty directory at the staged target path.
        let staged_path = rt.ingest.staging_dir().join(format!("{job_id}.tier2.part"));
        fs::create_dir_all(staged_path.join("blocker")).unwrap();

        rt.shared.write().await.active_downloads.insert(
            "alpha".to_string(),
            ActiveDownloadJob {
                job_id: job_id.to_string(),
                lease_attempt: 1,
                server_lease_attempt: 1,
                lease_token: "tok-stage-fail".to_string(),
                source_url: "https://zakupki.gov.ru/file?id=6".to_string(),
                referer_url: None,
                expected_filename: None,
                allowed_redirect_hosts: vec![],
                max_bytes: 1024,
                task_kind: "document".to_string(),
                allow_html: false,
                mode: "downloads_api".to_string(),
                upload: None,
                relative_filename: Some("agelto-jobs/keep-me.bin".to_string()),
                lease_until_ms: now_unix_ms() + 60_000,
                last_heartbeat_ms: now_unix_ms(),
                uploading: false,
                upload_cancel: CancellationToken::new(),
                bytes_sent: 0,
                observed_filename: None,
                observed_content_type: None,
            },
        );

        let reply = handle_download_event(
            Arc::clone(&rt),
            json!({
                "method": "download_tier2_complete",
                "profile": "alpha",
                "job_id": job_id,
                "lease_attempt": 1,
                "lease_token": "tok-stage-fail",
                "download_id": 77,
                "relative_path": "agelto-jobs/keep-me.bin",
            }),
        )
        .await;
        assert_eq!(reply["ok"], false);
        assert_eq!(reply["error"], "staging_move_failed");
        assert!(reply.get("cleanup_download_id").is_none());
        assert!(
            src_file.is_file(),
            "source file MUST NOT be deleted on staging failure"
        );

        rt.ingest.shutdown().await;
    }

    #[test]
    fn append_deadletter_appends_multiple_entries_with_dir_fsync() {
        let dir = tempfile::tempdir().unwrap();
        let dl_path = dir.path().join("jobs.deadletter.jsonl");
        append_deadletter(&dl_path, &json!({"seq": 1})).unwrap();
        append_deadletter(&dl_path, &json!({"seq": 2})).unwrap();
        let content = fs::read_to_string(&dl_path).unwrap();
        assert_eq!(content.lines().count(), 2);
        #[cfg(unix)]
        assert_eq!(
            fs::metadata(&dl_path).unwrap().permissions().mode() & 0o777,
            0o600
        );
    }

    #[cfg(unix)]
    #[tokio::test]
    async fn running_profile_with_unconfigured_prefs_is_not_modified_and_gates_tier2() {
        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("jobs.sqlite");
        let mut db = connect_db(db_path.clone()).await.unwrap();
        let root = profiles::profile_root(&db_path, "alpha");
        let prefs_path = root.join("data/Default/Preferences");
        fs::create_dir_all(prefs_path.parent().unwrap()).unwrap();
        let orig_bytes = serde_json::to_vec_pretty(&json!({
            "download": {"default_directory": "/tmp/wrong-dir"}
        }))
        .unwrap();
        fs::write(&prefs_path, &orig_bytes).unwrap();
        let lock_path = root.join("data/SingletonLock");
        std::os::unix::fs::symlink(format!("localhost-{}", std::process::id()), &lock_path)
            .unwrap();

        let mut reconciled = HashSet::new();
        let mut blocked_while_running = HashSet::new();

        // While running, Preferences MUST NOT be overwritten and profile is marked blocked for Tier-2.
        reconcile_profile_preferences_if_stopped(
            &mut db,
            &db_path,
            "alpha",
            &mut reconciled,
            &mut blocked_while_running,
        )
        .await;
        assert_eq!(fs::read(&prefs_path).unwrap(), orig_bytes);
        assert!(blocked_while_running.contains("alpha"));
        assert!(!reconciled.contains("alpha"));

        // Verify Tier-2 escalation is blocked when `tier2_ready_profiles` does not contain `alpha`.
        let (rt, _db_rx) = build_test_runtime(
            dir.path(),
            "http://127.0.0.1:1".to_string(),
            Duration::from_secs(30),
        )
        .await;
        let job_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e07";
        rt.shared.write().await.active_downloads.insert(
            "alpha".to_string(),
            ActiveDownloadJob {
                job_id: job_id.to_string(),
                lease_attempt: 1,
                server_lease_attempt: 1,
                lease_token: "tok-gate".to_string(),
                source_url: "https://zakupki.gov.ru/file?id=7".to_string(),
                referer_url: None,
                expected_filename: None,
                allowed_redirect_hosts: vec![],
                max_bytes: 1024,
                task_kind: "document".to_string(),
                allow_html: false,
                mode: "mv3_loopback".to_string(),
                upload: None,
                relative_filename: None,
                lease_until_ms: now_unix_ms() + 60_000,
                last_heartbeat_ms: now_unix_ms(),
                uploading: false,
                upload_cancel: CancellationToken::new(),
                bytes_sent: 0,
                observed_filename: None,
                observed_content_type: None,
            },
        );
        let fail_reply = handle_download_event(
            Arc::clone(&rt),
            json!({
                "method": "download_failed",
                "profile": "alpha",
                "job_id": job_id,
                "lease_attempt": 1,
                "lease_token": "tok-gate",
                "error_code": "browser_timeout",
                "fallback_to_downloads_recommended": true,
            }),
        )
        .await;
        assert_eq!(fail_reply["ok"], true);
        assert!(fail_reply.get("escalated_to_tier2").is_none());

        // Once browser stops (SingletonLock removed), reconciliation updates Preferences cleanly and Tier-2 becomes effective.
        fs::remove_file(&lock_path).unwrap();
        reconcile_profile_preferences_if_stopped(
            &mut db,
            &db_path,
            "alpha",
            &mut reconciled,
            &mut blocked_while_running,
        )
        .await;
        assert!(!blocked_while_running.contains("alpha"));
        assert!(reconciled.contains("alpha"));
        assert!(profiles::is_profile_tier2_download_dir_effective(
            &db_path, "alpha"
        ));

        rt.ingest.shutdown().await;
    }

    #[test]
    fn copy_to_private_staging_blocking_moves_and_fsyncs_atomically() {
        let dir = tempfile::tempdir().unwrap();
        let src = dir.path().join("src/file.bin");
        let dst = dir.path().join("staging/file.tier2.part");
        fs::create_dir_all(src.parent().unwrap()).unwrap();
        fs::write(&src, b"%PDF-1.7\ncross-fs-payload").unwrap();

        copy_to_private_staging_blocking(&src, &dst).unwrap();
        assert!(!src.exists());
        assert_eq!(fs::read(&dst).unwrap(), b"%PDF-1.7\ncross-fs-payload");
        #[cfg(unix)]
        assert_eq!(
            fs::metadata(&dst).unwrap().permissions().mode() & 0o777,
            0o600
        );
    }

    #[tokio::test]
    async fn chromium_cdp_driver_applies_proxy_and_completes_download_upload_without_mv3() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        use tokio::net::TcpListener;

        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("jobs.sqlite");
        let cdp_cfg = ChromiumCdpConfig::for_db_path(&db_path);
        if cdp_cfg.resolve_binary().is_none() {
            eprintln!("skipping chromium_cdp daemon e2e test: no local Chromium binary found");
            return;
        }

        // 1. Local target server serving an inline payload + session cookie.
        let payload = b"agelto-cdp-e2e-payload-0123456789";
        let expected_sha = hex::encode(Sha256::digest(payload));
        let target_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let target_port = target_listener.local_addr().unwrap().port();
        let target_server = tokio::spawn(async move {
            let (mut sock, _) = target_listener.accept().await.unwrap();
            let mut buf = [0u8; 2048];
            let _ = sock.read(&mut buf).await;
            let resp = format!(
                "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=utf-8\r\nSet-Cookie: cdp_sess=ok42; Path=/\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                payload.len()
            );
            sock.write_all(resp.as_bytes()).await.unwrap();
            sock.write_all(payload).await.unwrap();
        });

        // 2. Mock Laravel control/upload server.
        let acks: Arc<tokio::sync::Mutex<Vec<Value>>> =
            Arc::new(tokio::sync::Mutex::new(Vec::new()));
        /// (transfer mode, SHA-256 header, body) of every upload the mock API received.
        type RecordedUploads = Vec<(String, String, Vec<u8>)>;
        let uploads: Arc<tokio::sync::Mutex<RecordedUploads>> =
            Arc::new(tokio::sync::Mutex::new(Vec::new()));
        let acks_srv = Arc::clone(&acks);
        let uploads_srv = Arc::clone(&uploads);
        let api_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let api_port = api_listener.local_addr().unwrap().port();
        let api_cancel = CancellationToken::new();
        let api_cancel_srv = api_cancel.clone();
        let job_claimed = Arc::new(std::sync::atomic::AtomicBool::new(false));
        let job_claimed_srv = Arc::clone(&job_claimed);

        let api_server = tokio::spawn(async move {
            loop {
                let accept_res = tokio::select! {
                    _ = api_cancel_srv.cancelled() => break,
                    r = api_listener.accept() => r,
                };
                let Ok((mut sock, _)) = accept_res else {
                    break;
                };
                let acks_c = Arc::clone(&acks_srv);
                let uploads_c = Arc::clone(&uploads_srv);
                let claimed_c = Arc::clone(&job_claimed_srv);
                tokio::spawn(async move {
                    let mut req_buf = Vec::new();
                    let mut tmp = [0u8; 4096];
                    let header_end;
                    loop {
                        let n = sock.read(&mut tmp).await.unwrap_or(0);
                        if n == 0 {
                            return;
                        }
                        req_buf.extend_from_slice(&tmp[..n]);
                        if let Some(pos) = req_buf.windows(4).position(|w| w == b"\r\n\r\n") {
                            header_end = pos + 4;
                            break;
                        }
                    }
                    let header_str = String::from_utf8_lossy(&req_buf[..header_end]).to_string();
                    let mut lines = header_str.lines();
                    let req_line = lines.next().unwrap_or("");
                    let mut content_length = 0_usize;
                    let mut transfer_mode = String::new();
                    let mut sha_header = String::new();
                    for line in lines {
                        if let Some((k, v)) = line.split_once(':') {
                            match k.trim().to_ascii_lowercase().as_str() {
                                "content-length" => {
                                    content_length = v.trim().parse().unwrap_or(0);
                                }
                                "x-transfer-mode" => transfer_mode = v.trim().to_string(),
                                "x-content-sha256" => sha_header = v.trim().to_string(),
                                _ => {}
                            }
                        }
                    }
                    let mut body = req_buf[header_end..].to_vec();
                    while body.len() < content_length {
                        let n = sock.read(&mut tmp).await.unwrap_or(0);
                        if n == 0 {
                            break;
                        }
                        body.extend_from_slice(&tmp[..n]);
                    }
                    body.truncate(content_length);

                    let (status, resp_body) = if req_line.starts_with("GET /api/desktop/v1/config")
                    {
                        (
                            "200 OK",
                            json!({
                                "workstation_id": "ws-cdp-1",
                                "route_profile_key": null,
                                "profiles": [{
                                    "profile": "cdp-prof-1",
                                    "driver_kind": "chromium_cdp",
                                    "mode": "direct",
                                    "generation": "b1:direct",
                                    "force_revoke": false,
                                }]
                            })
                            .to_string(),
                        )
                    } else if req_line.starts_with("POST /api/desktop/v1/ack") {
                        if let Ok(v) = serde_json::from_slice::<Value>(&body) {
                            acks_c.lock().await.push(v);
                        }
                        ("200 OK", json!({"ok": true}).to_string())
                    } else if req_line.starts_with("POST /api/desktop/v1/downloads/next") {
                        if !claimed_c.swap(true, Ordering::SeqCst) {
                            (
                                "200 OK",
                                json!({
                                    "task": {
                                        "id": "job-cdp-1",
                                        "task_kind": "detail_part",
                                        "source_url": format!("http://127.0.0.1:{target_port}/item"),
                                        "max_bytes": 1048576,
                                        "lease_attempt": 1,
                                        "preferred_tier": "mv3_loopback",
                                    }
                                })
                                .to_string(),
                            )
                        } else {
                            ("204 No Content", String::new())
                        }
                    } else if req_line
                        .starts_with("POST /api/desktop/v1/downloads/job-cdp-1/upload")
                    {
                        uploads_c
                            .lock()
                            .await
                            .push((transfer_mode, sha_header, body));
                        ("200 OK", json!({"ok": true}).to_string())
                    } else {
                        ("404 Not Found", json!({"error": "not_found"}).to_string())
                    };
                    let resp = format!(
                        "HTTP/1.1 {status}\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{resp_body}",
                        resp_body.len()
                    );
                    let _ = sock.write_all(resp.as_bytes()).await;
                });
            }
        });

        let mut db = connect_db(db_path.clone()).await.unwrap();
        let (rt, mut db_rx) = build_test_runtime(
            dir.path(),
            format!("http://127.0.0.1:{api_port}"),
            Duration::from_secs(30),
        )
        .await;
        let (auth_tx, mut auth_rx) = mpsc::unbounded_channel();
        let mut proxy_manager = ProxyManager::new(auth_tx);
        let mut sent_acks = HashMap::new();
        let mut created_profiles = HashSet::new();
        let mut reconciled_prefs = HashSet::new();
        let mut prefs_blocked = HashSet::new();
        let deadletter = dir.path().join("deadletter.jsonl");
        let bypass = Vec::new();
        let mut state = SyncState {
            db: &mut db,
            db_path: &db_path,
            deadletter_path: &deadletter,
            runtime: &rt,
            bypass_list: &bypass,
            proxy_manager: &mut proxy_manager,
            auth_rx: &mut auth_rx,
            db_rx: &mut db_rx,
            sent_acks: &mut sent_acks,
            created_profiles: &mut created_profiles,
            reconciled_prefs: &mut reconciled_prefs,
            prefs_blocked_while_running: &mut prefs_blocked,
        };

        // Single sync_once must apply proxy immediately (no MV3 extension), ACK applied,
        // claim the task, and dispatch ChromiumCdpDriver in background!
        sync_once(&mut state).await.unwrap();

        let ack_list = acks.lock().await.clone();
        assert_eq!(
            ack_list.len(),
            1,
            "expected immediate applied ACK without MV3"
        );
        assert_eq!(ack_list[0]["profile"], "cdp-prof-1");
        assert_eq!(ack_list[0]["status"], "applied");
        assert_eq!(ack_list[0]["applied_generation"], "b1:direct");

        // Wait for background ChromiumCdpDriver download + upload to finish.
        let deadline = tokio::time::Instant::now() + Duration::from_secs(20);
        loop {
            if !uploads.lock().await.is_empty() {
                break;
            }
            assert!(
                tokio::time::Instant::now() < deadline,
                "timed out waiting for chromium_cdp upload"
            );
            tokio::time::sleep(Duration::from_millis(50)).await;
        }

        let uploaded = uploads.lock().await.clone();
        assert_eq!(uploaded.len(), 1);
        assert_eq!(uploaded[0].0, "browser_fetch");
        assert_eq!(uploaded[0].1, expected_sha);
        assert_eq!(uploaded[0].2, payload);

        // Verify exported cookies were stored in SessionStore with CHIPS jar!
        {
            let guard = rt.shared.read().await;
            let meta = guard.session_store.list_metadata(&HashMap::new());
            assert_eq!(meta.len(), 1);
            assert_eq!(meta[0]["profile"], "cdp-prof-1");
            assert!(meta[0]["chipsCookieCount"].as_u64().unwrap_or(0) >= 1);
        }

        rt.drivers.shutdown_all().await;
        rt.ingest.shutdown().await;
        proxy_manager.shutdown().await;
        api_cancel.cancel();
        let _ = target_server.await;
        let _ = api_server.await;
    }

    #[tokio::test]
    async fn chromium_cdp_driver_captures_queued_card_and_delivers_to_captures_endpoint() {
        use tokio::io::{AsyncReadExt, AsyncWriteExt};
        use tokio::net::TcpListener;
        use uuid::Uuid;

        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("jobs.sqlite");
        let cdp_cfg = ChromiumCdpConfig::for_db_path(&db_path);
        if cdp_cfg.resolve_binary().is_none() {
            eprintln!("skipping chromium_cdp card daemon e2e test: no local Chromium binary found");
            return;
        }

        let card_html = concat!(
            "<!DOCTYPE html><html><head><meta charset=\"utf-8\"></head><body>",
            "<a class=\"cardMainInfo__purchaseLink\">№ 0338200009125000001</a>",
            "<section class=\"blockInfo__section\">",
            "<span class=\"section__title\">Идентификационный код закупки (ИКЗ)</span>",
            "<span class=\"section__info\">252410001365041010100100020011811244</span>",
            "</section>",
            "<section class=\"blockInfo__section\">",
            "<span class=\"section__title\">Наименование объекта закупки</span>",
            "<span class=\"section__info\">Поставка оборудования</span>",
            "</section>",
            "</body></html>"
        );

        // 1. Local loopback server serving one valid card HTML and one invalid error page.
        let card_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let card_port = card_listener.local_addr().unwrap().port();
        let card_cancel = CancellationToken::new();
        let card_cancel_srv = card_cancel.clone();
        let card_server = tokio::spawn(async move {
            loop {
                let acc = tokio::select! {
                    _ = card_cancel_srv.cancelled() => break,
                    r = card_listener.accept() => r,
                };
                let Ok((mut sock, _)) = acc else {
                    break;
                };
                tokio::spawn(async move {
                    let mut buf = [0u8; 4096];
                    let Ok(n) = sock.read(&mut buf).await else {
                        return;
                    };
                    if n == 0 {
                        return;
                    }
                    let req = String::from_utf8_lossy(&buf[..n]);
                    let path = req
                        .lines()
                        .next()
                        .and_then(|l| l.split_whitespace().nth(1))
                        .unwrap_or("/");
                    if path == "/card-ok" {
                        let resp = format!(
                            "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nSet-Cookie: cdp_card_sess=ok99; Path=/\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                            card_html.len()
                        );
                        let _ = sock.write_all(resp.as_bytes()).await;
                        let _ = sock.write_all(card_html.as_bytes()).await;
                    } else {
                        let body = b"<html><body>error page</body></html>";
                        let resp = format!(
                            "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                            body.len()
                        );
                        let _ = sock.write_all(resp.as_bytes()).await;
                        let _ = sock.write_all(body).await;
                    }
                    let _ = sock.shutdown().await;
                });
            }
        });

        // 2. Mock Laravel control API server recording POST /api/desktop/v1/captures.
        let captures: Arc<tokio::sync::Mutex<Vec<Value>>> =
            Arc::new(tokio::sync::Mutex::new(Vec::new()));
        let captures_srv = Arc::clone(&captures);
        let api_listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let api_port = api_listener.local_addr().unwrap().port();
        let api_cancel = CancellationToken::new();
        let api_cancel_srv = api_cancel.clone();
        let api_server = tokio::spawn(async move {
            loop {
                let acc = tokio::select! {
                    _ = api_cancel_srv.cancelled() => break,
                    r = api_listener.accept() => r,
                };
                let Ok((mut sock, _)) = acc else {
                    break;
                };
                let captures_c = Arc::clone(&captures_srv);
                tokio::spawn(async move {
                    let mut req_buf = Vec::new();
                    let mut tmp = [0u8; 4096];
                    let header_end;
                    loop {
                        let n = sock.read(&mut tmp).await.unwrap_or(0);
                        if n == 0 {
                            return;
                        }
                        req_buf.extend_from_slice(&tmp[..n]);
                        if let Some(pos) = req_buf.windows(4).position(|w| w == b"\r\n\r\n") {
                            header_end = pos + 4;
                            break;
                        }
                    }
                    let header_str = String::from_utf8_lossy(&req_buf[..header_end]).to_string();
                    let mut lines = header_str.lines();
                    let req_line = lines.next().unwrap_or("");
                    let mut content_length = 0_usize;
                    for line in lines {
                        if let Some((k, v)) = line.split_once(':')
                            && k.trim().eq_ignore_ascii_case("content-length")
                        {
                            content_length = v.trim().parse().unwrap_or(0);
                        }
                    }
                    let mut body = req_buf[header_end..].to_vec();
                    while body.len() < content_length {
                        let n = sock.read(&mut tmp).await.unwrap_or(0);
                        if n == 0 {
                            break;
                        }
                        body.extend_from_slice(&tmp[..n]);
                    }
                    body.truncate(content_length);

                    let (status, resp_body) = if req_line.starts_with("GET /api/desktop/v1/config")
                    {
                        (
                            "200 OK",
                            json!({
                                "workstation_id": "ws-cdp-card",
                                "route_profile_key": null,
                                "profiles": [{
                                    "profile": "cdp-card-1",
                                    "driver_kind": "chromium_cdp",
                                    "route_id": "route-card-1",
                                    "mode": "direct",
                                    "generation": "b1:card-direct",
                                    "force_revoke": false,
                                }]
                            })
                            .to_string(),
                        )
                    } else if req_line.starts_with("POST /api/desktop/v1/ack") {
                        ("200 OK", json!({"ok": true}).to_string())
                    } else if req_line.starts_with("POST /api/desktop/v1/captures") {
                        if let Ok(v) = serde_json::from_slice::<Value>(&body) {
                            captures_c.lock().await.push(v);
                        }
                        ("200 OK", json!({"ok": true}).to_string())
                    } else if req_line.starts_with("POST /api/desktop/v1/downloads/next") {
                        ("204 No Content", String::new())
                    } else {
                        ("404 Not Found", json!({"error": "not_found"}).to_string())
                    };
                    let resp = format!(
                        "HTTP/1.1 {status}\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{resp_body}",
                        resp_body.len()
                    );
                    let _ = sock.write_all(resp.as_bytes()).await;
                });
            }
        });

        let mut db = connect_db(db_path.clone()).await.unwrap();
        let work_ok = Uuid::parse_str("11111111-2222-4333-8444-555555555501").unwrap();
        let work_err = Uuid::parse_str("11111111-2222-4333-8444-555555555502").unwrap();
        crate::append(
            &mut db,
            work_ok,
            0,
            "started",
            json!({
                "schema": "eis.common_info_fields.v1",
                "url": format!("http://127.0.0.1:{card_port}/card-ok"),
                "regNumber": "0338200009125000001",
                "profile": "cdp-card-1",
            }),
        )
        .await
        .unwrap();
        crate::append(
            &mut db,
            work_err,
            0,
            "started",
            json!({
                "schema": "eis.common_info_fields.v1",
                "url": format!("http://127.0.0.1:{card_port}/card-bad"),
                "regNumber": "0338200009125000002",
                "profile": "cdp-card-1",
            }),
        )
        .await
        .unwrap();

        let (rt, mut db_rx) = build_test_runtime(
            dir.path(),
            format!("http://127.0.0.1:{api_port}"),
            Duration::from_secs(30),
        )
        .await;
        let (auth_tx, mut auth_rx) = mpsc::unbounded_channel();
        let mut proxy_manager = ProxyManager::new(auth_tx);
        let mut sent_acks = HashMap::new();
        let mut created_profiles = HashSet::new();
        let mut reconciled_prefs = HashSet::new();
        let mut prefs_blocked = HashSet::new();
        let deadletter = dir.path().join("deadletter.jsonl");
        let bypass = Vec::new();
        let mut state = SyncState {
            db: &mut db,
            db_path: &db_path,
            deadletter_path: &deadletter,
            runtime: &rt,
            bypass_list: &bypass,
            proxy_manager: &mut proxy_manager,
            auth_rx: &mut auth_rx,
            db_rx: &mut db_rx,
            sent_acks: &mut sent_acks,
            created_profiles: &mut created_profiles,
            reconciled_prefs: &mut reconciled_prefs,
            prefs_blocked_while_running: &mut prefs_blocked,
        };

        // Single sync_once must capture both cards and immediately deliver them to /api/desktop/v1/captures!
        sync_once(&mut state).await.unwrap();

        let delivered = captures.lock().await.clone();
        assert_eq!(delivered.len(), 2, "expected 2 delivered card events");

        let ok_cap = delivered
            .iter()
            .find(|c| c["work_uuid"] == work_ok.to_string())
            .expect("missing finished capture");
        assert_eq!(ok_cap["event_kind"], "finished");
        assert_eq!(ok_cap["work_revision"], 2);
        assert_eq!(ok_cap["profile_name"], "cdp-card-1");
        assert_eq!(ok_cap["route_id"], "route-card-1");
        assert_eq!(ok_cap["applied_generation"], "b1:card-direct");
        assert_eq!(ok_cap["schema_name"], "eis.common_info_fields.v1");
        assert_eq!(ok_cap["reg_number"], "0338200009125000001");
        assert_eq!(ok_cap["payload"]["regNumber"], "0338200009125000001");
        assert_eq!(ok_cap["payload"]["fields"].as_array().unwrap().len(), 2);

        let err_cap = delivered
            .iter()
            .find(|c| c["work_uuid"] == work_err.to_string())
            .expect("missing source_unavailable capture");
        assert_eq!(err_cap["event_kind"], "source_unavailable");
        assert_eq!(err_cap["work_revision"], 2);
        assert_eq!(err_cap["route_id"], "route-card-1");
        assert_eq!(err_cap["applied_generation"], "b1:card-direct");
        assert_eq!(err_cap["payload"]["reason"], "eis_error_page");

        // Verify exported cookies were persisted in SessionStore.
        {
            let guard = rt.shared.read().await;
            let meta = guard.session_store.list_metadata(&HashMap::new());
            assert_eq!(meta.len(), 1);
            assert_eq!(meta[0]["profile"], "cdp-card-1");
            assert!(meta[0]["chipsCookieCount"].as_u64().unwrap_or(0) >= 1);
        }

        rt.drivers.shutdown_all().await;
        rt.ingest.shutdown().await;
        proxy_manager.shutdown().await;
        card_cancel.cancel();
        api_cancel.cancel();
        let _ = card_server.await;
        let _ = api_server.await;
    }
}
