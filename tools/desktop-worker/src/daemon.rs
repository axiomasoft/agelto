use crate::SCHEMA;
use crate::profiles;
use crate::proxy::{AuthFailureEvent, ProxyManager, UpstreamProxyConfig};
use anyhow::{Context, Result, bail, ensure};
use serde_json::{Value, json};
use sqlx::sqlite::{SqliteConnectOptions, SqliteSynchronous};
use sqlx::{Connection, Row, SqliteConnection};
use std::collections::{HashMap, HashSet};
use std::fs::{self, File};
use std::io::Write;
use std::os::unix::fs::{DirBuilderExt, OpenOptionsExt, PermissionsExt};
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::time::Duration;
use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};
use tokio::net::{UnixListener, UnixStream};
use tokio::sync::{RwLock, Semaphore, mpsc};
use tokio_util::sync::CancellationToken;
use zeroize::Zeroizing;

const MAX_SOCKETS: usize = 32;
const SOCK_IO_TIMEOUT: Duration = Duration::from_secs(2);
const MAX_RETRY_AFTER: Duration = Duration::from_secs(60);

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
}

#[derive(Clone)]
struct LocalProxyInfo {
    port: u16,
    mode: String,
    generation: Option<String>,
}

#[derive(Default)]
struct DaemonSharedState {
    live_configs: HashMap<String, Value>,
    local_ports: HashMap<String, LocalProxyInfo>,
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
        !env_name.is_empty() && env_name.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'_'),
        "invalid token environment variable name: {env_name:?}"
    );
    let val = std::env::var(env_name).with_context(|| {
        format!("Sync token environment variable {env_name} is required (never pass tokens in argv)")
    })?;
    ensure!(
        !val.trim().is_empty(),
        "Sync token environment variable {env_name} must not be empty"
    );
    Ok(Zeroizing::new(val))
}

pub fn validate_server_url(raw: &str, allow_insecure_http: bool) -> Result<String> {
    let parsed = reqwest::Url::parse(raw)
        .context("Invalid server URL: expected a valid http(s) URL")?;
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

fn sanitize_error_text(msg: &str) -> String {
    let mut out = String::with_capacity(msg.len());
    let mut rest = msg;
    while let Some(idx) = rest.to_ascii_lowercase().find("bearer ") {
        out.push_str(&rest[..idx + 7]);
        out.push_str("[redacted]");
        let after = &rest[idx + 7..];
        let skip = after.find(|c: char| c.is_whitespace()).unwrap_or(after.len());
        rest = &after[skip..];
    }
    out.push_str(rest);
    out
}

fn parse_retry_after(res: &reqwest::Response) -> Option<Duration> {
    let raw = res.headers().get(reqwest::header::RETRY_AFTER)?.to_str().ok()?;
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
        fs::DirBuilder::new()
            .recursive(true)
            .mode(0o700)
            .create(parent)?;
    }
    let mut file = fs::OpenOptions::new()
        .create(true)
        .truncate(false)
        .read(true)
        .write(true)
        .mode(0o600)
        .open(lock_path)?;
    file.set_permissions(fs::Permissions::from_mode(0o600))?;
    file.try_lock()
        .with_context(|| format!("Another sync daemon is already holding {}", lock_path.display()))?;
    let _ = file.set_len(0);
    let _ = writeln!(file, "{}", std::process::id());
    let _ = file.flush();
    Ok(file)
}

