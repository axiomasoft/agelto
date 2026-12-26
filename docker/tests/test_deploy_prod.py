"""Run the actual promotion and rollback scripts without a daemon, database or credentials."""
import fcntl
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import time
import unittest


OLD, NEW = "a" * 40, "b" * 40

DOCKER = r'''#!/usr/bin/env bash
set -eu
echo "$IMAGE_TAG $*" >> calls
if [[ $IMAGE_TAG == "$OLD" && -L local/cd/current ]]; then
    case "$FAULT:$*" in
        rollback-drain:*" stop scheduler "*|rollback-horizon:*" stop horizon horizon-prepare"|\
        rollback-app:*"180 app"|rollback-workers:*"180 scheduler "*|\
        rollback-health:*" ps -q postgres"|rollback-stop:*" stop app-green") exit 42 ;;
    esac
fi
case "$*" in
    "ps -a -q --filter label=com.docker.compose.project=agelto_prod --filter label=com.docker.compose.service=agelto-supervisor")
        if [[ $FAULT == supervisor ]]; then echo container; fi
        if [[ $FAULT == inspect ]]; then exit 1; fi ;;
    "ps -a -q --filter name=^/agelto-supervisor$")
        if [[ $FAULT == named-supervisor ]]; then echo container; fi ;;
    *"config --environment")
        echo IMAGE_REGISTRY=ghcr.io/owner
        echo APP_URL=https://example.test
        echo AGELTO_DOCUMENTS_DEPLOY="${TEST_DOCUMENTS:-false}"
        echo DB_DATABASE="${TEST_DB:-agelto}" ;;
    *" ps -aq horizon")
        if [[ $FAULT != missing ]]; then echo horizon; fi ;;
    *" ps -q "*|*" ps -aq "*) echo "${!#}" ;;
    *" stop horizon horizon-prepare")
        if [[ $FAULT == disconnect && $IMAGE_TAG == "$NEW" ]]; then
            touch draining
            until [[ -f resume ]]; do
                if (( SECONDS > 10 )); then exit 1; fi
                sleep 0.02
            done
            echo 'drain completed'
        fi ;;
    "inspect -f "*ExitCode*)
        if [[ ${!#} == horizon ]]; then echo "$DRAIN_RESULT"; else echo "exited 0"; fi ;;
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
    *" migrate --database=intel "*) [[ $FAULT != intel ]] ;;
    *" intel:partitions:ensure") [[ $FAULT != partitions ]] ;;
    *" migrate --force")
        if [[ $FAULT == migration || $FAULT == disconnect || $FAULT == rollback-* ]]; then exit 124; fi ;;
    *" process:daemon feed --health") [[ $FAULT != daemon || $IMAGE_TAG != "$NEW" ]] ;;
esac
'''

CURL = r'''#!/usr/bin/env bash
set -eu
slot=app
if [[ -f local/cd/current/green ]]; then slot=app-green; fi
echo "ingress $slot" >> calls
if [[ $FAULT == ingress && $slot == app-green ]]; then exit 22; fi
if [[ $FAULT == rollback-ingress && -L local/cd/current ]]; then exit 22; fi
printf 'HTTP/2 200\r\nX-Agelto-Slot: %s\r\n' "$slot"
'''


