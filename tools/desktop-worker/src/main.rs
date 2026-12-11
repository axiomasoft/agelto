mod browser;
mod control_rpc;
mod daemon;
mod desktop_os;
mod driver;
mod html_card;
mod ingest;
mod local_control;
mod multipart_upload;
mod profiles;
mod proxy;
mod session_broker;
mod upload_failure;

use anyhow::{Context, Result, bail, ensure};
use clap::{Parser, Subcommand};
use serde_json::{Value, json};
use sqlx::sqlite::{SqliteConnectOptions, SqliteRow, SqliteSynchronous};
use sqlx::{Connection, Row, SqliteConnection};
use std::{io::Read, path::PathBuf, time::Duration};
use uuid::Uuid;

#[derive(Parser)]
struct Cli {
    /// Path to the worker journal in a private local directory.
    #[arg(long)]
    db: Option<PathBuf>,
    #[command(subcommand)]
    command: Command,
}

fn default_browser() -> PathBuf {
    #[cfg(unix)]
    return PathBuf::from("/usr/bin/yandex-browser");
    #[cfg(windows)]
    {
        let paths = ["LOCALAPPDATA", "ProgramFiles", "ProgramFiles(x86)"]
            .into_iter()
            .filter_map(std::env::var_os)
            .map(|dir| PathBuf::from(dir).join("Yandex/YandexBrowser/Application/browser.exe"));
        paths
            .into_iter()
            .find(|path| path.is_file())
            .unwrap_or_else(|| {
                PathBuf::from(r"C:\Program Files\Yandex\YandexBrowser\Application\browser.exe")
            })
    }
}

#[derive(Subcommand)]
enum Command {
    /// Queue a common-info capture for the local browser.
    QueueCard {
        work: Uuid,
        procedure: String,
        number: String,
        #[arg(long)]
        profile: Option<String>,
    },
    /// Create an isolated Yandex user-data directory and register its native host.
    ProfileCreate {
        name: String,
    },
    /// Open the dedicated profile in the regular desktop browser (foreground, interactive).
    ProfileOpen {
        name: String,
        #[arg(long, default_value_os_t = default_browser())]
        browser: PathBuf,
    },
    /// Start a managed browser profile via the running daemon (detached, idempotent singleton).
    ProfileStart {
        name: Option<String>,
        #[arg(long, default_value_t = false)]
        all: bool,
    },
    /// Stop a managed browser profile via the running daemon.
    ProfileStop {
        name: Option<String>,
        #[arg(long, default_value_t = false)]
        all: bool,
    },
    /// Report which registered profiles have a live extension connection.
    Profiles,
    /// Record non-secret desired proxy metadata for a profile (JSON on stdin).
    ProxyDesired,
    /// Atomically synchronize non-secret desired proxy metadata for all profiles of a workstation (JSON on stdin).
    ProxyDesiredSync,
    /// Show desired vs applied proxy state for all managed profiles.
    ProxyStatus,
    /// Show RAM-only Session-Broker metadata (active Anubis JWT cookies per profile, no secret values).
    Sessions,
    /// Check workstation readiness (browser, policy, profiles, extension connection, proxy sync).
    Doctor {
        #[arg(long, default_value_os_t = default_browser())]
        browser: PathBuf,
        #[arg(long)]
        driver: Option<String>,
        #[arg(long)]
        chromium_bin: Option<PathBuf>,
    },
    #[command(hide = true)]
    NativeHost {
        name: String,
        origin: String,
    },
    /// Сохранить токен станции из stdin в хранилище DPAPI текущего пользователя.
    #[cfg(windows)]
    StoreToken,
    /// Run the unified Rust sync daemon and per-profile transparent local HTTP CONNECT proxy.
    Daemon {
        #[arg(long)]
        server: Option<String>,
        #[arg(long, default_value = "AGELTO_SYNC_TOKEN")]
        token_env: String,
        #[arg(long, default_value_t = 3000)]
        interval_ms: u64,
        #[arg(long, default_value_t = 10000)]
        fetch_timeout_ms: u64,
        #[arg(long)]
        bypass: Vec<String>,
        #[arg(long, default_value_t = false)]
        allow_insecure_http: bool,
        #[arg(long)]
        socket: Option<PathBuf>,
        #[arg(long, default_value_t = false)]
        once: bool,
        #[arg(long, default_value_os_t = default_browser())]
        browser: PathBuf,
        #[arg(long)]
        driver: Option<String>,
        #[arg(long)]
        chromium_bin: Option<PathBuf>,
        #[arg(long, default_value_t = 10)]
        max_open_profiles: usize,
    },
    /// Import a common-info HTML file saved by the operator.
    ImportCard {
        work: Uuid,
        file: PathBuf,
    },
    /// Internal browser adapter protocol. One JSON request on stdin.
    #[command(hide = true)]
    BrowserRequest,
    /// Register the work UUID. Read its immutable description as JSON on stdin.
    Start {
        work: Uuid,
    },
    /// Record the last completed step as JSON on stdin.
    Checkpoint {
        work: Uuid,
        revision: i64,
    },
    /// Suspend work and persist the operator event. Read JSON details on stdin.
    Pause {
        work: Uuid,
        revision: i64,
    },
    /// Record an explicit operator decision to resume.
    Resume {
        work: Uuid,
        revision: i64,
    },
    /// Persist the structured result supplied on stdin.
    Finish {
        work: Uuid,
        revision: i64,
    },
    Cancel {
        work: Uuid,
        revision: i64,
    },
    /// Read the current state or a particular revision.
    Show {
        work: Uuid,
        revision: Option<i64>,
    },
    /// List unfinished work after restart. Page by the last returned work UUID.
    Recover {
        after: Option<Uuid>,
    },
    /// Read the oldest event awaiting acknowledgement.
    Next,
    /// Confirm receipt after the consumer has durably handled the event.
    Ack {
        work: Uuid,
        revision: i64,
    },
}

