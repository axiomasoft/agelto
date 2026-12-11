pub mod alerts;
pub mod config;
pub mod dgram;
pub mod http;
pub mod process;
pub mod state;
pub mod supervisor;
pub mod watchdog;

use std::collections::HashMap;
use std::net::SocketAddr;
use std::sync::Arc;

use anyhow::Context;
use tokio::net::TcpListener;
use tokio::sync::{Semaphore, mpsc, watch};
use tracing::info;

use crate::alerts::AlertManager;
use crate::config::Config;
use crate::dgram::{bind_datagram_socket, run_dgram_listener};
use crate::process::enable_subreaper;
use crate::state::{SharedState, SupervisorState};
use crate::supervisor::{
    SupervisorContext, spawn_external_heartbeat_monitors, spawn_service_supervisors,
};
use crate::watchdog::spawn_watchdog_tasks;

pub struct RunningSupervisor {
    pub addr: SocketAddr,
    pub state: SharedState,
    pub handle: tokio::task::JoinHandle<()>,
}

pub async fn start_supervisor(
    cfg: Config,
    shutdown_rx: watch::Receiver<bool>,
) -> anyhow::Result<RunningSupervisor> {
    cfg.validate()?;
    if let Err(err) = enable_subreaper() {
        tracing::warn!(error = %err, "PR_SET_CHILD_SUBREAPER could not be enabled");
    }

    let state = SupervisorState::from_config(&cfg);
    let alerts = AlertManager::new(cfg.alerts.clone())?;
    let dgram_sock = bind_datagram_socket(&cfg.supervisor.socket_path)?;

    let mut routes = HashMap::new();
    let mut rxs = HashMap::new();
    for svc in &cfg.services {
        let (tx, rx) = mpsc::unbounded_channel();
        routes.insert(svc.name.clone(), tx);
        rxs.insert(svc.name.clone(), rx);
    }
    let mut hb_rxs = HashMap::new();
    for hb in &cfg.heartbeats {
        let (tx, rx) = mpsc::unbounded_channel();
        routes.insert(hb.name.clone(), tx.clone());
        let display_name = hb.display_name().to_string();
        if display_name != hb.name {
            routes.insert(display_name, tx);
        }
        hb_rxs.insert(hb.name.clone(), rx);
    }

    let listener = TcpListener::bind(&cfg.supervisor.listen_addr)
        .await
        .with_context(|| {
            format!(
                "failed to bind HTTP listener {}",
                cfg.supervisor.listen_addr
            )
        })?;
    let addr = listener.local_addr()?;
    info!(%addr, socket = %cfg.supervisor.socket_path.display(), "agelto-supervisor listening");

    let rotation_semaphore = Arc::new(Semaphore::new(cfg.supervisor.max_concurrent_rotations));
    let app = http::router(state.clone());

    let mut dgram_shutdown = shutdown_rx.clone();
    let dgram_task = tokio::spawn(async move {
        run_dgram_listener(dgram_sock, routes, dgram_shutdown.clone()).await;
        let _ = dgram_shutdown.changed().await;
    });

    let service_handles = spawn_service_supervisors(
        cfg.services.clone(),
        SupervisorContext {
            socket_path: cfg.supervisor.socket_path.clone(),
            rss_poll_ms: cfg.supervisor.rss_poll_ms,
            rotation_semaphore,
            state: state.clone(),
            alerts: alerts.clone(),
            shutdown: shutdown_rx.clone(),
        },
        rxs,
    );

    let watchdog_handles = spawn_watchdog_tasks(
        cfg.checks.clone(),
        state.clone(),
        alerts.clone(),
        shutdown_rx.clone(),
    );
    let heartbeat_handles = spawn_external_heartbeat_monitors(
        cfg.heartbeats.clone(),
        cfg.supervisor.rss_poll_ms,
        state.clone(),
        alerts,
        shutdown_rx.clone(),
        hb_rxs,
    );

    let mut http_shutdown = shutdown_rx.clone();
    let http_task = tokio::spawn(async move {
        let _ = axum::serve(listener, app)
            .with_graceful_shutdown(async move {
                while !*http_shutdown.borrow() {
                    if http_shutdown.changed().await.is_err() {
                        break;
                    }
                }
            })
            .await;
    });

    let socket_path = cfg.supervisor.socket_path.clone();
    let handle = tokio::spawn(async move {
        let _ = http_task.await;
        for h in service_handles {
            let _ = h.await;
        }
        for h in watchdog_handles {
            let _ = h.await;
        }
        for h in heartbeat_handles {
            let _ = h.await;
        }
        dgram_task.abort();
        let _ = std::fs::remove_file(&socket_path);
    });

    Ok(RunningSupervisor {
        addr,
        state,
        handle,
    })
}
