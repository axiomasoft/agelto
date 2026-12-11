#![cfg(unix)]

use serde_json::{Value, json};
use std::io::Write;
use std::path::Path;
use std::process::{Command, Output, Stdio};
use std::sync::Barrier;

const WORK: &str = "1dad8e0b-502b-418d-a0e7-3dfdcbb327df";

#[test]
fn результат_сохраняется_в_каталог_по_умолчанию_после_устранения_ошибки_диска() {
    let dir = tempfile::tempdir().unwrap();
    let queue = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .env("XDG_STATE_HOME", dir.path())
        .args(["queue-card", WORK, "ea20", "0338200009125000001"])
        .output()
        .unwrap();
    ok(queue);
    let db = dir.path().join("agelto/desktop/jobs.sqlite");
    let folder = db.with_extension("results");
    std::fs::write(&folder, b"occupied").unwrap();
    let card = json!({"schema":"eis.common_info_fields.v1","regNumber":"0338200009125000001",
        "fields":[{"label":"Идентификационный код закупки (ИКЗ)","value":"252410001365041010100100020011811244"}]});
    let save = json!({"method":"complete","work":WORK,"card":card}).to_string();
    assert!(!run(&db, &["browser-request"], &save).status.success());
    assert_eq!(ok(run(&db, &["show", WORK], ""))["payload"], card);
    std::fs::remove_file(&folder).unwrap();
    ok(run(&db, &["browser-request"], r#"{"method":"pending"}"#));
    let bytes = std::fs::read(folder.join(format!("{WORK}.json"))).unwrap();
    assert_eq!(serde_json::from_slice::<Value>(&bytes).unwrap(), card);
}

#[test]
fn потерянный_файл_журнала_не_выглядит_как_пустая_очередь() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("missing.sqlite");
    assert!(!run(&db, &["recover"], "").status.success());
    assert!(!db.exists());
}

fn run(db: &Path, args: &[&str], input: &str) -> Output {
    let mut child = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(db)
        .args(args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();
    child
        .stdin
        .take()
        .unwrap()
        .write_all(input.as_bytes())
        .unwrap();
    child.wait_with_output().unwrap()
}

fn ok(output: Output) -> Value {
    assert!(
        output.status.success(),
        "{}",
        String::from_utf8_lossy(&output.stderr)
    );
    serde_json::from_slice(&output.stdout).unwrap()
}

#[test]
fn пауза_и_контрольная_точка_переживают_перезапуск() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["start", WORK], "{}"));
    ok(run(&db, &["checkpoint", WORK, "1"], r#"{"page":3}"#));
    let pause = ok(run(&db, &["pause", WORK, "2"], r#"{"reason":"review"}"#));
    assert_eq!(
        ok(run(&db, &["recover"], "")),
        json!([{
            "work":WORK,"revision":3,"checkpoint":2,"kind":"operator_action_required"
        }])
    );
    assert_eq!(
        ok(run(&db, &["show", WORK, "2"], ""))["payload"],
        json!({"page":3})
    );
    assert!(!run(&db, &["finish", WORK, "3"], "{}").status.success());
    ok(run(&db, &["resume", WORK, "3"], ""));
    ok(run(&db, &["finish", WORK, "4"], r#"{"items":[1]}"#));
    assert_eq!(
        ok(run(&db, &["pause", WORK, "2"], r#"{"reason":"review"}"#)),
        pause
    );
    assert!(!run(&db, &["pause", WORK, "2"], "{}").status.success());
    assert_eq!(ok(run(&db, &["recover"], "")), json!([]));
    assert!(!run(&db, &["resume", WORK, "5"], "").status.success());
}

#[test]
fn потерянное_подтверждение_сохраняет_результат_для_повторной_доставки() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    let first = ok(run(&db, &["start", WORK], "{}"));
    let result = ok(run(&db, &["finish", WORK, "1"], r#"{"items":[1]}"#));
    assert_eq!(ok(run(&db, &["next"], "")), first);
    assert!(!run(&db, &["ack", WORK, "2"], "").status.success());
    ok(run(&db, &["ack", WORK, "1"], ""));
    assert_eq!(ok(run(&db, &["next"], "")), result);
    assert_eq!(ok(run(&db, &["next"], "")), result);
    ok(run(&db, &["ack", WORK, "2"], ""));
    ok(run(&db, &["ack", WORK, "2"], ""));
    assert_eq!(ok(run(&db, &["next"], "")), Value::Null);
    assert_eq!(ok(run(&db, &["show", WORK], "")), result);
}

#[test]
fn конкурентные_команды_фиксируют_только_один_исход() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["start", WORK], "{}"));
    let barrier = Barrier::new(2);
    std::thread::scope(|s| {
        let attempts = ["finish", "pause"].map(|op| {
            s.spawn({
                let db = &db;
                let barrier = &barrier;
                move || {
                    barrier.wait();
                    run(db, &[op, WORK, "1"], "{}").status.success()
                }
            })
        });
        assert_eq!(
            attempts
                .map(|t| t.join().unwrap())
                .into_iter()
                .filter(|v| *v)
                .count(),
            1
        );
    });
    assert_eq!(ok(run(&db, &["show", WORK], ""))["revision"], 2);
}

fn send_native(stdin: &mut impl Write, msg: &Value) {
    let bytes = serde_json::to_vec(msg).unwrap();
    stdin
        .write_all(&(bytes.len() as u32).to_ne_bytes())
        .unwrap();
    stdin.write_all(&bytes).unwrap();
    stdin.flush().unwrap();
}

fn read_native(stdout: &mut impl std::io::Read) -> Value {
    let mut len = [0u8; 4];
    stdout.read_exact(&mut len).unwrap();
    let mut buf = vec![0u8; u32::from_ne_bytes(len) as usize];
    stdout.read_exact(&mut buf).unwrap();
    serde_json::from_slice(&buf).unwrap()
}

#[test]
fn замена_сессии_и_аварийный_обрыв_корректно_обновляют_connected() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "p1"], ""));
    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    let spawn_host = || {
        Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
            .arg("--db")
            .arg(&db)
            .args(["native-host", "p1", origin])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap()
    };
    let mut first = spawn_host();
    send_native(
        first.stdin.as_mut().unwrap(),
        &json!({"id":"1","method":"status"}),
    );
    let reply1 = read_native(first.stdout.as_mut().unwrap());
    assert_eq!(reply1["data"]["profile"], "p1");
    assert_eq!(ok(run(&db, &["profiles"], ""))[0]["connected"], true);

    // Replace with a second session; closing the first must not disconnect the second.
    let mut second = spawn_host();
    send_native(
        second.stdin.as_mut().unwrap(),
        &json!({"id":"2","method":"status"}),
    );
    let reply2 = read_native(second.stdout.as_mut().unwrap());
    assert_eq!(reply2["data"]["profile"], "p1");

    drop(first.stdin.take());
    first.wait().unwrap();
    assert_eq!(ok(run(&db, &["profiles"], ""))[0]["connected"], true);

    // Abrupt SIGKILL must immediately clear connected status without waiting 90 seconds.
    second.kill().unwrap();
    second.wait().unwrap();
    assert_eq!(ok(run(&db, &["profiles"], ""))[0]["connected"], false);
}

#[test]
fn повторное_сохранение_идемпотентно_а_отличающийся_результат_отклоняется() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(
        &db,
        &["queue-card", WORK, "ea20", "0338200009125000001"],
        "",
    ));
    let card_a = json!({"schema":"eis.common_info_fields.v1","regNumber":"0338200009125000001",
        "fields":[{"label":"Идентификационный код закупки (ИКЗ)","value":"252410001365041010100100020011811244"}]});
    let card_b = json!({"schema":"eis.common_info_fields.v1","regNumber":"0338200009125000001",
        "fields":[{"label":"Идентификационный код закупки (ИКЗ)","value":"252410001365041010100100020011811245"}]});
    let req_a = json!({"method":"complete","work":WORK,"card":card_a}).to_string();
    let req_b = json!({"method":"complete","work":WORK,"card":card_b}).to_string();
    assert_eq!(ok(run(&db, &["browser-request"], &req_a))["revision"], 2);
    assert_eq!(ok(run(&db, &["browser-request"], &req_a))["revision"], 2);
    assert!(!run(&db, &["browser-request"], &req_b).status.success());
}

