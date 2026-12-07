use encoding_rs::WINDOWS_1251;
use serde_json::{Value, json};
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
    stream
        .write_all(format!("{req}\n").as_bytes())
        .unwrap();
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
                            if line.to_ascii_lowercase().starts_with("proxy-authorization:") {
                                auth_log.lock().unwrap().push(line.to_string());
                            }
                        }
                        if reject.load(Ordering::Relaxed)
                            || !text.contains("Proxy-Authorization: Basic dXNlcjE6c2VjcmV0LXBhc3MtMQ==")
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
    let server_addr =
        spawn_mock_agelto_server(Arc::clone(&stop), Arc::clone(&mock_state), "test-sync-token");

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
        &["queue-card", WORK, "ea20", "0338200009125000001", "--profile", "alpha"],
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
        assert!(Instant::now() < auth_deadline, "expected proxy_auth_failed in SQLite, got {statuses}");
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
        assert!(Instant::now() < revoke_deadline, "expected blocked after 401");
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
        json!(["decojboedmjojiohafogfjiginklijdh;https://internal.example/agelto/updates.xml"])
    );
    assert_eq!(policy["NativeMessagingBlocklist"], json!(["*"]));
    assert_eq!(policy["NativeMessagingAllowlist"], json!(["ru.agelto.desktop"]));
    assert_eq!(policy["WebRtcIPHandling"], "disable_non_proxied_udp");
    assert_eq!(policy["QuicAllowed"], false);
    assert_eq!(policy["DnsOverHttpsMode"], "off");
    assert_eq!(policy["NetworkPredictionOptions"], 2);
    assert!(policy.get("ProxySettings").is_none());
    assert!(policy.get("NativeMessagingUserLevelHosts").is_none());
}
