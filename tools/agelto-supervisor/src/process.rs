use std::collections::{BTreeMap, HashSet};
use std::ffi::CString;
use std::fs;
use std::os::fd::{FromRawFd, OwnedFd, RawFd};
use std::os::unix::ffi::OsStrExt;
use std::path::Path;
use std::process::Stdio;
use std::sync::{LazyLock, Mutex};
use std::time::{Duration, Instant};

use anyhow::{Context, bail};
use tokio::process::{Child, Command};

static DIRECT_CHILD_PIDS: LazyLock<Mutex<HashSet<u32>>> =
    LazyLock::new(|| Mutex::new(HashSet::new()));

/// Marks the current supervisor process as a child subreaper so reparented descendants
/// are adopted by this supervisor instead of leaking into PID 1.
pub fn enable_subreaper() -> anyhow::Result<()> {
    let rc = unsafe { libc::prctl(libc::PR_SET_CHILD_SUBREAPER, 1, 0, 0, 0) };
    if rc != 0 {
        return Err(std::io::Error::last_os_error())
            .context("prctl(PR_SET_CHILD_SUBREAPER) failed");
    }
    Ok(())
}

/// Async wrapper for reading `/proc/<pid>/status` off the Tokio worker threads.
pub async fn read_proc_rss_bytes_async(pid: u32) -> Option<u64> {
    tokio::task::spawn_blocking(move || read_proc_rss_bytes(pid))
        .await
        .ok()
        .flatten()
}

/// Async wrapper for `statvfs` off the Tokio worker threads.
pub async fn read_disk_free_percent_async(
    path: std::path::PathBuf,
) -> anyhow::Result<(f64, u64, u64)> {
    tokio::task::spawn_blocking(move || read_disk_free_percent(&path))
        .await
        .context("disk check task panicked")?
}

/// Async wrapper for reaping orphan zombies off the Tokio worker threads.
pub async fn reap_orphan_zombies_async() {
    let _ = tokio::task::spawn_blocking(reap_orphan_zombies).await;
}

/// Reads `VmRSS` in bytes from `/proc/<pid>/status`.
pub fn read_proc_rss_bytes(pid: u32) -> Option<u64> {
    let status = fs::read_to_string(format!("/proc/{pid}/status")).ok()?;
    for line in status.lines() {
        if let Some(rest) = line.strip_prefix("VmRSS:") {
            let kb: u64 = rest.split_whitespace().next()?.parse().ok()?;
            return kb.checked_mul(1024);
        }
    }
    None
}

/// Returns `(free_percent, available_bytes, total_bytes)` for the filesystem containing `path`.
pub fn read_disk_free_percent(path: &Path) -> anyhow::Result<(f64, u64, u64)> {
    let c_path = CString::new(path.as_os_str().as_bytes())
        .with_context(|| format!("path contains interior NUL: {}", path.display()))?;
    let mut stat: libc::statvfs = unsafe { std::mem::zeroed() };
    let rc = unsafe { libc::statvfs(c_path.as_ptr(), &mut stat) };
    if rc != 0 {
        return Err(std::io::Error::last_os_error())
            .with_context(|| format!("statvfs failed for {}", path.display()));
    }
    let block_size = if stat.f_frsize > 0 {
        stat.f_frsize as u64
    } else {
        stat.f_bsize as u64
    };
    let total = (stat.f_blocks as u64).saturating_mul(block_size);
    let avail = (stat.f_bavail as u64).saturating_mul(block_size);
    if total == 0 {
        bail!("statvfs reported zero total bytes for {}", path.display());
    }
    let free_pct = (avail as f64 / total as f64) * 100.0;
    Ok((free_pct, avail, total))
}

pub struct ManagedChild {
    pub child: Child,
    pub pid: u32,
    pub started_at: Instant,
    _keepalive_write: OwnedFd,
}

impl Drop for ManagedChild {
    fn drop(&mut self) {
        if let Ok(mut guard) = DIRECT_CHILD_PIDS.lock() {
            guard.remove(&self.pid);
        }
    }
}

/// Reaps any reparented grandchild zombies adopted via `PR_SET_CHILD_SUBREAPER` without
/// touching direct `tokio::process::Child` PIDs managed by Tokio's own reaper.
pub fn reap_orphan_zombies() {
    let my_pid = std::process::id();
    let Ok(entries) = fs::read_dir("/proc") else {
        return;
    };

    for entry in entries.flatten() {
        let Ok(name) = entry.file_name().into_string() else {
            continue;
        };
        let Ok(pid) = name.parse::<u32>() else {
            continue;
        };
        if DIRECT_CHILD_PIDS
            .lock()
            .is_ok_and(|guard| guard.contains(&pid))
        {
            continue;
        }
        let Ok(stat) = fs::read_to_string(format!("/proc/{pid}/stat")) else {
            continue;
        };
        // Format: "pid (comm) state ppid ..." — find last ')' to handle spaces/parens in comm.
        let Some(rparen) = stat.rfind(')') else {
            continue;
        };
        let rest = stat[rparen + 1..].trim_start();
        let mut parts = rest.split_whitespace();
        let state = parts.next();
        let ppid = parts.next().and_then(|s| s.parse::<u32>().ok());
        if state == Some("Z") && ppid == Some(my_pid) {
            // Re-check under the same lock that serializes spawn + PID registration
            // so we never steal the exit status of a freshly spawned direct Child.
            if let Ok(guard) = DIRECT_CHILD_PIDS.lock()
                && !guard.contains(&pid)
            {
                let mut status = 0;
                unsafe {
                    libc::waitpid(pid as libc::pid_t, &mut status, libc::WNOHANG);
                }
            }
        }
    }
}

