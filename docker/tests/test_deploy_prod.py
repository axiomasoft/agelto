"""Run the actual promotion and rollback scripts without a daemon, database or credentials."""
import fcntl
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


OLD, NEW = "a" * 40, "b" * 40

DOCKER = r'''#!/usr/bin/env bash
set -eu
echo "$IMAGE_TAG $*" >> calls
case "$*" in
    *"config --environment")
        echo IMAGE_REGISTRY=ghcr.io/owner
        echo APP_URL=https://example.test ;;
    *" ps -q "*|*" ps -aq "*) echo "${!#}" ;;
    "inspect -f "*ExitCode*)
        if [[ $FAULT == kill && ${!#} == horizon ]]; then echo "exited 137"; else echo "exited 0"; fi ;;
    "inspect -f {{.Config.Image}} "*) echo "ghcr.io/owner/agelto/app:$OLD" ;;
    "inspect -f "*)
        name=app
        if [[ ${!#} == horizon-prepare ]]; then name=worker-prepare; fi
        if [[ $FAULT == health && ${!#} == redis-cache && $IMAGE_TAG == "$NEW" ]]; then
            echo "unhealthy redis"
        else
            echo "healthy ghcr.io/owner/agelto/$name:$IMAGE_TAG"
        fi ;;
    "image inspect --format "*postgres:*) echo "$IMAGE_TAG" ;;
    "image inspect --format "*) printf '%s:%064d\n' "$IMAGE_TAG" 0 ;;
    "pull "*) [[ $FAULT != pull ]] ;;
    *" migrate --force") [[ $FAULT != migration ]] ;;
    *" process:daemon feed --health") [[ $FAULT != daemon || $IMAGE_TAG != "$NEW" ]] ;;
esac
'''

CURL = r'''#!/usr/bin/env bash
set -eu
slot=app
if [[ -f local/cd/current/green ]]; then slot=app-green; fi
echo "ingress $slot" >> calls
if [[ $FAULT == ingress && $slot == app-green ]]; then exit 22; fi
printf 'HTTP/2 200\r\nX-Agelto-Slot: %s\r\n' "$slot"
'''


class Deployment(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.state = self.root / "local/cd"
        self.state.mkdir(parents=True)
        self.current = self.state / "current"
        self.log = self.root / "calls"
        scripts = self.root / "docker/scripts"
        scripts.mkdir(parents=True)
        for script in ("deploy-prod.sh", "release-deploy.sh"):
            shutil.copyfile(Path("docker/scripts") / script, scripts / script)
        (scripts / "secrets-init.sh").write_text("exit 0\n")
        (self.root / ".env.production").touch()
        (self.root / "bin").mkdir()
        for name, body in (("docker", DOCKER), ("curl", CURL)):
            (self.root / "bin" / name).write_text(body)
            (self.root / "bin" / name).chmod(0o700)

    def deploy(self, sha=NEW, fault=""):
        self.log.write_text("")
        result = subprocess.run(["bash", "docker/scripts/deploy-prod.sh", sha], cwd=self.root,
                                env=dict(os.environ, PATH=f"{self.root}/bin:{os.environ['PATH']}",
                                         FAULT=fault, OLD=OLD, NEW=NEW),
                                capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode == 0, not fault, result.stdout + result.stderr)
        self.last_stderr = result.stderr
        return self.log.read_text()

    def test_switch_and_replay(self):
        log = self.deploy()
        phases = ["pull ghcr.io/owner/agelto/postgres:", "stop scheduler", "stop horizon horizon-prepare",
                  "migrate --force", "180 app-green", "180 scheduler", "exec -T app-green php artisan process:daemon project --health",
                  "ingress app-green"]
        offsets = [log.index(phase) for phase in phases]
        self.assertEqual(sorted(offsets), offsets)
        self.assertEqual((self.current / "sha").read_text().strip(), NEW)
        self.assertEqual((self.current / "previous").read_text().strip(), OLD)
        self.assertNotRegex(self.deploy(), r" stop | migrate | up | pull ")
        self.deploy(OLD)
        self.assertEqual(self.current.readlink(), Path("app"))

    def test_failure_restores_old_release_and_reports_failure(self):
        for fault in ("kill", "migration", "health", "daemon", "ingress"):
            with self.subTest(fault=fault):
                log = self.deploy(fault=fault)
                self.assertEqual((self.current / "sha").read_text().strip(), OLD)
                self.assertIn("Restored", self.last_stderr)
                self.assertIn("ingress app", log)
                self.assertRegex(log, OLD + r" compose .* up .* scheduler ")
                self.assertNotIn("migrate:rollback", log)
                if fault == "kill":
                    self.assertNotIn("migrate --force", log)
                if fault == "migration":
                    self.assertNotRegex(log, NEW + r" compose .* up ")
                if fault == "ingress":
                    self.assertIn("ingress app-green", log)

    def test_reject_before_drain(self):
        self.assertFalse(self.deploy("latest", "invalid"))
        self.assertNotIn(" stop ", self.deploy(fault="pull"))
        with (self.state / "lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.assertFalse(self.deploy(fault="locked"))


if __name__ == "__main__":
    unittest.main()
