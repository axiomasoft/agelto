use anyhow::{Context, Result, bail};
use base64::Engine as _;
use base64::engine::general_purpose::{URL_SAFE, URL_SAFE_NO_PAD};
use reqwest::header::{
    ACCEPT, ACCEPT_LANGUAGE, COOKIE, HeaderMap, HeaderValue, REFERER, USER_AGENT,
};
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::time::{Duration, SystemTime, UNIX_EPOCH};
use tokio::io::AsyncWriteExt;
use tokio_util::sync::CancellationToken;
use zeroize::Zeroizing;

use crate::driver::chips::ChipsCookieJar;
use crate::ingest::{ANUBIS_PREFIX_BYTES, is_disallowed_html_or_anubis_with_mode};

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum PrefixVerdict {
    Ok,
    Antibot,
    HtmlError,
}

fn classify_initial_prefix(
    prefix: &[u8],
    content_type: Option<&str>,
    allow_html: bool,
) -> PrefixVerdict {
    let slice = &prefix[..prefix.len().min(ANUBIS_PREFIX_BYTES)];
    let lower = String::from_utf8_lossy(slice).to_lowercase();
    if lower.contains("id=\"anubis_challenge\"")
        || lower.contains("id='anubis_challenge'")
        || lower.contains("anubis_challenge")
        || lower.contains("/.within.website/x/")
        || lower.contains("techaro.lol-anubis")
        || lower.contains("не удалось подтвердить, что запрос выполнен пользователем")
    {
        return PrefixVerdict::Antibot;
    }
    let ct_html = !allow_html
        && content_type
            .map(|ct| {
                let l = ct.trim().to_ascii_lowercase();
                l.starts_with("text/html") || l.starts_with("application/xhtml+xml")
            })
            .unwrap_or(false);
    if ct_html || is_disallowed_html_or_anubis_with_mode(slice, allow_html) {
        return PrefixVerdict::HtmlError;
    }
    PrefixVerdict::Ok
}

const SESSION_EXPIRY_SAFETY_MARGIN_SECS: u64 = 60;
const MAX_VARNISH_EMPTY_RETRIES: u32 = 3;
const DEFAULT_USER_AGENT: &str = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 YaBrowser/25.2.0.0 Safari/537.36";

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SessionBrokerMode {
    Auto,
    BrowserOnly,
    BrokerOnly,
}

impl SessionBrokerMode {
    pub fn from_env() -> Self {
        match std::env::var("AGELTO_SESSION_BROKER_MODE")
            .unwrap_or_else(|_| "auto".to_string())
            .trim()
            .to_ascii_lowercase()
            .as_str()
        {
            "browser_only" | "browser" | "off" | "disabled" => Self::BrowserOnly,
            "broker_only" | "broker" => Self::BrokerOnly,
            _ => Self::Auto,
        }
    }

    pub fn as_str(self) -> &'static str {
        match self {
            Self::Auto => "auto",
            Self::BrowserOnly => "browser_only",
            Self::BrokerOnly => "broker_only",
        }
    }
}

/// RAM-only session entry bound to a specific sticky proxy generation.
/// Never serialized to SQLite, JSON logs, or disk.
#[derive(Clone)]
pub struct ProfileSession {
    pub profile: String,
    pub domain: String,
    pub proxy_generation: Option<String>,
    pub cookie_header: Zeroizing<String>,
    pub chips_jar: Option<ChipsCookieJar>,
    pub user_agent: String,
    pub antibot_auth_present: bool,
    pub expires_at: Option<u64>,
    pub updated_at: u64,
}

impl ProfileSession {
    pub fn cookie_header_for_url(
        &self,
        url: &reqwest::Url,
        top_level_site: Option<&str>,
    ) -> Zeroizing<String> {
        if let Some(jar) = &self.chips_jar
            && let Some(host) = url.host_str()
        {
            let site = top_level_site
                .map(str::to_string)
                .or_else(|| ChipsCookieJar::extract_site_origin(url.as_str()));
            let built = jar.build_cookie_header(
                host,
                url.path(),
                url.scheme().eq_ignore_ascii_case("https"),
                site.as_deref(),
                now_unix_secs() as i64,
            );
            if !built.trim().is_empty() {
                return built;
            }
        }
        self.cookie_header.clone()
    }