#[test]
fn один_маршрут_прокси_нельзя_назначить_двум_разным_профилям() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "eis-1"], ""));
    ok(run(&db, &["profile-create", "eis-2"], ""));
    let route = "11111111-2222-3333-4444-555555555555";
    let p1 = json!({
        "profile": "eis-1",
        "route_id": route,
        "generation": "b1:r1:e1:c1",
        "mode": "proxy",
        "scheme": "http",
        "host": "10.0.0.1",
        "port": 3128
    })
    .to_string();
    let p2 = json!({
        "profile": "eis-2",
        "route_id": route,
        "generation": "b1:r1:e1:c1",
        "mode": "proxy",
        "scheme": "http",
        "host": "10.0.0.1",
        "port": 3128
    })
    .to_string();
    ok(run(&db, &["proxy-desired"], &p1));
    let conflict = run(&db, &["proxy-desired"], &p2);
    assert!(!conflict.status.success());
    assert!(
        String::from_utf8_lossy(&conflict.stderr).contains("already assigned to profile 'eis-1'")
    );
}

#[test]
fn proxy_desired_отклоняет_передачу_учётных_данных_в_sqlite() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "eis-1"], ""));
    let with_secret = json!({
        "profile": "eis-1",
        "route_id": "11111111-2222-3333-4444-555555555555",
        "generation": "b1:r1:e1:c1",
        "mode": "proxy",
        "scheme": "http",
        "host": "10.0.0.1",
        "port": 3128,
        "password": "leaked-password"
    })
    .to_string();
    let out = run(&db, &["proxy-desired"], &with_secret);
    assert!(!out.status.success());
    assert!(String::from_utf8_lossy(&out.stderr).contains("secrets must never be stored"));
}

