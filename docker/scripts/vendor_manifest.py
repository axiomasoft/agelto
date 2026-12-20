#!/usr/bin/env python3
"""Strict manifest shared by vendor sync, deployment and the isolated rig."""
import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
from dataclasses import dataclass
from enum import Enum


class VersionPolicy(Enum):
    """How a vendor repository versions the packages it ships."""
    DEV_MAIN = "dev-main"
    SEMVER = "semver"


@dataclass(frozen=True)
class VendorRepository:
    """Allowlisted repository: its GitHub path and the exact package set it must ship."""
    path: str
    packages: dict[str, str]
    version_policy: VersionPolicy
    # Direct packages are required by composer.json; the rest arrive transitively.
    direct: bool


CATALOGUE = {
    "azguard": VendorRepository(
        "axiomasoft/azguard",
        {"packages/core": "axiomasoft/azguard", "packages/filament": "axiomasoft/azguard-filament"},
        VersionPolicy.DEV_MAIN, direct=True),
    "proxyma": VendorRepository(
        "axiomasoft/proxyma",
        {"packages/core": "axiomasoft/proxyma-core", "packages/filament": "axiomasoft/proxyma-filament"},
        VersionPolicy.SEMVER, direct=True),
    "controllm": VendorRepository(
        "axiomasoft/controllm",
        {
            "packages/core": "axiomasoft/controllm-core",
            "packages/filament": "axiomasoft/controllm-filament",
            "packages/proxyma-bridge": "axiomasoft/controllm-proxyma-bridge",
        },
        VersionPolicy.SEMVER, direct=True),
    "browsehub": VendorRepository(
        "axiomasoft/browsehub",
        {
            "packages/core": "axiomasoft/browsehub-core",
            "packages/filament": "axiomasoft/browsehub-filament",
            "packages/proxyma-bridge": "axiomasoft/browsehub-proxyma-bridge",
        },
        VersionPolicy.SEMVER, direct=True),
    "packman": VendorRepository(
        "axiomasoft/packman",
        {"packages/core": "axiomasoft/packman", "packages/schema": "axiomasoft/packman-schema",
         "packages/plugins": "axiomasoft/packman-plugins", "packages/panels": "axiomasoft/packman-panels",
         "packages/filament": "axiomasoft/packman-filament"},
        VersionPolicy.SEMVER, direct=False),
}
REPOSITORIES = {key: repository.path for key, repository in CATALOGUE.items()}
SEMVER = re.compile(
    r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)"
    r"(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)"
    r"(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?"
    r"(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?"
)


def require(condition, message):
    if not condition:
        raise ValueError(message)


def load(path):
    value = json.loads(Path(path).read_text())
    require(isinstance(value, dict) and type(value.get("version")) is int, "invalid manifest/version")
    if value.get("version") == 1:
        require(set(value) == {"version", "repository", "commit", "packages"}, "invalid v1 manifest")
        require(all(set(p) == {"name", "path"} for p in value["packages"]), "invalid v1 packages")
        rows = [{"key": "azguard", **{k: value[k] for k in ("repository", "commit")},
                 "packages": [{**p, "version": "dev-main"} for p in value["packages"]]}]
    else:
        require(set(value) == {"version", "repositories"} and type(value["version"]) is int
                and value["version"] == 2, "vendor manifest must be strict v1 or v2")
        rows = value["repositories"]
    require(isinstance(rows, list) and rows, "repositories must be nonempty")
    keys, names = set(), set()
    for row in rows:
        require(isinstance(row, dict) and set(row) == {"key", "repository", "commit", "packages"}, "invalid repository fields")
        key = row["key"]
        require(isinstance(key, str) and key in REPOSITORIES and key not in keys, "invalid/duplicate checkout key")
        keys.add(key)
        require(row["repository"] == {"host": "github.com", "path": REPOSITORIES[key]}, "repository is not allowlisted")
        require(isinstance(row["commit"], str) and re.fullmatch(r"[0-9a-f]{40}", row["commit"])
                and row["commit"] != "0" * 40, "commit must be full lowercase SHA")
        packages = row["packages"]
        require(isinstance(packages, list) and packages, "packages must be nonempty")
        paths = set()
        catalogue = CATALOGUE[key]
        for package in packages:
            require(isinstance(package, dict) and set(package) == {"name", "path", "version"}, "invalid package fields")
            name, subpath, version = (package[k] for k in ("name", "path", "version"))
            expected = catalogue.packages
            require(isinstance(subpath, str) and subpath in expected and name == expected[subpath]
                    and name not in names and subpath not in paths, "invalid/duplicate package or path traversal")
            require(isinstance(version, str)
                    and (SEMVER.fullmatch(version) is not None if catalogue.version_policy is VersionPolicy.SEMVER
                         else version == VersionPolicy.DEV_MAIN.value),
                    "invalid package version")
            paths.add(subpath)
            names.add(name)
        require(paths == set(catalogue.packages), "every catalogued package subpath is required")
        require(len({package["version"] for package in packages}) == 1, "repository packages must share one version")
    return rows


