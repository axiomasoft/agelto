"""Prepare the EIS image input from official downloads or an offline directory."""

import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import ssl
import subprocess
import tempfile
from urllib.parse import urlparse
from urllib.request import urlopen


ROOT = Path(__file__).resolve().parents[1]


def prepare(source, destination):
    manifest = json.loads((ROOT / "config/platforms/eis-ca.json").read_text())
    cached = {}
    if destination.is_file() and not source:
        for block in re.findall(rb"-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----",
                                destination.read_bytes(), re.S):
            der = ssl.PEM_cert_to_DER_cert(block.decode("ascii"))
            cached[hashlib.sha256(der).hexdigest()] = der
    bundle = []
    for url, fingerprint in manifest.items():
        if source:
            data = (source / Path(urlparse(url).path).name).read_bytes()
        elif fingerprint in cached:
            data = cached[fingerprint]
        else:
            with urlopen(url, timeout=15) as response:
                data = response.read(65537)
        if len(data) > 65536:
            raise ValueError(f"Oversized certificate from {url}")
        if data.lstrip().startswith(b"-----BEGIN"):
            data = ssl.PEM_cert_to_DER_cert(data.decode("ascii").strip())
        if hashlib.sha256(data).hexdigest() != fingerprint:
            raise ValueError(f"Unexpected certificate from {url}")
        pem = ssl.DER_cert_to_PEM_cert(data).encode("ascii")
        subprocess.run(["openssl", "x509", "-noout", "-checkend", "0"], input=pem, check=True)
        bundle.append(pem)
    with tempfile.NamedTemporaryFile(dir=destination.parent, delete=False) as output:
        temporary = Path(output.name)
    try:
        temporary.write_bytes(b"".join(bundle))
        temporary.chmod(0o644)
        os.replace(temporary, destination)
    finally:
        temporary.unlink(missing_ok=True)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, help="directory with the three official files")
    parser.add_argument("--output", type=Path, default=ROOT / "docker/php/certs/russian-trusted-ca.pem")
    args = parser.parse_args()
    prepare(args.source, args.output)
