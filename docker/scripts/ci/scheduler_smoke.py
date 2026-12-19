"""Run inside the shipped app without mounting the checkout or loading production secrets."""
import json
import os
from pathlib import Path
import subprocess


def command(service, tag):
    image = f"agelto/app:{tag}"
    if service["image"] != image:
        raise ValueError("unexpected scheduler image")
    # The production secrets entrypoint drops privileges to www-data. When bypassing it,
    # use the worker cache ownership and verify it against the image's passwd database.
    cache, = (item for item in service["tmpfs"] if item.startswith(service["working_dir"] + "/bootstrap/cache:"))
    opts = dict(part.split("=", 1) for part in cache.split(":")[1].split(",") if "=" in part)
    user = service.get("user") or f"{opts['uid']}:{opts['gid']}"
    args = ["docker", "run", "--rm", "--pull", "never", "-i", "--network", "none", "--user", user, "-w", service["working_dir"]]
    if service.get("read_only"):
        args.append("--read-only")
    for field in ("tmpfs", "security_opt", "cap_drop", "cap_add", "pids_limit", "mem_limit", "cpus"):
        flag = "memory" if field == "mem_limit" else field.replace("_", "-")
        values = service.get(field, [])
        for value in values if isinstance(values, list) else [values]:
            args.extend(["--" + flag, str(value)])
    return args + ["--entrypoint", "php", image]


if __name__ == "__main__":
    config = subprocess.check_output(["docker", "compose", "--env-file", ".env.example", "--env-file",
                                      ".env.docker.production.example", "-f", "docker-compose.prod.yml",
                                      "config", "--format", "json"])
    scheduler = json.loads(config)["services"]["scheduler"]
    subprocess.run(command(scheduler, os.environ["IMAGE_TAG"]), check=True,
                   input=Path("docker/tests/scheduler-smoke.php").read_bytes())
