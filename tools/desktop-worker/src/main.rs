mod browser;
mod profiles;

use anyhow::{Context, Result, bail, ensure};
use clap::{Parser, Subcommand};
use serde_json::{Value, json};
use sqlx::sqlite::{SqliteConnectOptions, SqliteRow, SqliteSynchronous};
use sqlx::{Connection, Row, SqliteConnection};
use std::os::unix::fs::DirBuilderExt;
use std::os::unix::process::CommandExt;
use std::{
    io::Read,
    path::PathBuf,
    process::Stdio,
    time::{Duration, Instant},
};
use uuid::Uuid;

#[derive(Parser)]
struct Cli {
    /// Path to the worker journal in a private local directory.
    #[arg(long)]
    db: Option<PathBuf>,
    #[command(subcommand)]
    command: Command,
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
    /// Open the dedicated profile in the regular desktop browser.
    ProfileOpen {
        name: String,
        #[arg(long, default_value = "/usr/bin/yandex-browser")]
        browser: PathBuf,
    },
    /// Report which registered profiles have a live extension connection.
    Profiles,
    /// Record non-secret desired proxy metadata for a profile (JSON on stdin).
    ProxyDesired,
    /// Atomically synchronize non-secret desired proxy metadata for all profiles of a workstation (JSON on stdin).
    ProxyDesiredSync,
    /// Show desired vs applied proxy state for all managed profiles.
    ProxyStatus,
    /// Check workstation readiness (browser, policy, profiles, extension connection, proxy sync).
    Doctor {
        #[arg(long, default_value = "/usr/bin/yandex-browser")]
        browser: PathBuf,
    },
    #[command(hide = true)]
    NativeHost {
        name: String,
        origin: String,
    },
    /// Import a common-info HTML file saved by the operator.
    ImportCard {
        work: Uuid,
        file: PathBuf,
    },
    /// Run one visible browser for this local journal until stopped.
    RunBrowser {
        #[arg(long, default_value = "/usr/bin/yandex-browser")]
        browser: PathBuf,
        #[arg(long)]
        profile: Option<PathBuf>,
        /// Process this one queued job and close the browser.
        #[arg(long)]
        work: Option<Uuid>,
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

#[tokio::main(flavor = "current_thread")]
async fn main() -> Result<()> {
    let cli = Cli::parse();
    let path = match cli.db {
        Some(path) => std::path::absolute(path)?,
        None => {
            let state = std::env::var_os("XDG_STATE_HOME")
                .map(PathBuf::from)
                .filter(|p| p.is_absolute())
                .or_else(|| std::env::var_os("HOME").map(|h| PathBuf::from(h).join(".local/state")))
                .context("no default state directory; specify --db")?
                .join("agelto/desktop");
            std::fs::DirBuilder::new()
                .recursive(true)
                .mode(0o700)
                .create(&state)?;
            state.join("jobs.sqlite")
        }
    };
    let registering = matches!(
        cli.command,
        Command::Start { .. }
            | Command::QueueCard { .. }
            | Command::RunBrowser { .. }
            | Command::ProfileCreate { .. }
            | Command::Profiles
            | Command::ProxyDesired
            | Command::ProxyDesiredSync
            | Command::ProxyStatus
            | Command::Doctor { .. }
    );
    if matches!(cli.command, Command::ProfileOpen { .. }) && !path.exists() {
        bail!(
            "Локальная БД не найдена: {}. Сначала создайте профиль командой `profile-create <name>` или запустите sync/agent.mjs.",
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
        Command::Profiles => profiles::list(&mut db).await?,
        Command::ProxyDesired => profiles::set_proxy_desired(&mut db, input()?).await?,
        Command::ProxyDesiredSync => profiles::set_proxy_desired_sync(&mut db, input()?).await?,
        Command::ProxyStatus => profiles::proxy_status(&mut db).await?,
        Command::Doctor { browser } => {
            let report = profiles::doctor(&mut db, &path, &browser).await?;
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
            db.close().await?;
            return Err(profiles::launch(&path, &name, &browser)).context("launch Yandex Browser");
        }
        Command::NativeHost { name, origin } => {
            return profiles::serve(&mut db, &path, &name, &origin).await;
        }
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
            const MAX_STDOUT: u64 = 8 * 1024 * 1024;
            const MAX_STDERR: u64 = 64 * 1024;
            const TIMEOUT: Duration = Duration::from_secs(15);

            let mut child = std::process::Command::new("php")
                .arg(resolve_asset("import-card.php"))
                .arg(file)
                .stdin(Stdio::null())
                .stdout(Stdio::piped())
                .stderr(Stdio::piped())
                .spawn()
                .context("launch offline HTML parser")?;

            let mut stdout_pipe = child.stdout.take().context("capture parser stdout")?;
            let mut stderr_pipe = child.stderr.take().context("capture parser stderr")?;

            let stdout_handle = std::thread::spawn(move || -> std::io::Result<(Vec<u8>, bool)> {
                let mut buf = Vec::new();
                let mut truncated = false;
                (&mut stdout_pipe).take(MAX_STDOUT + 1).read_to_end(&mut buf)?;
                if buf.len() as u64 > MAX_STDOUT {
                    truncated = true;
                    buf.truncate(MAX_STDOUT as usize);
                }
                Ok((buf, truncated))
            });
            let stderr_handle = std::thread::spawn(move || -> std::io::Result<Vec<u8>> {
                let mut buf = Vec::new();
                (&mut stderr_pipe).take(MAX_STDERR).read_to_end(&mut buf)?;
                Ok(buf)
            });

            let deadline = Instant::now() + TIMEOUT;
            let status = loop {
                if let Some(status) = child.try_wait()? {
                    break status;
                }
                if Instant::now() >= deadline {
                    let _ = child.kill();
                    let _ = child.wait();
                    let _ = stdout_handle.join();
                    let _ = stderr_handle.join();
                    bail!("offline HTML parser timed out after {}s", TIMEOUT.as_secs());
                }
                std::thread::sleep(Duration::from_millis(25));
            };

            let (stdout, stdout_exceeded) = stdout_handle
                .join()
                .map_err(|_| anyhow::anyhow!("parser stdout reader panicked"))??;
            let stderr = stderr_handle
                .join()
                .map_err(|_| anyhow::anyhow!("parser stderr reader panicked"))??;

            ensure!(!stdout_exceeded, "offline HTML parser output exceeded 8 MiB");
            ensure!(
                status.success(),
                "{}",
                String::from_utf8_lossy(&stderr).trim()
            );
            let card: Value = serde_json::from_slice(&stdout)?;
            browser::request(
                &mut db,
                json!({"method":"import","work":work.to_string(),"card":card}),
                &path.with_extension("results"),
            )
            .await?
        }
        Command::RunBrowser {
            browser,
            profile,
            work,
        } => {
            let profile = profile.unwrap_or_else(|| path.with_extension("browser-profile"));
            let lock = std::fs::File::options()
                .create(true)
                .truncate(false)
                .write(true)
                .open(path.with_extension("browser.lock"))?;
            lock.try_lock()
                .context("browser worker already running for this journal")?;
            db.close().await?;
            let error = std::process::Command::new("node")
                .arg(resolve_asset("browser/run.mjs"))
                .arg(std::env::current_exe()?)
                .arg(path)
                .arg(browser)
                .arg(profile)
                .args(work.map(|id| id.to_string()))
                .stdin(lock)
                .exec();
            return Err(error).context("launch Node browser adapter");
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
            let next_row = sqlx::query("SELECT * FROM desktop_events WHERE delivered=0 ORDER BY seq LIMIT 1")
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