class ProductionObservability(unittest.TestCase):
    def test_documents_overlay_is_separate_and_prepare_uses_its_own_secret(self):
        env = dict(os.environ, IMAGE_TAG=NEW, APP_URL="https://example.test", ADMIN_EMAIL="ops@example.test",
                   DB_DATABASE="test", DB_USERNAME="test", INTEL_PREPARE_DB_USERNAME="prepare_writer",
                   AGELTO_DOCUMENTS_DEPLOY="true")
        for key in ("MAX_DOWNLOADED", "MAX_PENDING_PREPARED", "DOWNLOAD_STOP_BYTES", "PREPARE_STOP_BYTES",
                    "MIN_FREE_BYTES", "MIN_FREE_INODES", "MIN_FREE_PERCENT", "RESUME_BYTES", "RESUME_INODES",
                    "RESERVATION_INODES", "RASTER_BATCH_BYTES"):
            env["DOCUMENTS_" + key] = "10"
        args = ["docker", "compose", "--env-file", "/dev/null", "-f", "docker-compose.prod.yml",
                "-f", "docker/compose.cd.yml"]
        settings = subprocess.check_output(args + ["config", "--environment"], env=env, text=True)
        self.assertIn("AGELTO_DOCUMENTS_DEPLOY=true", settings.splitlines())
        model = subprocess.check_output(args + ["-f", "docker/compose.documents.yml", "config", "--format", "json"], env=env)
        services = json.loads(model)["services"]
        for name in ("app", "app-green", "scheduler", "horizon", "horizon-prepare", "process-relay",
                     "process-reconciler", "process-feeder", "process-projector"):
            service = services[name]
            cfg = service["environment"]
            self.assertEqual(cfg["INTEL_IR_ENABLED"], "true")
            self.assertEqual(cfg["DOCUMENTS_GUARD_DISK"], "true")
            self.assertEqual(cfg["BLOB_RETENTION_ENABLED"], "false")
            self.assertNotEqual(cfg["INTEL_DB_DATABASE"], cfg["DB_DATABASE"])
            self.assertTrue(any(v["target"] == cfg["DOCUMENTS_S3_VOLUME"] and v["read_only"]
                                for v in service["volumes"]))
            secrets = {s["source"] for s in service["secrets"]}
            if name == "horizon-prepare":
                self.assertEqual(cfg["INTEL_DB_USERNAME"], "prepare_writer")
                self.assertIn("prepare_intel_db_password", secrets)
                self.assertTrue(secrets.isdisjoint({"intel_db_password", "proxyma_wire_digest_key", "app_key"}))
            else:
                self.assertIn("intel_db_password", secrets)

    def test_release_and_safe_defaults_for_both_slots_and_workers(self):
        for sha in (NEW, OLD):
            env = dict(os.environ, IMAGE_TAG=sha, APP_URL="https://example.test",
                       ADMIN_EMAIL="ops@example.test", DB_DATABASE="test", DB_USERNAME="test",
                       PULSE_ENABLED="true", SENTRY_SEND_DEFAULT_PII="true", LOG_CHANNEL="json")
            model = subprocess.check_output([
                "docker", "compose", "--env-file", "/dev/null", "--profile", "*",
                "-f", "docker-compose.prod.yml", "-f", "docker/compose.cd.yml",
                "config", "--format", "json",
            ], env=env)
            services = json.loads(model)["services"]
            for name in ("app", "app-green", "doctor", "scheduler", "horizon", "horizon-prepare",
                         "process-relay", "process-reconciler", "process-feeder", "process-projector"):
                with self.subTest(service=name, sha=sha):
                    service = services[name]
                    settings = service["environment"]
                    self.assertEqual(settings["APP_RELEASE"], sha)
                    self.assertTrue(service["image"].endswith(":" + sha))
                    self.assertEqual(settings["PULSE_ENABLED"], "false")
                    self.assertEqual(settings["SENTRY_SEND_DEFAULT_PII"], "false")
                    self.assertEqual(settings["SENTRY_ENABLE_LOGS"], "false")
                    self.assertFalse(settings.get("SENTRY_DSN"))
                    self.assertFalse(settings.get("SENTRY_LARAVEL_DSN"))
                    self.assertEqual(settings["LOG_CHANNEL"], "json_stderr")
                    self.assertEqual(service["logging"]["driver"], "json-file")
                    self.assertRegex(service["logging"]["options"]["max-size"], r"^[1-9]\d*[kmg]$")
                    self.assertGreater(int(service["logging"]["options"]["max-file"]), 0)


