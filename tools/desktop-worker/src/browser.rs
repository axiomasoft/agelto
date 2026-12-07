use crate::{append, append_in_transaction, event};
use anyhow::{Context, Result, bail, ensure};
use serde_json::{Value, json};
use sqlx::{Connection, Row, SqliteConnection};
use std::{
    fs,
    io::{ErrorKind, Write},
    os::unix::fs::DirBuilderExt,
    path::Path,
};
use uuid::Uuid;

const SCHEMA_NAME: &str = "eis.common_info_fields.v1";

pub async fn enqueue(
    db: &mut SqliteConnection,
    work: Uuid,
    procedure: &str,
    number: &str,
    profile: Option<&str>,
) -> Result<Value> {
    ensure!(
        number.len() == 19 && number.bytes().all(|c| c.is_ascii_digit()),
        "expected 19-digit registry number"
    );
    ensure!(
        !procedure.is_empty()
            && procedure.len() <= 32
            && procedure
                .bytes()
                .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit()),
        "invalid procedure"
    );
    let url = format!(
        "https://zakupki.gov.ru/epz/order/notice/{procedure}/view/common-info.html?regNumber={number}"
    );
    let mut job = json!({"schema":SCHEMA_NAME, "url":url, "regNumber":number});
    if let Some(name) = profile {
        job["profile"] = json!(name);
    }
    append(db, work, 0, "started", job).await
}

async fn export_result(db: &mut SqliteConnection, work: Uuid, dir: &Path) -> Result<()> {
    let row = sqlx::query(
        "SELECT revision, payload FROM desktop_events WHERE work=? AND kind='finished'",
    )
    .bind(work.to_string())
    .fetch_one(&mut *db)
    .await?;
    let payload: &str = row.try_get("payload")?;
    fs::DirBuilder::new()
        .recursive(true)
        .mode(0o700)
        .create(dir)?;
    let dest = dir.join(format!("{work}.json"));
    let mut tmp = tempfile::NamedTempFile::new_in(dir)?;
    tmp.write_all(payload.as_bytes())?;
    tmp.as_file().sync_all()?;
    if let Err(e) = tmp.persist_noclobber(&dest) {
        if e.error.kind() != ErrorKind::AlreadyExists {
            return Err(e.error.into());
        }
        ensure!(
            fs::read(&dest)? == payload.as_bytes(),
            "result file differs: {}",
            dest.display()
        );
    }
    fs::File::open(dir)?.sync_all()?;
    if let Some(parent) = dir.parent() {
        fs::File::open(parent)?.sync_all()?;
    }
    sqlx::query(
        "INSERT INTO desktop_result_files(work,revision) VALUES(?,?) ON CONFLICT(work) DO NOTHING",
    )
    .bind(work.to_string())
    .bind(row.try_get::<i64, _>("revision")?)
    .execute(&mut *db)
    .await?;
    Ok(())
}

pub async fn repair_exports(
    db: &mut SqliteConnection,
    dir: &Path,
    profile: Option<&str>,
) -> Result<()> {
    let unsaved: Vec<String> = sqlx::query_scalar(
        "SELECT j.work FROM desktop_events j JOIN desktop_events f ON f.work=j.work AND f.kind='finished'
         LEFT JOIN desktop_result_files r ON r.work=j.work WHERE j.revision=1 AND r.work IS NULL
         AND json_extract(j.payload,'$.schema')=? AND json_extract(j.payload,'$.profile') IS ?
         ORDER BY f.seq LIMIT 32"
    ).bind(SCHEMA_NAME).bind(profile).fetch_all(&mut *db).await?;
    for id in unsaved {
        export_result(db, id.parse()?, dir).await?;
    }
    Ok(())
}