const SCHEMA: &str = "
CREATE TABLE IF NOT EXISTS desktop_events (
    seq INTEGER PRIMARY KEY,
    work TEXT NOT NULL,
    revision INTEGER NOT NULL CHECK(revision > 0),
    kind TEXT NOT NULL,
    payload TEXT NOT NULL,
    delivered INTEGER NOT NULL DEFAULT 0 CHECK(delivered IN (0,1)),
    UNIQUE(work, revision)
);
CREATE INDEX IF NOT EXISTS desktop_pending ON desktop_events(seq) WHERE delivered=0;
CREATE TABLE IF NOT EXISTS desktop_profiles (
    name TEXT PRIMARY KEY, session TEXT, seen INTEGER
);
CREATE TABLE IF NOT EXISTS desktop_result_files (
    work TEXT PRIMARY KEY,
    revision INTEGER NOT NULL,
    FOREIGN KEY(work, revision) REFERENCES desktop_events(work, revision)
);
CREATE TABLE IF NOT EXISTS desktop_capture_provenance (
    work TEXT NOT NULL,
    revision INTEGER NOT NULL,
    route_id TEXT,
    applied_generation TEXT,
    PRIMARY KEY(work, revision)
);
CREATE TABLE IF NOT EXISTS desktop_profile_proxies (
    profile TEXT PRIMARY KEY,
    workstation_id TEXT,
    route_id TEXT,
    desired_generation TEXT,
    applied_generation TEXT,
    apply_status TEXT NOT NULL DEFAULT 'pending_sync',
    apply_error TEXT,
    mode TEXT NOT NULL DEFAULT 'blocked',
    scheme TEXT,
    host TEXT,
    port INTEGER,
    credential_version INTEGER,
    force_revoke INTEGER NOT NULL DEFAULT 0,
    updated_at INTEGER,
    applied_at INTEGER
);
CREATE UNIQUE INDEX IF NOT EXISTS desktop_profile_proxies_active_route
    ON desktop_profile_proxies(route_id) WHERE mode='proxy' AND route_id IS NOT NULL;
CREATE TABLE IF NOT EXISTS desktop_download_tasks (
    job_id TEXT PRIMARY KEY,
    profile TEXT NOT NULL,
    source_url TEXT NOT NULL,
    status TEXT NOT NULL,
    staging_path TEXT,
    sha256 TEXT,
    size_bytes INTEGER,
    filename TEXT,
    content_type TEXT,
    transport_tier TEXT,
    updated_at INTEGER
);
";

fn input() -> Result<Value> {
    const LIMIT: u64 = 8 * 1024 * 1024;
    let mut bytes = Vec::new();
    std::io::stdin().take(LIMIT + 1).read_to_end(&mut bytes)?;
    ensure!(bytes.len() as u64 <= LIMIT, "JSON exceeds 8 MiB");
    let value: Value = serde_json::from_slice(&bytes).context("expected JSON on stdin")?;
    ensure!(value.is_object(), "expected a JSON object");
    Ok(value)
}

