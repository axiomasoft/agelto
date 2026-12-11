#![cfg(unix)]

use encoding_rs::WINDOWS_1251;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::collections::VecDeque;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{SocketAddr, TcpListener, TcpStream};
use std::os::unix::fs::PermissionsExt;
use std::os::unix::net::UnixStream;
use std::path::Path;
use std::process::{Child, Command, Stdio};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

const WORK: &str = "2dad8e0b-502b-418d-a0e7-3dfdcbb327df";

struct ChildGuard(Child);

impl Drop for ChildGuard {
    fn drop(&mut self) {
        let _ = self.0.kill();
        let _ = self.0.wait();
    }
}

fn cli(db: &Path, args: &[&str], stdin_data: &str) -> Value {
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
        .write_all(stdin_data.as_bytes())
        .unwrap();
    let out = child.wait_with_output().unwrap();
    assert!(
        out.status.success(),
        "cli {:?} failed: {}",
        args,
        String::from_utf8_lossy(&out.stderr)
    );
    serde_json::from_slice(&out.stdout).unwrap()
}

fn unix_rpc(sock: &Path, req: &Value) -> Value {
    let mut stream = UnixStream::connect(sock).unwrap();
    stream
        .set_read_timeout(Some(Duration::from_secs(2)))
        .unwrap();
    stream.write_all(format!("{req}\n").as_bytes()).unwrap();
    let mut line = String::new();
    BufReader::new(stream).read_line(&mut line).unwrap();
    serde_json::from_str(line.trim()).unwrap()
}

fn spawn_echo_server(stop: Arc<AtomicBool>) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    listener.set_nonblocking(true).unwrap();
    let addr = listener.local_addr().unwrap();
    std::thread::spawn(move || {
        while !stop.load(Ordering::Relaxed) {
            match listener.accept() {
                Ok((mut conn, _)) => {
                    let _ = conn.set_nonblocking(false);
                    std::thread::spawn(move || {
                        let mut buf = [0u8; 1024];
                        while let Ok(n) = conn.read(&mut buf) {
                            if n == 0 || conn.write_all(&buf[..n]).is_err() {
                                break;
                            }
                        }
                    });
                }
                Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                    std::thread::sleep(Duration::from_millis(10));
                }
                Err(_) => break,
            }
        }
    });
    addr
}

fn spawn_upstream_proxy(
    stop: Arc<AtomicBool>,
    echo_addr: SocketAddr,
    reject_407: Arc<AtomicBool>,
    saw_auth: Arc<Mutex<Vec<String>>>,
) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    listener.set_nonblocking(true).unwrap();
    let addr = listener.local_addr().unwrap();
    std::thread::spawn(move || {
        while !stop.load(Ordering::Relaxed) {
            match listener.accept() {
                Ok((mut conn, _)) => {
                    let _ = conn.set_nonblocking(false);
                    let reject = Arc::clone(&reject_407);
                    let auth_log = Arc::clone(&saw_auth);
                    std::thread::spawn(move || {
                        let mut head = Vec::new();
                        let mut tmp = [0u8; 2048];
                        loop {
                            let Ok(n) = conn.read(&mut tmp) else {
                                return;
                            };
                            if n == 0 {
                                return;
                            }
                            head.extend_from_slice(&tmp[..n]);
                            if head.windows(4).any(|w| w == b"\r\n\r\n") || head.len() > 32_768 {
                                break;
                            }
                        }
                        let text = String::from_utf8_lossy(&head).into_owned();
                        for line in text.lines() {
                            if line
                                .to_ascii_lowercase()
                                .starts_with("proxy-authorization:")
                            {
                                auth_log.lock().unwrap().push(line.to_string());
                            }
                        }
                        if reject.load(Ordering::Relaxed)
                            || !text
                                .contains("Proxy-Authorization: Basic dXNlcjE6c2VjcmV0LXBhc3MtMQ==")
                        {
                            let _ = conn.write_all(
                                b"HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic realm=\"test\"\r\nContent-Length: 0\r\n\r\n",
                            );
                            return;
                        }
                        if text.starts_with("CONNECT ") {
                            let Ok(mut target) = TcpStream::connect(echo_addr) else {
                                return;
                            };
                            let _ = conn.write_all(b"HTTP/1.1 200 Connection Established\r\n\r\n");
                            let mut t_clone = target.try_clone().unwrap();
                            let mut c_clone = conn.try_clone().unwrap();
                            let h = std::thread::spawn(move || {
                                let _ = std::io::copy(&mut c_clone, &mut t_clone);
                            });
                            let _ = std::io::copy(&mut target, &mut conn);
                            let _ = h.join();
                        }
                    });
                }
                Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                    std::thread::sleep(Duration::from_millis(10));
                }
                Err(_) => break,
            }
        }
    });
    addr
}

struct MockServerState {
    config_body: Value,
    unauthorized: bool,
    capture_status: u16,
    acks: Vec<Value>,
    captures: Vec<Value>,
}