    pub fn is_valid(&self, now_unix: u64, expected_generation: Option<&str>) -> bool {
        if !self.antibot_auth_present || self.cookie_header.trim().is_empty() {
            return false;
        }
        if let Some(exp_gen) = expected_generation
            && self.proxy_generation.as_deref() != Some(exp_gen)
        {
            return false;
        }
        if let Some(exp) = self.expires_at
            && exp <= now_unix.saturating_add(SESSION_EXPIRY_SAFETY_MARGIN_SECS)
        {
            return false;
        }
        true
    }

    pub fn metadata_json(&self, now_unix: u64, expected_generation: Option<&str>) -> Value {
        json!({
            "profile": self.profile,
            "domain": self.domain,
            "proxyGeneration": self.proxy_generation,
            "antibotAuthPresent": self.antibot_auth_present,
            "expiresAt": self.expires_at,
            "updatedAt": self.updated_at,
            "active": self.is_valid(now_unix, expected_generation),
            "chipsCookieCount": self.chips_jar.as_ref().map_or(0, ChipsCookieJar::cookie_count),
            "chipsPartitionedCount": self.chips_jar.as_ref().map_or(0, ChipsCookieJar::partitioned_count),
        })
    }
}

#[derive(Default)]
pub struct SessionStore {
    sessions: HashMap<String, ProfileSession>,
}

impl SessionStore {
    pub fn upsert(
        &mut self,
        profile: &str,
        domain: &str,
        proxy_generation: Option<String>,
        cookie_header: String,
        user_agent: Option<String>,
        reported_expires_at: Option<u64>,
    ) -> Value {
        let now_unix = now_unix_secs();
        let trimmed_cookie = cookie_header.trim().to_string();
        if trimmed_cookie.is_empty() {
            self.sessions.remove(profile);
            return json!({
                "profile": profile,
                "stored": false,
                "antibotAuthPresent": false,
            });
        }
        let antibot_auth_present = has_antibot_auth_cookie(&trimmed_cookie);
        let jwt_exp = extract_antibot_jwt_exp(&trimmed_cookie);
        let expires_at = jwt_exp.or(reported_expires_at);
        let ua = user_agent
            .map(|u| u.trim().to_string())
            .filter(|u| !u.is_empty())
            .unwrap_or_else(|| DEFAULT_USER_AGENT.to_string());

        let entry = ProfileSession {
            profile: profile.to_string(),
            domain: domain.to_ascii_lowercase(),
            proxy_generation: proxy_generation.clone(),
            cookie_header: Zeroizing::new(trimmed_cookie),
            chips_jar: None,
            user_agent: ua,
            antibot_auth_present,
            expires_at,
            updated_at: now_unix,
        };
        let meta = entry.metadata_json(now_unix, proxy_generation.as_deref());
        self.sessions.insert(profile.to_string(), entry);
        meta
    }

    pub fn upsert_chips(
        &mut self,
        profile: &str,
        domain: &str,
        proxy_generation: Option<String>,
        chips_jar: ChipsCookieJar,
        user_agent: Option<String>,
    ) -> Value {
        let now_unix = now_unix_secs();
        let top_level_site = format!("https://{}", domain.to_ascii_lowercase());
        let rendered = chips_jar.build_cookie_header(
            domain,
            "/",
            true,
            Some(&top_level_site),
            now_unix as i64,
        );
        let trimmed_cookie = rendered.trim().to_string();
        if trimmed_cookie.is_empty() && chips_jar.cookie_count() == 0 {
            self.sessions.remove(profile);
            return json!({
                "profile": profile,
                "stored": false,
                "antibotAuthPresent": false,
            });
        }
        let antibot_auth_present = has_antibot_auth_cookie(&trimmed_cookie);
        let expires_at = extract_antibot_jwt_exp(&trimmed_cookie);
        let ua = user_agent
            .map(|u| u.trim().to_string())
            .filter(|u| !u.is_empty())
            .unwrap_or_else(|| DEFAULT_USER_AGENT.to_string());

        let entry = ProfileSession {
            profile: profile.to_string(),
            domain: domain.to_ascii_lowercase(),
            proxy_generation: proxy_generation.clone(),
            cookie_header: Zeroizing::new(trimmed_cookie),
            chips_jar: Some(chips_jar),
            user_agent: ua,
            antibot_auth_present,
            expires_at,
            updated_at: now_unix,
        };
        let meta = entry.metadata_json(now_unix, proxy_generation.as_deref());
        self.sessions.insert(profile.to_string(), entry);
        meta
    }

