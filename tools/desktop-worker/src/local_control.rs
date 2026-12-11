use anyhow::{Context, Result, ensure};
use serde_json::Value;
use std::{
    path::{Path, PathBuf},
    time::Duration,
};
use tokio::io::{AsyncBufReadExt, AsyncReadExt, AsyncWriteExt, BufReader};

pub const MAX_LINE_BYTES: u64 = 65_536;

pub fn endpoint(db: &Path, configured: Option<PathBuf>) -> PathBuf {
    configured
        .or_else(|| {
            std::env::var_os("AGELTO_DAEMON_SOCK")
                .map(PathBuf::from)
                .filter(|path| path.is_absolute())
        })
        .unwrap_or_else(|| db.with_extension("sync.sock"))
}

pub async fn query(db: &Path, request: &Value, deadline: Duration) -> Result<Value> {
    query_at(&endpoint(db, None), request, deadline).await
}

async fn query_at(path: &Path, request: &Value, deadline: Duration) -> Result<Value> {
    #[cfg(unix)]
    let unavailable = "sync.sock недоступен. Запустите `agelto-desktop-worker daemon`";
    #[cfg(windows)]
    let unavailable =
        "Именованный канал Windows недоступен. Запустите `agelto-desktop-worker daemon`";
    let mut stream = tokio::time::timeout(deadline, platform::connect(path))
        .await
        .context("таймаут подключения к desktop-worker daemon")?
        .context(unavailable)?;
    let payload = request.to_string() + "\n";
    tokio::time::timeout(Duration::from_secs(2), stream.write_all(payload.as_bytes()))
        .await
        .context("таймаут записи в канал daemon")??;
    let mut reader = BufReader::new(stream).take(MAX_LINE_BYTES + 1);
    let mut line = String::new();
    let n = tokio::time::timeout(deadline, reader.read_line(&mut line))
        .await
        .context("таймаут чтения из канала daemon")??;
    ensure!(
        n != 0 && n as u64 <= MAX_LINE_BYTES,
        "daemon вернул пустой или слишком длинный ответ"
    );
    serde_json::from_str(&line).context("некорректный JSON от daemon")
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[tokio::test]
    async fn local_endpoint_round_trips_one_json_message() {
        let directory = tempfile::tempdir().unwrap();
        let endpoint = directory.path().join("agent.sock");
        let mut listener = Listener::bind(&endpoint).unwrap();
        let server = tokio::spawn(async move {
            let mut stream = BufReader::new(listener.accept().await.unwrap());
            let mut line = String::new();
            stream.read_line(&mut line).await.unwrap();
            assert_eq!(
                serde_json::from_str::<Value>(&line).unwrap(),
                json!({"ping": true})
            );
            stream
                .get_mut()
                .write_all(b"{\"ok\":true}\n")
                .await
                .unwrap();
            // Дождаться чтения ответа клиентом перед закрытием серверного дескриптора.
            assert_eq!(stream.read_line(&mut line).await.unwrap_or_default(), 0);
        });
        let result = query_at(&endpoint, &json!({"ping": true}), Duration::from_secs(2))
            .await
            .unwrap();
        assert_eq!(result, json!({"ok": true}));
        server.await.unwrap();
    }
}

pub use platform::{Listener, ServerStream};

#[cfg(unix)]
mod platform {
    use super::*;
    use std::{fs, io};
    use tokio::net::{UnixListener, UnixStream};

    pub type ServerStream = UnixStream;

    pub struct Listener {
        path: PathBuf,
        listener: UnixListener,
        uid: u32,
    }

    impl Listener {
        pub fn bind(path: &Path) -> Result<Self> {
            if let Some(parent) = path.parent() {
                crate::desktop_os::create_private_dir(parent)?;
            }
            if path.exists() {
                fs::remove_file(path)?;
            }
            let listener = UnixListener::bind(path)
                .with_context(|| format!("bind daemon Unix socket at {}", path.display()))?;
            let server = Self {
                path: path.to_path_buf(),
                listener,
                uid: unsafe { libc::geteuid() },
            };
            crate::desktop_os::set_permissions(path, 0o600)?;
            Ok(server)
        }