fn spawn_mock_agelto_server(
    stop: Arc<AtomicBool>,
    state: Arc<Mutex<MockServerState>>,
    expected_token: &'static str,
) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    listener.set_nonblocking(true).unwrap();
    let addr = listener.local_addr().unwrap();
    std::thread::spawn(move || {
        while !stop.load(Ordering::Relaxed) {
            match listener.accept() {
                Ok((mut conn, _)) => {
                    let _ = conn.set_nonblocking(false);
                    let st = Arc::clone(&state);
                    std::thread::spawn(move || {
                        let mut buf = Vec::new();
                        let mut tmp = [0u8; 4096];
                        let head_end;
                        loop {
                            let Ok(n) = conn.read(&mut tmp) else {
                                return;
                            };
                            if n == 0 {
                                return;
                            }
                            buf.extend_from_slice(&tmp[..n]);
                            if let Some(pos) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
                                head_end = pos + 4;
                                break;
                            }
                            if buf.len() > 65_536 {
                                return;
                            }
                        }
                        let head_str = String::from_utf8_lossy(&buf[..head_end]).into_owned();
                        let mut lines = head_str.lines();
                        let req_line = lines.next().unwrap_or("");
                        let mut parts = req_line.split_whitespace();
                        let method = parts.next().unwrap_or("");
                        let path = parts.next().unwrap_or("");
                        let mut content_len = 0usize;
                        let mut auth_ok = false;
                        for line in lines {
                            if let Some((k, v)) = line.split_once(':') {
                                if k.eq_ignore_ascii_case("content-length") {
                                    content_len = v.trim().parse().unwrap_or(0);
                                } else if k.eq_ignore_ascii_case("authorization") {
                                    auth_ok = v.trim() == format!("Bearer {expected_token}");
                                }
                            }
                        }
                        while buf.len() < head_end + content_len {
                            let Ok(n) = conn.read(&mut tmp) else {
                                return;
                            };
                            if n == 0 {
                                break;
                            }
                            buf.extend_from_slice(&tmp[..n]);
                        }
                        let body_bytes = &buf[head_end..buf.len().min(head_end + content_len)];

                        let mut guard = st.lock().unwrap();
                        if guard.unauthorized || !auth_ok {
                            let body = r#"{"error":"Unauthorized"}"#;
                            let _ = conn.write_all(
                                format!(
                                    "HTTP/1.1 401 Unauthorized\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
                                    body.len()
                                )
                                .as_bytes(),
                            );
                            return;
                        }

                        let (status, resp_body) = match (method, path) {
                            ("GET", "/api/desktop/v1/config") => {
                                (200u16, guard.config_body.to_string())
                            }
                            ("POST", "/api/desktop/v1/ack") => {
                                if let Ok(v) = serde_json::from_slice::<Value>(body_bytes) {
                                    guard.acks.push(v);
                                }
                                (200u16, r#"{"stale":false}"#.to_string())
                            }
                            ("POST", "/api/desktop/v1/captures") => {
                                if let Ok(v) = serde_json::from_slice::<Value>(body_bytes) {
                                    guard.captures.push(v);
                                }
                                let code = guard.capture_status;
                                if code >= 400 {
                                    (code, r#"{"error":"rejected_fixture"}"#.to_string())
                                } else {
                                    (200u16, r#"{"accepted":true}"#.to_string())
                                }
                            }
                            _ => (404u16, r#"{"error":"not_found"}"#.to_string()),
                        };
                        let _ = conn.write_all(
                            format!(
                                "HTTP/1.1 {status} OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{resp_body}",
                                resp_body.len()
                            )
                            .as_bytes(),
                        );
                    });
                }
                Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                    std::thread::sleep(Duration::from_millis(10));
                }
                Err(_) => break,
            }
        }
    });
    addr
}

#[test]
fn import_card_разбирает_windows_1251_карточку_без_php_подпроцесса() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    cli(
        &db,
        &["queue-card", WORK, "ea20", "0338200009125000001"],
        "",
    );

    let html_utf8 = r#"<!DOCTYPE html><html><body>
<a class="cardMainInfo__purchaseLink">№ 0338200009125000001<script>888</script></a>
<section class="blockInfo__section">
  <span class="section__title">Идентификационный код закупки (ИКЗ)</span>
  <span class="section__info">252410001365041010100100020011811244</span>
</section>
<section class="blockInfo__section">
  <span class="section__title">Наименование закупки</span>
  <span class="section__info">Капитальный ремонт</span>
</section>
</body></html>"#;
    let (cp1251_bytes, _, had_errors) = WINDOWS_1251.encode(html_utf8);
    assert!(!had_errors);

    let html_file = dir.path().join("card-cp1251.html");
    std::fs::write(&html_file, cp1251_bytes).unwrap();

    // Run with empty PATH to guarantee zero php binary dependency.
    let out = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .env("PATH", "")
        .arg("--db")
        .arg(&db)
        .arg("import-card")
        .arg(WORK)
        .arg(&html_file)
        .output()
        .unwrap();
    assert!(
        out.status.success(),
        "import-card failed without PHP: {}",
        String::from_utf8_lossy(&out.stderr)
    );

    let shown = cli(&db, &["show", WORK], "");
    assert_eq!(shown["kind"], "finished");
    assert_eq!(shown["payload"]["fields"][1]["value"], "Капитальный ремонт");

    let exported = dir.path().join("jobs.results").join(format!("{WORK}.json"));
    assert!(exported.is_file());
}