    pub fn get_valid(
        &self,
        profile: &str,
        expected_generation: Option<&str>,
    ) -> Option<ProfileSession> {
        let now_unix = now_unix_secs();
        let session = self.sessions.get(profile)?;
        if session.is_valid(now_unix, expected_generation) {
            Some(session.clone())
        } else {
            None
        }
    }

    pub fn invalidate(&mut self, profile: &str) {
        self.sessions.remove(profile);
    }

    pub fn invalidate_all(&mut self) {
        self.sessions.clear();
    }

    pub fn list_metadata(
        &self,
        active_generations: &HashMap<String, Option<String>>,
    ) -> Vec<Value> {
        let now_unix = now_unix_secs();
        let mut names: Vec<&String> = self.sessions.keys().collect();
        names.sort();
        names
            .into_iter()
            .filter_map(|name| {
                let s = self.sessions.get(name)?;
                let expected_gen = active_generations.get(name).and_then(|g| g.as_deref());
                Some(s.metadata_json(now_unix, expected_gen))
            })
            .collect()
    }
}

pub fn has_antibot_auth_cookie(cookie_header: &str) -> bool {
    for part in cookie_header.split(';') {
        let Some((name, val)) = part.trim().split_once('=') else {
            continue;
        };
        let lower = name.trim().to_ascii_lowercase();
        if (lower.contains("anubis-auth") || lower == "anubis-cookie") && !val.trim().is_empty() {
            return true;
        }
    }
    false
}

/// Decodes the unverified `exp` claim from an antibot JWT cookie (strictly for local TTL tracking).
pub fn extract_antibot_jwt_exp(cookie_header: &str) -> Option<u64> {
    for part in cookie_header.split(';') {
        let Some((name, val)) = part.trim().split_once('=') else {
            continue;
        };
        let lower = name.trim().to_ascii_lowercase();
        if !lower.contains("anubis-auth") && lower != "anubis-cookie" {
            continue;
        }
        let mut segs = val.trim().split('.');
        let _header = segs.next()?;
        let payload_b64 = segs.next()?;
        let _sig = segs.next()?;
        let decoded = URL_SAFE_NO_PAD
            .decode(payload_b64)
            .or_else(|_| URL_SAFE.decode(payload_b64))
            .ok()?;
        let parsed: Value = serde_json::from_slice(&decoded).ok()?;
        if let Some(exp) = parsed.get("exp").and_then(Value::as_u64) {
            return Some(exp);
        }
    }
    None
}

pub enum BrokerDownloadOutcome {
    Downloaded {
        bytes_written: u64,
        sha256: String,
        content_type: Option<String>,
        filename: Option<String>,
    },
    AntibotChallenge,
    FallbackRecommended(String),
}

pub fn locate_eis_ca_bundle() -> Option<PathBuf> {
    if let Some(explicit) = std::env::var_os("AGELTO_EIS_CA_PEM") {
        let path = PathBuf::from(explicit);
        if path.is_file() {
            return Some(path);
        }
    }
    let candidates = [
        PathBuf::from("docker/php/certs/russian-trusted-ca.pem"),
        PathBuf::from("../../docker/php/certs/russian-trusted-ca.pem"),
    ];
    for c in candidates {
        if c.is_file() {
            return Some(c);
        }
    }
    if let Ok(exe) = std::env::current_exe() {
        for ancestor in exe.ancestors() {
            let candidate = ancestor.join("docker/php/certs/russian-trusted-ca.pem");
            if candidate.is_file() {
                return Some(candidate);
            }
        }
    }
    None
}

fn build_broker_http_client(
    local_proxy_port: Option<u16>,
    ca_bundle_path: Option<&Path>,
) -> Result<reqwest::Client> {
    let mut builder = reqwest::Client::builder()
        .connect_timeout(Duration::from_secs(15))
        .timeout(Duration::from_secs(300))
        .redirect(reqwest::redirect::Policy::none());

    if let Some(port) = local_proxy_port {
        let proxy_url = format!("http://127.0.0.1:{port}");
        builder = builder.proxy(reqwest::Proxy::all(&proxy_url).context("configure broker proxy")?);
    } else {
        builder = builder.no_proxy();
    }

    if let Some(ca_path) = ca_bundle_path {
        let pem = std::fs::read(ca_path)
            .with_context(|| format!("read EIS CA bundle {}", ca_path.display()))?;
        let certs = reqwest::Certificate::from_pem_bundle(&pem)
            .with_context(|| format!("parse EIS CA bundle {}", ca_path.display()))?;
        for cert in certs {
            builder = builder.add_root_certificate(cert);
        }
    }

    builder.build().context("build session broker HTTP client")
}