# Variables that point Git at a different repository or object store. Every vendor checkout is addressed by
# `git -C <checkout>` alone: an inherited GIT_DIR (for example from a Pest TIA recording home) would make the
# SHA, origin and cleanliness checks verify the wrong repository.
GIT_REPOSITORY_SELECTORS = frozenset({
    "GIT_DIR", "GIT_WORK_TREE", "GIT_INDEX_FILE", "GIT_COMMON_DIR", "GIT_OBJECT_DIRECTORY",
    "GIT_ALTERNATE_OBJECT_DIRECTORIES", "GIT_NAMESPACE", "GIT_PREFIX", "GIT_CEILING_DIRECTORIES",
})


def git_environment():
    return {name: value for name, value in os.environ.items() if name not in GIT_REPOSITORY_SELECTORS}


def git(root, *args, check=True, timeout=60):
    try:
        result = subprocess.run(
            ["git", "-C", str(root), *args],
            capture_output=True, text=True, env=git_environment(), timeout=timeout,
        )
    except subprocess.TimeoutExpired as exc:
        raise ValueError(f"vendor Git operation timed out ({' '.join(args)})") from exc
    detail = result.stderr.strip() or result.stdout.strip()
    require(
        not check or result.returncode == 0,
        f"vendor Git operation failed ({' '.join(args)}): {detail}" if detail else f"vendor Git operation failed ({' '.join(args)})",
    )
    return result


def origin_matches(origin, row):
    repo = row["repository"]["path"]
    return origin in {f"{prefix}{repo}{suffix}" for prefix in
                      ("https://github.com/", "git@github.com:", "ssh://git@github.com/") for suffix in ("", ".git")}


def safe_checkout(root, row):
    path = root / "local/vendors" / row["key"]
    require(all(not p.is_symlink() for p in (root / "local", path.parent, path)), "vendor path is a symlink")
    return path


def check_checkout(path, row, *, exact=True):
    require((path / ".git").is_dir() and not (path / ".git").is_symlink(), "vendor checkout is missing/unsafe")
    require(origin_matches(git(path, "config", "--get", "remote.origin.url").stdout.strip(), row), "vendor origin differs")
    require(not git(path, "status", "--porcelain", "--untracked-files=all").stdout.strip(), "vendor checkout is dirty")
    if not exact:
        return
    require(git(path, "rev-parse", "HEAD").stdout.strip() == row["commit"], "vendor SHA differs from manifest")
    for package in row["packages"]:
        folder = path / package["path"]
        require(not folder.is_symlink() and not folder.parent.is_symlink()
                and folder.resolve().is_relative_to(path.resolve()), "unsafe package path")
        file = folder / "composer.json"
        require(file.is_file() and not file.is_symlink(), "vendor package is missing")
        actual = json.loads(file.read_text())
        require(actual.get("name") == package["name"], "vendor package name differs")
        if row["key"] in {"proxyma", "controllm", "browsehub"} and package["path"] in {"packages/filament", "packages/proxyma-bridge"}:
            core_name = f"axiomasoft/{row['key']}-core"
            require(actual.get("require", {}).get(core_name) in {"self.version", package["version"]},
                    "UI/core versions must match")


def serialized(value):
    # Composer hashes raw composer.json + PHP serialize(path repository options).
    if isinstance(value, bool):
        return f"b:{int(value)};".encode()
    if isinstance(value, str):
        raw = value.encode()
        return f's:{len(raw)}:"'.encode() + raw + b'";'
    if isinstance(value, dict):
        return f"a:{len(value)}:{{".encode() + b"".join(serialized(k) + serialized(v) for k, v in value.items()) + b"}"
    raise ValueError("unsupported Composer option")