#[test]
fn daemon_синхронизирует_прокси_проксирует_connect_без_утечки_кредов_и_отсекает_туннели() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    let sock = db.with_extension("sync.sock");

    let stop = Arc::new(AtomicBool::new(false));
    let echo_addr = spawn_echo_server(Arc::clone(&stop));
    let reject_407 = Arc::new(AtomicBool::new(false));
    let saw_auth = Arc::new(Mutex::new(Vec::new()));
    let upstream_addr = spawn_upstream_proxy(
        Arc::clone(&stop),
        echo_addr,
        Arc::clone(&reject_407),
        Arc::clone(&saw_auth),
    );

    let workstation_id = "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee";
    let route_id = "11111111-2222-4333-8444-555555555555";
    let mock_state = Arc::new(Mutex::new(MockServerState {
        config_body: json!({
            "workstation_id": workstation_id,
            "profiles": [{
                "profile": "alpha",
                "route_id": route_id,
                "generation": "b1:r1:e1:c1",
                "mode": "proxy",
                "force_revoke": false,
                "proxy": {
                    "scheme": "http",
                    "host": "127.0.0.1",
                    "port": upstream_addr.port(),
                    "username": "user1",
                    "password": "secret-pass-1",
                    "credential_version": 1
                }
            }]
        }),
        unauthorized: false,
        capture_status: 422,
        acks: Vec::new(),
        captures: Vec::new(),
    }));
    let server_addr = spawn_mock_agelto_server(
        Arc::clone(&stop),
        Arc::clone(&mock_state),
        "test-sync-token",
    );

    let _daemon = ChildGuard(
        Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
            .env("AGELTO_SYNC_TOKEN", "test-sync-token")
            .arg("--db")
            .arg(&db)
            .args([
                "daemon",
                "--server",
                &format!("http://127.0.0.1:{}", server_addr.port()),
                "--interval-ms",
                "150",
                "--allow-insecure-http",
            ])
            .stdin(Stdio::null())
            .stdout(Stdio::null())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap(),
    );

    // 1. Wait until sync.sock accepts ping & has 0600 permissions + local_proxy port is ready.
    let deadline = Instant::now() + Duration::from_secs(5);
    let local_port = loop {
        assert!(Instant::now() < deadline, "timeout waiting for daemon sync");
        if sock.exists()
            && let Ok(mut s) = UnixStream::connect(&sock)
            && s.write_all(b"{\"local_proxy\":\"alpha\"}\n").is_ok()
        {
            let mut line = String::new();
            if BufReader::new(s).read_line(&mut line).is_ok()
                && let Ok(v) = serde_json::from_str::<Value>(line.trim())
                && let Some(p) = v["port"].as_u64()
            {
                break p as u16;
            }
        }
        std::thread::sleep(Duration::from_millis(25));
    };

    let sock_mode = std::fs::metadata(&sock).unwrap().permissions().mode() & 0o777;
    assert_eq!(sock_mode, 0o600);
    assert_eq!(unix_rpc(&sock, &json!({"ping": true}))["daemon"], "rust");

    // 2. Credentials MUST NEVER appear on sync.sock.
    let live_cfg = unix_rpc(&sock, &json!({"profile": "alpha"}));
    assert_eq!(live_cfg["mode"], "proxy");
    assert_eq!(live_cfg["proxy"]["host"], "127.0.0.1");
    assert_eq!(live_cfg["proxy"]["port"], local_port);
    assert!(live_cfg["proxy"].get("username").is_none());
    assert!(live_cfg["proxy"].get("password").is_none());

    // 3. Queue + complete a capture item so sync loop exercises /api/desktop/v1/captures dead-lettering.
    cli(
        &db,
        &[
            "queue-card",
            WORK,
            "ea20",
            "0338200009125000001",
            "--profile",
            "alpha",
        ],
        "",
    );
    let card = json!({
        "schema": "eis.common_info_fields.v1",
        "regNumber": "0338200009125000001",
        "fields": [{"label": "Идентификационный код закупки (ИКЗ)", "value": "252410001365041010100100020011811244"}]
    });
    cli(
        &db,
        &["browser-request"],
        &json!({"method":"complete","work":WORK,"card":card}).to_string(),
    );

    // Wait for deadletter write and queue advancement.
    let dl_path = db.with_extension("deadletter.jsonl");
    let dl_deadline = Instant::now() + Duration::from_secs(5);
    while Instant::now() < dl_deadline {
        if dl_path.is_file() && cli(&db, &["next"], "") == Value::Null {
            break;
        }
        std::thread::sleep(Duration::from_millis(50));
    }
    assert!(dl_path.is_file());
    assert_eq!(
        std::fs::metadata(&dl_path).unwrap().permissions().mode() & 0o777,
        0o600
    );
    assert!(std::fs::read_to_string(&dl_path).unwrap().contains("422"));

    // 4. Open CONNECT tunnel with ZERO auth from client -> upstream sees Basic auth injected by Rust.
    let mut tunnel = TcpStream::connect(("127.0.0.1", local_port)).unwrap();
    tunnel
        .write_all(
            format!(
                "CONNECT 127.0.0.1:{} HTTP/1.1\r\nHost: 127.0.0.1:{}\r\n\r\n",
                echo_addr.port(),
                echo_addr.port()
            )
            .as_bytes(),
        )
        .unwrap();
    let mut head_buf = [0u8; 512];
    let n = tunnel.read(&mut head_buf).unwrap();
    assert!(String::from_utf8_lossy(&head_buf[..n]).starts_with("HTTP/1.1 200"));
    tunnel.write_all(b"RUST_PROXY_PING").unwrap();
    let mut echo_buf = [0u8; 15];
    tunnel.read_exact(&mut echo_buf).unwrap();
    assert_eq!(&echo_buf, b"RUST_PROXY_PING");
    assert!(!saw_auth.lock().unwrap().is_empty());

    // 5. Upstream 407 is intercepted (client gets 502 + X-Agelto-Proxy-Error, SQLite gets proxy_auth_failed).
    reject_407.store(true, Ordering::Relaxed);
    let mut c407 = TcpStream::connect(("127.0.0.1", local_port)).unwrap();
    c407.write_all(b"CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\n\r\n")
        .unwrap();
    let mut r407 = String::new();
    c407.read_to_string(&mut r407).unwrap();
    assert!(r407.starts_with("HTTP/1.1 502"));
    assert!(r407.contains("X-Agelto-Proxy-Error: proxy_auth_failed"));

    let auth_deadline = Instant::now() + Duration::from_secs(3);
    loop {
        let statuses = cli(&db, &["proxy-status"], "");
        if statuses[0]["apply_status"] == "proxy_auth_failed" {
            break;
        }
        assert!(
            Instant::now() < auth_deadline,
            "expected proxy_auth_failed in SQLite, got {statuses}"
        );
        std::thread::sleep(Duration::from_millis(30));
    }

    // 6. HTTP 401 unauthorized -> immediate fail-closed: tunnel cut, new reqs get 503, SQLite blocked.
    mock_state.lock().unwrap().unauthorized = true;
    let revoke_deadline = Instant::now() + Duration::from_secs(5);
    loop {
        let statuses = cli(&db, &["proxy-status"], "");
        if statuses[0]["mode"] == "blocked"
            && statuses[0]["apply_error"] == "workstation_unauthorized"
        {
            break;
        }
        assert!(
            Instant::now() < revoke_deadline,
            "expected blocked after 401"
        );
        std::thread::sleep(Duration::from_millis(30));
    }
    let mut eof_check = [0u8; 8];
    tunnel
        .set_read_timeout(Some(Duration::from_secs(1)))
        .unwrap();
    assert_eq!(tunnel.read(&mut eof_check).unwrap(), 0);

    let mut c503 = TcpStream::connect(("127.0.0.1", local_port)).unwrap();
    c503.write_all(b"CONNECT example.com:443 HTTP/1.1\r\nHost: example.com:443\r\n\r\n")
        .unwrap();
    let mut r503 = String::new();
    c503.read_to_string(&mut r503).unwrap();
    assert!(r503.starts_with("HTTP/1.1 503"));

    stop.store(true, Ordering::Relaxed);
}

#[test]
fn install_yandex_policy_устанавливает_жёсткую_политику_без_глобального_прокси() {
    let dir = tempfile::tempdir().unwrap();
    let script = Path::new(env!("CARGO_MANIFEST_DIR")).join("packaging/install-yandex-policy.sh");
    let out = Command::new("bash")
        .arg(&script)
        .args([
            "--update-url",
            "https://internal.example/agelto/updates.xml",
            "--policy-dir",
        ])
        .arg(dir.path())
        .output()
        .unwrap();
    assert!(
        out.status.success(),
        "{}",
        String::from_utf8_lossy(&out.stderr)
    );
    let policy_bytes = std::fs::read(dir.path().join("agelto-extension.json")).unwrap();
    let policy: Value = serde_json::from_slice(&policy_bytes).unwrap();
    assert_eq!(
        policy["ExtensionInstallForcelist"],
        json!(["dppclpdomednagohpngppiegpldkpofa;https://internal.example/agelto/updates.xml"])
    );
    assert_eq!(
        policy["ExtensionSettings"]["dppclpdomednagohpngppiegpldkpofa"],
        json!({
            "installation_mode": "force_installed",
            "update_url": "https://internal.example/agelto/updates.xml",
            "override_update_url": true,
        })
    );
    assert_eq!(policy["NativeMessagingBlocklist"], json!(["*"]));
    assert_eq!(
        policy["NativeMessagingAllowlist"],
        json!(["ru.agelto.desktop"])
    );
    assert_eq!(policy["WebRtcIPHandling"], "disable_non_proxied_udp");
    assert_eq!(policy["QuicAllowed"], false);
    assert_eq!(policy["DnsOverHttpsMode"], "off");
    assert_eq!(policy["NetworkPredictionOptions"], 2);
    assert_eq!(policy["BackgroundModeEnabled"], false);
    assert_eq!(policy["SyncDisabled"], true);
    assert_eq!(policy["CloudDocumentsDisabled"], true);
    assert!(policy.get("ProxySettings").is_none());
    assert!(policy.get("NativeMessagingUserLevelHosts").is_none());
}

