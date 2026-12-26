"""Render the production-like local stack without creating containers or using workstation secrets."""

import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
CONSUMERS = ("app", "horizon", "horizon-prepare", "process-relay", "process-feeder",
             "process-projector", "process-reconciler", "scheduler")


class LocalStackTest(unittest.TestCase):
    def setUp(self):
        area = tempfile.TemporaryDirectory()
        self.addCleanup(area.cleanup)
        self.root = Path(area.name)
        for file in ("docker-compose.prod.yml", "docker/compose.local.yml", "docker/instances/dev.yml",
                     "scripts/ops/local-stack", "scripts/ops/eis-local"):
            (self.root / file).parent.mkdir(parents=True, exist_ok=True)
            shutil.copy(ROOT / file, self.root / file)
        for instance in ("trial", "dev", "prod", "core_test"):
            folder = self.root / "local" / instance
            folder.mkdir(parents=True)
            settings = dict(IMAGE_TAG="local-test", DB_USERNAME="worker", DB_DATABASE="trial_db",
                            INTEL_PREPARE_DB_USERNAME="prepare", APP_URL="http://127.0.0.1:8080",
                            ADMIN_EMAIL="ops@example.invalid")
            for key in ("MAX_DOWNLOADED", "MAX_PENDING_PREPARED", "DOWNLOAD_STOP_BYTES", "PREPARE_STOP_BYTES",
                        "MIN_FREE_BYTES", "MIN_FREE_INODES", "MIN_FREE_PERCENT", "RESUME_BYTES", "RESUME_INODES",
                        "RESERVATION_INODES", "RASTER_BATCH_BYTES"):
                settings["DOCUMENTS_" + key] = "10"
            (folder / ".env").write_text("".join(f"{k}={v}\n" for k, v in settings.items()))

    def render(self, name, wrapper="local-stack"):
        env = dict(os.environ, AGELTO_INSTANCE=name, PG_VOLUME_NAME="foreign", DB_DATABASE="foreign",
                   INTEL_DB_HOST="foreign", DOCUMENTS_MIN_FREE_BYTES="0", MINIO_BUCKET="foreign",
                   COMPOSE_PROJECT_NAME="foreign", IMAGE_TAG="foreign", EIS_LISTING_TRANSPORT="foreign")
        return json.loads(subprocess.check_output([self.root / "scripts/ops" / wrapper, "config", "--format", "json"],
                                                 cwd=self.root, env=env, stderr=subprocess.PIPE))

    def test_plain_and_mixed_instances(self):
        plain = self.render("trial")
        self.assertNotIn("eis", json.dumps(plain["services"]).lower())
        (self.root / "docker/instances/trial.yml").write_text(
            "services:\n" + "".join(f"  {s}:\n    environment:\n      ALPHA_TRANSPORT: api\n"
                                    "      BETA_TRANSPORT: browser\n" for s in CONSUMERS))
        mixed = self.render("trial")
        self.assertEqual(plain["volumes"], mixed["volumes"])
        self.assertEqual(mixed["name"], "agelto_trial")
        self.assertEqual(mixed["volumes"]["pgsql_data"]["name"], "agelto_trial_pgsql_data")
        for service in CONSUMERS:
            component = mixed["services"][service]
            self.assertTrue(component["image"].endswith(":local-test"))
            env = component["environment"]
            self.assertEqual((env["ALPHA_TRANSPORT"], env["BETA_TRANSPORT"]), ("api", "browser"))
            self.assertEqual(env["DB_DATABASE"], "trial_db")
            self.assertEqual(env["DOCUMENTS_GUARD_DISK"], "true")
            self.assertEqual(env["DOCUMENTS_S3_VOLUME"], "/run/trial-s3-capacity")
            for flag in ("AGENTHUB_ENABLED", "BLOB_RETENTION_ENABLED", "DOCUMENT_REPRESENTATION_GC_ENABLED"):
                self.assertEqual(env[flag], "false")
        prepare = mixed["services"]["horizon-prepare"]
        self.assertEqual(prepare["environment"]["INTEL_DB_USERNAME"], "prepare")
        self.assertEqual({secret["source"] for secret in prepare["secrets"]},
                         {"prepare_" + key for key in ("app_key", "db_password", "redis_password",
                                                       "minio_app_password", "intel_db_password")})

    def test_existing_installation(self):
        legacy = self.render("trial", "eis-local")
        self.assertEqual(legacy, self.render("dev"))
        self.assertEqual(legacy["name"], "agelto_dev")
        self.assertEqual(legacy["volumes"]["pgsql_data"]["name"], "agelto_dev_pgsql_data")
        for service in CONSUMERS:
            env = legacy["services"][service]["environment"]
            self.assertEqual(env["EIS_LISTING_TRANSPORT"], "desktop_browser")
            self.assertEqual(env["EIS_DETAIL_TRANSPORT"], "desktop_browser")
        self.assertEqual(legacy["services"]["postgres"]["secrets"][0]["source"], "local_postgres_password")
        prod = self.render("prod")
        self.assertEqual(prod["name"], "agelto_prod")
        self.assertEqual(prod["volumes"]["pgsql_data"]["name"], "agelto_prod_pgsql_data")
        self.assertEqual(prod["services"]["postgres"]["secrets"][0]["source"], "local_postgres_password")

    def test_isolate_inherited_limits_endpoints_and_volume_overrides(self):
        with (self.root / "local/trial/.env").open("a") as env:
            env.write("PG_VOLUME_NAME=other_database\n")
        config = self.render("trial")
        self.assertEqual(config["volumes"]["pgsql_data"]["name"], "agelto_trial_pgsql_data")
        for service in CONSUMERS:
            env = config["services"][service]["environment"]
            self.assertEqual(env["INTEL_DB_HOST"], "postgres")
            self.assertEqual(env["DOCUMENTS_MIN_FREE_BYTES"], "10")
            self.assertNotIn("foreign", env.values())

    def test_refuses_unknown_or_reserved_instances(self):
        for name in ("", "absent", "../trial", "core_test"):
            with self.subTest(name=name), self.assertRaises(subprocess.CalledProcessError):
                self.render(name)


if __name__ == "__main__":
    unittest.main()