#[test]
fn устаревший_proxy_ack_игнорируется_а_ошибка_прокси_блокирует_выдачу_заданий() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "eis-1"], ""));
    ok(run(
        &db,
        &[
            "queue-card",
            WORK,
            "ea20",
            "0338200009125000001",
            "--profile",
            "eis-1",
        ],
        "",
    ));
    let desired = json!({
        "profile": "eis-1",
        "route_id": "11111111-2222-3333-4444-555555555555",
        "generation": "b5:r1:e1:c1",
        "mode": "proxy",
        "scheme": "http",
        "host": "10.0.0.1",
        "port": 3128
    })
    .to_string();
    ok(run(&db, &["proxy-desired"], &desired));

    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    let mut host = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(&db)
        .args(["native-host", "eis-1", origin])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();

    // 1. Apply b5 -> work becomes available.
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"a1","method":"proxy_ack","generation":"b5:r1:e1:c1","status":"applied","error":null}),
    );
    assert_eq!(
        read_native(host.stdout.as_mut().unwrap())["data"]["stale"],
        false
    );

    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"s1","method":"status"}),
    );
    assert_eq!(
        read_native(host.stdout.as_mut().unwrap())["data"]["work"]["id"],
        WORK
    );

    // 2. Late stale ACK b2 must be ignored and must not overwrite b5.
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"a2","method":"proxy_ack","generation":"b2:r1:e1:c1","status":"blocked","error":"old"}),
    );
    let stale_reply = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(stale_reply["data"]["stale"], true);
    assert_eq!(stale_reply["data"]["applied_generation"], "b5:r1:e1:c1");

    // 3. Proxy auth failure (407) or conflict must immediately gate work to null (fail-closed).
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"a3","method":"proxy_ack","generation":"b5:r1:e1:c1","status":"proxy_auth_failed","error":"HTTP 407"}),
    );
    assert_eq!(
        read_native(host.stdout.as_mut().unwrap())["data"]["status"],
        "proxy_auth_failed"
    );

    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"s2","method":"status"}),
    );
    assert_eq!(
        read_native(host.stdout.as_mut().unwrap())["data"]["work"],
        Value::Null
    );

    drop(host.stdin.take());
    host.wait().unwrap();
}

