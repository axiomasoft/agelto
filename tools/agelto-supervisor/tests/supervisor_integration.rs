use std::collections::BTreeMap;
use std::fs;
use std::net::SocketAddr;
use std::path::{Path, PathBuf};
use std::sync::Arc;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant};
use tokio::process::Command as TokioCommand;

use axum::extract::State;
use axum::http::StatusCode;
use axum::routing::{get, post};
use axum::{Json, Router};
use serde_json::Value;
use tempfile::TempDir;
use tokio::net::TcpListener;
use tokio::sync::{Mutex, watch};

use agelto_supervisor::config::{
    AlertsConfig, CheckConfig, CheckKind, Config, HeartbeatConfig, ReadyMode, ServiceConfig,
    SupervisorConfig,
};
use agelto_supervisor::process::{read_disk_free_percent, read_proc_rss_bytes};
use agelto_supervisor::start_supervisor;

fn base_service(name: &str, script: &str) -> ServiceConfig {
    ServiceConfig {
        name: name.to_string(),
        command: vec![
            "python3".to_string(),
            "-u".to_string(),
            "-c".to_string(),
            script.to_string(),
        ],
        working_dir: None,
        env: BTreeMap::new(),
        critical: true,
        ready_mode: ReadyMode::Datagram,
        ready_timeout_ms: 4000,
        ready_min_uptime_ms: 200,
        max_runtime_secs: None,
        runtime_jitter_pct: 0,
        max_rss_mb: None,
        stall_timeout_secs: None,
        stop_grace_ms: 2000,
        backoff_min_ms: 100,
        backoff_max_ms: 500,
        stable_secs: 5,
        rotation_failure_cooldown_secs: 10,
    }
}

fn base_config(dir: &TempDir, services: Vec<ServiceConfig>, checks: Vec<CheckConfig>) -> Config {
    Config {
        supervisor: SupervisorConfig {
            listen_addr: "127.0.0.1:0".to_string(),
            socket_path: dir.path().join("sup.sock"),
            max_concurrent_rotations: 1,
            rss_poll_ms: 100,
        },
        services,
        heartbeats: vec![],
        checks,
        alerts: AlertsConfig {
            webhook_url: None,
            telegram_bot_token_env: None,
            telegram_chat_id: None,
            cooldown_secs: 60,
            timeout_ms: 2000,
        },
    }
}

async fn wait_until<F, Fut>(timeout: Duration, mut cond: F)
where
    F: FnMut() -> Fut,
    Fut: std::future::Future<Output = bool>,
{
    let start = Instant::now();
    while start.elapsed() < timeout {
        if cond().await {
            return;
        }
        tokio::time::sleep(Duration::from_millis(50)).await;
    }
    panic!("condition not met within {:?}", timeout);
}

