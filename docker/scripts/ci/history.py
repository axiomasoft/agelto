"""Check protected inputs against the base tree, independently of regenerated manifests."""
import hashlib
import json
import os
from pathlib import Path
import subprocess

from plan import changed

BASELINE = Path("scripts/sql-boundary-baseline.json")
INITIAL = "470baa98af3b84674511a25f8d73b3cd41aa1714ab4e73e1e04dde531d8d19a0"


def check(previous, current, removed):
    if removed:
        raise ValueError(f"Published migrations removed or renamed: {sorted(removed)}")
    for path, entry in current.items():
        old = previous.get(path, {})
        if any(old.get(field) != entry[field] for field in ("owner", "expires")):
            raise ValueError(f"New SQL baseline path or changed metadata: {path}")
        for rule, hashes in entry["sites"].items():
            for digest, count in hashes.items():
                limit = old["sites"].get(rule, {}).get(digest, 0)
                if type(count) is not int or not 0 < count <= limit:
                    raise ValueError(f"SQL baseline increased: {path} {rule} {digest}")


def main():
    base = os.environ.get("BASE_SHA")
    if changed(base) is None:
        # A dispatch has no before SHA. Never treat a missing base as an empty inventory.
        base = subprocess.check_output(["git", "rev-parse", "--verify", "HEAD^"], text=True).strip()
    tracked = subprocess.check_output(["git", "ls-tree", "-r", "--name-only", base, "--",
                                       "database/migrations", str(BASELINE)], text=True).splitlines()
    removed = {path for path in tracked if path.endswith(".php") and not Path(path).is_file()}
    if str(BASELINE) in tracked:
        previous = json.loads(subprocess.check_output(["git", "show", f"{base}:{BASELINE}"]))
    else:
        if hashlib.sha256(BASELINE.read_bytes()).hexdigest() != INITIAL:
            raise ValueError("Unexpected initial SQL baseline")
        previous = json.loads(BASELINE.read_bytes())
    check(previous, json.loads(BASELINE.read_bytes()), removed)


if __name__ == "__main__":
    main()