fn event(row: SqliteRow) -> Result<Value> {
    Ok(json!({
        "work": row.try_get::<String, _>("work")?,
        "revision": row.try_get::<i64, _>("revision")?,
        "kind": row.try_get::<String, _>("kind")?,
        "payload": serde_json::from_str::<Value>(row.try_get("payload")?)?,
    }))
}

async fn append(
    db: &mut SqliteConnection,
    work: Uuid,
    expected: i64,
    kind: &str,
    payload: Value,
) -> Result<Value> {
    let mut tx = db.begin_with("BEGIN IMMEDIATE").await?;
    let result = append_in_transaction(&mut tx, work, expected, kind, payload).await?;
    tx.commit().await?;
    Ok(result)
}

async fn append_in_transaction(
    tx: &mut sqlx::Transaction<'_, sqlx::Sqlite>,
    work: Uuid,
    expected: i64,
    kind: &str,
    payload: Value,
) -> Result<Value> {
    let work = work.to_string();
    ensure!(expected >= 0, "negative revision");
    let revision = expected.checked_add(1).context("revision overflow")?;
    let value = json!({"work": work, "revision": revision, "kind": kind, "payload": payload});
    let existing = sqlx::query("SELECT * FROM desktop_events WHERE work=? AND revision=?")
        .bind(&work)
        .bind(revision)
        .fetch_optional(&mut **tx)
        .await?;
    if let Some(row) = existing {
        ensure!(
            event(row)? == value,
            "conflicting operation at revision {revision}"
        );
        return Ok(value);
    }

    let latest = sqlx::query(
        "SELECT revision, kind FROM desktop_events WHERE work=? ORDER BY revision DESC LIMIT 1",
    )
    .bind(&work)
    .fetch_optional(&mut **tx)
    .await?;
    let (current, previous) = match &latest {
        Some(row) => (row.try_get("revision")?, row.try_get("kind")?),
        None => (0_i64, ""),
    };
    ensure!(
        expected == current,
        "expected revision {expected}, found {current}"
    );
    let allowed = match previous {
        "" => kind == "started",
        "operator_action_required" => {
            matches!(
                kind,
                "resumed" | "source_unavailable" | "verification_failed" | "cancelled"
            )
        }
        "source_unavailable" => matches!(kind, "resumed" | "verification_failed" | "cancelled"),
        "verification_failed" => matches!(kind, "finished" | "cancelled"),
        "started" | "checkpoint" | "resumed" => matches!(
            kind,
            "checkpoint"
                | "operator_action_required"
                | "source_unavailable"
                | "verification_failed"
                | "finished"
                | "cancelled"
        ),
        _ => false,
    };
    ensure!(allowed, "invalid transition from {previous:?} to {kind}");
    sqlx::query("INSERT INTO desktop_events(work, revision, kind, payload) VALUES(?,?,?,?)")
        .bind(work)
        .bind(revision)
        .bind(kind)
        .bind(payload.to_string())
        .execute(&mut **tx)
        .await?;
    Ok(value)
}

pub(crate) fn resolve_asset(relative: &str) -> PathBuf {
    if let Ok(exe) = std::env::current_exe()
        && let Some(dir) = exe.parent()
    {
        for candidate in [dir.join(relative), dir.join("..").join("..").join(relative)] {
            if candidate.exists() {
                return std::fs::canonicalize(&candidate)
                    .or_else(|_| std::path::absolute(&candidate))
                    .unwrap_or(candidate);
            }
        }
    }
    PathBuf::from(env!("CARGO_MANIFEST_DIR")).join(relative)
}