#[test]
fn doctor_проверяет_режим_браузера_и_отсутствующие_зависимости() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    let out = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .env("PARSER_BROWSER_MODE", "headless")
        .arg("--db")
        .arg(&db)
        .args(["doctor", "--browser", "/nonexistent/yandex-browser"])
        .output()
        .unwrap();
    assert!(!out.status.success());
    let report: Value = serde_json::from_slice(&out.stdout).unwrap();
    assert_eq!(report["ready"], false);
    assert_eq!(report["browser_mode"], "headless");
    assert_eq!(report["checks"]["browser_mode_real"], false);
    assert_eq!(report["checks"]["browser_installed"], false);
    assert!(report["issues"].as_array().unwrap().len() >= 4);
}

#[test]
fn proxy_desired_sync_атомарно_меняет_маршруты_между_профилями_и_отзывает_удалённые() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "alpha"], ""));
    ok(run(&db, &["profile-create", "beta"], ""));
    let r1 = "11111111-2222-3333-4444-555555555555";
    let r2 = "22222222-3333-4444-5555-666666666666";

    let initial = json!({
        "workstation_id": WORK,
        "prune_missing": true,
        "profiles": [
            {"profile": "alpha", "route_id": r1, "generation": "b1:r1:e1:c1", "mode": "proxy", "scheme": "http", "host": "10.0.0.1", "port": 3128},
            {"profile": "beta",  "route_id": r2, "generation": "b1:r1:e1:c1", "mode": "proxy", "scheme": "http", "host": "10.0.0.2", "port": 3129}
        ]
    }).to_string();
    ok(run(&db, &["proxy-desired-sync"], &initial));

    // Swap r1 <-> r2 atomically without deadlock on unique route constraint.
    let swapped = json!({
        "workstation_id": WORK,
        "prune_missing": true,
        "profiles": [
            {"profile": "alpha", "route_id": r2, "generation": "b2:r1:e1:c1", "mode": "proxy", "scheme": "http", "host": "10.0.0.2", "port": 3129},
            {"profile": "beta",  "route_id": r1, "generation": "b2:r1:e1:c1", "mode": "proxy", "scheme": "http", "host": "10.0.0.1", "port": 3128}
        ]
    }).to_string();
    ok(run(&db, &["proxy-desired-sync"], &swapped));

    let status = ok(run(&db, &["proxy-status"], ""));
    assert_eq!(status[0]["profile"], "alpha");
    assert_eq!(status[0]["route_id"], r2);
    assert_eq!(status[1]["profile"], "beta");
    assert_eq!(status[1]["route_id"], r1);

    // Revoke all (e.g. workstation HTTP 401): both profiles transition to blocked fail-closed.
    let revoke =
        json!({"revoke_all": true, "block_reason": "workstation_unauthorized"}).to_string();
    ok(run(&db, &["proxy-desired-sync"], &revoke));
    let after_revoke = ok(run(&db, &["proxy-status"], ""));
    assert_eq!(after_revoke[0]["mode"], "blocked");
    assert_eq!(after_revoke[0]["apply_error"], "workstation_unauthorized");
    assert_eq!(after_revoke[1]["mode"], "blocked");
}

#[test]
fn proxy_ack_отклоняет_устаревшую_ревизию_по_r_e_c_и_rehydrate_восстанавливает_ram_после_рестарта()
{
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "eis-1"], ""));
    let desired = json!({
        "profile": "eis-1",
        "route_id": "11111111-2222-3333-4444-555555555555",
        "generation": "b1:r2:e2:c2",
        "mode": "proxy",
        "scheme": "http",
        "host": "10.0.0.1",
        "port": 3128
    })
    .to_string();
    ok(run(&db, &["proxy-desired"], &desired));

    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    let mut host = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(&db)
        .args(["native-host", "eis-1", origin])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();

    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"a1","method":"proxy_ack","generation":"b1:r2:e2:c2","status":"applied","error":null}),
    );
    assert_eq!(
        read_native(host.stdout.as_mut().unwrap())["data"]["stale"],
        false
    );

    // Same b1, older r1:e1:c1 must be rejected as stale!
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"a2","method":"proxy_ack","generation":"b1:r1:e1:c1","status":"applied","error":null}),
    );
    let stale = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(stale["data"]["stale"], true);
    assert_eq!(stale["data"]["applied_generation"], "b1:r2:e2:c2");

    // Extension restarted (hasActiveProxy=false) while sync.sock is down: must surface explicit sync.sock error.
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"s1","method":"status","hasActiveProxy":false,"appliedGeneration":null}),
    );
    let status = read_native(host.stdout.as_mut().unwrap());
    assert!(
        status["data"]["proxy"]["error"]
            .as_str()
            .unwrap_or("")
            .contains("sync.sock"),
        "expected sync.sock diagnostic error, got: {}",
        status
    );

    drop(host.stdin.take());
    host.wait().unwrap();
}