def package_files(checkout, row):
    """Read pinned blobs, never checkout-local secrets, symlinks or submodules."""
    argv = ["git", "-C", str(checkout), "ls-tree", "-rz", "--full-tree", row["commit"], "--",
            *[p["path"] for p in row["packages"]]]
    try:
        result = subprocess.run(argv, capture_output=True, env=git_environment(), timeout=60)
    except subprocess.TimeoutExpired as exc:
        raise ValueError("cannot read pinned package tree: git ls-tree timed out") from exc
    detail = result.stderr.decode("utf-8", "replace").strip()
    require(result.returncode == 0, f"cannot read pinned package tree: {detail}" if detail else "cannot read pinned package tree")
    entries = []
    for entry in filter(None, result.stdout.split(b"\0")):
        meta, name = entry.split(b"\t", 1)
        mode, kind, oid = meta.split()
        path = Path(name.decode())
        require(not path.is_absolute() and ".." not in path.parts, "unsafe package path")
        require(mode in {b"100644", b"100755"} and kind == b"blob", "package contains a symlink or special file")
        require(not any(part in {".git", "secrets", "credentials", "auth.json", "vendor", "node_modules"}
                        or part.startswith((".env", "id_rsa", "id_ed25519")) or part.endswith(".key")
                        for part in path.parts), "package contains a forbidden credential/build path")
        entries.append((name.decode(), oid))
    # git archive applies export-ignore/export-subst; snapshots must match raw pinned source.
    try:
        result = subprocess.run(
            ["git", "-C", str(checkout), "cat-file", "--batch"],
            input=b"".join(oid + b"\n" for _, oid in entries), capture_output=True,
            env=git_environment(), timeout=60,
        )
    except subprocess.TimeoutExpired as exc:
        raise ValueError("cannot read pinned package blobs: git cat-file timed out") from exc
    detail = result.stderr.decode("utf-8", "replace").strip()
    require(result.returncode == 0, f"cannot read pinned package blobs: {detail}" if detail else "cannot read pinned package blobs")
    stream, files = io.BytesIO(result.stdout), {}
    for name, oid in entries:
        header = stream.readline().split()
        require(len(header) == 3 and header[:2] == [oid, b"blob"] and header[2].isdigit(), "invalid pinned blob header")
        size = int(header[2])
        files[name] = stream.read(size)
        require(len(files[name]) == size and stream.read(1) == b"\n", "incomplete pinned blob")
    require(all(p["path"] + "/composer.json" in files for p in row["packages"]), "pinned package manifest is missing")
    return files


def package_hashes(files, row):
    return {p["path"]: hashlib.sha256(b"".join(name.encode() + b"\0" + files[name] + b"\0"
            for name in sorted(files) if name.startswith(p["path"] + "/"))).hexdigest() for p in row["packages"]}


def composer_contract(root, rows):
    composer = json.loads((root / "composer.json").read_text())
    lock = json.loads((root / "composer.lock").read_text())
    locked = lock["packages"] + lock.get("packages-dev", [])
    for row in rows:
        pinned = package_files(root / "local/vendors" / row["key"], row)
        for package in row["packages"]:
            url = f"local/vendors/{row['key']}/{package['path']}"
            repos = [r for r in composer.get("repositories", []) if r.get("url") == url]
            require(len(repos) == 1 and repos[0].get("type") == "path", "missing/duplicate Composer path repository")
            options = repos[0].get("options", {})
            require(options.get("symlink") is False and options.get("versions", {}).get(package["name"]) == package["version"], "Composer must copy the pinned version")
            requirement = composer["require"].get(package["name"])
            require(requirement == package["version"] if CATALOGUE[row["key"]].direct else requirement is None,
                    "Composer requirement differs")
            records = [p for p in locked if p["name"] == package["name"]]
            require(len(records) == 1, "missing/duplicate locked package")
            record = records[0]
            require(record["version"] == package["version"] and record.get("dist", {}).get("url") == url
                    and record["dist"].get("type") == "path" and record.get("transport-options", {}).get("symlink") is False, "Composer lock differs")
            raw = pinned[package["path"] + "/composer.json"]
            reference = options.get("reference", "auto")
            require(reference in {"auto", "config"}, "Composer reference must bind source")
            nested_git = root / "local/vendors" / row["key"] / package["path"] / ".git"
            expected = (row["commit"] if reference == "auto" and nested_git.is_dir()
                        else hashlib.sha1(raw + serialized({**options, "relative": True})).hexdigest())
            require(record["dist"].get("reference") == expected, "Composer reference differs from pinned source")