#[test]
fn install_yandex_policy_публикует_только_crx_и_не_трогает_политику() {
    let dir = tempfile::tempdir().unwrap();
    let ext_dir = dir.path().join("extensions");
    let policy_dir = dir.path().join("policy");
    std::fs::create_dir_all(&policy_dir).unwrap();
    let policy_path = policy_dir.join("agelto-extension.json");
    let preserved = b"{\"keep\":true}\n";
    std::fs::write(&policy_path, preserved).unwrap();

    let manifest = Path::new(env!("CARGO_MANIFEST_DIR")).join("extension/manifest.json");
    let crx = dir.path().join("agelto-1.2.6.crx");
    let other = dir.path().join("agelto-1.2.6-other.crx");
    write_fixture_crx(&manifest, &crx, "1.2.6", "one");
    write_fixture_crx(&manifest, &other, "1.2.6", "two");

    let script = Path::new(env!("CARGO_MANIFEST_DIR")).join("packaging/install-yandex-policy.sh");
    let publish = Command::new("bash")
        .arg(&script)
        .arg("--crx-only")
        .arg("--crx")
        .arg(&crx)
        .arg("--extensions-dir")
        .arg(&ext_dir)
        .arg("--policy-dir")
        .arg(&policy_dir)
        .output()
        .unwrap();
    assert!(
        publish.status.success(),
        "stderr: {}",
        String::from_utf8_lossy(&publish.stderr)
    );

    assert_eq!(std::fs::read(&policy_path).unwrap(), preserved);
    let published = ext_dir.join("agelto-extension-1.2.6.crx");
    assert_eq!(
        std::fs::read(&published).unwrap(),
        std::fs::read(&crx).unwrap()
    );
    let mode = std::fs::metadata(&published).unwrap().permissions().mode() & 0o777;
    assert_eq!(mode, 0o644);
    let descriptor_path = ext_dir.join("dppclpdomednagohpngppiegpldkpofa.json");
    let descriptor: Value =
        serde_json::from_slice(&std::fs::read(&descriptor_path).unwrap()).unwrap();
    assert_eq!(descriptor["external_version"], "1.2.6");
    assert_eq!(
        descriptor["external_crx"].as_str().unwrap(),
        published.canonicalize().unwrap().to_str().unwrap()
    );
    assert!(std::fs::read_dir(&ext_dir).unwrap().all(|entry| {
        !entry
            .unwrap()
            .file_name()
            .to_string_lossy()
            .starts_with('.')
    }));

    let again = Command::new("bash")
        .arg(&script)
        .arg("--crx-only")
        .arg("--crx")
        .arg(&crx)
        .arg("--extensions-dir")
        .arg(&ext_dir)
        .output()
        .unwrap();
    assert!(
        again.status.success(),
        "{}",
        String::from_utf8_lossy(&again.stderr)
    );
    assert_eq!(
        std::fs::read(&published).unwrap(),
        std::fs::read(&crx).unwrap()
    );

    let conflict = Command::new("bash")
        .arg(&script)
        .arg("--crx-only")
        .arg("--crx")
        .arg(&other)
        .arg("--extensions-dir")
        .arg(&ext_dir)
        .output()
        .unwrap();
    assert!(!conflict.status.success());
    assert!(String::from_utf8_lossy(&conflict.stderr).contains("Не удалось опубликовать"));
    assert_eq!(
        std::fs::read(&published).unwrap(),
        std::fs::read(&crx).unwrap()
    );

    let missing = Command::new("bash")
        .arg(&script)
        .arg("--crx-only")
        .arg("--extensions-dir")
        .arg(&ext_dir)
        .output()
        .unwrap();
    assert_eq!(missing.status.code(), Some(2));
}

fn write_fixture_crx(manifest: &Path, dest: &Path, version: &str, payload: &str) {
    let mut child = Command::new("python3")
        .arg("-")
        .arg(manifest)
        .arg(dest)
        .arg(version)
        .arg(payload)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();
    let script = r#"
import io, json, sys, zipfile
from pathlib import Path
manifest = json.loads(Path(sys.argv[1]).read_text())
manifest["version"] = sys.argv[3]
buf = io.BytesIO()
with zipfile.ZipFile(buf, "w") as archive:
    archive.writestr("manifest.json", json.dumps(manifest))
    archive.writestr("payload.txt", sys.argv[4])
Path(sys.argv[2]).write_bytes(b"Cr24" + (3).to_bytes(4, "little") + (0).to_bytes(4, "little") + buf.getvalue())
"#;
    child
        .stdin
        .take()
        .unwrap()
        .write_all(script.as_bytes())
        .unwrap();
    let finished = child.wait_with_output().unwrap();
    assert!(
        finished.status.success(),
        "{}",
        String::from_utf8_lossy(&finished.stderr)
    );
}

fn send_native_msg(stdin: &mut impl Write, msg: &Value) {
    let bytes = serde_json::to_vec(msg).unwrap();
    stdin
        .write_all(&(bytes.len() as u32).to_ne_bytes())
        .unwrap();
    stdin.write_all(&bytes).unwrap();
    stdin.flush().unwrap();
}

fn read_native_msg(stdout: &mut impl Read) -> Value {
    let mut len = [0u8; 4];
    stdout.read_exact(&mut len).unwrap();
    let mut buf = vec![0u8; u32::from_ne_bytes(len) as usize];
    stdout.read_exact(&mut buf).unwrap();
    serde_json::from_slice(&buf).unwrap()
}