#[test]
fn doctor_не_выдаёт_ложный_ready_при_рассинхроне_профилей_и_при_техобслуживании_еис() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "alpha"], ""));
    ok(run(&db, &["profile-create", "beta"], ""));

    // alpha: applied in SQLite, but browser is disconnected.
    ok(run(
        &db,
        &["proxy-desired"],
        &json!({
            "profile": "alpha",
            "route_id": "11111111-2222-3333-4444-555555555555",
            "generation": "b1:r1:e1:c1",
            "mode": "proxy",
            "scheme": "http",
            "host": "10.0.0.1",
            "port": 3128
        })
        .to_string(),
    ));
    // beta: connected, but proxy_auth_failed.
    ok(run(
        &db,
        &["proxy-desired"],
        &json!({
            "profile": "beta",
            "route_id": "22222222-3333-4444-5555-666666666666",
            "generation": "b1:r1:e1:c1",
            "mode": "proxy",
            "scheme": "http",
            "host": "10.0.0.2",
            "port": 3129
        })
        .to_string(),
    ));

    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    // Apply alpha then close it.
    let mut host_a = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(&db)
        .args(["native-host", "alpha", origin])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();
    send_native(
        host_a.stdin.as_mut().unwrap(),
        &json!({"id":"a1","method":"proxy_ack","generation":"b1:r1:e1:c1","status":"applied","error":null}),
    );
    let _ = read_native(host_a.stdout.as_mut().unwrap());
    drop(host_a.stdin.take());
    host_a.wait().unwrap();

    // Keep beta connected, mark proxy_auth_failed.
    let mut host_b = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(&db)
        .args(["native-host", "beta", origin])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();
    send_native(
        host_b.stdin.as_mut().unwrap(),
        &json!({"id":"b1","method":"proxy_ack","generation":"b1:r1:e1:c1","status":"proxy_auth_failed","error":"HTTP 407"}),
    );
    let _ = read_native(host_b.stdout.as_mut().unwrap());

    let out = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .env("PARSER_BROWSER_MODE", "real")
        .arg("--db")
        .arg(&db)
        .args(["doctor", "--browser", "/bin/sh"])
        .output()
        .unwrap();
    assert!(!out.status.success());
    let report: Value = serde_json::from_slice(&out.stdout).unwrap();
    assert_eq!(report["ready"], false);
    assert_eq!(report["checks"]["profiles_connected"], 1);
    assert_eq!(report["checks"]["proxies_synced"], 1);
    assert_eq!(report["checks"]["profiles_ready"], 0);
    assert_eq!(report["profile_issues"].as_array().unwrap().len(), 2);

    drop(host_b.stdin.take());
    host_b.wait().unwrap();

    // Missing DB on profile-open gives actionable hint instead of raw SQLite error.
    let missing_out = run(
        &dir.path().join("nope.sqlite"),
        &["profile-open", "alpha"],
        "",
    );
    assert!(!missing_out.status.success());
    assert!(String::from_utf8_lossy(&missing_out.stderr).contains("profile-create"));
}