#[tokio::test]
async fn zero_gap_blue_green_rotation_and_rollback_preserve_readiness() {
    let dir = TempDir::new().unwrap();
    let term_log = dir.path().join("terminated.txt");

    // 1. Successful zero-gap rotation
    let script = format!(
        r#"
import json, os, signal, socket, sys, time
sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
addr = os.environ['AGELTO_SUPERVISOR_SOCK']
role = os.environ['AGELTO_SUPERVISOR_ROLE']
pid = os.getpid()
stopping = False
def on_term(sig, frame):
    global stopping
    stopping = True
    with open({term_path:?}, 'a') as f:
        f.write(f"{{pid}}\n")
signal.signal(signal.SIGTERM, on_term)
sock.sendto(json.dumps({{"event": "ready", "daemon": role, "pid": pid}}).encode(), addr)
while not stopping:
    time.sleep(0.05)
"#,
        term_path = term_log.to_string_lossy().to_string()
    );

    let mut svc = base_service("relay", &script);
    svc.max_runtime_secs = Some(1);
    let cfg = base_config(&dir, vec![svc], vec![]);

    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);

    wait_until(Duration::from_secs(5), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK)
    })
    .await;

    let initial: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    let blue_pid = initial["services"]["relay"]["active_pid"].as_u64().unwrap();

    wait_until(Duration::from_secs(6), || async {
        let Ok(resp) = client.get(format!("{base_url}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["relay"]["rotations_total"]
            .as_u64()
            .unwrap_or(0)
            >= 1
    })
    .await;

    let after: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    let green_pid = after["services"]["relay"]["active_pid"].as_u64().unwrap();
    assert_ne!(blue_pid, green_pid);
    assert_eq!(
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .unwrap()
            .status(),
        StatusCode::OK
    );
    wait_until(Duration::from_secs(5), || {
        let term_log = term_log.clone();
        async move {
            fs::read_to_string(&term_log)
                .unwrap_or_default()
                .lines()
                .any(|l| l.trim() == blue_pid.to_string())
        }
    })
    .await;
    let terminated = fs::read_to_string(&term_log).unwrap_or_default();
    assert!(
        terminated.lines().any(|l| l.trim() == blue_pid.to_string()),
        "expected blue pid {blue_pid} in terminated log: {terminated:?}"
    );

    let _ = tx.send(true);
    let _ = sup.handle.await;

    // 2. Failed green rollback keeps blue alive
    let dir2 = TempDir::new().unwrap();
    let sentinel = dir2.path().join("blue_started");
    let fail_green_script = format!(
        r#"
import json, os, socket, sys, time
sentinel = {sentinel:?}
if os.path.exists(sentinel):
    sys.exit(2)
open(sentinel, 'w').write('1')
sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
sock.sendto(json.dumps({{"event": "ready", "daemon": os.environ['AGELTO_SUPERVISOR_ROLE'], "pid": os.getpid()}}).encode(), os.environ['AGELTO_SUPERVISOR_SOCK'])
while True:
    time.sleep(0.05)
"#,
        sentinel = sentinel.to_string_lossy().to_string()
    );
    let mut svc2 = base_service("feed", &fail_green_script);
    svc2.max_runtime_secs = Some(1);
    let cfg2 = base_config(&dir2, vec![svc2], vec![]);

    let (tx2, rx2) = watch::channel(false);
    let sup2 = start_supervisor(cfg2, rx2).await.unwrap();
    let base_url2 = format!("http://{}", sup2.addr);

    wait_until(Duration::from_secs(5), || async {
        client
            .get(format!("{base_url2}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK)
    })
    .await;

    let before_rb: Value = client
        .get(format!("{base_url2}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    let preserved_pid = before_rb["services"]["feed"]["active_pid"]
        .as_u64()
        .unwrap();

    wait_until(Duration::from_secs(6), || async {
        let Ok(resp) = client.get(format!("{base_url2}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["feed"]["rotation_failures_total"]
            .as_u64()
            .unwrap_or(0)
            >= 1
    })
    .await;

    let after_rb: Value = client
        .get(format!("{base_url2}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    assert_eq!(
        after_rb["services"]["feed"]["active_pid"].as_u64(),
        Some(preserved_pid)
    );
    assert_eq!(
        after_rb["services"]["feed"]["health"].as_str(),
        Some("healthy")
    );
    assert_eq!(
        client
            .get(format!("{base_url2}/readyz"))
            .send()
            .await
            .unwrap()
            .status(),
        StatusCode::OK
    );

    let _ = tx2.send(true);
    let _ = sup2.handle.await;
}

#[tokio::test]
async fn out_of_band_stall_kills_process_group_and_restarts() {
    let dir = TempDir::new().unwrap();
    let first_run = dir.path().join("stalled_once");
    let child_pid_file = dir.path().join("child.pid");

    let script = format!(
        r#"
import json, os, socket, subprocess, time
sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
addr = os.environ['AGELTO_SUPERVISOR_SOCK']
role = os.environ['AGELTO_SUPERVISOR_ROLE']
pid = os.getpid()
sock.sendto(json.dumps({{"event": "ready", "daemon": role, "pid": pid}}).encode(), addr)
if not os.path.exists({first_run:?}):
    open({first_run:?}, 'w').write('1')
    sub = subprocess.Popen(['sleep', '60'])
    open({child_pid_file:?}, 'w').write(str(sub.pid))
    sock.sendto(json.dumps({{"event": "tick_start", "daemon": role, "pid": pid}}).encode(), addr)
    while True:
        time.sleep(0.1)
else:
    while True:
        sock.sendto(json.dumps({{"event": "tick_start", "daemon": role, "pid": pid}}).encode(), addr)
        sock.sendto(json.dumps({{"event": "tick_done", "daemon": role, "pid": pid, "error_code": None}}).encode(), addr)
        time.sleep(0.2)
"#,
        first_run = first_run.to_string_lossy().to_string(),
        child_pid_file = child_pid_file.to_string_lossy().to_string(),
    );

    let mut svc = base_service("reconcile", &script);
    svc.stall_timeout_secs = Some(1);
    let cfg = base_config(&dir, vec![svc], vec![]);

    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);

    wait_until(Duration::from_secs(8), || async {
        let Ok(resp) = client.get(format!("{base_url}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["reconcile"]["stalls_total"]
            .as_u64()
            .unwrap_or(0)
            >= 1
            && val["services"]["reconcile"]["health"].as_str() == Some("healthy")
    })
    .await;

    // Give kernel a brief moment to clean up killed subprocess and verify child PID is gone.
    if let Ok(raw) = fs::read_to_string(&child_pid_file)
        && let Ok(sub_pid) = raw.trim().parse::<u32>()
    {
        wait_until(Duration::from_secs(2), || async {
            !Path::new(&format!("/proc/{sub_pid}")).exists()
        })
        .await;
    }

    let _ = tx.send(true);
    let _ = sup.handle.await;
}

#[tokio::test]
async fn heartbeat_during_stalled_tick_does_not_reset_stall_timeout() {
    let dir = TempDir::new().unwrap();
    let first_run = dir.path().join("stalled_with_hb_once");

    let script = format!(
        r#"
import json, os, socket, time
sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
addr = os.environ['AGELTO_SUPERVISOR_SOCK']
role = os.environ['AGELTO_SUPERVISOR_ROLE']
pid = os.getpid()
sock.sendto(json.dumps({{"event": "ready", "daemon": role, "pid": pid}}).encode(), addr)
if not os.path.exists({first_run:?}):
    open({first_run:?}, 'w').write('1')
    sock.sendto(json.dumps({{"event": "tick_start", "daemon": role, "pid": pid}}).encode(), addr)
    # Keep sending heartbeat every 150ms without tick_done; stall_timeout_secs=1 must still trip.
    while True:
        time.sleep(0.15)
        sock.sendto(json.dumps({{"event": "heartbeat", "daemon": role, "pid": pid, "error_code": None}}).encode(), addr)
else:
    while True:
        sock.sendto(json.dumps({{"event": "tick_start", "daemon": role, "pid": pid}}).encode(), addr)
        sock.sendto(json.dumps({{"event": "tick_done", "daemon": role, "pid": pid, "error_code": None}}).encode(), addr)
        time.sleep(0.2)
"#,
        first_run = first_run.to_string_lossy().to_string(),
    );

    let mut svc = base_service("relay", &script);
    svc.stall_timeout_secs = Some(1);
    let cfg = base_config(&dir, vec![svc], vec![]);

    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);

    wait_until(Duration::from_secs(8), || async {
        let Ok(resp) = client.get(format!("{base_url}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["relay"]["stalls_total"]
            .as_u64()
            .unwrap_or(0)
            >= 1
            && val["services"]["relay"]["health"].as_str() == Some("healthy")
    })
    .await;

    let _ = tx.send(true);
    let _ = sup.handle.await;
}

#[tokio::test]
async fn degraded_daemon_keeps_readyz_200_and_reports_prometheus_metric() {
    let dir = TempDir::new().unwrap();
    let script = r#"
import json, os, socket, time
sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
addr = os.environ['AGELTO_SUPERVISOR_SOCK']
role = os.environ['AGELTO_SUPERVISOR_ROLE']
pid = os.getpid()
sock.sendto(json.dumps({"event": "ready", "daemon": role, "pid": pid}).encode(), addr)
sock.sendto(json.dumps({"event": "tick_done", "daemon": role, "pid": pid, "error_code": "outbox_quarantined"}).encode(), addr)
while True:
    time.sleep(0.1)
"#;
    let svc = base_service("degraded-svc", script);
    let cfg = base_config(&dir, vec![svc], vec![]);

    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);

    wait_until(Duration::from_secs(5), || async {
        let Ok(resp) = client.get(format!("{base_url}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["degraded-svc"]["health"].as_str() == Some("degraded")
    })
    .await;

    assert_eq!(
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .unwrap()
            .status(),
        StatusCode::OK
    );

    let health: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    assert_eq!(
        health["services"]["degraded-svc"]["last_error_code"].as_str(),
        Some("outbox_quarantined")
    );

    let metrics = client
        .get(format!("{base_url}/metrics"))
        .send()
        .await
        .unwrap()
        .text()
        .await
        .unwrap();
    assert!(metrics.contains("agelto_supervisor_service_up{service=\"degraded-svc\"} 1"));
    assert!(metrics.contains("agelto_supervisor_service_degraded{service=\"degraded-svc\"} 1"));

    let _ = tx.send(true);
    let _ = sup.handle.await;
}

#[test]
fn external_proc_rss_and_disk_statvfs_readers_work() {
    let rss = read_proc_rss_bytes(std::process::id()).expect("self VmRSS readable on Linux");
    assert!(rss > 0);

    let (free_pct, avail, total) = read_disk_free_percent(Path::new("/tmp")).unwrap();
    assert!(free_pct > 0.0 && free_pct <= 100.0);
    assert!(total >= avail && total > 0);
}

#[derive(Clone)]
struct MockTargetState {
    up_ok: Arc<AtomicBool>,
    webhooks: Arc<Mutex<Vec<Value>>>,
}

#[tokio::test]
async fn watchdog_checks_alert_dedup_recovery_and_cli_probe_validate() {
    let up_ok = Arc::new(AtomicBool::new(true));
    let webhooks = Arc::new(Mutex::new(Vec::<Value>::new()));
    let mock_state = MockTargetState {
        up_ok: up_ok.clone(),
        webhooks: webhooks.clone(),
    };

    let mock_app = Router::new()
        .route(
            "/up",
            get(|State(st): State<MockTargetState>| async move {
                if st.up_ok.load(Ordering::SeqCst) {
                    StatusCode::OK
                } else {
                    StatusCode::INTERNAL_SERVER_ERROR
                }
            }),
        )
        .route(
            "/webhook",
            post(
                |State(st): State<MockTargetState>, Json(body): Json<Value>| async move {
                    st.webhooks.lock().await.push(body);
                    StatusCode::OK
                },
            ),
        )
        .with_state(mock_state);

    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let mock_addr: SocketAddr = listener.local_addr().unwrap();
    let mock_server = tokio::spawn(async move {
        let _ = axum::serve(listener, mock_app).await;
    });

    // Hold the first non-critical probe until readiness has been observed.
    let barrier = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = barrier.local_addr().unwrap().port();
    let dir = TempDir::new().unwrap();
    let mut cfg = base_config(
        &dir,
        vec![],
        vec![
            CheckConfig {
                name: "app_up".to_string(),
                critical: true,
                interval_secs: 1,
                timeout_ms: 1500,
                kind: CheckKind::Http {
                    url: format!("http://{mock_addr}/up"),
                    expected_status: 200,
                },
            },
            CheckConfig {
                name: "json_probe".to_string(),
                critical: false,
                // Keep the first result observable for the entire assertion window.
                interval_secs: 60,
                timeout_ms: 15000,
                kind: CheckKind::Command {
                    command: vec![
                        "python3".to_string(),
                        "-c".to_string(),
                        "import json, socket, sys; s = socket.create_connection(('127.0.0.1', int(sys.argv[1]))); s.recv(1); print(json.dumps({'ok': True, 'count': 3}))".to_string(),
                        port.to_string(),
                    ],
                    working_dir: None,
                    parse_json: true,
                },
            },
            CheckConfig {
                name: "tmp_disk".to_string(),
                critical: true,
                interval_secs: 1,
                timeout_ms: 1500,
                kind: CheckKind::Disk {
                    path: PathBuf::from("/tmp"),
                    min_free_percent: 0.1,
                },
            },
        ],
    );
    cfg.alerts.webhook_url = Some(format!("http://{mock_addr}/webhook"));
    cfg.alerts.cooldown_secs = 60;

    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);
    let bin = env!("CARGO_BIN_EXE_agelto-supervisor");

    let (release, _) = tokio::time::timeout(Duration::from_secs(5), barrier.accept())
        .await
        .expect("json_probe did not reach the barrier")
        .unwrap();
    wait_until(Duration::from_secs(5), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK)
    })
    .await;

    let snapshot = || async {
        let health: Value = client
            .get(format!("{base_url}/healthz"))
            .send()
            .await
            .unwrap()
            .json()
            .await
            .unwrap();
        health["checks"].clone()
    };
    let mut checks = snapshot().await;
    assert!(checks["json_probe"]["last_checked_epoch_ms"].is_null());
    drop(release);

    let completed = tokio::time::timeout(Duration::from_secs(5), async {
        let mut poll = tokio::time::interval(Duration::from_millis(25));
        loop {
            poll.tick().await;
            checks = snapshot().await;
            if checks["json_probe"]["last_checked_epoch_ms"].is_u64() {
                break;
            }
        }
    })
    .await;
    let probe = &checks["json_probe"];
    assert!(completed.is_ok(), "json_probe timed out: {probe}");
    assert_eq!(probe["ok"], true, "first json_probe failed: {probe}");
    assert_eq!(probe["details"]["count"], 3, "{probe}");
    assert_eq!(checks["tmp_disk"]["ok"], true);

    // CLI probe --live and --ready when healthy
    assert!(
        TokioCommand::new(bin)
            .args(["probe", "--url", &base_url, "--live"])
            .status()
            .await
            .unwrap()
            .success()
    );
    assert!(
        TokioCommand::new(bin)
            .args(["probe", "--url", &base_url, "--ready"])
            .status()
            .await
            .unwrap()
            .success()
    );

    // Flip /up to 500 -> readiness becomes 503, single firing webhook sent despite multiple 1s checks
    up_ok.store(false, Ordering::SeqCst);
    wait_until(Duration::from_secs(5), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::SERVICE_UNAVAILABLE)
    })
    .await;

    // CLI probe --ready returns non-zero when unhealthy while --live stays 0
    assert!(
        TokioCommand::new(bin)
            .args(["probe", "--url", &base_url, "--live"])
            .status()
            .await
            .unwrap()
            .success()
    );
    assert!(
        !TokioCommand::new(bin)
            .args(["probe", "--url", &base_url, "--ready"])
            .status()
            .await
            .unwrap()
            .success()
    );

    tokio::time::sleep(Duration::from_millis(1300)).await;
    {
        let events = webhooks.lock().await;
        let firing_count = events
            .iter()
            .filter(|e| e["status"] == "firing" && e["key"] == "check:app_up")
            .count();
        assert_eq!(
            firing_count, 1,
            "expected cooldown deduplication: {events:?}"
        );
    }

    // Recover /up -> readiness 200 and resolved webhook emitted
    up_ok.store(true, Ordering::SeqCst);
    wait_until(Duration::from_secs(5), || async {
        let ready = client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK);
        let resolved = webhooks
            .lock()
            .await
            .iter()
            .any(|e| e["status"] == "resolved" && e["key"] == "check:app_up");
        ready && resolved
    })
    .await;

    // CLI validate checks (valid example config vs invalid config)
    let example_cfg = Path::new(env!("CARGO_MANIFEST_DIR")).join("supervisor.example.toml");
    assert!(
        TokioCommand::new(bin)
            .args(["validate", "--config", example_cfg.to_str().unwrap()])
            .status()
            .await
            .unwrap()
            .success()
    );

    let bad_cfg = dir.path().join("bad.toml");
    fs::write(&bad_cfg, "[[services]]\nname = \"\"\ncommand = []\n").unwrap();
    assert!(
        !TokioCommand::new(bin)
            .args(["validate", "--config", bad_cfg.to_str().unwrap()])
            .status()
            .await
            .unwrap()
            .success()
    );

    let _ = tx.send(true);
    let _ = sup.handle.await;
    mock_server.abort();
}

#[tokio::test]
async fn external_heartbeat_routes_gate_readiness_and_validate_sidecar_toml() {
    use std::os::unix::net::UnixDatagram;

    let bin = env!("CARGO_BIN_EXE_agelto-supervisor");
    let sidecar_cfg = Path::new(env!("CARGO_MANIFEST_DIR"))
        .join("..")
        .join("..")
        .join("docker")
        .join("supervisor")
        .join("supervisor.sidecar.toml");
    assert!(
        TokioCommand::new(bin)
            .args(["validate", "--config", sidecar_cfg.to_str().unwrap()])
            .status()
            .await
            .unwrap()
            .success()
    );

    let dir = TempDir::new().unwrap();
    let mut cfg = base_config(&dir, vec![], vec![]);
    cfg.heartbeats = vec![
        ("feed", "process-feeder"),
        ("relay", "process-relay"),
        ("project", "process-projector"),
        ("reconcile", "process-reconciler"),
    ]
    .into_iter()
    .map(|(route, svc_name)| HeartbeatConfig {
        name: route.to_string(),
        service_name: Some(svc_name.to_string()),
        critical: true,
        expiry_secs: 1,
        startup_grace_secs: Some(5),
    })
    .collect();

    let sock_path = cfg.supervisor.socket_path.clone();
    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);

    // Initially not ready while external daemons have not heartbeated
    assert_eq!(
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .unwrap()
            .status(),
        StatusCode::SERVICE_UNAVAILABLE
    );

    let sender = UnixDatagram::unbound().unwrap();
    for (idx, route) in ["feed", "relay", "project", "reconcile"].iter().enumerate() {
        let payload = serde_json::json!({
            "event": "ready",
            "daemon": route,
            "pid": 1000 + idx,
        });
        sender
            .send_to(payload.to_string().as_bytes(), &sock_path)
            .unwrap();
    }

    wait_until(Duration::from_secs(3), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK)
    })
    .await;

    // Keep 3 daemons alive while letting 'reconcile' expire past expiry_secs=1
    let deadline = Instant::now() + Duration::from_millis(1400);
    while Instant::now() < deadline {
        for (idx, route) in ["feed", "relay", "project"].iter().enumerate() {
            let payload = serde_json::json!({
                "event": "heartbeat",
                "daemon": route,
                "pid": 1000 + idx,
            });
            sender
                .send_to(payload.to_string().as_bytes(), &sock_path)
                .unwrap();
        }
        tokio::time::sleep(Duration::from_millis(200)).await;
    }

    wait_until(Duration::from_secs(3), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::SERVICE_UNAVAILABLE)
    })
    .await;

    let health: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    assert_eq!(
        health["services"]["process-reconciler"]["health"].as_str(),
        Some("down")
    );
    assert_eq!(
        health["services"]["process-reconciler"]["last_error_code"].as_str(),
        Some("heartbeat_expired")
    );

    // Resume 'reconcile' and verify readiness recovers to 200
    for (idx, route) in ["feed", "relay", "project", "reconcile"].iter().enumerate() {
        let payload = serde_json::json!({
            "event": "heartbeat",
            "daemon": route,
            "pid": 1000 + idx,
        });
        sender
            .send_to(payload.to_string().as_bytes(), &sock_path)
            .unwrap();
    }

    wait_until(Duration::from_secs(3), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK)
    })
    .await;

    let _ = tx.send(true);
    let _ = sup.handle.await;
}