#[test]
fn dw4_и_dw5_немаршрутизируемый_capture_идёт_в_deadletter_ban_loopback_и_lockfile_не_удаляется() {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    let stop = Arc::new(AtomicBool::new(false));
    let mock_state = Arc::new(Mutex::new(MockServerState {
        config_body: json!({
            "workstation_id": "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee",
            "profiles": []
        }),
        unauthorized: false,
        capture_status: 200,
        acks: Vec::new(),
        captures: Vec::new(),
    }));
    let server_addr =
        spawn_mock_agelto_server(Arc::clone(&stop), Arc::clone(&mock_state), "test-token");

    // 1. DW-5: `--bypass <-loopback>` MUST be rejected fail-closed at startup!
    let banned = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .env("AGELTO_SYNC_TOKEN", "test-token")
        .arg("--db")
        .arg(&db)
        .args([
            "daemon",
            "--server",
            &format!("http://127.0.0.1:{}", server_addr.port()),
            "--bypass",
            "<-loopback>",
            "--allow-insecure-http",
            "--once",
        ])
        .output()
        .unwrap();
    assert!(
        !banned.status.success(),
        "<-loopback> in --bypass must fail"
    );
    assert!(
        String::from_utf8_lossy(&banned.stderr).contains("<-loopback>"),
        "expected <-loopback> error, got: {}",
        String::from_utf8_lossy(&banned.stderr)
    );

    // 2. DW-4: Queue & complete an unprofiled card (missing `profile`) -> MUST be written to deadletter.jsonl!
    cli(
        &db,
        &["queue-card", WORK, "ea20", "0338200009125000001"],
        "",
    );
    let card = json!({
        "schema": "eis.common_info_fields.v1",
        "regNumber": "0338200009125000001",
        "fields": [{"label": "Идентификационный код закупки (ИКЗ)", "value": "252410001365041010100100020011811244"}]
    });
    cli(
        &db,
        &["browser-request"],
        &json!({"method":"complete","work":WORK,"card":card}).to_string(),
    );

    let once_out = Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
        .env("AGELTO_SYNC_TOKEN", "test-token")
        .arg("--db")
        .arg(&db)
        .args([
            "daemon",
            "--server",
            &format!("http://127.0.0.1:{}", server_addr.port()),
            "--allow-insecure-http",
            "--once",
        ])
        .output()
        .unwrap();
    assert!(
        once_out.status.success(),
        "daemon --once failed: {}",
        String::from_utf8_lossy(&once_out.stderr)
    );

    let dl_path = db.with_extension("deadletter.jsonl");
    assert!(
        dl_path.is_file(),
        "unroutable capture must be dead-lettered"
    );
    let dl_text = std::fs::read_to_string(&dl_path).unwrap();
    assert!(
        dl_text.contains("unroutable_capture_missing_profile_or_reg_number"),
        "unexpected deadletter content: {dl_text}"
    );
    assert_eq!(cli(&db, &["next"], ""), Value::Null);

    // 3. DW-5: `sync.lock` must remain on disk (never unlinked before flock release).
    assert!(
        db.with_extension("sync.lock").is_file(),
        "sync.lock must not be unlinked on exit"
    );

    stop.store(true, Ordering::Relaxed);
}

struct DownloadMockState {
    config_body: Value,
    pending_tasks: VecDeque<Value>,
    heartbeats: Vec<(String, Value)>,
    uploads: Vec<(String, String, String, Vec<u8>)>, // (task_id, transfer_mode, sha256, bytes)
    fails: Vec<(String, Value)>,
}

fn spawn_mock_download_server(
    stop: Arc<AtomicBool>,
    state: Arc<Mutex<DownloadMockState>>,
    expected_token: &'static str,
) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    listener.set_nonblocking(true).unwrap();
    let addr = listener.local_addr().unwrap();
    std::thread::spawn(move || {
        while !stop.load(Ordering::Relaxed) {
            match listener.accept() {
                Ok((mut conn, _)) => {
                    let _ = conn.set_nonblocking(false);
                    let st = Arc::clone(&state);
                    std::thread::spawn(move || {
                        let mut buf = Vec::new();
                        let mut tmp = [0u8; 8192];
                        let head_end;
                        loop {
                            let Ok(n) = conn.read(&mut tmp) else {
                                return;
                            };
                            if n == 0 {
                                return;
                            }
                            buf.extend_from_slice(&tmp[..n]);
                            if let Some(pos) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
                                head_end = pos + 4;
                                break;
                            }
                            if buf.len() > 65_536 {
                                return;
                            }
                        }
                        let head_str = String::from_utf8_lossy(&buf[..head_end]).into_owned();
                        let mut lines = head_str.lines();
                        let req_line = lines.next().unwrap_or("");
                        let mut parts = req_line.split_whitespace();
                        let method = parts.next().unwrap_or("");
                        let path = parts.next().unwrap_or("");
                        let mut content_len = 0usize;
                        let mut auth_ok = false;
                        let mut transfer_mode = String::new();
                        let mut content_sha = String::new();
                        for line in lines {
                            if let Some((k, v)) = line.split_once(':') {
                                let kl = k.trim().to_ascii_lowercase();
                                let val = v.trim();
                                match kl.as_str() {
                                    "content-length" => content_len = val.parse().unwrap_or(0),
                                    "authorization" => {
                                        auth_ok = val == format!("Bearer {expected_token}");
                                    }
                                    "x-transfer-mode" => transfer_mode = val.to_string(),
                                    "x-content-sha256" => content_sha = val.to_string(),
                                    _ => {}
                                }
                            }
                        }
                        while buf.len() < head_end + content_len {
                            let Ok(n) = conn.read(&mut tmp) else {
                                return;
                            };
                            if n == 0 {
                                break;
                            }
                            buf.extend_from_slice(&tmp[..n]);
                        }
                        let body_bytes =
                            buf[head_end..buf.len().min(head_end + content_len)].to_vec();

                        if !auth_ok {
                            let _ = conn.write_all(
                                b"HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
                            );
                            return;
                        }

                        let mut guard = st.lock().unwrap();
                        let (status, resp_body) =
                            if method == "GET" && path == "/api/desktop/v1/config" {
                                (200u16, guard.config_body.to_string())
                            } else if method == "POST" && path == "/api/desktop/v1/ack" {
                                (200u16, r#"{"stale":false}"#.to_string())
                            } else if method == "POST" && path == "/api/desktop/v1/downloads/next" {
                                if let Some(task) = guard.pending_tasks.pop_front() {
                                    (200u16, json!({"task": task}).to_string())
                                } else {
                                    (204u16, String::new())
                                }
                            } else if method == "POST"
                                && path.starts_with("/api/desktop/v1/downloads/")
                                && path.ends_with("/heartbeat")
                            {
                                let tid = path
                                    .trim_start_matches("/api/desktop/v1/downloads/")
                                    .trim_end_matches("/heartbeat")
                                    .to_string();
                                let parsed = serde_json::from_slice::<Value>(&body_bytes)
                                    .unwrap_or(Value::Null);
                                guard.heartbeats.push((tid.clone(), parsed));
                                (
                                200u16,
                                json!({"task_id": tid, "lease_until": "2099-01-01T00:00:00+00:00"})
                                    .to_string(),
                            )
                            } else if method == "POST"
                                && path.starts_with("/api/desktop/v1/downloads/")
                                && path.ends_with("/upload")
                            {
                                let tid = path
                                    .trim_start_matches("/api/desktop/v1/downloads/")
                                    .trim_end_matches("/upload")
                                    .to_string();
                                let len = body_bytes.len();
                                guard.uploads.push((
                                    tid.clone(),
                                    transfer_mode,
                                    content_sha.clone(),
                                    body_bytes,
                                ));
                                (
                                    200u16,
                                    json!({
                                        "task_id": tid,
                                        "blob_id": "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb",
                                        "size_bytes": len,
                                        "sha256": content_sha,
                                        "detected_extension": "zip"
                                    })
                                    .to_string(),
                                )
                            } else if method == "POST"
                                && path.starts_with("/api/desktop/v1/downloads/")
                                && path.ends_with("/fail")
                            {
                                let tid = path
                                    .trim_start_matches("/api/desktop/v1/downloads/")
                                    .trim_end_matches("/fail")
                                    .to_string();
                                let parsed = serde_json::from_slice::<Value>(&body_bytes)
                                    .unwrap_or(Value::Null);
                                guard.fails.push((tid.clone(), parsed));
                                (
                                    200u16,
                                    json!({"task_id": tid, "status": "failed", "attempts": 1})
                                        .to_string(),
                                )
                            } else {
                                (404u16, r#"{"error":"not_found"}"#.to_string())
                            };
                        let _ = conn.write_all(
                            format!(
                                "HTTP/1.1 {status} OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{resp_body}",
                                resp_body.len()
                            )
                            .as_bytes(),
                        );
                    });
                }
                Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                    std::thread::sleep(Duration::from_millis(10));
                }
                Err(_) => break,
            }
        }
    });
    addr
}

