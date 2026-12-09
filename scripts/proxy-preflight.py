#!/usr/bin/env python3
"""
Agelto Proxy Preflight — проверка кандидатов прокси/VDS перед вводом в пул ЕИС.

Использование:
  python3 scripts/proxy-preflight.py socks5://user:pass@host:1080
  python3 scripts/proxy-preflight.py --from-list resources/proxies/list.json --profile vds-vintera
  python3 scripts/proxy-preflight.py --from-list resources/proxies/list.json --json

Проверки (без решения/обхода Anubis и без ослабления TLS):
  1. Прохождение туннеля / HTTP CONNECT (отлов шлюзового 403 на .gov.ru vs TCP DROP)
  2. Выходной IPv4 и стабильность sticky-IP (3 последовательных запроса)
  3. RIPE RDAP (ASSIGNED PA vs LEGACY) + ASN / страна (ip-api.com)
  4. Строгая проверка TLS НУЦ Минцифры на rus-ssl.zakupki.gov.ru и zakupki.gov.ru
  5. Инспекция #anubis_challenge (алгоритм и difficulty: норма <= 5, тревога >= 6)
  6. Доступность ЭТП 223-ФЗ (roseltorg.ru, sberbank-ast.ru, rts-tender.ru)
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import re
import socket
import subprocess
import sys
import tempfile
import urllib.parse
from pathlib import Path
from typing import Any

REPO_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_CA = REPO_ROOT / "docker/php/certs/russian-trusted-ca.pem"
BROWSER_UA = (
    "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 "
    "(KHTML, like Gecko) Chrome/131.0.0.0 YaBrowser/25.2.0.0 Safari/537.36"
)


def mask_proxy_url(raw_url: str) -> str:
    p = urllib.parse.urlsplit(raw_url)
    host_port = p.hostname or ""
    if p.port:
        host_port = f"{host_port}:{p.port}"
    return f"{p.scheme}://{host_port}"


def curl_proxy_arg(raw_url: str) -> str:
    p = urllib.parse.urlsplit(raw_url)
    # Use socks5h so DNS resolves on the proxy side (no local DNS leak).
    scheme = "socks5h" if p.scheme.lower() == "socks5" else p.scheme.lower()
    return urllib.parse.urlunsplit((scheme, p.netloc, "", "", ""))


def check_raw_http_connect(raw_url: str, target: str = "zakupki.gov.ru:443") -> dict[str, Any]:
    p = urllib.parse.urlsplit(raw_url)
    scheme = p.scheme.lower()
    if scheme not in ("http",):
        return {"skipped": True, "reason": f"scheme={scheme}"}
    host = p.hostname
    port = p.port or 80
    if not host:
        return {"ok": False, "error": "missing host"}

    auth_hdr = ""
    if p.username is not None:
        user = urllib.parse.unquote(p.username)
        pw = urllib.parse.unquote(p.password or "")
        token = base64.b64encode(f"{user}:{pw}".encode("utf-8")).decode("ascii")
        auth_hdr = f"Proxy-Authorization: Basic {token}\r\n"

    req = (
        f"CONNECT {target} HTTP/1.1\r\n"
        f"Host: {target}\r\n"
        f"{auth_hdr}"
        f"Proxy-Connection: Keep-Alive\r\n\r\n"
    ).encode("utf-8")

    try:
        with socket.create_connection((host, port), timeout=8) as sock:
            sock.settimeout(8)
            sock.sendall(req)
            resp = sock.recv(1024).decode("utf-8", "replace")
    except Exception as exc:
        return {"ok": False, "error": str(exc)}

    lines = [ln.strip() for ln in resp.splitlines() if ln.strip()]
    status_line = lines[0] if lines else ""
    body_hint = ""
    if "\r\n\r\n" in resp:
        body_hint = resp.split("\r\n\r\n", 1)[1].strip()[:120]
    m = re.match(r"HTTP/\d(?:\.\d)?\s+(\d{3})", status_line)
    code = int(m.group(1)) if m else None
    return {
        "ok": code is not None and 200 <= code < 300,
        "status": code,
        "status_line": status_line,
        "body_hint": body_hint,
    }


def curl_fetch(
    proxy_url: str,
    url: str,
    ca_path: Path | None = None,
    timeout: int = 12,
) -> dict[str, Any]:
    with tempfile.NamedTemporaryFile(delete=False) as hf, tempfile.NamedTemporaryFile(delete=False) as bf:
        hpath, bpath = hf.name, bf.name
    try:
        cmd = [
            "curl",
            "-4",
            "-sS",
            "-m",
            str(timeout),
            "-x",
            curl_proxy_arg(proxy_url),
            "-A",
            BROWSER_UA,
            "-D",
            hpath,
            "-o",
            bpath,
            "-w",
            "%{http_code} %{time_total}",
            url,
        ]
        if ca_path is not None:
            cmd.extend(["--cacert", str(ca_path)])
        proc = subprocess.run(cmd, capture_output=True, text=True)
        if proc.returncode != 0:
            return {
                "ok": False,
                "rc": proc.returncode,
                "error": proc.stderr.strip()[:200],
            }
        parts = proc.stdout.strip().split()
        code = int(parts[0]) if parts and parts[0].isdigit() else 0
        elapsed = float(parts[1]) if len(parts) > 1 else 0.0
        body = Path(bpath).read_text(encoding="utf-8", errors="replace")
        hdrs = Path(hpath).read_text(encoding="utf-8", errors="replace")
        return {
            "ok": 200 <= code < 400,
            "http_code": code,
            "time_s": round(elapsed, 3),
            "bytes": os.path.getsize(bpath),
            "headers": hdrs,
            "body": body,
        }
    finally:
        for fpath in (hpath, bpath):
            if os.path.exists(fpath):
                os.unlink(fpath)


def check_sticky_ip(proxy_url: str, attempts: int = 3) -> dict[str, Any]:
    endpoints = ["https://2ip.io/", "https://api.ipify.org/"]
    seen: list[str] = []
    errors: list[str] = []
    chosen_endpoint = None
    for ep in endpoints:
        res = curl_fetch(proxy_url, ep, ca_path=None, timeout=8)
        if res.get("ok"):
            ip = res["body"].strip()
            if re.fullmatch(r"\d{1,3}(?:\.\d{1,3}){3}", ip):
                chosen_endpoint = ep
                seen.append(ip)
                break
        else:
            errors.append(f"{ep}: {res.get('error', res.get('http_code'))}")
    if not chosen_endpoint:
        return {"ok": False, "ips": [], "sticky": False, "errors": errors}
    for _ in range(attempts - 1):
        res = curl_fetch(proxy_url, chosen_endpoint, ca_path=None, timeout=8)
        if res.get("ok"):
            ip = res["body"].strip()
            if re.fullmatch(r"\d{1,3}(?:\.\d{1,3}){3}", ip):
                seen.append(ip)
    unique = sorted(set(seen))
    return {
        "ok": len(unique) == 1 and len(seen) >= 2,
        "ip": unique[0] if len(unique) == 1 else None,
        "ips": unique,
        "sticky": len(unique) == 1,
        "samples": len(seen),
    }


def inspect_ip_reputation(ip: str) -> dict[str, Any]:
    info: dict[str, Any] = {"ip": ip}
    # RIPE RDAP (status: ASSIGNED PA vs LEGACY)
    rdap = subprocess.run(
        ["curl", "-sS", "-m", "6", f"https://rdap.db.ripe.net/ip/{ip}"],
        capture_output=True,
        text=True,
    )
    if rdap.returncode == 0 and rdap.stdout.strip().startswith("{"):
        try:
            d = json.loads(rdap.stdout)
            info["ripe_type"] = d.get("type")
            info["ripe_country"] = d.get("country")
            info["ripe_name"] = d.get("name")
            info["ripe_range"] = f"{d.get('startAddress')}-{d.get('endAddress')}"
        except Exception:
            pass

    # ip-api.com (country, city, ASN)
    geo = subprocess.run(
        [
            "curl",
            "-sS",
            "-m",
            "6",
            f"http://ip-api.com/json/{ip}?fields=status,countryCode,city,isp,as,hosting,proxy",
        ],
        capture_output=True,
        text=True,
    )
    if geo.returncode == 0 and geo.stdout.strip().startswith("{"):
        try:
            g = json.loads(geo.stdout)
            if g.get("status") == "success":
                info["country"] = g.get("countryCode")
                info["city"] = g.get("city")
                info["as"] = g.get("as")
                info["isp"] = g.get("isp")
        except Exception:
            pass
    return info


def parse_anubis(body: str) -> dict[str, Any] | None:
    m = re.search(r'<script[^>]*id=["\']anubis_challenge["\'][^>]*>(.*?)</script>', body, re.S)
    if not m:
        return None
    try:
        data = json.loads(m.group(1).strip())
        rules = data.get("rules") or {}
        return {
            "algorithm": rules.get("algorithm"),
            "difficulty": rules.get("difficulty"),
        }
    except Exception:
        return {"raw_detected": True}


def run_preflight(label: str, proxy_url: str, ca_path: Path) -> dict[str, Any]:
    report: dict[str, Any] = {
        "label": label,
        "proxy": mask_proxy_url(proxy_url),
        "verdict": "PASS",
        "issues": [],
        "warnings": [],
    }

    # 1. Raw HTTP CONNECT check (catches upstream 403 blocklists immediately)
    conn = check_raw_http_connect(proxy_url)
    report["raw_connect"] = conn
    if not conn.get("skipped") and not conn.get("ok"):
        status = conn.get("status")
        hint = conn.get("body_hint") or conn.get("error") or ""
        report["verdict"] = "FAIL"
        if status == 403:
            report["issues"].append(f"Upstream proxy blocks .gov.ru (HTTP 403: {hint})")
        else:
            report["issues"].append(f"HTTP CONNECT failed (status={status}: {hint})")

    # 2. Sticky exit IPv4
    sticky = check_sticky_ip(proxy_url)
    report["sticky_ip"] = sticky
    if not sticky.get("ok"):
        report["warnings"].append(f"Sticky IPv4 check incomplete/failed: {sticky}")
    elif not sticky.get("sticky"):
        report["verdict"] = "FAIL"
        report["issues"].append(f"Rotating IP detected ({sticky['ips']}): breaks Anubis JWT")

    # 3. RIPE RDAP & ASN reputation
    if sticky.get("ip"):
        rep = inspect_ip_reputation(sticky["ip"])
        report["reputation"] = rep
        if rep.get("country") and rep["country"] != "RU":
            report["verdict"] = "FAIL"
            report["issues"].append(f"Exit IP country is {rep['country']}, expected RU")
        if rep.get("ripe_type") == "LEGACY":
            report["warnings"].append(
                "RIPE prefix status is LEGACY (higher risk of Rostelecom/EIS geo-DROP)"
            )

    # 4. Strict TLS check on rus-ssl.zakupki.gov.ru
    rus_ssl = curl_fetch(proxy_url, "https://rus-ssl.zakupki.gov.ru/", ca_path=ca_path, timeout=12)
    report["rus_ssl"] = {k: v for k, v in rus_ssl.items() if k not in ("body", "headers")}
    if not rus_ssl.get("ok"):
        report["verdict"] = "FAIL"
        report["issues"].append(
            f"rus-ssl.zakupki.gov.ru failed: {rus_ssl.get('error', rus_ssl.get('http_code'))}"
        )

    # 5. zakupki.gov.ru home + Anubis difficulty inspection
    home = curl_fetch(
        proxy_url,
        "https://zakupki.gov.ru/epz/main/public/home.html",
        ca_path=ca_path,
        timeout=12,
    )
    anubis = parse_anubis(home.get("body", "")) if home.get("ok") else None
    report["zakupki_home"] = {
        **{k: v for k, v in home.items() if k not in ("body", "headers")},
        "anubis": anubis,
    }
    if not home.get("ok"):
        report["verdict"] = "FAIL"
        report["issues"].append(
            f"zakupki.gov.ru unreachable: {home.get('error', home.get('http_code'))}"
        )
    elif anubis and isinstance(anubis.get("difficulty"), int) and anubis["difficulty"] >= 6:
        report["warnings"].append(
            f"High Anubis difficulty={anubis['difficulty']} (subnet may be flagged)"
        )

    # 6. ETP 223-FZ reachability (roseltorg, sberbank-ast, rts-tender)
    etp_results: dict[str, Any] = {}
    for name, url in [
        ("roseltorg", "https://www.roseltorg.ru/"),
        ("sberbank_ast", "https://www.sberbank-ast.ru/"),
        ("rts_tender", "https://www.rts-tender.ru/"),
    ]:
        r = curl_fetch(proxy_url, url, ca_path=None, timeout=10)
        etp_results[name] = {
            "http_code": r.get("http_code"),
            "time_s": r.get("time_s"),
            "error": r.get("error"),
        }
    report["etp"] = etp_results

    if report["verdict"] == "PASS" and report["warnings"]:
        report["verdict"] = "WARN"
    return report


def load_from_list(list_path: Path, profile_filter: str | None) -> list[tuple[str, str]]:
    data = json.loads(list_path.read_text(encoding="utf-8"))
    items = data.get("proxies", data) if isinstance(data, dict) else data
    out: list[tuple[str, str]] = []
    for idx, item in enumerate(items):
        if not item.get("enabled", True):
            continue
        label = item.get("browser_profile") or f"proxy-{idx + 1}"
        if profile_filter and label != profile_filter:
            continue
        proto = str(item["protocol"]).lower()
        user = urllib.parse.quote(str(item.get("username", "")), safe="")
        pw = urllib.parse.quote(str(item.get("password", "")), safe="")
        auth = f"{user}:{pw}@" if user else ""
        url = f"{proto}://{auth}{item['host']}:{item['port']}"
        out.append((label, url))
    return out


def main() -> int:
    parser = argparse.ArgumentParser(description="Agelto EIS proxy preflight checker")
    parser.add_argument("proxy_url", nargs="?", help="Proxy URL (http/https/socks5://user:pass@host:port)")
    parser.add_argument("--from-list", type=Path, help="Read proxies from resources/proxies/list.json")
    parser.add_argument("--profile", help="Filter single browser_profile from --from-list")
    parser.add_argument("--ca", type=Path, default=DEFAULT_CA, help="Path to russian-trusted-ca.pem")
    parser.add_argument("--json", action="store_true", help="Output full JSON report")
    args = parser.parse_args()

    if not args.ca.is_file():
        print(f"ERROR: CA bundle not found: {args.ca}", file=sys.stderr)
        return 2

    targets: list[tuple[str, str]] = []
    if args.proxy_url:
        targets.append(("cli", args.proxy_url))
    elif args.from_list:
        targets = load_from_list(args.from_list, args.profile)
    else:
        parser.error("Specify proxy_url or --from-list")

    if not targets:
        print("No matching proxies found.", file=sys.stderr)
        return 2

    reports = [run_preflight(label, url, args.ca) for label, url in targets]
    if args.json:
        print(json.dumps(reports, ensure_ascii=False, indent=2))
    else:
        for rep in reports:
            ip = rep.get("sticky_ip", {}).get("ip") or "-"
            as_info = rep.get("reputation", {}).get("as") or "-"
            ripe_type = rep.get("reputation", {}).get("ripe_type") or "-"
            eis = rep.get("zakupki_home", {})
            anubis = eis.get("anubis") or {}
            diff = anubis.get("difficulty", "-")
            print(
                f"[{rep['verdict']}] {rep['label']} ({rep['proxy']}) | "
                f"exit={ip} ({ripe_type}, {as_info}) | "
                f"eis={eis.get('http_code', 'ERR')} ({eis.get('time_s', '-')}s, anubis_d={diff})"
            )
            for issue in rep["issues"]:
                print(f"  ISSUE: {issue}")
            for warn in rep["warnings"]:
                print(f"  WARN:  {warn}")

    return 0 if all(r["verdict"] != "FAIL" for r in reports) else 1


if __name__ == "__main__":
    raise SystemExit(main())