#[tokio::test]
async fn stale_stopping_and_late_heartbeat_from_old_instance_do_not_drop_new_instance() {
    use std::os::unix::net::UnixDatagram;

    let webhooks = Arc::new(Mutex::new(Vec::<Value>::new()));
    let hooks_ref = webhooks.clone();
    let mock_app = Router::new().route(
        "/webhook",
        post(move |Json(body): Json<Value>| {
            let hooks = hooks_ref.clone();
            async move {
                hooks.lock().await.push(body);
                StatusCode::OK
            }
        }),
    );
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let mock_addr = listener.local_addr().unwrap();
    let mock_server = tokio::spawn(async move {
        let _ = axum::serve(listener, mock_app).await;
    });

    let dir = TempDir::new().unwrap();
    let mut cfg = base_config(&dir, vec![], vec![]);
    cfg.alerts.webhook_url = Some(format!("http://{mock_addr}/webhook"));
    cfg.heartbeats = vec![
        HeartbeatConfig {
            name: "feed".to_string(),
            service_name: Some("process-feeder".to_string()),
            critical: true,
            expiry_secs: 3,
            startup_grace_secs: Some(5),
        },
        HeartbeatConfig {
            name: "relay".to_string(),
            service_name: Some("process-relay".to_string()),
            critical: true,
            expiry_secs: 3,
            startup_grace_secs: Some(5),
        },
    ];

    let sock_path = cfg.supervisor.socket_path.clone();
    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);
    let sender = UnixDatagram::unbound().unwrap();

    // Start instance 1 on both routes; relay simulates PID=1 container restart reuse.
    for (daemon, pid, inst) in [("feed", 1001, "feed-1"), ("relay", 1, "relay-1")] {
        let payload = serde_json::json!({
            "event": "ready",
            "daemon": daemon,
            "pid": pid,
            "instance_id": inst,
        });
        sender
            .send_to(payload.to_string().as_bytes(), &sock_path)
            .unwrap();
    }

    wait_until(Duration::from_secs(3), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::OK)
    })
    .await;

    // Newer instances become active (feed gets new PID, relay reuses PID=1 with new instance_id).
    for (daemon, pid, inst) in [("feed", 1002, "feed-2"), ("relay", 1, "relay-2")] {
        let payload = serde_json::json!({
            "event": "ready",
            "daemon": daemon,
            "pid": pid,
            "instance_id": inst,
        });
        sender
            .send_to(payload.to_string().as_bytes(), &sock_path)
            .unwrap();
    }

    wait_until(Duration::from_secs(3), || async {
        let Ok(resp) = client.get(format!("{base_url}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["process-feeder"]["active_pid"].as_u64() == Some(1002)
    })
    .await;

    // Delayed stopping and late degraded heartbeat from old instances must be ignored.
    for payload in [
        serde_json::json!({"event": "stopping", "daemon": "feed", "pid": 1001, "instance_id": "feed-1"}),
        serde_json::json!({"event": "stopping", "daemon": "relay", "pid": 1, "instance_id": "relay-1"}),
        serde_json::json!({"event": "heartbeat", "daemon": "feed", "pid": 1001, "instance_id": "feed-1", "error_code": "stale_err"}),
        serde_json::json!({"event": "heartbeat", "daemon": "relay", "pid": 1, "instance_id": "relay-1", "error_code": "stale_err"}),
    ] {
        sender
            .send_to(payload.to_string().as_bytes(), &sock_path)
            .unwrap();
    }

    tokio::time::sleep(Duration::from_millis(250)).await;
    assert_eq!(
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .unwrap()
            .status(),
        StatusCode::OK
    );
    let health: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    assert_eq!(
        health["services"]["process-feeder"]["health"].as_str(),
        Some("healthy")
    );
    assert_eq!(
        health["services"]["process-feeder"]["active_pid"].as_u64(),
        Some(1002)
    );
    assert!(health["services"]["process-feeder"]["last_error_code"].is_null());
    assert_eq!(
        health["services"]["process-relay"]["health"].as_str(),
        Some("healthy")
    );
    assert!(health["services"]["process-relay"]["last_error_code"].is_null());
    assert!(
        webhooks.lock().await.is_empty(),
        "unexpected alerts for stale stopping/heartbeat: {:?}",
        *webhooks.lock().await
    );

    // Stopping from the active instance MUST transition to Down and fail /readyz.
    let active_stop = serde_json::json!({
        "event": "stopping",
        "daemon": "feed",
        "pid": 1002,
        "instance_id": "feed-2",
    });
    sender
        .send_to(active_stop.to_string().as_bytes(), &sock_path)
        .unwrap();

    wait_until(Duration::from_secs(3), || async {
        client
            .get(format!("{base_url}/readyz"))
            .send()
            .await
            .is_ok_and(|r| r.status() == StatusCode::SERVICE_UNAVAILABLE)
    })
    .await;

    let _ = tx.send(true);
    let _ = sup.handle.await;
    mock_server.abort();
}

#[tokio::test]
async fn green_survives_stall_timeout_during_slow_blue_drain() {
    let dir = TempDir::new().unwrap();
    let blue_sentinel = dir.path().join("blue_started");
    let blue_drained = dir.path().join("blue_drained");

    let script = format!(
        r#"
import json, os, signal, socket, time
sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
addr = os.environ['AGELTO_SUPERVISOR_SOCK']
role = os.environ['AGELTO_SUPERVISOR_ROLE']
pid = os.getpid()
is_blue = not os.path.exists({sentinel:?})
if is_blue:
    open({sentinel:?}, 'w').write('1')
stopping = False
def on_term(sig, frame):
    global stopping
    stopping = True
signal.signal(signal.SIGTERM, on_term)
sock.sendto(json.dumps({{"event": "ready", "daemon": role, "pid": pid}}).encode(), addr)
while not stopping:
    sock.sendto(json.dumps({{"event": "heartbeat", "daemon": role, "pid": pid}}).encode(), addr)
    time.sleep(0.15)
if is_blue:
    # Drain longer than stall_timeout_secs=1 to verify monitor loop is not blocked.
    time.sleep(1.4)
    open({drained:?}, 'w').write(str(pid))
"#,
        sentinel = blue_sentinel.to_string_lossy().to_string(),
        drained = blue_drained.to_string_lossy().to_string(),
    );

    let mut svc = base_service("relay", &script);
    svc.max_runtime_secs = Some(2);
    svc.stall_timeout_secs = Some(1);
    svc.stop_grace_ms = 4000;
    let cfg = base_config(&dir, vec![svc], vec![]);

    let (tx, rx) = watch::channel(false);
    let sup = start_supervisor(cfg, rx).await.unwrap();
    let client = reqwest::Client::new();
    let base_url = format!("http://{}", sup.addr);

    wait_until(Duration::from_secs(6), || async {
        let Ok(resp) = client.get(format!("{base_url}/healthz")).send().await else {
            return false;
        };
        let Ok(val) = resp.json::<Value>().await else {
            return false;
        };
        val["services"]["relay"]["rotations_total"]
            .as_u64()
            .unwrap_or(0)
            >= 1
    })
    .await;

    let after_promote: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    let green_pid = after_promote["services"]["relay"]["active_pid"]
        .as_u64()
        .unwrap();

    // Wait past stall_timeout_secs=1 while blue drains in background; green must stay healthy.
    wait_until(Duration::from_secs(5), || async { blue_drained.exists() }).await;

    let final_health: Value = client
        .get(format!("{base_url}/healthz"))
        .send()
        .await
        .unwrap()
        .json()
        .await
        .unwrap();
    assert_eq!(
        final_health["services"]["relay"]["active_pid"].as_u64(),
        Some(green_pid)
    );
    assert_eq!(
        final_health["services"]["relay"]["stalls_total"].as_u64(),
        Some(0)
    );
    assert_eq!(
        final_health["services"]["relay"]["restarts_total"].as_u64(),
        Some(0)
    );
    assert_eq!(
        final_health["services"]["relay"]["health"].as_str(),
        Some("healthy")
    );

    let _ = tx.send(true);
    let _ = sup.handle.await;
}

#[tokio::test]
async fn graceful_shutdown_during_boot_and_rotation_emits_no_fault_alert() {
    let webhooks = Arc::new(Mutex::new(Vec::<Value>::new()));
    let hooks_ref = webhooks.clone();
    let mock_app = Router::new().route(
        "/webhook",
        post(move |Json(body): Json<Value>| {
            let hooks = hooks_ref.clone();
            async move {
                hooks.lock().await.push(body);
                StatusCode::OK
            }
        }),
    );
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let mock_addr = listener.local_addr().unwrap();
    let mock_server = tokio::spawn(async move {
        let _ = axum::serve(listener, mock_app).await;
    });

    // Case 1: shutdown while service is still booting in Datagram mode.
    let dir1 = TempDir::new().unwrap();
    let boot_started = dir1.path().join("boot_started");
    let boot_script = format!(
        r#"
import os, signal, sys, time
open({boot_started:?}, 'w').write('1')
signal.signal(signal.SIGTERM, lambda s, f: sys.exit(0))
while True:
    time.sleep(0.05)
"#,
        boot_started = boot_started.to_string_lossy().to_string()
    );
    let mut svc1 = base_service("booting", &boot_script);
    svc1.ready_timeout_ms = 5000;
    svc1.stop_grace_ms = 1000;
    let mut cfg1 = base_config(&dir1, vec![svc1], vec![]);
    cfg1.alerts.webhook_url = Some(format!("http://{mock_addr}/webhook"));

    let (tx1, rx1) = watch::channel(false);
    let sup1 = start_supervisor(cfg1, rx1).await.unwrap();
    wait_until(Duration::from_secs(3), || async { boot_started.exists() }).await;
    let _ = tx1.send(true);
    let _ = sup1.handle.await;

    // Case 2: shutdown while green is booting during blue-green rotation.
    let dir2 = TempDir::new().unwrap();
    let blue_marker = dir2.path().join("blue");
    let green_marker = dir2.path().join("green");
    let rot_script = format!(
        r#"
import json, os, signal, socket, sys, time
signal.signal(signal.SIGTERM, lambda s, f: sys.exit(0))
if not os.path.exists({blue:?}):
    open({blue:?}, 'w').write('1')
    sock = socket.socket(socket.AF_UNIX, socket.SOCK_DGRAM)
    sock.sendto(json.dumps({{"event": "ready", "daemon": os.environ['AGELTO_SUPERVISOR_ROLE'], "pid": os.getpid()}}).encode(), os.environ['AGELTO_SUPERVISOR_SOCK'])
else:
    open({green:?}, 'w').write('1')
while True:
    time.sleep(0.05)
"#,
        blue = blue_marker.to_string_lossy().to_string(),
        green = green_marker.to_string_lossy().to_string(),
    );
    let mut svc2 = base_service("rotating", &rot_script);
    svc2.max_runtime_secs = Some(1);
    svc2.ready_timeout_ms = 5000;
    svc2.stop_grace_ms = 1000;
    let mut cfg2 = base_config(&dir2, vec![svc2], vec![]);
    cfg2.alerts.webhook_url = Some(format!("http://{mock_addr}/webhook"));

    let (tx2, rx2) = watch::channel(false);
    let sup2 = start_supervisor(cfg2, rx2).await.unwrap();
    wait_until(Duration::from_secs(5), || async { green_marker.exists() }).await;
    let _ = tx2.send(true);
    let _ = sup2.handle.await;

    tokio::time::sleep(Duration::from_millis(100)).await;
    let events = webhooks.lock().await;
    assert!(
        events.is_empty(),
        "expected no fault alerts on graceful shutdown, got: {events:?}"
    );
    mock_server.abort();
}