fn host_allowed(url: &reqwest::Url, allowed_hosts: &[String], initial_host: &str) -> bool {
    let Some(host) = url.host_str() else {
        return false;
    };
    let lower = host.to_ascii_lowercase();
    if lower == initial_host.to_ascii_lowercase() {
        return true;
    }
    allowed_hosts
        .iter()
        .any(|h| h.trim().eq_ignore_ascii_case(&lower))
}

fn parse_filename_from_disposition(header: &str) -> Option<String> {
    let lower = header.to_ascii_lowercase();
    if let Some(idx) = lower.find("filename*=") {
        let rest = &header[idx + 10..];
        let token = rest.split(';').next().unwrap_or(rest).trim();
        let raw = token
            .strip_prefix("UTF-8''")
            .or_else(|| token.strip_prefix("utf-8''"))
            .unwrap_or(token)
            .trim_matches('"');
        if !raw.is_empty() {
            return Some(raw.to_string());
        }
    }
    if let Some(idx) = lower.find("filename=") {
        let rest = &header[idx + 9..];
        let token = rest
            .split(';')
            .next()
            .unwrap_or(rest)
            .trim()
            .trim_matches('"');
        if !token.is_empty() {
            return Some(token.to_string());
        }
    }
    None
}

/// Streams a target URL to `dest_path` using the profile's sticky local proxy and RAM-cached session cookie.
/// Includes Varnish 0-byte cold-cache retries and 8 KiB Anubis/HTML guard.
#[allow(clippy::too_many_arguments)]
pub async fn download_to_staging_with_session(
    source_url: &str,
    referer_url: Option<&str>,
    allowed_redirect_hosts: &[String],
    max_bytes: u64,
    local_proxy_port: Option<u16>,
    ca_bundle_path: Option<&Path>,
    session: &ProfileSession,
    dest_path: &Path,
    allow_html: bool,
    cancel: &CancellationToken,
) -> Result<BrokerDownloadOutcome> {
    let client = build_broker_http_client(local_proxy_port, ca_bundle_path)?;
    let initial_url = reqwest::Url::parse(source_url).context("parse source_url")?;
    let initial_host = initial_url
        .host_str()
        .context("missing host in source_url")?
        .to_string();

    let mut headers = HeaderMap::new();
    headers.insert(
        USER_AGENT,
        HeaderValue::from_str(&session.user_agent)
            .unwrap_or_else(|_| HeaderValue::from_static(DEFAULT_USER_AGENT)),
    );
    headers.insert(
        ACCEPT,
        HeaderValue::from_static("text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8"),
    );
    headers.insert(ACCEPT_LANGUAGE, HeaderValue::from_static("ru-RU,ru;q=0.9"));
    headers.insert("sec-fetch-site", HeaderValue::from_static("same-origin"));
    headers.insert("sec-fetch-mode", HeaderValue::from_static("navigate"));
    let initial_top_level_site = ChipsCookieJar::extract_site_origin(initial_url.as_str());
    if let Some(ref_url) = referer_url
        && let Ok(val) = HeaderValue::from_str(ref_url)
    {
        headers.insert(REFERER, val);
    }

    for attempt in 0..=MAX_VARNISH_EMPTY_RETRIES {
        if cancel.is_cancelled() {
            bail!("download cancelled");
        }

        let mut current_url = initial_url.clone();
        let mut resp_opt = None;
        for _hop in 0..=3 {
            let mut hop_headers = headers.clone();
            let cookie_val =
                session.cookie_header_for_url(&current_url, initial_top_level_site.as_deref());
            if !cookie_val.trim().is_empty() {
                hop_headers.insert(
                    COOKIE,
                    HeaderValue::from_str(cookie_val.as_str()).context("invalid cookie header")?,
                );
            }
            let send_fut = client.get(current_url.clone()).headers(hop_headers).send();
            let resp = tokio::select! {
                _ = cancel.cancelled() => bail!("download cancelled"),
                r = send_fut => match r {
                    Ok(resp) => resp,
                    Err(err) => return Ok(BrokerDownloadOutcome::FallbackRecommended(format!("http_error: {err}"))),
                }
            };
            if resp.status().is_redirection() {
                let Some(loc) = resp
                    .headers()
                    .get(reqwest::header::LOCATION)
                    .and_then(|v| v.to_str().ok())
                else {
                    return Ok(BrokerDownloadOutcome::FallbackRecommended(
                        "redirect_missing_location".to_string(),
                    ));
                };
                let next_url = match current_url.join(loc) {
                    Ok(u) => u,
                    Err(_) => {
                        return Ok(BrokerDownloadOutcome::FallbackRecommended(
                            "redirect_invalid_url".to_string(),
                        ));
                    }
                };
                if !host_allowed(&next_url, allowed_redirect_hosts, &initial_host) {
                    return Ok(BrokerDownloadOutcome::FallbackRecommended(format!(
                        "redirect_disallowed_host:{}",
                        next_url.host_str().unwrap_or("")
                    )));
                }
                current_url = next_url;
                continue;
            }
            resp_opt = Some(resp);
            break;
        }

        let Some(mut resp) = resp_opt else {
            return Ok(BrokerDownloadOutcome::FallbackRecommended(
                "too_many_redirects".to_string(),
            ));
        };

        let status = resp.status();
        if status.as_u16() == 403 || status.as_u16() == 429 {
            return Ok(BrokerDownloadOutcome::FallbackRecommended(format!(
                "http_{}",
                status.as_u16()
            )));
        }
        if !status.is_success() {
            return Ok(BrokerDownloadOutcome::FallbackRecommended(format!(
                "http_{}",
                status.as_u16()
            )));
        }

        let content_type = resp
            .headers()
            .get(reqwest::header::CONTENT_TYPE)
            .and_then(|v| v.to_str().ok())
            .map(str::to_string);
        let filename = resp
            .headers()
            .get(reqwest::header::CONTENT_DISPOSITION)
            .and_then(|v| v.to_str().ok())
            .and_then(parse_filename_from_disposition);

        let mut prefix_buf: Vec<u8> = Vec::new();
        let mut prefix_checked = false;
        let mut file_opt: Option<tokio::fs::File> = None;
        let mut hasher = Sha256::new();
        let mut total_bytes: u64 = 0;

        while let Some(chunk_res) = tokio::select! {
            _ = cancel.cancelled() => bail!("download cancelled"),
            c = resp.chunk() => c.transpose(),
        } {
            let chunk = match chunk_res {
                Ok(c) => c,
                Err(err) => {
                    let _ = tokio::fs::remove_file(dest_path).await;
                    return Ok(BrokerDownloadOutcome::FallbackRecommended(format!(
                        "stream_error: {err}"
                    )));
                }
            };
            total_bytes = total_bytes.saturating_add(chunk.len() as u64);
            if total_bytes > max_bytes {
                let _ = tokio::fs::remove_file(dest_path).await;
                bail!("broker download exceeded max_bytes ({max_bytes})");
            }

            if !prefix_checked {
                prefix_buf.extend_from_slice(&chunk);
                if prefix_buf.len() >= ANUBIS_PREFIX_BYTES {
                    match classify_initial_prefix(&prefix_buf, content_type.as_deref(), allow_html)
                    {
                        PrefixVerdict::Antibot => {
                            return Ok(BrokerDownloadOutcome::AntibotChallenge);
                        }
                        PrefixVerdict::HtmlError => {
                            return Ok(BrokerDownloadOutcome::FallbackRecommended(
                                "html_error_payload".to_string(),
                            ));
                        }
                        PrefixVerdict::Ok => {}
                    }
                    let mut f = tokio::fs::File::create(dest_path)
                        .await
                        .context("create broker staging file")?;
                    f.write_all(&prefix_buf).await?;
                    hasher.update(&prefix_buf);
                    prefix_buf.clear();
                    file_opt = Some(f);
                    prefix_checked = true;
                }
            } else if let Some(ref mut f) = file_opt {
                f.write_all(&chunk).await?;
                hasher.update(&chunk);
            }
        }

        // Varnish 0-byte cold-cache miss: retry with exponential backoff (1s -> 2s -> 4s).
        if total_bytes == 0 {
            if attempt < MAX_VARNISH_EMPTY_RETRIES {
                let backoff = Duration::from_secs(1u64 << attempt);
                tokio::select! {
                    _ = cancel.cancelled() => bail!("download cancelled"),
                    _ = tokio::time::sleep(backoff) => {}
                }
                continue;
            }
            return Ok(BrokerDownloadOutcome::FallbackRecommended(
                "varnish_empty_body".to_string(),
            ));
        }

        if !prefix_checked {
            match classify_initial_prefix(&prefix_buf, content_type.as_deref(), allow_html) {
                PrefixVerdict::Antibot => return Ok(BrokerDownloadOutcome::AntibotChallenge),
                PrefixVerdict::HtmlError => {
                    return Ok(BrokerDownloadOutcome::FallbackRecommended(
                        "html_error_payload".to_string(),
                    ));
                }
                PrefixVerdict::Ok => {}
            }
            let mut f = tokio::fs::File::create(dest_path)
                .await
                .context("create broker staging file")?;
            f.write_all(&prefix_buf).await?;
            hasher.update(&prefix_buf);
            f.flush().await?;
            f.sync_all().await?;
        } else if let Some(mut f) = file_opt {
            f.flush().await?;
            f.sync_all().await?;
        }

        let sha256 = hex::encode(hasher.finalize());
        return Ok(BrokerDownloadOutcome::Downloaded {
            bytes_written: total_bytes,
            sha256,
            content_type,
            filename,
        });
    }

    Ok(BrokerDownloadOutcome::FallbackRecommended(
        "varnish_empty_body".to_string(),
    ))
}