#[test]
fn proxy_ack_отзыва_сходится_при_совпадении_с_desired_а_revoke_all_идемпотентен() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "p1"], ""));
    ok(run(
        &db,
        &["proxy-desired"],
        &json!({
            "profile": "p1",
            "route_id": "11111111-2222-3333-4444-555555555555",
            "generation": "b1:r2:e3:c1",
            "mode": "proxy",
            "scheme": "http",
            "host": "10.0.0.1",
            "port": 3128
        })
        .to_string(),
    ));

    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    let mut host = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(&db)
        .args(["native-host", "p1", origin])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();

    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"1","method":"proxy_ack","generation":"b1:r2:e3:c1","status":"applied","error":null}),
    );
    let r1 = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(r1["data"]["stale"], false);

    // Move desired generation to a fail-closed revocation generation.
    ok(run(
        &db,
        &["proxy-desired"],
        &json!({
            "profile": "p1",
            "generation": "b1:r2:disabled",
            "mode": "blocked",
            "block_reason": "route_disabled",
            "force_revoke": true
        })
        .to_string(),
    ));

    // Delayed active `applied` ACK is rejected as stale while revoked.
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"2","method":"proxy_ack","generation":"b1:r2:e4:c1","status":"applied","error":null}),
    );
    let r2 = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(r2["data"]["stale"], true);

    // Revocation ACK matching desired_generation must converge (stale=false).
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"3","method":"proxy_ack","generation":"b1:r2:disabled","status":"blocked","error":"route_disabled"}),
    );
    let r3 = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(r3["data"]["stale"], false);
    assert_eq!(r3["data"]["status"], "blocked");

    drop(host.stdin.take());
    host.wait().unwrap();

    // Idempotent revoke_all must not bump b{N} on repeated offline calls.
    ok(run(
        &db,
        &["proxy-desired-sync"],
        &json!({"revoke_all": true, "block_reason": "workstation_unauthorized"}).to_string(),
    ));
    let first_status = ok(run(&db, &["proxy-status"], ""));
    let gen_after_first = first_status[0]["desired_generation"]
        .as_str()
        .unwrap()
        .to_string();
    assert!(gen_after_first.ends_with(":workstation_unauthorized"));

    ok(run(
        &db,
        &["proxy-desired-sync"],
        &json!({"revoke_all": true, "block_reason": "workstation_unauthorized"}).to_string(),
    ));
    let second_status = ok(run(&db, &["proxy-status"], ""));
    assert_eq!(second_status[0]["desired_generation"], gen_after_first);
}

#[test]
fn dw1_транзиентный_sync_agent_unavailable_не_создаёт_вечный_deadlock_и_ставит_force_reapply() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    let sock = db.with_extension("sync.sock");
    ok(run(&db, &["profile-create", "alpha"], ""));
    ok(run(
        &db,
        &["proxy-desired"],
        &json!({
            "profile": "alpha",
            "route_id": "11111111-2222-3333-4444-555555555555",
            "generation": "b1:r1:e1:c1",
            "mode": "proxy",
            "scheme": "http",
            "host": "10.0.0.1",
            "port": 3128
        })
        .to_string(),
    ));

    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    let mut host = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .arg("--db")
        .arg(&db)
        .args(["native-host", "alpha", origin])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();

    // 1. Apply b1:r1:e1:c1 initially
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"a1","method":"proxy_ack","generation":"b1:r1:e1:c1","status":"applied","error":null}),
    );
    assert_eq!(
        read_native(host.stdout.as_mut().unwrap())["data"]["stale"],
        false
    );

    // 2. Daemon is down (no sync.sock) and extension restarts -> MUST return synthetic transient generation!
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"s1","method":"status","hasActiveProxy":false,"appliedGeneration":null}),
    );
    let st_down = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(st_down["data"]["desiredProxy"]["mode"], "blocked");
    assert_eq!(
        st_down["data"]["desiredProxy"]["generation"],
        "transient:sync_agent_unavailable"
    );
    assert_eq!(
        st_down["data"]["desiredProxy"]["block_reason"],
        "sync_agent_unavailable"
    );

    // 3. Extension ACKs transient blocked -> applied_generation MUST NOT be overwritten with transient string
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({
            "id":"a2",
            "method":"proxy_ack",
            "generation":"transient:sync_agent_unavailable",
            "status":"blocked",
            "error":"sync_agent_unavailable"
        }),
    );
    let ack_transient = read_native(host.stdout.as_mut().unwrap());
    assert_eq!(ack_transient["data"]["transient"], true);
    assert_eq!(ack_transient["data"]["applied_generation"], "b1:r1:e1:c1");
    assert_eq!(ack_transient["data"]["status"], "blocked");

    // 4. Bring mock sync.sock online serving live proxy for b1:r1:e1:c1
    let listener = std::os::unix::net::UnixListener::bind(&sock).unwrap();
    let sock_thread = std::thread::spawn(move || {
        if let Ok((mut stream, _)) = listener.accept() {
            let mut line = String::new();
            let _ = std::io::BufRead::read_line(&mut std::io::BufReader::new(&stream), &mut line);
            let live = json!({
                "profile": "alpha",
                "route_id": "11111111-2222-3333-4444-555555555555",
                "generation": "b1:r1:e1:c1",
                "mode": "proxy",
                "force_revoke": false,
                "bypassList": [],
                "local_proxy_port": 44444,
                "proxy": {"scheme": "http", "host": "127.0.0.1", "port": 44444}
            });
            let _ = stream.write_all(format!("{live}\n").as_bytes());
        }
    });

    // 5. Next status poll MUST leave blocked and set force_reapply: true (NO deadlock!)
    send_native(
        host.stdin.as_mut().unwrap(),
        &json!({"id":"s2","method":"status","hasActiveProxy":false,"appliedGeneration":null}),
    );
    let st_recovered = read_native(host.stdout.as_mut().unwrap());
    sock_thread.join().unwrap();
    assert_eq!(st_recovered["data"]["desiredProxy"]["mode"], "proxy");
    assert_eq!(
        st_recovered["data"]["desiredProxy"]["generation"],
        "b1:r1:e1:c1"
    );
    assert_eq!(st_recovered["data"]["desiredProxy"]["force_reapply"], true);

    drop(host.stdin.take());
    host.wait().unwrap();
}