#[tokio::main]
async fn main() -> Result<()> {
    #[cfg(windows)]
    let native_origin = {
        let mut positional = std::env::args_os()
            .skip(1)
            .filter(|arg| !arg.to_string_lossy().starts_with("--parent-window="));
        positional.next().filter(|origin| {
            positional.next().is_none()
                && origin.to_string_lossy().starts_with("chrome-extension://")
        })
    };
    #[cfg(windows)]
    let cli = if let Some(origin) = native_origin {
        let db = std::env::var_os("AGELTO_NATIVE_DB")
            .context("браузер должен быть запущен через desktop-worker daemon")?;
        let profile = std::env::var("AGELTO_NATIVE_PROFILE")
            .context("браузер не привязан к профилю desktop-worker")?;
        Cli {
            db: Some(db.into()),
            command: Command::NativeHost {
                name: profile,
                origin: origin
                    .into_string()
                    .map_err(|_| anyhow::anyhow!("некорректный origin расширения"))?,
            },
        }
    } else {
        Cli::parse()
    };
    #[cfg(unix)]
    let cli = Cli::parse();
    let path = match cli.db {
        Some(path) => std::path::absolute(path)?,
        None => {
            #[cfg(unix)]
            let state = std::env::var_os("XDG_STATE_HOME")
                .map(PathBuf::from)
                .filter(|p| p.is_absolute())
                .or_else(|| std::env::var_os("HOME").map(|h| PathBuf::from(h).join(".local/state")))
                .context("no default state directory; specify --db")?
                .join("agelto/desktop");
            #[cfg(windows)]
            let state = desktop_os::windows::state_dir()?;
            desktop_os::create_private_dir(&state)?;
            state.join("jobs.sqlite")
        }
    };
    #[cfg(windows)]
    if matches!(cli.command, Command::StoreToken) {
        let mut token = zeroize::Zeroizing::new(String::new());
        std::io::stdin().take(4097).read_to_string(&mut token)?;
        let ciphertext = desktop_os::windows::protect_token(token.trim().as_bytes())?;
        profiles::install_file(&path.with_extension("sync-token.dpapi"), &ciphertext, 0o600)?;
        println!("Токен станции сохранён для текущего пользователя Windows");
        return Ok(());
    }
    if let Command::Daemon {
        server,
        token_env,
        interval_ms,
        fetch_timeout_ms,
        bypass,
        allow_insecure_http,
        socket,
        once,
        browser,
        driver,
        chromium_bin,
        max_open_profiles,
    } = cli.command
    {
        let server_url = server
            .or_else(|| std::env::var("AGELTO_SYNC_URL").ok())
            .filter(|s| !s.trim().is_empty())
            .context("Set --server or AGELTO_SYNC_URL environment variable.")?;
        #[cfg(unix)]
        let token = daemon::read_token_from_env(&token_env)?;
        #[cfg(windows)]
        let token = if token_env == "AGELTO_SYNC_TOKEN" && std::env::var_os(&token_env).is_none() {
            let ciphertext = std::fs::read(path.with_extension("sync-token.dpapi")).context(
                "сохраните токен станции через store-token или задайте AGELTO_SYNC_TOKEN",
            )?;
            let plaintext = desktop_os::windows::unprotect_token(&ciphertext)?;
            zeroize::Zeroizing::new(std::str::from_utf8(&plaintext)?.to_string())
        } else {
            daemon::read_token_from_env(&token_env)?
        };
        let default_driver = match driver {
            Some(raw) => raw.parse::<driver::DriverKind>()?,
            None => driver::DriverKind::from_env_or_default(),
        };
        return daemon::run(daemon::DaemonOptions {
            db_path: path,
            server_url,
            token,
            interval_ms,
            fetch_timeout_ms,
            bypass_list: bypass,
            allow_insecure_http,
            socket_path: socket,
            once,
            browser,
            default_driver,
            chromium_bin,
            max_open_profiles,
            centrifugo: std::env::var("AGELTO_SYNC_CENTRIFUGO").as_deref() == Ok("1"),
            s3_multipart: std::env::var("AGELTO_SYNC_S3_MULTIPART").as_deref() == Ok("1"),
        })
        .await;
    }
    let registering = matches!(
        cli.command,
        Command::Start { .. }
            | Command::QueueCard { .. }
            | Command::ProfileCreate { .. }
            | Command::Profiles
            | Command::ProxyDesired
            | Command::ProxyDesiredSync
            | Command::ProxyStatus
            | Command::Doctor { .. }
    );
    if matches!(cli.command, Command::ProfileOpen { .. }) && !path.exists() {
        bail!(
            "Локальная БД не найдена: {}. Сначала создайте профиль командой `profile-create <name>` или запустите `agelto-desktop-worker daemon`.",
            path.display()
        );
    }
    let options = SqliteConnectOptions::new()
        .filename(&path)
        .create_if_missing(registering)
        .journal_mode(sqlx::sqlite::SqliteJournalMode::Wal)
        .busy_timeout(Duration::from_secs(10))
        .synchronous(SqliteSynchronous::Full);
    let mut db = SqliteConnection::connect_with(&options).await?;
    if registering || matches!(cli.command, Command::NativeHost { .. }) {
        sqlx::raw_sql(SCHEMA).execute(&mut db).await?;
    }
    let result = match cli.command {
        Command::ProfileCreate { name } => profiles::create(&mut db, &path, &name).await?,
        Command::Profiles => profiles::list(&mut db, &path).await?,
        Command::ProfileStart { name, all } => {
            if let Some(ref n) = name {
                profiles::registered(&mut db, n).await?;
            }
            profiles::request_profile_start(&path, name.as_deref(), all).await?
        }
        Command::ProfileStop { name, all } => {
            if let Some(ref n) = name {
                profiles::registered(&mut db, n).await?;
            }
            profiles::request_profile_stop(&path, name.as_deref(), all).await?
        }
        Command::ProxyDesired => profiles::set_proxy_desired(&mut db, input()?).await?,
        Command::ProxyDesiredSync => profiles::set_proxy_desired_sync(&mut db, input()?).await?,
        Command::ProxyStatus => profiles::proxy_status(&mut db).await?,
        Command::Sessions => profiles::request_sessions(&path).await?,
        Command::Doctor {
            browser,
            driver,
            chromium_bin,
        } => {
            let mut report = profiles::doctor(&mut db, &path, &browser).await?;
            let selected_driver = match driver {
                Some(raw) => Some(raw.parse::<driver::DriverKind>()?),
                None => None,
            };
            let yandex_drv = driver::yandex_mv3::YandexMv3Driver::new(browser.clone());
            let yandex_diag = driver::BrowserDriver::doctor_checks(&yandex_drv, &path).await;
            let cdp_diag = {
                let mut cdp_cfg = driver::chromium_cdp::ChromiumCdpConfig::for_db_path(&path);
                if let Some(bin) = chromium_bin {
                    cdp_cfg.binary = Some(bin);
                }
                let cdp_drv = driver::chromium_cdp::ChromiumCdpDriver::new(cdp_cfg);
                driver::BrowserDriver::doctor_checks(&cdp_drv, &path).await
            };

            if let Some(obj) = report.as_object_mut() {
                obj.insert(
                    "default_driver".to_string(),
                    json!(
                        selected_driver
                            .unwrap_or_else(driver::DriverKind::from_env_or_default)
                            .as_str()
                    ),
                );
                obj.insert(
                    "drivers".to_string(),
                    json!({
                        "yandex_mv3": yandex_diag,
                        "chromium_cdp": cdp_diag,
                    }),
                );
                if selected_driver == Some(driver::DriverKind::ChromiumCdp) {
                    let cdp_ok = obj["drivers"]["chromium_cdp"]["binary_exists"]
                        .as_bool()
                        .unwrap_or(false);
                    let sync_ok = obj.get("checks").is_some_and(|checks| {
                        checks["sync_agent_running"].as_bool() == Some(true)
                            && checks["maintenance_hold"].as_bool() == Some(false)
                    });
                    obj.insert("ready".to_string(), json!(cdp_ok && sync_ok));
                }
            }
            let ready = report["ready"].as_bool().unwrap_or(false);
            println!("{report}");
            if !ready {
                std::process::exit(1);
            }
            return Ok(());
        }
        Command::ProfileOpen { name, browser } => {
            profiles::registered(&mut db, &name).await?;
            if profiles::is_connected(&mut db, &name).await? {
                println!("{}", json!({"profile":name,"connected":true}));
                return Ok(());
            }
            let managed = profiles::is_managed_proxy_profile(&mut db, &name).await?;
            db.close().await?;
            return profiles::launch(&path, &name, &browser, managed)
                .await
                .context("launch Yandex Browser");
        }
        Command::NativeHost { name, origin } => {
            daemon::harden_process();
            return profiles::serve(&mut db, &path, &name, &origin).await;
        }
        Command::Daemon { .. } => unreachable!(),
        #[cfg(windows)]
        Command::StoreToken => unreachable!(),
        Command::QueueCard {
            work,
            procedure,
            number,
            profile,
        } => {
            if let Some(name) = &profile {
                profiles::registered(&mut db, name).await?;
            }
            browser::enqueue(&mut db, work, &procedure, &number, profile.as_deref()).await?
        }
        Command::ImportCard { work, file } => {
            let card = html_card::parse_card_file(&file)?;
            browser::request(
                &mut db,
                json!({"method":"import","work":work.to_string(),"card":card}),
                &path.with_extension("results"),
            )
            .await?
        }
        Command::BrowserRequest => {
            browser::request(&mut db, input()?, &path.with_extension("results")).await?
        }
        Command::Start { work } => append(&mut db, work, 0, "started", input()?).await?,
        Command::Checkpoint { work, revision } => {
            append(&mut db, work, revision, "checkpoint", input()?).await?
        }
        Command::Pause { work, revision } => {
            append(
                &mut db,
                work,
                revision,
                "operator_action_required",
                input()?,
            )
            .await?
        }
        Command::Resume { work, revision } => {
            append(&mut db, work, revision, "resumed", Value::Null).await?
        }
        Command::Finish { work, revision } => {
            append(&mut db, work, revision, "finished", input()?).await?
        }
        Command::Cancel { work, revision } => {
            append(&mut db, work, revision, "cancelled", Value::Null).await?
        }
        Command::Show { work, revision } => {
            let row = sqlx::query("SELECT * FROM desktop_events WHERE work=? AND (revision=? OR ? IS NULL) ORDER BY revision DESC LIMIT 1")
                .bind(work.to_string())
                .bind(revision)
                .bind(revision)
                .fetch_optional(&mut db)
                .await?
                .with_context(|| format!("work {work} (revision={revision:?}) not found in local journal"))?;
            event(row)?
        }
        Command::Recover { after } => {
            let rows = sqlx::query(
                "SELECT e.work, e.revision, e.kind,
                        (SELECT max(c.revision) FROM desktop_events c
                         WHERE c.work=e.work AND c.kind='checkpoint') AS checkpoint
                 FROM desktop_events e WHERE e.work > ?
                   AND e.revision=(SELECT max(x.revision) FROM desktop_events x WHERE x.work=e.work)
                   AND e.kind NOT IN ('finished','cancelled')
                 ORDER BY e.work LIMIT 100",
            )
            .bind(after.map(|id| id.to_string()).unwrap_or_default())
            .fetch_all(&mut db)
            .await?;
            let mut work = Vec::new();
            for row in rows {
                work.push(json!({"work": row.try_get::<String, _>("work")?,
                    "revision": row.try_get::<i64, _>("revision")?, "kind": row.try_get::<String, _>("kind")?,
                    "checkpoint": row.try_get::<Option<i64>, _>("checkpoint")?}));
            }
            Value::Array(work)
        }
        Command::Next => {
            let next_row =
                sqlx::query("SELECT * FROM desktop_events WHERE delivered=0 ORDER BY seq LIMIT 1")
                    .fetch_optional(&mut db)
                    .await?;
            match next_row {
                Some(row) => {
                    let mut val = event(row)?;
                    if let (Some(w), Some(rev)) = (val["work"].as_str(), val["revision"].as_i64())
                        && let Ok(Some(prov)) = sqlx::query(
                            "SELECT route_id, applied_generation FROM desktop_capture_provenance WHERE work=? AND revision=?",
                        )
                        .bind(w)
                        .bind(rev)
                        .fetch_optional(&mut db)
                        .await
                        && let Some(obj) = val.as_object_mut()
                    {
                        if let Ok(Some(rid)) = prov.try_get::<Option<String>, _>("route_id") {
                            obj.insert("capture_route_id".to_string(), json!(rid));
                        }
                        if let Ok(Some(gen_val)) = prov.try_get::<Option<String>, _>("applied_generation") {
                            obj.insert("capture_applied_generation".to_string(), json!(gen_val));
                        }
                    }
                    val
                }
                None => Value::Null,
            }
        }
        Command::Ack { work, revision } => {
            let changed = sqlx::query("UPDATE desktop_events SET delivered=1 WHERE work=? AND revision=? AND (delivered=1 OR seq=(SELECT min(seq) FROM desktop_events WHERE delivered=0))")
                .bind(work.to_string()).bind(revision).execute(&mut db).await?.rows_affected();
            if changed != 1 {
                bail!("unknown or out-of-order acknowledgement");
            }
            json!({"work": work.to_string(), "acknowledged": revision})
        }
    };
    println!("{result}");
    Ok(())
}
