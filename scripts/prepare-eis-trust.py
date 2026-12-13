"""Prepare the EIS trust bundle from official downloads, AIA/CDP mirrors, or an offline directory."""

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

CANONICAL_MIRRORS: dict[str, list[str]] = {
    # Russian Trusted Root CA (2022-03-01 .. 2032-02-27)
    "d26d2d0231b7c39f92cc738512ba54103519e4405d68b5bd703e9788ca8ecf31": [
        "http://nuc-cdp.digital.gov.ru/cdp/rootca_ssl_rsa2022.crt",
        "http://nuc-cdp.voskhod.ru/cdp/rootca_ssl_rsa2022.crt",
    ],
    # Russian Trusted Sub CA 2022 (2022-03-02 .. 2027-03-06 11:25:19 UTC)
    "bbbde2103e790b999ec62bd03cf625a5a2e7c316e10afe6a490eedead8b3fd9b": [
        "http://nuc-cdp.digital.gov.ru/cdp/subca_ssl_rsa2022.crt",
        "http://nuc-cdp.voskhod.ru/cdp/subca_ssl_rsa2022.crt",
    ],
    # Russian Trusted Sub CA 2024 (2024-07-15 .. 2029-07-19 12:50:41 UTC)
    "2155785036c900dbb5f1bb2a1569c80c55595bd6bf94867a29bbddbc7d88a3f2": [
        "http://nuc-cdp.digital.gov.ru/cdp/subca_ssl_rsa2024.crt",
        "http://nuc-cdp.voskhod.ru/cdp/subca_ssl_rsa2024.crt",
    ],
}

GOST_OIDS = (
    "1.2.643.7.1.1.1.",
    "1.2.643.2.2.",
)


def _candidate_urls(entry_key: str, entry_value: str | dict) -> tuple[list[str], str]:
    if isinstance(entry_value, str):
        fingerprint = entry_value
        urls = [entry_key, *CANONICAL_MIRRORS.get(fingerprint, [])]
    elif isinstance(entry_value, dict):
        fingerprint = entry_value["sha256"]
        raw_urls = entry_value.get("urls") or [entry_key]
        urls = [*raw_urls, *CANONICAL_MIRRORS.get(fingerprint, [])]
    else:
        raise ValueError(f"Unsupported manifest entry for {entry_key}")

    deduped = list(dict.fromkeys(urls))
    return deduped, fingerprint


def _validate_certificate_candidate(data: bytes, fingerprint: str, source_label: str) -> bytes:
    if len(data) > 65536:
        raise ValueError(f"Oversized certificate from {source_label}")
    der = data
    if der.lstrip().startswith(b"-----BEGIN"):
        der = ssl.PEM_cert_to_DER_cert(der.decode("ascii").strip())
    if hashlib.sha256(der).hexdigest() != fingerprint:
        raise ValueError(f"Unexpected certificate SHA-256 from {source_label} (expected {fingerprint})")
    pem = ssl.DER_cert_to_PEM_cert(der).encode("ascii")
    _assert_rsa_or_ec_without_gost(pem, source_label)
    return pem


def _load_validated_certificate_pem(urls: list[str], source: Path | None, cached: dict[str, bytes], fingerprint: str) -> bytes:
    if source is not None:
        last_error: Exception | None = None
        for candidate in urls:
            local_file = source / Path(urlparse(candidate).path).name
            if not local_file.is_file():
                continue
            try:
                return _validate_certificate_candidate(local_file.read_bytes(), fingerprint, str(local_file))
            except Exception as exc:
                last_error = exc
        if last_error is not None:
            raise RuntimeError(f"Invalid certificate {fingerprint} in {source}: {last_error}") from last_error
        raise FileNotFoundError(f"Certificate {fingerprint} not found in {source} (tried {[Path(urlparse(u).path).name for u in urls]})")

    if fingerprint in cached:
        try:
            return _validate_certificate_candidate(cached[fingerprint], fingerprint, f"cache:{fingerprint}")
        except Exception:
            pass

    last_error: Exception | None = None
    for candidate in urls:
        parsed_url = urlparse(candidate)
        if parsed_url.scheme not in ("http", "https"):
            last_error = ValueError(f"Unsupported URL scheme for certificate source: {candidate}")
            continue
        try:
            with urlopen(candidate, timeout=15) as response:
                data = response.read(65537)
            return _validate_certificate_candidate(data, fingerprint, candidate)
        except Exception as exc:
            last_error = exc
    raise RuntimeError(f"Failed to download valid certificate {fingerprint} from all sources ({urls}): {last_error}") from last_error


def _assert_rsa_or_ec_without_gost(pem: bytes, source_label: str) -> None:
    subprocess.run(
        ["openssl", "x509", "-noout", "-checkend", "0"],
        input=pem,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
        timeout=10,
        check=True,
    )
    text_proc = subprocess.run(
        ["openssl", "x509", "-noout", "-text"],
        input=pem,
        capture_output=True,
        timeout=10,
        check=True,
    )
    cert_text = text_proc.stdout.decode("utf-8", errors="replace")
    lower_text = cert_text.lower()
    if any(oid in cert_text for oid in GOST_OIDS) or "gost" in lower_text:
        raise ValueError(f"GOST certificate rejected from {source_label}")
    if "public key algorithm: rsaencryption" not in lower_text and "public key algorithm: id-ecpublickey" not in lower_text:
        raise ValueError(f"Non-RSA/EC certificate rejected from {source_label}")


def prepare(source, destination):
    manifest = json.loads((ROOT / "config/platforms/eis-ca.json").read_text())
    cached = {}
    if destination.is_file() and not source:
        for block in re.findall(rb"-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----",
                                destination.read_bytes(), re.S):
            try:
                der = ssl.PEM_cert_to_DER_cert(block.decode("ascii"))
                cached[hashlib.sha256(der).hexdigest()] = der
            except (UnicodeDecodeError, ValueError, ssl.SSLError):
                continue
    bundle = []
    for entry_key, entry_value in manifest.items():
        urls, fingerprint = _candidate_urls(entry_key, entry_value)
        bundle.append(_load_validated_certificate_pem(urls, source, cached, fingerprint))
    destination.parent.mkdir(parents=True, exist_ok=True)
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
    parser.add_argument("--source", type=Path, help="directory with the official certificate files")
    parser.add_argument("--output", type=Path, default=ROOT / "docker/php/certs/russian-trusted-ca.pem")
    args = parser.parse_args()
    prepare(args.source, args.output)
