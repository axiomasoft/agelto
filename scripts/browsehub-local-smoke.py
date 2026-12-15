#!/usr/bin/env python3
"""Exercise the Linux BrowseHub daemon on loopback with an ephemeral direct profile.

The three byte fixtures test transport and hashing only. No account or real
workstation is used. A nonzero exit also signals a misleading doctor verdict.
"""
import argparse
import hashlib
import json
import os
import subprocess
import sys
import tempfile
import threading
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

FIXTURES = {
    "listing.csv": ("text/csv", b"id,name\r\n42,fixture\r\n"),
    "card.html": ("text/html", b"<!doctype html><html><body>fixture-42</body></html>"),
    "file.pdf": ("application/pdf", b"%PDF-1.4\n%fixture-42\n%%EOF\n"),
}


class FixtureServer(ThreadingHTTPServer):
    def __init__(self):
        super().__init__(("127.0.0.1", 0), Handler)
        self.origin = f"http://127.0.0.1:{self.server_port}"
        self.workstation = str(uuid.uuid4())
        self.queue = list(FIXTURES)
        self.lock = threading.Lock()
        self.active = {}
        self.results = {}
        self.done = threading.Event()


class Handler(BaseHTTPRequestHandler):
    server: FixtureServer

    def log_message(self, *_):
        pass

    def send(self, data, mime="application/json", filename=None):
        body = data if isinstance(data, bytes) else json.dumps(data).encode()
        self.send_response(200)
        self.send_header("Content-Type", mime)
        if filename:
            self.send_header("Content-Disposition", f'attachment; filename="{filename}"')
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/api/browsehub/v1/config":
            return self.send({
                "workstation": {"id": self.server.workstation, "route_pool_key": "direct"},
                "profiles": [{
                    "profile_name": "audit", "mode": "direct", "desired_running": True,
                    "desired_generation": "1:1:0", "driver_kind": "chromium_cdp",
                }],
            })
        name = self.path.removeprefix("/")
        if name not in FIXTURES:
            return self.send_error(404)
        mime, data = FIXTURES[name]
        self.send(data, mime, None if name.endswith(".html") else name)

    def do_POST(self):
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            return self.send_error(400)
        if not 0 <= length <= 65536:
            return self.send_error(413)
        body = self.rfile.read(length)
        server = self.server
        with server.lock:
            if self.path.endswith("/next"):
                if not server.queue or server.active:
                    return self.send({"task": None})
                name = server.queue.pop(0)
                job = str(uuid.uuid4())
                server.active[job] = name
                return self.send({"task": {
                    "id": job, "consumer_key": "audit", "lease_attempt": 1,
                    "operation_kind": "fetch_binary" if name.endswith(".pdf") else "fetch_text",
                    "target_url": f"{server.origin}/{name}", "expected_filename": name,
                    "max_bytes": 65536, "allow_html": name.endswith(".html"),
                }})
            if self.path.endswith(("/upload", "/fail")):
                job = self.path.split("/")[-2]
                if job not in server.active:
                    return self.send_error(409)
                name = server.active.pop(job)
                server.results[name] = (
                    self.path.endswith("/upload") and body == FIXTURES[name][1]
                    and hashlib.sha256(body).hexdigest() == self.headers.get("X-Content-SHA256")
                )
                if not server.queue:
                    server.done.set()
        self.send({"ok": True, "updated": 1})


def smoke(worker, chrome):
    unit = "browsehub-smoke-" + uuid.uuid4().hex[:12]
    with tempfile.TemporaryDirectory(prefix="bh-smoke-") as home, FixtureServer() as server:
        threading.Thread(target=server.serve_forever, daemon=True).start()
        cli = [worker, "--db", home + "/worker.sqlite"]
        driver = ["--driver", "chromium_cdp", "--chromium-bin", chrome]
        environment = {"HOME": home, "XDG_STATE_HOME": home, "XDG_CONFIG_HOME": home,
                       "XDG_CACHE_HOME": home, "PATH": os.defpath}
        # Use a clean process environment even when the user service manager has an active account.
        try:
            subprocess.run([
                "systemd-run", "--user", "--quiet", "--collect", "--unit=" + unit,
                "-p", "RuntimeMaxSec=95s", "--working-directory=" + home, "/usr/bin/env", "-i",
                *(f"{key}={value}" for key, value in environment.items()),
                "BROWSEHUB_SYNC_TOKEN=local-fixture", "BROWSEHUB_ALLOW_PRIVATE_TARGETS=true",
                *cli, "daemon", *driver, "--server", server.origin, "--interval-ms", "1000",
            ], check=True, timeout=15)
            completed = server.done.wait(70)
            doctor = subprocess.run([*cli, "doctor", *driver], capture_output=True, text=True,
                                    cwd=home, env=environment, timeout=10)
            try:
                status = json.loads(doctor.stdout or "{}")
            except json.JSONDecodeError:
                status = {}
                if doctor.stderr:
                    print(doctor.stderr.strip())
            ready = doctor.returncode == 0 and status.get("ready") is True
            print(json.dumps({"bytes_and_hash": server.results, "doctor_ready": ready,
                              "daemon_reported_profiles": status.get("checks", {}).get("cdp_ready_profiles")}))
            return completed and ready and server.results == dict.fromkeys(FIXTURES, True)
        finally:
            try:
                subprocess.run(["systemctl", "--user", "stop", unit], check=False, timeout=15)
            except (OSError, subprocess.SubprocessError) as exc:
                print(f"Failed to stop {unit}: {exc}", file=sys.stderr)
            try:
                server.shutdown()
            except Exception as exc:
                print(f"Failed to shutdown fixture server: {exc}", file=sys.stderr)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("worker", type=Path)
    parser.add_argument("--chrome", type=Path, default=Path("/usr/bin/google-chrome"))
    args = parser.parse_args()
    raise SystemExit(0 if smoke(args.worker.resolve(strict=True), args.chrome.absolute()) else 1)