pub async fn request(db: &mut SqliteConnection, msg: Value, dir: &Path) -> Result<Value> {
    if msg["method"] == "maintenance" {
        let hold: Option<String> = sqlx::query_scalar(
            "SELECT e.work FROM desktop_events e
             WHERE e.kind='source_unavailable' AND json_extract(e.payload,'$.reason')='maintenance'
             AND NOT EXISTS (SELECT 1 FROM desktop_events n WHERE n.work=e.work AND n.revision>e.revision)
             ORDER BY e.seq LIMIT 1",
        ).fetch_optional(&mut *db).await?;
        return Ok(json!({"work":hold}));
    }
    if msg["method"] == "pending" {
        // Repair the interval between a durable result and its filesystem receipt.
        repair_exports(db, dir, None).await?;
        let next: Option<String> = sqlx::query_scalar(
            "SELECT j.work FROM desktop_events j WHERE j.revision=1
             AND json_extract(j.payload,'$.schema')=?
             AND json_extract(j.payload,'$.profile') IS NULL
             AND (SELECT kind FROM desktop_events e WHERE e.work=j.work
                  ORDER BY revision DESC LIMIT 1) NOT IN ('finished','cancelled','source_unavailable','verification_failed')
             ORDER BY j.seq LIMIT 1",
        )
        .bind(SCHEMA_NAME)
        .fetch_optional(&mut *db)
        .await?;
        return Ok(json!({"work":next}));
    }
    let work: Uuid = msg["work"].as_str().context("missing work ID")?.parse()?;
    let records = sqlx::query("SELECT * FROM desktop_events WHERE work=? AND (revision=1 OR revision=(SELECT max(revision) FROM desktop_events WHERE work=?)) ORDER BY revision")
        .bind(work.to_string()).bind(work.to_string()).fetch_all(&mut *db).await?;
    let first = records.first().context("unknown job")?;
    let job: Value = serde_json::from_str(first.try_get("payload")?)?;
    ensure!(job["schema"] == SCHEMA_NAME, "not a browser job");
    let state = event(records.into_iter().last().context("unknown job")?)?;
    let revision = state["revision"]
        .as_i64()
        .context("invalid stored revision")?;
    let kind = state["kind"].as_str().context("invalid stored kind")?;
    match msg["method"].as_str() {
        Some("dispatch") if kind == "started" && msg["revision"].as_i64() == Some(revision) => {
            append(
                db,
                work,
                revision,
                "checkpoint",
                json!({"navigation_reserved":true}),
            )
            .await?;
            Ok(json!({"revision":revision+1}))
        }
        Some("describe") => Ok(json!({"job":job, "kind":kind,"revision":revision})),
        Some("export") if kind == "finished" => {
            export_result(db, work, dir).await?;
            Ok(json!({"revision":revision}))
        }
        Some("source_error") => {
            let reason = msg["reason"].as_str().context("missing source error")?;
            ensure!(
                matches!(
                    reason,
                    "eis_error_page" | "maintenance" | "verification_failed"
                ),
                "unknown source error"
            );
            let next_kind = if reason == "verification_failed" {
                "verification_failed"
            } else {
                "source_unavailable"
            };
            append(
                db,
                work,
                msg["revision"].as_i64().context("missing revision")?,
                next_kind,
                json!({"regNumber":job["regNumber"], "reason":reason}),
            )
            .await
        }
        Some("pause") if kind == "operator_action_required" => Ok(json!({"revision":revision})),
        Some("pause") if matches!(kind, "checkpoint" | "resumed") => {
            let paused = append(
                db,
                work,
                revision,
                "operator_action_required",
                json!({"regNumber":job["regNumber"],"reason":"card_unavailable"}),
            )
            .await?;
            Ok(json!({"revision":paused["revision"]}))
        }
        Some("complete" | "import") => {
            let importing = msg["method"] == "import";
            ensure!(
                importing || !matches!(kind, "source_unavailable" | "verification_failed"),
                "browser collection paused"
            );
            let card = &msg["card"];
            ensure!(
                card["schema"] == SCHEMA_NAME
                    && card["regNumber"].is_string()
                    && card["regNumber"] == job["regNumber"],
                "unexpected registry number or schema"
            );
            let fields = card["fields"].as_array().context("missing fields")?;
            ensure!(
                !fields.is_empty()
                    && fields.iter().all(|f| ["label", "value"]
                        .iter()
                        .all(|k| f[k].as_str().is_some_and(|s| !s.trim().is_empty()))),
                "invalid fields"
            );
            let has_identification = fields.iter().any(|field| {
                let label = field["label"].as_str().unwrap_or_default();
                let digits: String = field["value"]
                    .as_str()
                    .unwrap_or_default()
                    .split_whitespace()
                    .collect();
                label.contains("Идентификационный код закупки")
                    && digits.len() == 36
                    && digits.bytes().all(|c| c.is_ascii_digit())
            });
            ensure!(
                has_identification,
                "missing procurement identification code"
            );
            if kind == "finished" {
                ensure!(state["payload"] == *card, "conflicting capture");
                export_result(db, work, dir).await?;
                return Ok(json!({"revision":revision}));
            }
            let mut tx = db.begin_with("BEGIN IMMEDIATE").await?;
            let expected = if kind == "operator_action_required"
                || (importing && kind == "source_unavailable")
            {
                append_in_transaction(&mut tx, work, revision, "resumed", Value::Null).await?;
                revision + 1
            } else {
                revision
            };
            let saved =
                append_in_transaction(&mut tx, work, expected, "finished", card.clone()).await?;
            tx.commit().await?;
            export_result(db, work, dir).await?;
            Ok(json!({"revision":saved["revision"]}))
        }
        _ => bail!("operation unavailable in current state"),
    }
}