/// Spawns a command in its own process group (`setpgid(0, 0)`) with an inherited keepalive pipe.
/// If the supervisor is killed with SIGKILL, the OS closes the write end and the child observes EOF.
pub fn spawn_isolated(
    command: &[String],
    working_dir: Option<&Path>,
    env: &BTreeMap<String, String>,
    capture_stdio: bool,
) -> anyhow::Result<ManagedChild> {
    if command.is_empty() {
        bail!("cannot spawn empty command");
    }

    let mut fds = [0 as RawFd; 2];
    let rc = unsafe { libc::pipe2(fds.as_mut_ptr(), libc::O_CLOEXEC) };
    if rc != 0 {
        return Err(std::io::Error::last_os_error()).context("pipe2 failed");
    }
    let read_fd = fds[0];
    let write_fd = unsafe { OwnedFd::from_raw_fd(fds[1]) };

    let mut cmd = Command::new(&command[0]);
    if command.len() > 1 {
        cmd.args(&command[1..]);
    }
    if let Some(dir) = working_dir {
        cmd.current_dir(dir);
    }
    cmd.env("AGELTO_SUPERVISOR_KEEPALIVE_FD", read_fd.to_string());
    for (k, v) in env {
        cmd.env(k, v);
    }
    if capture_stdio {
        cmd.stdin(Stdio::null())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped());
    } else {
        cmd.stdin(Stdio::null())
            .stdout(Stdio::inherit())
            .stderr(Stdio::inherit());
    }

    // Async-signal-safe pre_exec only: setpgid + clear FD_CLOEXEC on keepalive read_fd.
    unsafe {
        cmd.pre_exec(move || {
            if libc::setpgid(0, 0) != 0 {
                return Err(std::io::Error::last_os_error());
            }
            if libc::fcntl(read_fd, libc::F_SETFD, 0) != 0 {
                return Err(std::io::Error::last_os_error());
            }
            Ok(())
        });
    }

    // Hold DIRECT_CHILD_PIDS across spawn + insert so reap_orphan_zombies cannot race
    // and reap a short-lived direct child before its PID is registered.
    let (child, pid) = {
        let mut guard = DIRECT_CHILD_PIDS
            .lock()
            .unwrap_or_else(std::sync::PoisonError::into_inner);
        let child_res = cmd.spawn();
        // Parent closes read_fd regardless of spawn outcome.
        unsafe {
            libc::close(read_fd);
        }
        let child = child_res.with_context(|| format!("failed to spawn '{}'", command[0]))?;
        let pid = child.id().context("spawned child exited before PID read")?;
        guard.insert(pid);
        (child, pid)
    };

    Ok(ManagedChild {
        child,
        pid,
        started_at: Instant::now(),
        _keepalive_write: write_fd,
    })
}

/// Sends `SIGTERM` to the entire process group `-pid`, waits up to `grace` for `child`
/// to exit, and escalates to `SIGKILL` on `-pid` if the child or any member of its
/// process group is still running.
pub async fn terminate_process_group(managed: &mut ManagedChild, grace: Duration) {
    let pgid = -(managed.pid as libc::pid_t);
    let _ = unsafe { libc::kill(pgid, libc::SIGTERM) };

    match tokio::time::timeout(grace, managed.child.wait()).await {
        Ok(_) => {
            // Ensure no surviving grandchildren remain in the process group after leader exit.
            if unsafe { libc::kill(pgid, 0) } == 0 {
                let _ = unsafe { libc::kill(pgid, libc::SIGKILL) };
            }
        }
        Err(_) => {
            let _ = unsafe { libc::kill(pgid, libc::SIGKILL) };
            let _ = tokio::time::timeout(Duration::from_secs(2), managed.child.wait()).await;
        }
    }
    reap_orphan_zombies_async().await;
}

/// Sends SIGKILL immediately to a process group (used on check timeouts / hard stalls).
pub fn kill_process_group_now(pid: u32) {
    let pgid = -(pid as libc::pid_t);
    let _ = unsafe { libc::kill(pgid, libc::SIGKILL) };
}