#[test]
fn dual_plane_mv3_download_bridge_tier1_4mib_chunked_и_tier2_fallback_с_anubis_guard_и_zero_sqlite_token()
 {
    let dir = tempfile::tempdir().unwrap();
    let db = dir.path().join("jobs.sqlite");
    let sock = db.with_extension("sync.sock");
    let stop = Arc::new(AtomicBool::new(false));

    let task1_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e91";
    let task2_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e92";
    let task3_id = "0194b8c0-7f2a-7d10-9a11-4f8c2a1b3e93";

    let mut tasks = VecDeque::new();
    tasks.push_back(json!({
        "id": task1_id,
        "document_id": 101,
        "source_url": "https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1",
        "referer_url": "https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=0338200009125000001",
        "expected_filename": "ЛСР_01.zip",
        "allowed_redirect_hosts": ["zakupki.gov.ru", "filestore.zakupki.gov.ru"],
        "max_bytes": 16_777_216,
        "lease_until": "2099-01-01T00:00:00+00:00",
        "preferred_tier": "mv3_loopback"
    }));
    tasks.push_back(json!({
        "id": task2_id,
        "document_id": 102,
        "source_url": "https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=2",
        "referer_url": null,
        "expected_filename": "doc2.pdf",
        "allowed_redirect_hosts": ["zakupki.gov.ru"],
        "max_bytes": 16_777_216,
        "lease_until": "2099-01-01T00:00:00+00:00",
        "preferred_tier": "mv3_loopback"
    }));
    tasks.push_back(json!({
        "id": task3_id,
        "document_id": 103,
        "source_url": "https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=3",
        "referer_url": null,
        "expected_filename": "doc3.pdf",
        "allowed_redirect_hosts": ["zakupki.gov.ru"],
        "max_bytes": 16_777_216,
        "lease_until": "2099-01-01T00:00:00+00:00",
        "preferred_tier": "chrome_downloads"
    }));

    let mock_state = Arc::new(Mutex::new(DownloadMockState {
        config_body: json!({
            "workstation_id": "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee",
            "route_profile_key": "eis-download",
            "profiles": [{
                "profile": "alpha",
                "route_id": "11111111-2222-4333-8444-555555555555",
                "generation": "b1:r1:e1:c1",
                "mode": "proxy",
                "force_revoke": false,
                "proxy": {
                    "scheme": "http",
                    "host": "127.0.0.1",
                    "port": 65500,
                    "credential_version": 1
                }
            }]
        }),
        pending_tasks: tasks,
        heartbeats: Vec::new(),
        uploads: Vec::new(),
        fails: Vec::new(),
    }));

    let server_addr =
        spawn_mock_download_server(Arc::clone(&stop), Arc::clone(&mock_state), "dl-sync-token");

    let _daemon = ChildGuard(
        Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
            .env("AGELTO_SYNC_TOKEN", "dl-sync-token")
            .arg("--db")
            .arg(&db)
            .args([
                "daemon",
                "--server",
                &format!("http://127.0.0.1:{}", server_addr.port()),
                "--interval-ms",
                "120",
                "--allow-insecure-http",
            ])
            .stdin(Stdio::null())
            .stdout(Stdio::null())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap(),
    );

    // Wait for daemon to finish first sync and auto-create profile `alpha`
    let deadline = Instant::now() + Duration::from_secs(5);
    loop {
        assert!(Instant::now() < deadline, "timeout waiting for daemon");
        if sock.exists() && unix_rpc(&sock, &json!({"local_proxy": "alpha"}))["port"].is_u64() {
            break;
        }
        std::thread::sleep(Duration::from_millis(25));
    }

    // Connect native-host as MV3 extension for `alpha` and ACK proxy applied
    let origin = "chrome-extension://dppclpdomednagohpngppiegpldkpofa/";
    let mut host = ChildGuard(
        Command::new(env!("CARGO_BIN_EXE_agelto-desktop-worker"))
            .arg("--db")
            .arg(&db)
            .args(["native-host", "alpha", origin])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap(),
    );
    let host_in = host.0.stdin.as_mut().unwrap();
    let host_out = host.0.stdout.as_mut().unwrap();

    send_native_msg(
        host_in,
        &json!({"id":"ack1","method":"proxy_ack","generation":"b1:r1:e1:c1","status":"applied","error":null}),
    );
    assert_eq!(read_native_msg(host_out)["data"]["stale"], false);

    // 1. Poll status until daemon claims task1 and returns JOB_START (Tier-1 mv3_loopback)
    let job1 = loop {
        assert!(
            Instant::now() < deadline,
            "timeout waiting for task1 JOB_START"
        );
        send_native_msg(
            host_in,
            &json!({"id":"st1","method":"status","hasActiveProxy":true,"appliedGeneration":"b1:r1:e1:c1"}),
        );
        let reply = read_native_msg(host_out);
        if reply["data"]["downloadJob"].is_object() {
            break reply["data"]["downloadJob"].clone();
        }
        std::thread::sleep(Duration::from_millis(40));
    };

    assert_eq!(job1["type"], "JOB_START");
    assert_eq!(job1["job_id"], task1_id);
    let job1_attempt = job1["lease_attempt"].as_u64().unwrap();
    let job1_token = job1["lease_token"].as_str().unwrap().to_string();
    assert_eq!(job1["mode"], "mv3_loopback");
    assert_eq!(job1["expected_filename"], "ЛСР_01.zip");
    assert_eq!(job1["upload"]["chunk_bytes"], 4_194_304);
    let endpoint = job1["upload"]["endpoint"].as_str().unwrap().to_string();
    let bearer = job1["upload"]["bearer_token"].as_str().unwrap().to_string();
    assert_eq!(bearer.len(), 64);

    // CRITICAL INVARIANT: Bearer token MUST NEVER appear in SQLite or WAL!
    let sqlite_raw = std::fs::read(&db).unwrap();
    assert!(
        !String::from_utf8_lossy(&sqlite_raw).contains(&bearer),
        "One-time ingest Bearer token leaked into jobs.sqlite!"
    );
    let wal_path = dir.path().join("jobs.sqlite-wal");
    if wal_path.exists() {
        let wal_raw = std::fs::read(&wal_path).unwrap();
        assert!(
            !String::from_utf8_lossy(&wal_raw).contains(&bearer),
            "One-time ingest Bearer token leaked into jobs.sqlite-wal!"
        );
    }

    // Stream 4 MiB + 4096 bytes into ephemeral ingest server
    let url_rest = endpoint.strip_prefix("http://127.0.0.1:").unwrap();
    let (port_str, path_prefix) = url_rest.split_once('/').unwrap();
    let ingest_port: u16 = port_str.parse().unwrap();
    let base_path = format!("/{path_prefix}");

    let mut chunk0 = vec![0x42u8; 4_194_304];
    chunk0[0..4].copy_from_slice(b"PK\x03\x04");
    let chunk1 = vec![0x99u8; 4096];
    let mut expected_payload = Vec::with_capacity(chunk0.len() + chunk1.len());
    expected_payload.extend_from_slice(&chunk0);
    expected_payload.extend_from_slice(&chunk1);
    let expected_sha = hex::encode(Sha256::digest(&expected_payload));

    let mut ing = TcpStream::connect(("127.0.0.1", ingest_port)).unwrap();
    let req0 = format!(
        "PUT {base_path}/chunks/0 HTTP/1.1\r\n\
         Host: 127.0.0.1:{ingest_port}\r\n\
         Origin: chrome-extension://dppclpdomednagohpngppiegpldkpofa\r\n\
         Sec-Fetch-Site: none\r\n\
         Authorization: Bearer {bearer}\r\n\
         Content-Type: application/octet-stream\r\n\
         X-Chunk-Offset: 0\r\n\
         Content-Length: {}\r\n\r\n",
        chunk0.len()
    );
    ing.write_all(req0.as_bytes()).unwrap();
    ing.write_all(&chunk0).unwrap();
    let mut rbuf = [0u8; 512];
    let n0 = ing.read(&mut rbuf).unwrap();
    assert!(String::from_utf8_lossy(&rbuf[..n0]).starts_with("HTTP/1.1 204"));

    // Send download_progress over native-host
    send_native_msg(
        host_in,
        &json!({
            "id":"p1",
            "method":"download_progress",
            "job_id":task1_id,
            "lease_attempt":job1_attempt,
            "lease_token":job1_token,
            "bytes_sent":4_194_304,
            "chunk_seq":1
        }),
    );
    assert_eq!(read_native_msg(host_out)["data"]["abort"], false);

    let req1 = format!(
        "PUT {base_path}/chunks/1 HTTP/1.1\r\n\
         Host: 127.0.0.1:{ingest_port}\r\n\
         Origin: chrome-extension://dppclpdomednagohpngppiegpldkpofa\r\n\
         Sec-Fetch-Site: none\r\n\
         Authorization: Bearer {bearer}\r\n\
         Content-Type: application/octet-stream\r\n\
         X-Chunk-Offset: 4194304\r\n\
         Content-Length: {}\r\n\r\n",
        chunk1.len()
    );
    ing.write_all(req1.as_bytes()).unwrap();
    ing.write_all(&chunk1).unwrap();
    let n1 = ing.read(&mut rbuf).unwrap();
    assert!(String::from_utf8_lossy(&rbuf[..n1]).starts_with("HTTP/1.1 204"));

    let commit_json = json!({
        "total_bytes": expected_payload.len(),
        "expected_content_length": expected_payload.len(),
        "filename": "ЛСР_01.zip",
        "content_type": "application/zip"
    })
    .to_string();
    let reqc = format!(
        "POST {base_path}/commit HTTP/1.1\r\n\
         Host: 127.0.0.1:{ingest_port}\r\n\
         Origin: chrome-extension://dppclpdomednagohpngppiegpldkpofa\r\n\
         Sec-Fetch-Site: none\r\n\
         Authorization: Bearer {bearer}\r\n\
         Content-Type: application/json\r\n\
         Content-Length: {}\r\n\
         Connection: close\r\n\r\n{commit_json}",
        commit_json.len()
    );
    ing.write_all(reqc.as_bytes()).unwrap();
    let mut commit_out = Vec::new();
    ing.read_to_end(&mut commit_out).unwrap();
    assert!(String::from_utf8_lossy(&commit_out).starts_with("HTTP/1.1 200"));

    // Send download_done over native-host -> daemon streams upload to mock Agelto server!
    send_native_msg(
        host_in,
        &json!({
            "id":"d1",
            "method":"download_done",
            "job_id":task1_id,
            "lease_attempt":job1_attempt,
            "lease_token":job1_token,
            "mode":"mv3_loopback",
            "bytes_transferred":expected_payload.len(),
            "sha256":expected_sha,
            "filename":"ЛСР_01.zip",
            "content_type":"application/zip"
        }),
    );
    let done_reply = read_native_msg(host_out);
    assert_eq!(done_reply["data"]["ok"], true);

    let staging_part = dir
        .path()
        .join("downloads")
        .join(format!("{task1_id}.part"));
    let up_deadline = Instant::now() + Duration::from_secs(5);
    loop {
        assert!(
            Instant::now() < up_deadline,
            "timeout waiting for Tier-1 upload and staging cleanup"
        );
        if !mock_state.lock().unwrap().uploads.is_empty() && !staging_part.exists() {
            break;
        }
        std::thread::sleep(Duration::from_millis(30));
    }
    {
        let guard = mock_state.lock().unwrap();
        assert_eq!(guard.uploads[0].0, task1_id);
        assert_eq!(guard.uploads[0].1, "mv3_loopback");
        assert_eq!(guard.uploads[0].2, expected_sha);
        assert_eq!(guard.uploads[0].3, expected_payload);
    }
    // 2. Task 2: Tier-1 recommends Tier-2 fallback -> daemon escalates in-place to downloads_api ->
    //    Tier-2 Anubis HTML file is rejected before upload!
    let job2_dl = Instant::now() + Duration::from_secs(5);
    let job2 = loop {
        assert!(
            Instant::now() < job2_dl,
            "timeout waiting for task2 JOB_START"
        );
        send_native_msg(
            host_in,
            &json!({"id":"st2","method":"status","hasActiveProxy":true,"appliedGeneration":"b1:r1:e1:c1"}),
        );
        let r = read_native_msg(host_out);
        if r["data"]["downloadJob"]["job_id"] == task2_id {
            assert_eq!(r["data"]["downloadJob"]["mode"], "mv3_loopback");
            break r["data"]["downloadJob"].clone();
        }
        std::thread::sleep(Duration::from_millis(40));
    };
    let job2_attempt = job2["lease_attempt"].as_u64().unwrap();
    let job2_token = job2["lease_token"].as_str().unwrap().to_string();

    send_native_msg(
        host_in,
        &json!({
            "id":"f2",
            "method":"download_failed",
            "job_id":task2_id,
            "lease_attempt":job2_attempt,
            "lease_token":job2_token,
            "error_code":"browser_timeout",
            "detail":"speed below 0.85 MiB/s",
            "retryable":true,
            "fallback_to_downloads_recommended":true
        }),
    );
    let esc_reply = read_native_msg(host_out);
    assert_eq!(esc_reply["data"]["escalated_to_tier2"], true);

    send_native_msg(
        host_in,
        &json!({"id":"st2b","method":"status","hasActiveProxy":true,"appliedGeneration":"b1:r1:e1:c1"}),
    );
    let job2_tier2 = read_native_msg(host_out)["data"]["downloadJob"].clone();
    assert_eq!(job2_tier2["mode"], "downloads_api");
    assert_eq!(job2_tier2["upload"], Value::Null);
    let job2_tier2_attempt = job2_tier2["lease_attempt"].as_u64().unwrap();
    let job2_tier2_token = job2_tier2["lease_token"].as_str().unwrap().to_string();
    assert_ne!(job2_tier2_attempt, job2_attempt);
    assert_ne!(job2_tier2_token, job2_token);
    let rel2 = job2_tier2["relative_filename"]
        .as_str()
        .unwrap()
        .to_string();

    let tier2_path2 = dir.path().join("jobs.profiles/alpha/downloads").join(&rel2);
    std::fs::create_dir_all(tier2_path2.parent().unwrap()).unwrap();
    std::fs::write(
        &tier2_path2,
        b"<!doctype html><html><script id=\"anubis_challenge\">{}</script></html>",
    )
    .unwrap();

    send_native_msg(
        host_in,
        &json!({
            "id":"t2a",
            "method":"download_tier2_complete",
            "job_id":task2_id,
            "lease_attempt":job2_tier2_attempt,
            "lease_token":job2_tier2_token,
            "download_id":42,
            "relative_path":rel2,
            "filename":"doc2.pdf",
            "mime":"application/pdf",
            "bytes_transferred":72
        }),
    );
    let t2a_reply = read_native_msg(host_out);
    assert_eq!(t2a_reply["data"]["ok"], true);
    assert_eq!(t2a_reply["data"]["queued_upload"], true);
    assert_eq!(t2a_reply["data"]["cleanup_download_id"], 42);
    assert!(
        !tier2_path2.exists(),
        "Anubis tier2 file must be moved out of downloads dir immediately"
    );
    let fail_deadline = Instant::now() + Duration::from_secs(5);
    loop {
        assert!(
            Instant::now() < fail_deadline,
            "timeout waiting for async Tier-2 Anubis rejection"
        );
        if !mock_state.lock().unwrap().fails.is_empty() {
            break;
        }
        std::thread::sleep(Duration::from_millis(30));
    }
    assert_eq!(mock_state.lock().unwrap().fails.len(), 1);
    assert_eq!(
        mock_state.lock().unwrap().fails[0].1["error_code"],
        "anubis_blocked"
    );

    // 3. Task 3: Direct Tier-2 chrome_downloads valid PDF -> uploaded with X-Transfer-Mode: chrome_downloads!
    let job3_dl = Instant::now() + Duration::from_secs(5);
    let job3 = loop {
        assert!(
            Instant::now() < job3_dl,
            "timeout waiting for task3 JOB_START"
        );
        send_native_msg(
            host_in,
            &json!({"id":"st3","method":"status","hasActiveProxy":true,"appliedGeneration":"b1:r1:e1:c1"}),
        );
        let r = read_native_msg(host_out);
        if r["data"]["downloadJob"]["job_id"] == task3_id {
            assert_eq!(r["data"]["downloadJob"]["mode"], "downloads_api");
            break r["data"]["downloadJob"].clone();
        }
        std::thread::sleep(Duration::from_millis(40));
    };
    let job3_attempt = job3["lease_attempt"].as_u64().unwrap();
    let job3_token = job3["lease_token"].as_str().unwrap().to_string();
    let rel3 = job3["relative_filename"].as_str().unwrap().to_string();

    let pdf_bytes = b"%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";
    let pdf_sha = hex::encode(Sha256::digest(pdf_bytes));
    let tier2_path3 = dir.path().join("jobs.profiles/alpha/downloads").join(&rel3);
    std::fs::create_dir_all(tier2_path3.parent().unwrap()).unwrap();
    std::fs::write(&tier2_path3, pdf_bytes).unwrap();

    send_native_msg(
        host_in,
        &json!({
            "id":"t2b",
            "method":"download_tier2_complete",
            "job_id":task3_id,
            "lease_attempt":job3_attempt,
            "lease_token":job3_token,
            "download_id":99,
            "relative_path":rel3,
            "filename":"doc3.pdf",
            "mime":"application/pdf",
            "bytes_transferred":pdf_bytes.len()
        }),
    );
    let t2b_reply = read_native_msg(host_out);
    assert_eq!(t2b_reply["data"]["ok"], true);
    assert_eq!(t2b_reply["data"]["queued_upload"], true);
    assert_eq!(t2b_reply["data"]["cleanup_download_id"], 99);
    assert!(
        !tier2_path3.exists(),
        "Tier2 file must be moved out of downloads dir immediately"
    );
    let t2_up_deadline = Instant::now() + Duration::from_secs(5);
    loop {
        assert!(
            Instant::now() < t2_up_deadline,
            "timeout waiting for async Tier-2 upload"
        );
        if mock_state.lock().unwrap().uploads.len() >= 2 {
            break;
        }
        std::thread::sleep(Duration::from_millis(30));
    }
    assert!(
        !dir.path()
            .join("downloads")
            .join(format!("{task3_id}.tier2.part"))
            .exists(),
        "Tier2 staged file must be deleted after async upload"
    );
    {
        let guard = mock_state.lock().unwrap();
        assert_eq!(guard.uploads.len(), 2);
        assert_eq!(guard.uploads[1].0, task3_id);
        assert_eq!(guard.uploads[1].1, "chrome_downloads");
        assert_eq!(guard.uploads[1].2, pdf_sha);
        assert_eq!(guard.uploads[1].3, pdf_bytes);
    }

    stop.store(true, Ordering::Relaxed);
}