        pub async fn accept(&mut self) -> io::Result<ServerStream> {
            let (stream, _) = self.listener.accept().await?;
            if stream.peer_cred()?.uid() != self.uid {
                return Err(io::Error::from(io::ErrorKind::PermissionDenied));
            }
            Ok(stream)
        }
    }

    impl Drop for Listener {
        fn drop(&mut self) {
            let _ = fs::remove_file(&self.path);
        }
    }

    pub async fn connect(path: &Path) -> io::Result<UnixStream> {
        UnixStream::connect(path).await
    }
}

#[cfg(windows)]
mod platform {
    use super::*;
    use crate::desktop_os::windows::{PrivateAcl, process_sid, user_sid};
    use sha2::{Digest, Sha256};
    use std::{
        io,
        os::windows::{ffi::OsStrExt, io::AsRawHandle},
    };
    use tokio::net::windows::named_pipe::{
        ClientOptions, NamedPipeClient, NamedPipeServer, ServerOptions,
    };
    use windows_sys::Win32::{
        Foundation::ERROR_PIPE_BUSY,
        Storage::FileSystem::{SECURITY_IDENTIFICATION, SECURITY_SQOS_PRESENT},
        System::Pipes::GetNamedPipeServerProcessId,
    };

    pub type ServerStream = NamedPipeServer;

    pub struct Listener {
        name: String,
        sid: String,
        next: Option<NamedPipeServer>,
    }

    fn pipe_name(path: &Path, sid: &str) -> io::Result<String> {
        let path = std::path::absolute(path)?;
        let canonical = path
            .parent()
            .and_then(|parent| parent.canonicalize().ok())
            .and_then(|parent| path.file_name().map(|name| parent.join(name)))
            .unwrap_or(path);
        let mut hash = Sha256::new();
        hash.update(sid.as_bytes());
        for unit in canonical.as_os_str().encode_wide() {
            hash.update(unit.to_le_bytes());
        }
        Ok(format!(r"\\.\pipe\Agelto-{}", hex::encode(hash.finalize())))
    }

    fn create(name: &str, sid: &str, first: bool) -> io::Result<NamedPipeServer> {
        let acl = PrivateAcl::new(sid, false)?;
        let mut attributes = acl.attributes();
        // SECURITY_ATTRIBUTES и её дескриптор живут до возврата CreateNamedPipeW.
        unsafe {
            ServerOptions::new()
                .first_pipe_instance(first)
                .reject_remote_clients(true)
                .create_with_security_attributes_raw(
                    name,
                    std::ptr::from_mut(&mut attributes).cast(),
                )
        }
    }

    impl Listener {
        pub fn bind(path: &Path) -> Result<Self> {
            let sid = user_sid()?;
            let name = pipe_name(path, &sid)?;
            let server = create(&name, &sid, true)
                .context("не удалось создать именованный канал Windows для daemon")?;
            Ok(Self {
                name,
                sid,
                next: Some(server),
            })
        }

        pub async fn accept(&mut self) -> io::Result<ServerStream> {
            if self.next.is_none() {
                self.next = Some(create(&self.name, &self.sid, true)?);
            }
            self.next.as_ref().unwrap().connect().await?;
            let connected = self.next.take().unwrap();
            // Сохраняем хотя бы один открытый экземпляр канала в каждый момент времени.
            self.next = Some(create(&self.name, &self.sid, false)?);
            Ok(connected)
        }
    }

    pub async fn connect(path: &Path) -> io::Result<NamedPipeClient> {
        let sid = user_sid()?;
        let name = pipe_name(path, &sid)?;
        loop {
            match ClientOptions::new()
                .security_qos_flags(SECURITY_IDENTIFICATION | SECURITY_SQOS_PRESENT)
                .open(&name)
            {
                Ok(pipe) => {
                    let mut pid = 0;
                    if unsafe { GetNamedPipeServerProcessId(pipe.as_raw_handle(), &mut pid) } == 0 {
                        return Err(io::Error::last_os_error());
                    }
                    if process_sid(pid)? != sid {
                        return Err(io::Error::from(io::ErrorKind::PermissionDenied));
                    }
                    return Ok(pipe);
                }
                Err(error) if error.raw_os_error() == Some(ERROR_PIPE_BUSY as i32) => {
                    tokio::time::sleep(Duration::from_millis(25)).await
                }
                Err(error) => return Err(error),
            }
        }
    }
}
