use std::collections::HashMap;
use std::fs;
use std::os::unix::fs::PermissionsExt;
use std::path::Path;

use anyhow::Context;
use serde::Deserialize;
use tokio::net::UnixDatagram;
use tokio::sync::{mpsc, watch};
use tracing::{debug, warn};

#[derive(Debug, Clone, Deserialize)]
pub struct DaemonEvent {
    pub event: String,
    pub daemon: String,
    #[serde(default)]
    pub instance_id: Option<String>,
    pub pid: u32,
    #[serde(default)]
    pub error_code: Option<String>,
    #[serde(default)]
    pub ts: Option<u64>,
}

pub fn bind_datagram_socket(socket_path: &Path) -> anyhow::Result<UnixDatagram> {
    if let Some(parent) = socket_path.parent()
        && !parent.as_os_str().is_empty()
    {
        fs::create_dir_all(parent)
            .with_context(|| format!("failed to create socket parent {}", parent.display()))?;
        let norm_parent = crate::config::normalize_lexical(parent);
        if !matches!(
            norm_parent.to_str(),
            Some("/tmp" | "/run" | "/var/run" | "/")
        ) && let Err(err) = fs::set_permissions(parent, fs::Permissions::from_mode(0o700))
        {
            warn!(
                path = %parent.display(),
                error = %err,
                "failed to chmod 0700 socket parent directory"
            );
        }
    }
    if socket_path.exists() {
        fs::remove_file(socket_path)
            .with_context(|| format!("failed to remove stale socket {}", socket_path.display()))?;
    }

    let sock = UnixDatagram::bind(socket_path).with_context(|| {
        format!(
            "failed to bind Unix datagram socket {}",
            socket_path.display()
        )
    })?;
    fs::set_permissions(socket_path, fs::Permissions::from_mode(0o600))
        .with_context(|| format!("failed to chmod socket {}", socket_path.display()))?;
    Ok(sock)
}

pub async fn run_dgram_listener(
    sock: UnixDatagram,
    routes: HashMap<String, mpsc::Sender<DaemonEvent>>,
    mut shutdown: watch::Receiver<bool>,
) {
    let mut buf = vec![0u8; 4096];
    let mut dropped_full: u64 = 0;
    loop {
        tokio::select! {
            _ = crate::wait_shutdown(&mut shutdown) => {
                break;
            }
            res = sock.recv(&mut buf) => {
                match res {
                    Ok(n) => {
                        match serde_json::from_slice::<DaemonEvent>(&buf[..n]) {
                            Ok(evt) => {
                                if let Some(tx) = routes.get(&evt.daemon) {
                                    if let Err(mpsc::error::TrySendError::Full(dropped)) = tx.try_send(evt) {
                                        dropped_full = dropped_full.saturating_add(1);
                                        if dropped_full == 1 || dropped_full.is_multiple_of(100) {
                                            warn!(daemon = %dropped.daemon, dropped_full, "supervisor datagram queue full; dropping event");
                                        }
                                    }
                                } else {
                                    debug!(daemon = %evt.daemon, pid = evt.pid, "ignored datagram for unknown service");
                                }
                            }
                            Err(err) => {
                                warn!(error = %err, bytes = n, "malformed supervisor datagram ignored");
                            }
                        }
                    }
                    Err(err) => {
                        warn!(error = %err, "UnixDatagram recv error");
                        tokio::select! {
                            biased;
                            _ = crate::wait_shutdown(&mut shutdown) => break,
                            _ = tokio::time::sleep(std::time::Duration::from_millis(50)) => {}
                        }
                    }
                }
            }
        }
    }
}
