use anyhow::{Context, Result, ensure};
use base64::Engine as _;
use base64::engine::general_purpose::STANDARD;
use std::collections::HashMap;
use std::net::SocketAddr;
use std::sync::Arc;
use std::time::Duration;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::{RwLock, mpsc};
use tokio_util::sync::CancellationToken;
use zeroize::Zeroizing;

const MAX_HTTP_HEAD_BYTES: usize = 65_536;
const HANDSHAKE_TIMEOUT: Duration = Duration::from_secs(15);

#[derive(Clone, PartialEq, Eq)]
pub struct UpstreamProxyConfig {
    pub generation: String,
    pub route_id: Option<String>,
    pub scheme: String,
    pub host: String,
    pub port: u16,
    pub credential_version: Option<i64>,
    pub proxy_auth_header: Option<Zeroizing<String>>,
}

impl std::fmt::Debug for UpstreamProxyConfig {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("UpstreamProxyConfig")
            .field("generation", &self.generation)
            .field("route_id", &self.route_id)
            .field("scheme", &self.scheme)
            .field("host", &self.host)
            .field("port", &self.port)
            .field("credential_version", &self.credential_version)
            .field(
                "proxy_auth_header",
                &self.proxy_auth_header.as_ref().map(|_| "[redacted]"),
            )
            .finish()
    }
}

impl UpstreamProxyConfig {
    pub fn build_basic_auth(username: &str, password: &str) -> Result<Zeroizing<String>> {
        ensure!(
            !username.contains(['\r', '\n', '\0', ':']) && !password.contains(['\r', '\n', '\0']),
            "proxy credentials contain forbidden control characters"
        );
        let raw = Zeroizing::new(format!("{username}:{password}"));
        let encoded = Zeroizing::new(STANDARD.encode(raw.as_bytes()));
        Ok(Zeroizing::new(format!("Basic {}", encoded.as_str())))
    }
}

#[derive(Debug, Clone)]
pub struct AuthFailureEvent {
    pub profile: String,
    pub generation: String,
    pub detail: String,
}

#[derive(Clone)]
struct ActiveUpstream {
    config: UpstreamProxyConfig,
    cancel: CancellationToken,
}

struct ProfileProxyHandle {
    port: u16,
    slot: Arc<RwLock<Option<ActiveUpstream>>>,
    listener_cancel: CancellationToken,
}

pub struct ProxyManager {
    profiles: HashMap<String, ProfileProxyHandle>,
    auth_tx: mpsc::UnboundedSender<AuthFailureEvent>,
}

impl ProxyManager {
    pub fn new(auth_tx: mpsc::UnboundedSender<AuthFailureEvent>) -> Self {
        Self {
            profiles: HashMap::new(),
            auth_tx,
        }
    }