fn now_unix_secs() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::Arc;
    use std::sync::atomic::{AtomicUsize, Ordering};
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    use tokio::net::TcpListener;

    fn make_jwt_with_exp(exp: u64) -> String {
        let hdr = URL_SAFE_NO_PAD.encode(br#"{"alg":"EdDSA","typ":"JWT"}"#);
        let payload = URL_SAFE_NO_PAD.encode(format!(r#"{{"exp":{exp}}}"#).as_bytes());
        format!("{hdr}.{payload}.sig")
    }

    #[test]
    fn session_store_decodes_antibot_jwt_exp_and_enforces_sticky_proxy_generation() {
        let future_exp = now_unix_secs() + 3600;
        let jwt = make_jwt_with_exp(future_exp);
        let cookie = format!("techaro.lol-anubis-auth-347ddb4a={jwt}; session-cookie=abc");

        let mut store = SessionStore::default();
        let meta = store.upsert(
            "vds-vintera",
            "zakupki.gov.ru",
            Some("b1:r1:e2:c2".to_string()),
            cookie,
            None,
            None,
        );
        assert_eq!(meta["antibotAuthPresent"], true);
        assert_eq!(meta["expiresAt"], future_exp);
        assert_eq!(meta["active"], true);

        // Same generation -> valid
        assert!(
            store
                .get_valid("vds-vintera", Some("b1:r1:e2:c2"))
                .is_some()
        );
        // Different proxy generation (IP/route rotated) -> automatically rejected
        assert!(
            store
                .get_valid("vds-vintera", Some("b2:r1:e2:c2"))
                .is_none()
        );

        store.invalidate("vds-vintera");
        assert!(
            store
                .get_valid("vds-vintera", Some("b1:r1:e2:c2"))
                .is_none()
        );
    }

    #[tokio::test]
    async fn broker_retries_varnish_zero_byte_responses_and_succeeds() {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();
        let hits = Arc::new(AtomicUsize::new(0));
        let hits_srv = Arc::clone(&hits);

        let server = tokio::spawn(async move {
            for _ in 0..2 {
                let (mut sock, _) = listener.accept().await.unwrap();
                let mut buf = [0u8; 2048];
                let _ = sock.read(&mut buf).await.unwrap();
                let n = hits_srv.fetch_add(1, Ordering::SeqCst);
                if n == 0 {
                    // Simulate Varnish cold-cache 0-byte HTTP 200
                    sock.write_all(
                        b"HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
                    )
                    .await
                    .unwrap();
                } else {
                    let body = b"%PDF-1.7\nhello-estimate";
                    let resp = format!(
                        "HTTP/1.1 200 OK\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=\"smeta.pdf\"\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                        body.len()
                    );
                    sock.write_all(resp.as_bytes()).await.unwrap();
                    sock.write_all(body).await.unwrap();
                }
            }
        });

        let session = ProfileSession {
            profile: "vds-vintera".to_string(),
            domain: "zakupki.gov.ru".to_string(),
            proxy_generation: Some("g1".to_string()),
            cookie_header: Zeroizing::new("techaro.lol-anubis-auth-347ddb4a=tok".to_string()),
            chips_jar: None,
            user_agent: DEFAULT_USER_AGENT.to_string(),
            antibot_auth_present: true,
            expires_at: Some(now_unix_secs() + 3600),
            updated_at: now_unix_secs(),
        };
        let tmp = tempfile::tempdir().unwrap();
        let dest = tmp.path().join("out.bin");
        let cancel = CancellationToken::new();

        let outcome = download_to_staging_with_session(
            &format!("http://127.0.0.1:{port}/file.pdf"),
            Some("https://zakupki.gov.ru/"),
            &["127.0.0.1".to_string()],
            1024 * 1024,
            None,
            None,
            &session,
            &dest,
            false,
            &cancel,
        )
        .await
        .unwrap();

        match outcome {
            BrokerDownloadOutcome::Downloaded {
                bytes_written,
                filename,
                ..
            } => {
                assert_eq!(bytes_written, b"%PDF-1.7\nhello-estimate".len() as u64);
                assert_eq!(filename.as_deref(), Some("smeta.pdf"));
            }
            _ => panic!("expected Downloaded outcome after Varnish 0-byte retry"),
        }
        assert_eq!(hits.load(Ordering::SeqCst), 2);
        server.await.unwrap();
    }

    #[tokio::test]
    async fn broker_detects_antibot_html_and_signals_challenge_fallback() {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();

        let server = tokio::spawn(async move {
            let (mut sock, _) = listener.accept().await.unwrap();
            let mut buf = [0u8; 2048];
            let _ = sock.read(&mut buf).await.unwrap();
            let body = b"<!doctype html><html><script id=\"anubis_challenge\">{}</script></html>";
            let resp = format!(
                "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                body.len()
            );
            sock.write_all(resp.as_bytes()).await.unwrap();
            sock.write_all(body).await.unwrap();
        });

        let session = ProfileSession {
            profile: "vds-vintera".to_string(),
            domain: "zakupki.gov.ru".to_string(),
            proxy_generation: Some("g1".to_string()),
            cookie_header: Zeroizing::new("techaro.lol-anubis-auth-347ddb4a=expired".to_string()),
            chips_jar: None,
            user_agent: DEFAULT_USER_AGENT.to_string(),
            antibot_auth_present: true,
            expires_at: Some(now_unix_secs() + 3600),
            updated_at: now_unix_secs(),
        };
        let tmp = tempfile::tempdir().unwrap();
        let dest = tmp.path().join("out.bin");
        let cancel = CancellationToken::new();

        let outcome = download_to_staging_with_session(
            &format!("http://127.0.0.1:{port}/file.pdf"),
            None,
            &["127.0.0.1".to_string()],
            1024 * 1024,
            None,
            None,
            &session,
            &dest,
            false,
            &cancel,
        )
        .await
        .unwrap();

        assert!(matches!(outcome, BrokerDownloadOutcome::AntibotChallenge));
        assert!(!dest.exists());
        server.await.unwrap();
    }

    #[test]
    fn classify_prefix_allows_detail_html_but_still_blocks_antibot_and_transient_errors() {
        let valid_card = b"<!doctype html><html><body><a class=\"cardMainInfo__purchaseLink\">0338200009125000001</a></body></html>";
        assert_eq!(
            classify_initial_prefix(valid_card, Some("text/html; charset=utf-8"), false),
            PrefixVerdict::HtmlError
        );
        assert_eq!(
            classify_initial_prefix(valid_card, Some("text/html; charset=utf-8"), true),
            PrefixVerdict::Ok
        );

        let challenge = b"<!doctype html><html><script id=\"anubis_challenge\">{}</script></html>";
        assert_eq!(
            classify_initial_prefix(challenge, Some("text/html; charset=utf-8"), true),
            PrefixVerdict::Antibot
        );

        let maintenance =
            "<!doctype html><html><body>Ведутся технические работы</body></html>".as_bytes();
        assert_eq!(
            classify_initial_prefix(maintenance, Some("text/html; charset=utf-8"), true),
            PrefixVerdict::HtmlError
        );
    }
}