def composer_command():
    composer = shutil.which("composer")
    require(composer is not None, "Composer executable is required")
    requested = os.environ.get("AGELTO_PHP_BINARY")
    for candidate in ([requested] if requested else ["php8.6", "php"]):
        php = shutil.which(candidate)
        if php is None:
            continue
        try:
            result = subprocess.run([php, "-r", "echo PHP_VERSION_ID;"], capture_output=True, text=True, timeout=15)
        except subprocess.TimeoutExpired:
            continue
        version = result.stdout.strip()
        # composer.json requires PHP ^8.6; the runtime images ship exactly that line.
        if result.returncode == 0 and version.isdecimal() and 80600 <= int(version) < 90000:
            return [php, composer]
    raise ValueError("Composer checks require PHP >=8.6 <9; install it or set AGELTO_PHP_BINARY")


def run_composer_checks(root):
    command = composer_command()
    # Same narrow upper-bound waiver as docker/php/Dockerfile (mpdf caps php at ~8.5.0).
    environment = {**os.environ, "COMPOSER_IGNORE_PLATFORM_REQ": "php+"}
    container_command = [
        "docker", "compose", "-p", "agelto_core_test",
        "-f", str(Path(root) / "docker/compose.core-test.yml"),
        "exec", "-T", "-e", "COMPOSER_IGNORE_PLATFORM_REQ=php+",
        "-e", "COMPOSER_DISABLE_NETWORK=1", "app", "php", "/usr/bin/composer",
    ]

    def execute(argv):
        try:
            return subprocess.run(
                argv, cwd=root, env=environment, capture_output=True, text=True, timeout=180,
            )
        except subprocess.TimeoutExpired as exc:
            raise ValueError(f"Composer check timed out ({' '.join(argv[2:])})") from exc

    for arguments in (["validate", "--no-check-all", "--strict"],
                      ["install", "--dry-run", "--no-dev", "--no-scripts", "--no-interaction", "--no-progress", "--prefer-dist"]):
        result = execute([*command, *arguments])
        if result.returncode != 0:
            output = f"{result.stdout}\n{result.stderr}"
            # Herd and other host PHP distributions can provide PHP 8.6 without the
            # extensions present in the application image. Keep every Composer
            # extension check enabled by retrying in the isolated runtime, rather
            # than adding --ignore-platform-req flags to the host invocation.
            if re.search(r"requires ext-[A-Za-z0-9_]+ .*missing|ext-[A-Za-z0-9_]+ \* -> it is missing", output):
                require((Path(root) / "docker/compose.core-test.yml").is_file(),
                        "Composer check needs the isolated PHP runtime, but its Compose file is missing")
                container_result = execute([*container_command, *arguments])
                if container_result.returncode == 0:
                    continue
                output = f"{container_result.stdout}\n{container_result.stderr}"
            detail = " ".join(output.split())
            require(False, f"Composer check failed: {detail}" if detail else "Composer check failed")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--root", type=Path, default=Path(__file__).resolve().parents[2])
    parser.add_argument("--rows", action="store_true")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--composer-check", action="store_true")
    args = parser.parse_args()
    rows = load(args.root / "docker/private-vendors.lock.json")
    if args.rows:
        for row in rows:
            print(row["key"], row["repository"]["path"], row["commit"], sep="\t")
        return
    # Preflight every existing checkout before any fetch/checkout.
    for row in rows:
        path = safe_checkout(args.root, row)
        if args.check or path.exists():
            check_checkout(path, row, exact=args.check)
    for row in rows:
        path = safe_checkout(args.root, row)
        if not args.check:
            if not path.exists():
                path.parent.mkdir(parents=True, exist_ok=True)
                try:
                    result = subprocess.run(
                        ["git", "clone", "--no-checkout", f"https://github.com/{row['repository']['path']}.git", str(path)],
                        capture_output=True, env=git_environment(), timeout=180,
                    )
                except subprocess.TimeoutExpired as exc:
                    raise ValueError(f"vendor clone timed out for {row['key']}") from exc
                detail = result.stderr.decode("utf-8", "replace").strip()
                require(result.returncode == 0, f"vendor clone failed: {detail}" if detail else "vendor clone failed")
            if git(path, "cat-file", "-e", row["commit"] + "^{commit}", check=False).returncode:
                git(path, "fetch", "--quiet", "--no-tags", "origin", row["commit"], timeout=180)
            git(path, "checkout", "--detach", row["commit"])
            check_checkout(path, row)
        print(f"Vendor {row['key']} verified at {row['commit']}")
    if args.composer_check:
        composer_contract(args.root, rows)
        run_composer_checks(args.root)


if __name__ == "__main__":
    try:
        main()
    except (ValueError, OSError, KeyError, TypeError) as error:
        print(f"Vendor validation failed: {error}", file=sys.stderr)
        sys.exit(1)
