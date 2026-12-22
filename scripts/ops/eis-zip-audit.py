"""Cross-check ZIP bytes against eis-document-ledger.sql without extracting to disk.

Use a private ledger CSV (optionally gzipped). Feed stdin with repeated
ASCII lines '<parent version> <bytes>\\n' immediately followed by that many
original bytes. Empty or incomplete samples fail. Only version numbers and
aggregate counts are printed. Run offline with resource limits.
"""

import collections
import csv
import gzip
import hashlib
import io
import json
import sys
import zipfile


def members(data, encoding):
    with zipfile.ZipFile(io.BytesIO(data), metadata_encoding=encoding) as archive:
        files = [entry for entry in archive.infolist() if not entry.is_dir()]
        total = sum(entry.file_size for entry in files)
        if not files or len(files) > 200 or total > min(500 * 1024**2, 100 * len(data)):
            raise ValueError("archive limit")
        for entry in files:
            if entry.file_size > min(100 * 1024**2, 100 * entry.compress_size):
                raise ValueError("entry limit")
            path = entry.filename.replace(chr(92), "/")
            with archive.open(entry) as stream:
                digest = hashlib.file_digest(stream, "sha256").hexdigest()
            yield (path, digest), entry.file_size


def main(ledger, encoding="cp866"):
    parents = {}
    children = collections.defaultdict(collections.Counter)
    opener = gzip.open if ledger.endswith(".gz") else open
    with opener(ledger, "rt", encoding="utf-8", newline="") as stream:
        seen = set()
        for row in csv.DictReader(stream):
            if row["removed_at"] or row["link_removed"] or not row["version"]:
                continue
            version = int(row["version"])
            if version in seen:
                continue
            seen.add(version)
            if row["status"] == "expanded":
                parents[version] = (row["sha256"], int(row["size_bytes"]))
            if row["parent_version_id"]:
                key = (row["normalized_entry_path"], row["sha256"])
                children[int(row["parent_version_id"])][key] += 1

    totals = collections.Counter()
    checked = set()
    for line in iter(sys.stdin.buffer.readline, b""):
        version, length = map(int, line.split())
        if version in checked or not 0 <= length <= 128 * 1024**2:
            raise ValueError("duplicate or oversized input")
        checked.add(version)
        data = sys.stdin.buffer.read(length)
        if len(data) != length:
            raise EOFError("short input")
        try:
            if parents.get(version) != (hashlib.sha256(data).hexdigest(), length):
                raise ValueError("source mismatch")
            observed = collections.Counter()
            size = 0
            for key, n in members(data, encoding):
                observed[key] += 1
                size += n
            totals["unpacked_bytes"] += size
            totals["peak_bytes"] = max(totals["peak_bytes"], size)
            totals["entries"] += observed.total()
            expected = children[version]
            totals["catalog"] += expected.total()
            absent = (observed - expected).total()
            unexpected = (expected - observed).total()
            if absent or unexpected:
                totals["absent_from_catalog"] += absent
                totals["absent_from_archive"] += unexpected
                print(json.dumps(dict(version=version, absent=absent, unexpected=unexpected)))
            else:
                totals["matched"] += 1
        except (ValueError, RuntimeError, OSError, EOFError, zipfile.BadZipFile) as exc:
            print(json.dumps(dict(version=version, error=type(exc).__name__)))
            totals["errors"] += 1
    print(json.dumps(dict(totals, submitted=len(checked))))
    return int(not checked or totals["matched"] != len(checked))


if __name__ == "__main__":
    sys.exit(main(*sys.argv[1:]))