#[test]
fn dw3_managed_profile_open_fails_closed_without_daemon_and_dw5_prune_missing_is_idempotent() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    ok(run(&db, &["profile-create", "managed-1"], ""));
    // Verify Tier-2 profile downloads dir (0700) and Preferences were initialized
    let dl_dir = dir.path().join("jobs.profiles/managed-1/downloads");
    assert!(dl_dir.is_dir());
    let prefs_file = dir
        .path()
        .join("jobs.profiles/managed-1/data/Default/Preferences");
    assert!(prefs_file.is_file());
    let prefs: Value = serde_json::from_slice(&std::fs::read(&prefs_file).unwrap()).unwrap();
    assert_eq!(prefs["download"]["prompt_for_download"], false);

    ok(run(
        &db,
        &["proxy-desired"],
        &json!({
            "profile": "managed-1",
            "route_id": "11111111-2222-3333-4444-555555555555",
            "generation": "b1:r1:e1:c1",
            "mode": "proxy",
            "scheme": "http",
            "host": "10.0.0.1",
            "port": 3128
        })
        .to_string(),
    ));

    // DW-3: Without daemon sync.sock, profile-open MUST refuse launch (fail-closed)!
    let open_out = run(
        &db,
        &["profile-open", "managed-1", "--browser", "/bin/true"],
        "",
    );
    assert!(
        !open_out.status.success(),
        "managed profile-open must fail closed when daemon is unavailable"
    );
    assert!(
        String::from_utf8_lossy(&open_out.stderr).contains("fail-closed"),
        "expected fail-closed error, got: {}",
        String::from_utf8_lossy(&open_out.stderr)
    );

    // DW-5: prune_missing called repeatedly MUST NOT bump b{rev}:binding_deleted!
    let empty_sync = json!({
        "workstation_id": WORK,
        "profiles": [],
        "prune_missing": true,
        "block_reason": "binding_deleted"
    })
    .to_string();
    ok(run(&db, &["proxy-desired-sync"], &empty_sync));
    let first = ok(run(&db, &["proxy-status"], ""));
    let gen1 = first[0]["desired_generation"].as_str().unwrap().to_string();
    assert!(gen1.ends_with(":binding_deleted"), "got {gen1}");

    ok(run(&db, &["proxy-desired-sync"], &empty_sync));
    let second = ok(run(&db, &["proxy-status"], ""));
    assert_eq!(
        second[0]["desired_generation"], gen1,
        "prune_missing must be idempotent without incrementing b{{rev}} every tick"
    );

    // Legacy Command::RunBrowser must be completely removed from CLI
    let run_browser = run(&db, &["run-browser"], "");
    assert!(!run_browser.status.success());
}