    pub async fn ensure_profile(&mut self, profile: &str) -> Result<u16> {
        if let Some(handle) = self.profiles.get(profile) {
            return Ok(handle.port);
        }
        let listener = TcpListener::bind("127.0.0.1:0")
            .await
            .with_context(|| format!("bind loopback proxy for profile '{profile}'"))?;
        let addr: SocketAddr = listener.local_addr()?;
        let port = addr.port();
        let slot = Arc::new(RwLock::new(None));
        let listener_cancel = CancellationToken::new();

        let task_slot = Arc::clone(&slot);
        let task_cancel = listener_cancel.clone();
        let profile_name = profile.to_string();
        let auth_tx = self.auth_tx.clone();

        tokio::spawn(async move {
            loop {
                tokio::select! {
                    _ = task_cancel.cancelled() => break,
                    accepted = listener.accept() => {
                        match accepted {
                            Ok((stream, _peer)) => {
                                let conn_slot = Arc::clone(&task_slot);
                                let conn_profile = profile_name.clone();
                                let conn_auth_tx = auth_tx.clone();
                                let conn_listener_cancel = task_cancel.clone();
                                tokio::spawn(async move {
                                    handle_client(
                                        stream,
                                        conn_slot,
                                        conn_profile,
                                        conn_auth_tx,
                                        conn_listener_cancel,
                                    ).await;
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

        self.profiles.insert(
            profile.to_string(),
            ProfileProxyHandle {
                port,
                slot,
                listener_cancel,
            },
        );
        Ok(port)
    }

    pub async fn set_active(
        &mut self,
        profile: &str,
        config: UpstreamProxyConfig,
        force_cut: bool,
    ) -> Result<u16> {
        let port = self.ensure_profile(profile).await?;
        let handle = self
            .profiles
            .get(profile)
            .context("profile proxy handle missing after ensure")?;

        let prev = {
            let mut guard = handle.slot.write().await;
            if let Some(existing) = guard.as_ref()
                && !force_cut
                && existing.config == config
            {
                return Ok(port);
            }
            let new_active = ActiveUpstream {
                config,
                cancel: CancellationToken::new(),
            };
            guard.replace(new_active)
        };

        if let Some(old) = prev {
            old.cancel.cancel();
        }

        Ok(port)
    }

    pub async fn block_profile(&mut self, profile: &str) {
        if let Some(handle) = self.profiles.get(profile) {
            let prev = {
                let mut guard = handle.slot.write().await;
                guard.take()
            };
            if let Some(old) = prev {
                old.cancel.cancel();
            }
        }
    }

    pub async fn revoke_all(&mut self) {
        let keys: Vec<String> = self.profiles.keys().cloned().collect();
        for profile in keys {
            self.block_profile(&profile).await;
        }
    }

    pub async fn shutdown(&mut self) {
        self.revoke_all().await;
        for (_, handle) in self.profiles.drain() {
            handle.listener_cancel.cancel();
        }
    }
}

async fn write_simple_response(stream: &mut TcpStream, status_line: &str, extra_headers: &str) {
    let msg = format!(
        "{status_line}\r\n{extra_headers}Proxy-Connection: close\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"
    );
    let _ = stream.write_all(msg.as_bytes()).await;
    let _ = stream.shutdown().await;
}

async fn handle_client(
    mut client: TcpStream,
    slot: Arc<RwLock<Option<ActiveUpstream>>>,
    profile: String,
    auth_tx: mpsc::UnboundedSender<AuthFailureEvent>,
    listener_cancel: CancellationToken,
) {
    let _ = client.set_nodelay(true);
    let active = {
        let guard = slot.read().await;
        guard.clone()
    };
    let Some(active) = active else {
        write_simple_response(&mut client, "HTTP/1.1 503 Service Unavailable", "").await;
        return;
    };

    let cancel = active.cancel;
    let config = active.config;

    let head_result = tokio::select! {
        _ = listener_cancel.cancelled() => return,
        _ = cancel.cancelled() => return,
        res = tokio::time::timeout(HANDSHAKE_TIMEOUT, read_http_head(&mut client)) => res,
    };

    let Ok(Ok(Some((req_head, req_trailing)))) = head_result else {
        write_simple_response(&mut client, "HTTP/1.1 400 Bad Request", "").await;
        return;
    };

    let Some((method, target)) = parse_request_line(&req_head) else {
        write_simple_response(&mut client, "HTTP/1.1 400 Bad Request", "").await;
        return;
    };

    if config.scheme != "http" {
        write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
        return;
    }

    let upstream_addr = (config.host.as_str(), config.port);
    let connect_res = tokio::select! {
        _ = listener_cancel.cancelled() => return,
        _ = cancel.cancelled() => return,
        res = tokio::time::timeout(HANDSHAKE_TIMEOUT, TcpStream::connect(upstream_addr)) => res,
    };

    let Ok(Ok(mut upstream)) = connect_res else {
        write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
        return;
    };
    let _ = upstream.set_nodelay(true);

    if method.eq_ignore_ascii_case("CONNECT") {
        let mut connect_req = format!(
            "CONNECT {target} HTTP/1.1\r\nHost: {target}\r\nProxy-Connection: Keep-Alive\r\n"
        );
        if let Some(auth) = &config.proxy_auth_header {
            connect_req.push_str("Proxy-Authorization: ");
            connect_req.push_str(auth.as_str());
            connect_req.push_str("\r\n");
        }
        connect_req.push_str("\r\n");

        let send_res = tokio::select! {
            _ = listener_cancel.cancelled() => return,
            _ = cancel.cancelled() => return,
            res = tokio::time::timeout(HANDSHAKE_TIMEOUT, upstream.write_all(connect_req.as_bytes())) => res,
        };
        if !matches!(send_res, Ok(Ok(()))) {
            write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
            return;
        }

        let resp_res = tokio::select! {
            _ = listener_cancel.cancelled() => return,
            _ = cancel.cancelled() => return,
            res = tokio::time::timeout(HANDSHAKE_TIMEOUT, read_http_head(&mut upstream)) => res,
        };
        let Ok(Ok(Some((up_head, up_trailing)))) = resp_res else {
            write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
            return;
        };

        let Some(status) = parse_response_status(&up_head) else {
            write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
            return;
        };

        if status == 407 {
            let _ = auth_tx.send(AuthFailureEvent {
                profile,
                generation: config.generation,
                detail: "HTTP 407 upstream proxy authentication rejected".to_string(),
            });
            write_simple_response(
                &mut client,
                "HTTP/1.1 502 Bad Gateway",
                "X-Agelto-Proxy-Error: proxy_auth_failed\r\n",
            )
            .await;
            return;
        }

        if !(200..300).contains(&status) {
            write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
            return;
        }

        if client
            .write_all(b"HTTP/1.1 200 Connection Established\r\n\r\n")
            .await
            .is_err()
        {
            return;
        }
        if !req_trailing.is_empty() && upstream.write_all(&req_trailing).await.is_err() {
            return;
        }
        if !up_trailing.is_empty() && client.write_all(&up_trailing).await.is_err() {
            return;
        }

        tokio::select! {
            _ = listener_cancel.cancelled() => {}
            _ = cancel.cancelled() => {}
            _ = tokio::io::copy_bidirectional(&mut client, &mut upstream) => {}
        }
        return;
    }

    // Plain HTTP request forwarding
    let rebuilt = rebuild_plain_http_request(&req_head, config.proxy_auth_header.as_ref());
    let send_res = tokio::select! {
        _ = listener_cancel.cancelled() => return,
        _ = cancel.cancelled() => return,
        res = tokio::time::timeout(HANDSHAKE_TIMEOUT, async {
            upstream.write_all(&rebuilt).await?;
            if !req_trailing.is_empty() {
                upstream.write_all(&req_trailing).await?;
            }
            upstream.flush().await
        }) => res,
    };
    if !matches!(send_res, Ok(Ok(()))) {
        write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
        return;
    }

    let resp_res = tokio::select! {
        _ = listener_cancel.cancelled() => return,
        _ = cancel.cancelled() => return,
        res = tokio::time::timeout(HANDSHAKE_TIMEOUT, read_http_head(&mut upstream)) => res,
    };
    let Ok(Ok(Some((up_head, up_trailing)))) = resp_res else {
        write_simple_response(&mut client, "HTTP/1.1 502 Bad Gateway", "").await;
        return;
    };

    if parse_response_status(&up_head) == Some(407) {
        let _ = auth_tx.send(AuthFailureEvent {
            profile,
            generation: config.generation,
            detail: "HTTP 407 upstream proxy authentication rejected".to_string(),
        });
        write_simple_response(
            &mut client,
            "HTTP/1.1 502 Bad Gateway",
            "X-Agelto-Proxy-Error: proxy_auth_failed\r\n",
        )
        .await;
        return;
    }

    if client.write_all(&up_head).await.is_err() {
        return;
    }
    if !up_trailing.is_empty() && client.write_all(&up_trailing).await.is_err() {
        return;
    }

    tokio::select! {
        _ = listener_cancel.cancelled() => {}
        _ = cancel.cancelled() => {}
        _ = tokio::io::copy_bidirectional(&mut client, &mut upstream) => {}
    }
}

async fn read_http_head(stream: &mut TcpStream) -> Result<Option<(Vec<u8>, Vec<u8>)>> {
    let mut buf = Vec::with_capacity(1024);
    let mut tmp = [0u8; 4096];
    loop {
        if let Some(pos) = find_double_crlf(&buf) {
            let head_end = pos + 4;
            let trailing = buf.split_off(head_end);
            return Ok(Some((buf, trailing)));
        }
        if buf.len() >= MAX_HTTP_HEAD_BYTES {
            return Ok(None);
        }
        let n = stream.read(&mut tmp).await?;
        if n == 0 {
            return Ok(None);
        }
        let take = n.min(MAX_HTTP_HEAD_BYTES - buf.len());
        buf.extend_from_slice(&tmp[..take]);
    }
}

fn find_double_crlf(buf: &[u8]) -> Option<usize> {
    buf.windows(4).position(|w| w == b"\r\n\r\n")
}

fn parse_request_line(head: &[u8]) -> Option<(&str, &str)> {
    let s = std::str::from_utf8(head).ok()?;
    let line = s.split("\r\n").next()?;
    let mut parts = line.split_whitespace();
    let method = parts.next()?;
    let target = parts.next()?;
    let version = parts.next()?;
    if parts.next().is_some()
        || !version.starts_with("HTTP/")
        || target.contains(['\r', '\n', '\0'])
    {
        return None;
    }
    Some((method, target))
}

fn parse_response_status(head: &[u8]) -> Option<u16> {
    let s = std::str::from_utf8(head).ok()?;
    let line = s.split("\r\n").next()?;
    let mut parts = line.split_whitespace();
    let version = parts.next()?;
    if !version.starts_with("HTTP/") {
        return None;
    }
    parts.next()?.parse::<u16>().ok()
}

fn rebuild_plain_http_request(head: &[u8], auth: Option<&Zeroizing<String>>) -> Vec<u8> {
    let text = String::from_utf8_lossy(head);
    let mut lines = text.split("\r\n");
    let request_line = lines.next().unwrap_or_default();
    let mut out = String::with_capacity(head.len() + 128);
    out.push_str(request_line);
    out.push_str("\r\n");
    for line in lines {
        if line.is_empty() {
            continue;
        }
        if let Some((name, _)) = line.split_once(':') {
            let trimmed = name.trim();
            if trimmed.eq_ignore_ascii_case("proxy-authorization")
                || trimmed.eq_ignore_ascii_case("proxy-connection")
                || trimmed.eq_ignore_ascii_case("connection")
            {
                continue;
            }
        }
        out.push_str(line);
        out.push_str("\r\n");
    }
    if let Some(auth_val) = auth {
        out.push_str("Proxy-Authorization: ");
        out.push_str(auth_val.as_str());
        out.push_str("\r\n");
    }
    out.push_str("Proxy-Connection: close\r\nConnection: close\r\n\r\n");
    out.into_bytes()
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::Instant;

    async fn spawn_mock_upstream(
        expected_auth: &'static str,
        reject_with_407: bool,
        echo_addr: SocketAddr,
    ) -> SocketAddr {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        tokio::spawn(async move {
            while let Ok((mut conn, _)) = listener.accept().await {
                tokio::spawn(async move {
                    let Ok(Ok(Some((head, trailing)))) =
                        tokio::time::timeout(Duration::from_secs(5), read_http_head(&mut conn)).await
                    else {
                        return;
                    };
                    let head_str = String::from_utf8_lossy(&head);
                    let has_valid_auth = head_str.lines().any(|line| {
                        line.to_ascii_lowercase().starts_with("proxy-authorization:")
                            && line.contains(expected_auth)
                    });
                    if reject_with_407 || !has_valid_auth {
                        let _ = conn
                            .write_all(
                                b"HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic realm=\"test\"\r\nContent-Length: 0\r\n\r\n",
                            )
                            .await;
                        return;
                    }
                    if head_str.starts_with("CONNECT ") {
                        let Ok(mut target) = TcpStream::connect(echo_addr).await else {
                            return;
                        };
                        let _ = conn
                            .write_all(b"HTTP/1.1 200 Connection Established\r\n\r\n")
                            .await;
                        if !trailing.is_empty() {
                            let _ = target.write_all(&trailing).await;
                        }
                        let _ = tokio::io::copy_bidirectional(&mut conn, &mut target).await;
                    } else {
                        let body = b"plain-http-ok";
                        let resp = format!(
                            "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                            body.len()
                        );
                        let _ = conn.write_all(resp.as_bytes()).await;
                        let _ = conn.write_all(body).await;
                    }
                });
            }
        });
        addr
    }

    async fn spawn_echo_server() -> SocketAddr {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        tokio::spawn(async move {
            while let Ok((mut conn, _)) = listener.accept().await {
                tokio::spawn(async move {
                    let mut buf = [0u8; 1024];
                    while let Ok(n) = conn.read(&mut buf).await {
                        if n == 0 {
                            break;
                        }
                        if conn.write_all(&buf[..n]).await.is_err() {
                            break;
                        }
                    }
                });
            }
        });
        addr
    }

    #[tokio::test]
    async fn transparent_connect_tunnel_injects_auth_and_cuts_fast_on_revoke() {
        let echo_addr = spawn_echo_server().await;
        let expected_auth = "Basic dXNlcjE6c2VjcmV0"; // user1:secret
        let upstream_addr = spawn_mock_upstream(expected_auth, false, echo_addr).await;

        let (auth_tx, _auth_rx) = mpsc::unbounded_channel();
        let mut manager = ProxyManager::new(auth_tx);
        let auth_hdr = UpstreamProxyConfig::build_basic_auth("user1", "secret").unwrap();
        let port = manager
            .set_active(
                "alpha",
                UpstreamProxyConfig {
                    generation: "b1:r1:e1:c1".to_string(),
                    route_id: Some("r1".to_string()),
                    scheme: "http".to_string(),
                    host: "127.0.0.1".to_string(),
                    port: upstream_addr.port(),
                    credential_version: Some(1),
                    proxy_auth_header: Some(auth_hdr),
                },
                false,
            )
            .await
            .unwrap();

        let mut client = TcpStream::connect(("127.0.0.1", port)).await.unwrap();
        let req = format!(
            "CONNECT 127.0.0.1:{} HTTP/1.1\r\nHost: 127.0.0.1:{}\r\n\r\n",
            echo_addr.port(),
            echo_addr.port()
        );
        client.write_all(req.as_bytes()).await.unwrap();
        let (head, trailing) = read_http_head(&mut client).await.unwrap().unwrap();
        assert!(trailing.is_empty());
        assert_eq!(parse_response_status(&head), Some(200));

        // Echo data through raw tunnel
        client.write_all(b"HELLO_TUNNEL").await.unwrap();
        let mut reply = [0u8; 12];
        client.read_exact(&mut reply).await.unwrap();
        assert_eq!(&reply, b"HELLO_TUNNEL");

        // Revoke profile -> existing tunnel terminates in <100ms, new connections get 503
        let started = Instant::now();
        manager.block_profile("alpha").await;
        let mut eof_buf = [0u8; 16];
        let n = tokio::time::timeout(Duration::from_secs(1), client.read(&mut eof_buf))
            .await
            .expect("tunnel should close immediately after block_profile")
            .unwrap();
        assert_eq!(n, 0);
        assert!(started.elapsed() < Duration::from_millis(100));

        let mut blocked_client = TcpStream::connect(("127.0.0.1", port)).await.unwrap();
        blocked_client.write_all(req.as_bytes()).await.unwrap();
        let (blocked_head, _) = read_http_head(&mut blocked_client).await.unwrap().unwrap();
        assert_eq!(parse_response_status(&blocked_head), Some(503));

        manager.shutdown().await;
    }

    #[tokio::test]
    async fn intercepts_upstream_407_and_forwards_plain_http() {
        let echo_addr = spawn_echo_server().await;
        let auth_hdr = UpstreamProxyConfig::build_basic_auth("user1", "secret").unwrap();
        let ok_upstream = spawn_mock_upstream("Basic dXNlcjE6c2VjcmV0", false, echo_addr).await;

        let (auth_tx, mut auth_rx) = mpsc::unbounded_channel();
        let mut manager = ProxyManager::new(auth_tx);
        let port = manager
            .set_active(
                "beta",
                UpstreamProxyConfig {
                    generation: "b1:r1:e1:c1".to_string(),
                    route_id: None,
                    scheme: "http".to_string(),
                    host: "127.0.0.1".to_string(),
                    port: ok_upstream.port(),
                    credential_version: Some(1),
                    proxy_auth_header: Some(auth_hdr.clone()),
                },
                false,
            )
            .await
            .unwrap();

        let mut plain = TcpStream::connect(("127.0.0.1", port)).await.unwrap();
        plain
            .write_all(b"GET http://example.test/ping HTTP/1.1\r\nHost: example.test\r\n\r\n")
            .await
            .unwrap();
        let mut resp = Vec::new();
        plain.read_to_end(&mut resp).await.unwrap();
        assert!(String::from_utf8_lossy(&resp).ends_with("plain-http-ok"));

        // Now point to an upstream that always returns 407
        let rejecting_upstream =
            spawn_mock_upstream("Basic dXNlcjE6c2VjcmV0", true, echo_addr).await;
        manager
            .set_active(
                "beta",
                UpstreamProxyConfig {
                    generation: "b2:r1:e1:c1".to_string(),
                    route_id: None,
                    scheme: "http".to_string(),
                    host: "127.0.0.1".to_string(),
                    port: rejecting_upstream.port(),
                    credential_version: Some(1),
                    proxy_auth_header: Some(auth_hdr),
                },
                true,
            )
            .await
            .unwrap();

        let mut c407 = TcpStream::connect(("127.0.0.1", port)).await.unwrap();
        c407.write_all(b"CONNECT example.test:443 HTTP/1.1\r\nHost: example.test:443\r\n\r\n")
            .await
            .unwrap();
        let (head407, _) = read_http_head(&mut c407).await.unwrap().unwrap();
        assert_eq!(parse_response_status(&head407), Some(502));
        assert!(String::from_utf8_lossy(&head407).contains("X-Agelto-Proxy-Error: proxy_auth_failed"));

        let evt = auth_rx.try_recv().unwrap();
        assert_eq!(evt.profile, "beta");
        assert_eq!(evt.generation, "b2:r1:e1:c1");

        manager.shutdown().await;
    }
}