class Deployment(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.state = self.root / "local/cd"
        self.state.mkdir(parents=True)
        self.current = self.state / "current"
        self.log = self.root / "calls"
        self.deploy_log = self.state / f"deploy-{NEW}.log"
        self.status = self.state / f"deploy-{NEW}.status"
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

    def environment(self, fault, drain_result="exited 0"):
        return dict(os.environ, PATH=f"{self.root}/bin:{os.environ['PATH']}",
                    FAULT=fault, OLD=OLD, NEW=NEW, DRAIN_RESULT=drain_result)

    def deploy(self, sha=NEW, fault="", drain_result="exited 0"):
        self.log.write_text("")
        result = subprocess.run(["bash", "docker/scripts/deploy-prod.sh", sha], cwd=self.root,
                                env=self.environment(fault, drain_result),
                                capture_output=True, text=True, timeout=15)
        self.output = result.stdout + result.stderr
        expected = 124 if fault == "migration" else int(bool(fault))
        self.assertEqual(result.returncode, expected, self.output)
        if fault not in ("invalid", "locked"):
            self.assertEqual((self.state / f"deploy-{sha}.status").read_text(), f"{expected}\n")
            self.assertEqual(result.stdout, (self.state / f"deploy-{sha}.log").read_text())
        return self.log.read_text()

    def test_documents_migrates_separately_and_recovers_before_workers(self):
        from unittest.mock import patch
        with patch.dict(os.environ, TEST_DOCUMENTS="true"):
            for failure in ("intel", "partitions"):
                log = self.deploy(fault=failure)
                self.assertIn("Restored " + OLD, self.output)
                self.assertNotIn("180 app-green", log)
            log = self.deploy()
            self.assertIn("-f docker/compose.documents.yml", log)
            phases = ["migrate --force", "migrate --database=intel --path=database/migrations/intel --force",
                      "intel:partitions:ensure", "settings:clear-cache", "180 app-green"]
            offsets = [log.index(phase) for phase in phases]
            self.assertEqual(sorted(offsets), offsets)

    def test_switch_and_replay(self):
        log = self.deploy(drain_result="exited 143")
        phases = ["pull ghcr.io/owner/agelto/postgres:", "stop scheduler", "stop horizon horizon-prepare",
                  "migrate --force", "settings:clear-cache", "180 app-green", "180 scheduler",
                  "exec -T app-green php artisan process:daemon project --health",
                  "ingress app-green"]
        offsets = [log.index(phase) for phase in phases]
        self.assertEqual(sorted(offsets), offsets)
        self.assertIn("-e PGOPTIONS=-c lock_timeout=10s -c statement_timeout=300000 "
                      "app timeout 900 php artisan migrate --force", log)
        self.assertEqual((self.current / "sha").read_text().strip(), NEW)
        self.assertEqual((self.current / "previous").read_text().strip(), OLD)
        self.assertNotRegex(self.deploy(), r" stop | migrate | up | pull ")
        self.deploy(OLD)
        self.assertEqual(self.current.readlink(), Path("app"))

    def test_failure_restores_old_release_and_reports_failure(self):
        for fault in ("migration", "health", "daemon", "ingress"):
            with self.subTest(fault=fault):
                log = self.deploy(fault=fault)
                self.assertEqual((self.current / "sha").read_text().strip(), OLD)
                self.assertIn("Restored", self.output)
                self.assertIn("ingress app", log)
                self.assertRegex(log, OLD + r" compose .* settings:clear-cache")
                self.assertLess(log.rindex("settings:clear-cache"), log.rindex("180 scheduler"))
                self.assertRegex(log, OLD + r" compose .* up .* scheduler ")
                self.assertNotIn("migrate:rollback", log)
                if fault == "migration":
                    self.assertNotRegex(log, NEW + r" compose .* up ")
                if fault == "ingress":
                    self.assertIn("ingress app-green", log)

    def test_reject_unclean_drain(self):
        for result in ("exited 1", "exited 137", "exited 255", "running 0", "missing container"):
            with self.subTest(result=result):
                log = self.deploy(fault="missing" if result == "missing container" else "drain",
                                  drain_result=result)
                self.assertNotIn("migrate --force", log)
                self.assertIn(f"horizon did not drain: {result}", self.output)
                self.assertIn(f"Restored {OLD}", self.output)

    def test_rollback_reports_failed_step(self):
        for fault, step in (("drain", "drain workers"), ("horizon", "drain workers"),
                            ("app", "start app"), ("workers", "start workers"),
                            ("health", "health app"), ("ingress", "ingress app"),
                            ("stop", "stop app-green")):
            with self.subTest(fault=fault):
                self.deploy(fault=f"rollback-{fault}")
                self.assertIn(f"ROLLBACK FAILED: {step}", self.output)
                self.assertNotIn("Restored", self.output)

    def test_rollback_reports_failed_slot_selection(self):
        self.deploy(OLD)
        (self.state / "next").mkdir()
        self.deploy(fault="rollback-select")
        self.assertIn("ROLLBACK FAILED: select app", self.output)
        self.assertNotIn("Restored", self.output)

    def test_disconnect_during_drain_preserves_lock_and_rollback(self):
        self.status.write_text("0\n")
        self.deploy_log.write_text("stale log\n")
        with subprocess.Popen(["bash", "docker/scripts/deploy-prod.sh", NEW], cwd=self.root,
                              env=self.environment("disconnect"), start_new_session=True,
                              stdout=subprocess.PIPE, stderr=subprocess.STDOUT) as reader:
            try:
                self.wait_for(self.root / "draining")
                os.killpg(reader.pid, signal.SIGHUP)
                reader.communicate(timeout=3)
                self.assertEqual(reader.returncode, -signal.SIGHUP)
                self.assertFalse(self.status.exists())
                with (self.state / "lock").open("r") as lock:
                    with self.assertRaises(BlockingIOError):
                        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            finally:
                (self.root / "resume").touch()
        self.wait_for(self.status)
        self.assertEqual(self.status.read_text(), "124\n")
        output = self.deploy_log.read_text()
        self.assertNotIn("stale log", output)
        self.assertIn("drain completed", output)
        self.assertIn(f"Restored {OLD}", output)
        self.assertRegex(self.log.read_text(), OLD + r" compose .* up .* scheduler ")

    def wait_for(self, path):
        deadline = time.monotonic() + 5
        while not path.exists():
            self.assertLess(time.monotonic(), deadline, f"Timed out waiting for {path}")
            time.sleep(0.02)

    def test_reject_before_drain(self):
        self.assertFalse(self.deploy("latest", "invalid"))
        self.assertNotIn(" stop ", self.deploy(fault="pull"))
        for fault in ("supervisor", "named-supervisor", "inspect"):
            with self.subTest(fault=fault):
                self.assertNotRegex(self.deploy(fault=fault), r" stop | migrate | up | pull ")
                self.assertIn("agelto-supervisor", self.output)
        with (self.state / "lock").open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.assertFalse(self.deploy(fault="locked"))


if __name__ == "__main__":
    unittest.main()