async fn connect_db(db_path: &Path) -> Result<SqliteConnection> {
    if let Some(parent) = db_path.parent() {
        fs::DirBuilder::new()
            .recursive(true)
            .mode(0o700)
            .create(parent)?;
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

fn spawn_unix_socket_server(
    sock_path: &Path,
    shared: Arc<RwLock<DaemonSharedState>>,
    cancel: CancellationToken,
) -> Result<tokio::task::JoinHandle<()>> {
    if let Some(parent) = sock_path.parent() {
        fs::DirBuilder::new()
            .recursive(true)
            .mode(0o700)
            .create(parent)?;
    }
    if sock_path.exists() {
        let _ = fs::remove_file(sock_path);
    }

    let listener = UnixListener::bind(sock_path)
        .with_context(|| format!("bind daemon Unix socket at {}", sock_path.display()))?;
    fs::set_permissions(sock_path, fs::Permissions::from_mode(0o600))?;

    let expected_uid = unsafe { libc::geteuid() };
    let sem = Arc::new(Semaphore::new(MAX_SOCKETS));

    let handle = tokio::spawn(async move {
        loop {
            tokio::select! {
                _ = cancel.cancelled() => break,
                accepted = listener.accept() => {
                    match accepted {
                        Ok((stream, _)) => {
                            let Ok(permit) = Arc::clone(&sem).try_acquire_owned() else {
                                drop(stream);
                                continue;
                            };
                            let state = Arc::clone(&shared);
                            tokio::spawn(async move {
                                let _permit = permit;
                                handle_unix_client(stream, expected_uid, state).await;
                            });
                        }
                        Err(_) => {
                            tokio::time::sleep(Duration::from_millis(25)).await;
                        }
                    }
                }
            }
        }
    });

    Ok(handle)
}

async fn handle_unix_client(
    stream: UnixStream,
    expected_uid: u32,
    shared: Arc<RwLock<DaemonSharedState>>,
) {
    let Ok(cred) = stream.peer_cred() else {
        return;
    };
    if cred.uid() != expected_uid {
        return;
    }

    let (read_half, mut write_half) = stream.into_split();
    let mut reader = BufReader::new(read_half);
    let mut line = String::new();
    let read_res = tokio::time::timeout(SOCK_IO_TIMEOUT, reader.read_line(&mut line)).await;
    let Ok(Ok(n)) = read_res else {
        return;
    };
    if n == 0 || line.len() > 4096 {
        return;
    }

    let reply = match serde_json::from_str::<Value>(line.trim()) {
        Ok(req) => {
            if req["ping"].as_bool() == Some(true) {
                json!({
                    "ok": true,
                    "daemon": "rust",
                    "pid": std::process::id(),
                })
            } else if let Some(profile) = req["local_proxy"].as_str() {
                let guard = shared.read().await;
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
                let guard = shared.read().await;
                guard.live_configs.get(profile).cloned().unwrap_or(Value::Null)
            } else {
                Value::Null
            }
        }
        Err(_) => Value::Null,
    };

    let mut payload = serde_json::to_vec(&reply).unwrap_or_else(|_| b"null".to_vec());
    payload.push(b'\n');
    let _ = tokio::time::timeout(SOCK_IO_TIMEOUT, write_half.write_all(&payload)).await;
    let _ = write_half.shutdown().await;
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
    if let Some(parent) = deadletter_path.parent() {
        fs::DirBuilder::new()
            .recursive(true)
            .mode(0o700)
            .create(parent)?;
    }
    let mut file = fs::OpenOptions::new()
        .create(true)
        .append(true)
        .mode(0o600)
        .open(deadletter_path)?;
    file.set_permissions(fs::Permissions::from_mode(0o600))?;
    writeln!(file, "{entry}")?;
    file.flush()?;
    Ok(())
}

struct SyncState<'a> {
    db: &'a mut SqliteConnection,
    db_path: &'a Path,
    deadletter_path: &'a Path,
    client: &'a reqwest::Client,
    base_url: &'a str,
    token: &'a Zeroizing<String>,
    bypass_list: &'a [String],
    proxy_manager: &'a mut ProxyManager,
    shared: &'a Arc<RwLock<DaemonSharedState>>,
    auth_rx: &'a mut mpsc::UnboundedReceiver<AuthFailureEvent>,
    sent_acks: &'a mut HashMap<String, String>,
    created_profiles: &'a mut HashSet<String>,
}

async fn sync_once(state: &mut SyncState<'_>) -> Result<()> {
    flush_auth_failures(state.db, state.auth_rx, state.sent_acks).await;

    let auth_header = Zeroizing::new(format!("Bearer {}", state.token.as_str()));

    // 1. Pull desired configs from server
    let cfg_res = state
        .client
        .get(format!("{}/api/desktop/v1/config", state.base_url))
        .header(reqwest::header::AUTHORIZATION, auth_header.as_str())
        .header(reqwest::header::ACCEPT, "application/json")
        .send()
        .await
        .context("config fetch transport error")?;

    let status = cfg_res.status();
    let retry_after = parse_retry_after(&cfg_res);
    if status == reqwest::StatusCode::UNAUTHORIZED || status == reqwest::StatusCode::FORBIDDEN {
        state.proxy_manager.revoke_all().await;
        {
            let mut guard = state.shared.write().await;
            guard.live_configs.clear();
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
    if !status.is_success() {
        let hint = read_safe_error_hint(cfg_res).await;
        let msg = if hint.is_empty() {
            format!("config fetch failed: HTTP {status}")
        } else {
            format!("config fetch failed: HTTP {status} ({hint})")
        };
        return Err(SyncHttpError { msg, retry_after }.into());
    }

    let cfg: Value = cfg_res.json().await.context("invalid config JSON from server")?;
    let workstation_id = cfg["workstation_id"].clone();
    let incoming_profiles = cfg["profiles"]
        .as_array()
        .cloned()
        .unwrap_or_default();

    let existing_list = profiles::list(state.db).await?;
    if let Some(arr) = existing_list.as_array() {
        for p in arr {
            if let Some(name) = p["name"].as_str() {
                state.created_profiles.insert(name.to_string());
            }
        }
    }

    let mut desired_batch = Vec::with_capacity(incoming_profiles.len());
    let mut incoming_names = HashSet::with_capacity(incoming_profiles.len());
    for item in &incoming_profiles {
        let profile_name = item["profile"].as_str().context("missing profile name in config")?;
        incoming_names.insert(profile_name.to_string());
        if !state.created_profiles.contains(profile_name) {
            profiles::create(state.db, state.db_path, profile_name).await?;
            state.created_profiles.insert(profile_name.to_string());
        }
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

    profiles::set_proxy_desired_sync(
        state.db,
        json!({
            "workstation_id": workstation_id,
            "profiles": desired_batch,
            "prune_missing": true,
            "block_reason": "binding_deleted",
        }),
    )
    .await?;

    // Reconcile per-profile transparent Rust HTTP proxies and live_configs map (NO secrets in live_configs!)
    let mut next_live_configs: HashMap<String, Value> = HashMap::with_capacity(incoming_profiles.len());
    let mut next_local_ports: HashMap<String, LocalProxyInfo> = HashMap::with_capacity(incoming_profiles.len());

    let stale_profiles: Vec<String> = {
        let guard = state.shared.read().await;
        guard
            .local_ports
            .keys()
            .filter(|k| !incoming_names.contains(*k))
            .cloned()
            .collect()
    };
    for removed in stale_profiles {
        state.proxy_manager.block_profile(&removed).await;
        state.sent_acks.remove(&removed);
    }

    for item in &incoming_profiles {
        let profile_name = item["profile"].as_str().unwrap_or_default();
        let generation = item["generation"].as_str().unwrap_or_default().to_string();
        let mode = item["mode"].as_str().unwrap_or("blocked").to_string();
        let force_revoke = item["force_revoke"].as_bool().unwrap_or(false);
        let route_id = item["route_id"].as_str().map(str::to_string);

        if mode == "proxy"
            && let Some(proxy_obj) = item["proxy"].as_object()
            && let (Some(scheme), Some(host), Some(port_num)) = (
                proxy_obj.get("scheme").and_then(Value::as_str),
                proxy_obj.get("host").and_then(Value::as_str),
                proxy_obj.get("port").and_then(Value::as_u64).and_then(|p| u16::try_from(p).ok()),
            )
        {
            let credential_version = proxy_obj.get("credential_version").and_then(Value::as_i64);
            let username = proxy_obj.get("username").and_then(Value::as_str).unwrap_or("");
            let password = proxy_obj.get("password").and_then(Value::as_str).unwrap_or("");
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
                    "bypassList": state.bypass_list,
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
        } else {
            let local_port = state.proxy_manager.ensure_profile(profile_name).await?;
            state.proxy_manager.block_profile(profile_name).await;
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
        let mut guard = state.shared.write().await;
        guard.live_configs = next_live_configs;
        guard.local_ports = next_local_ports;
    }

    flush_auth_failures(state.db, state.auth_rx, state.sent_acks).await;

    // 2. Push unacknowledged proxy apply states back to server
    let profile_states = profiles::list(state.db).await?;
    let mut connected_map: HashMap<String, bool> = HashMap::new();
    if let Some(arr) = profile_states.as_array() {
        for p in arr {
            if let Some(name) = p["name"].as_str() {
                connected_map.insert(name.to_string(), p["connected"].as_bool().unwrap_or(false));
            }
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
                .client
                .post(format!("{}/api/desktop/v1/ack", state.base_url))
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

    // 3. Deliver finished / problem events from local journal idempotently
    for _ in 0..16 {
        let next_row = sqlx::query("SELECT * FROM desktop_events WHERE delivered=0 ORDER BY seq LIMIT 1")
            .fetch_optional(&mut *state.db)
            .await?;
        let Some(row) = next_row else {
            break;
        };
        let ev = crate::event(row)?;
        let work = ev["work"].as_str().unwrap_or_default().to_string();
        let revision = ev["revision"].as_i64().unwrap_or(0);
        let kind = ev["kind"].as_str().unwrap_or_default();

        if matches!(kind, "finished" | "verification_failed" | "source_unavailable") {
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
            let profile_name = start_payload["profile"].as_str();
            let reg_number = start_payload["regNumber"].as_str();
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
                    .client
                    .post(format!("{}/api/desktop/v1/captures", state.base_url))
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

    Ok(())
}

fn chrono_unix_timestamp() -> u64 {
    std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

pub async fn run(opts: DaemonOptions) -> Result<()> {
    harden_process();
    let base_url = validate_server_url(&opts.server_url, opts.allow_insecure_http)?;

    let sock_path = opts
        .socket_path
        .unwrap_or_else(|| opts.db_path.with_extension("sync.sock"));
    let lock_path = opts.db_path.with_extension("sync.lock");
    let deadletter_path = opts.db_path.with_extension("deadletter.jsonl");

    let _lock = acquire_sync_lock(&lock_path)?;
    let mut db = connect_db(&opts.db_path).await?;

    let client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .timeout(Duration::from_millis(opts.fetch_timeout_ms.max(500)))
        .build()?;

    let (auth_tx, mut auth_rx) = mpsc::unbounded_channel();
    let mut proxy_manager = ProxyManager::new(auth_tx);
    let shared = Arc::new(RwLock::new(DaemonSharedState::default()));
    let sock_cancel = CancellationToken::new();
    let sock_task = spawn_unix_socket_server(&sock_path, Arc::clone(&shared), sock_cancel.clone())?;

    let mut sent_acks = HashMap::new();
    let mut created_profiles = HashSet::new();

    let mut state = SyncState {
        db: &mut db,
        db_path: &opts.db_path,
        deadletter_path: &deadletter_path,
        client: &client,
        base_url: &base_url,
        token: &opts.token,
        bypass_list: &opts.bypass_list,
        proxy_manager: &mut proxy_manager,
        shared: &shared,
        auth_rx: &mut auth_rx,
        sent_acks: &mut sent_acks,
        created_profiles: &mut created_profiles,
    };

    if opts.once {
        let res = sync_once(&mut state).await;
        sock_cancel.cancel();
        let _ = sock_task.await;
        state.proxy_manager.shutdown().await;
        let _ = fs::remove_file(&sock_path);
        let _ = fs::remove_file(&lock_path);
        return res;
    }

    let base_interval = Duration::from_millis(opts.interval_ms.max(100));
    let mut current_backoff = base_interval;

    let mut sigterm =
        tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())?;
    let mut sigint =
        tokio::signal::unix::signal(tokio::signal::unix::SignalKind::interrupt())?;

    loop {
        let sleep_dur = match sync_once(&mut state).await {
            Ok(()) => {
                current_backoff = base_interval;
                base_interval
            }
            Err(sync_err) => {
                eprintln!("[daemon] {}", sanitize_error_text(&sync_err.to_string()));
                let retry_after = sync_err
                    .downcast_ref::<SyncHttpError>()
                    .and_then(|e| e.retry_after);
                let doubled = (current_backoff * 2).max(base_interval).min(MAX_RETRY_AFTER);
                current_backoff = match retry_after {
                    Some(ra) if ra > Duration::ZERO => doubled.max(ra).min(MAX_RETRY_AFTER),
                    _ => doubled,
                };
                current_backoff
            }
        };

        let deadline = tokio::time::Instant::now() + sleep_dur;
        loop {
            tokio::select! {
                _ = sigterm.recv() => {
                    sock_cancel.cancel();
                    let _ = sock_task.await;
                    state.proxy_manager.shutdown().await;
                    let _ = fs::remove_file(&sock_path);
                    let _ = fs::remove_file(&lock_path);
                    return Ok(());
                }
                _ = sigint.recv() => {
                    sock_cancel.cancel();
                    let _ = sock_task.await;
                    state.proxy_manager.shutdown().await;
                    let _ = fs::remove_file(&sock_path);
                    let _ = fs::remove_file(&lock_path);
                    return Ok(());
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
                _ = tokio::time::sleep_until(deadline) => break,
            }
        }
    }
}
