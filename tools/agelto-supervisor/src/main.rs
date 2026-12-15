use std::path::PathBuf;
use std::process::ExitCode;
use std::time::Duration;

use clap::{Args, Parser, Subcommand};
use tokio::sync::watch;
use tracing_subscriber::EnvFilter;

use agelto_supervisor::config::Config;
use agelto_supervisor::start_supervisor;

#[derive(Parser)]
#[command(
    name = "agelto-supervisor",
    version,
    about = "Unified server controller and watchdog for Agelto"
)]
struct Cli {
    #[command(subcommand)]
    command: Commands,
}

#[derive(Subcommand)]
enum Commands {
    /// Run the supervisor controller loop.
    Run {
        #[arg(long)]
        config: PathBuf,
    },
    /// Validate a TOML configuration file and exit.
    Validate {
        #[arg(long)]
        config: PathBuf,
    },
    /// Probe /livez or /readyz of a running supervisor and exit 0 or 1.
    Probe(ProbeArgs),
}

#[derive(Args)]
struct ProbeArgs {
    /// Base URL of supervisor HTTP server (e.g. http://127.0.0.1:9191).
    #[arg(long)]
    url: String,
    /// Probe /livez endpoint.
    #[arg(long, conflicts_with = "ready")]
    live: bool,
    /// Probe /readyz endpoint (default if neither --live nor --ready is passed).
    #[arg(long, conflicts_with = "live")]
    ready: bool,
    /// HTTP timeout in milliseconds.
    #[arg(long, default_value_t = 2000)]
    timeout_ms: u64,
}

#[tokio::main]
async fn main() -> ExitCode {
    tracing_subscriber::fmt()
        .with_env_filter(
            EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("info")),
        )
        .init();

    let cli = Cli::parse();
    match cli.command {
        Commands::Validate { config } => match Config::from_file(&config) {
            Ok(cfg) => {
                println!(
                    "valid: {} services, {} heartbeats, {} checks, listen={}",
                    cfg.services.len(),
                    cfg.heartbeats.len(),
                    cfg.checks.len(),
                    cfg.supervisor.listen_addr
                );
                ExitCode::SUCCESS
            }
            Err(err) => {
                eprintln!("invalid config: {err:#}");
                ExitCode::from(1)
            }
        },
        Commands::Probe(args) => run_probe(args).await,
        Commands::Run { config } => match Config::from_file(&config) {
            Ok(cfg) => {
                let signals = match register_shutdown_signals() {
                    Ok(s) => s,
                    Err(err) => {
                        eprintln!("failed to register signal handlers: {err:#}");
                        return ExitCode::from(1);
                    }
                };
                let (shutdown_tx, shutdown_rx) = watch::channel(false);
                let running = match start_supervisor(cfg, shutdown_rx).await {
                    Ok(r) => r,
                    Err(err) => {
                        eprintln!("failed to start supervisor: {err:#}");
                        return ExitCode::from(1);
                    }
                };
                signals.wait().await;
                let _ = shutdown_tx.send(true);
                let _ = running.handle.await;
                ExitCode::SUCCESS
            }
            Err(err) => {
                eprintln!("invalid config: {err:#}");
                ExitCode::from(1)
            }
        },
    }
}

async fn run_probe(args: ProbeArgs) -> ExitCode {
    let base = args.url.trim_end_matches('/');
    let path = if args.live { "/livez" } else { "/readyz" };
    let target = format!("{base}{path}");
    let client = match reqwest::Client::builder()
        .timeout(Duration::from_millis(args.timeout_ms.max(50)))
        .build()
    {
        Ok(c) => c,
        Err(err) => {
            eprintln!("probe client error: {err}");
            return ExitCode::from(1);
        }
    };
    match client.get(&target).send().await {
        Ok(resp) if resp.status().is_success() => ExitCode::SUCCESS,
        Ok(resp) => {
            eprintln!("probe {target} returned HTTP {}", resp.status().as_u16());
            ExitCode::from(1)
        }
        Err(err) => {
            eprintln!("probe {target} failed: {err}");
            ExitCode::from(1)
        }
    }
}

#[cfg(unix)]
struct ShutdownSignals {
    sigterm: tokio::signal::unix::Signal,
    sigint: tokio::signal::unix::Signal,
    sigquit: tokio::signal::unix::Signal,
}

#[cfg(not(unix))]
struct ShutdownSignals;

fn register_shutdown_signals() -> anyhow::Result<ShutdownSignals> {
    #[cfg(unix)]
    {
        use anyhow::Context;
        use tokio::signal::unix::{SignalKind, signal};
        let sigterm = signal(SignalKind::terminate()).context("SIGTERM handler")?;
        let sigint = signal(SignalKind::interrupt()).context("SIGINT handler")?;
        let sigquit = signal(SignalKind::quit()).context("SIGQUIT handler")?;
        Ok(ShutdownSignals {
            sigterm,
            sigint,
            sigquit,
        })
    }
    #[cfg(not(unix))]
    {
        Ok(ShutdownSignals)
    }
}

impl ShutdownSignals {
    async fn wait(mut self) {
        #[cfg(unix)]
        {
            tokio::select! {
                _ = self.sigterm.recv() => {}
                _ = self.sigint.recv() => {}
                _ = self.sigquit.recv() => {}
            }
        }
        #[cfg(not(unix))]
        {
            let _ = tokio::signal::ctrl_c().await;
        }
    }
}
