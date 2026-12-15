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
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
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


MAX_RESPONSE_BYTES = 5 * 1024 * 1024


def _escape_curl_config_value(value: str) -> str:
    return value.replace("\\", "\\\\").replace('"', '\\"').replace("\r", "").replace("\n", "")


def curl_fetch(
    proxy_url: str,
    url: str,
    ca_path: Path | None = None,
    timeout: int = 12,
) -> dict[str, Any]:
    hpath: str | None = None
    bpath: str | None = None
    try:
        with tempfile.NamedTemporaryFile(delete=False) as hf:
            hpath = hf.name
        with tempfile.NamedTemporaryFile(delete=False) as bf:
            bpath = bf.name
        cmd = [
            "curl",
            "-4",
            "-sS",
            "-m",
            str(timeout),
            "--max-filesize",
            str(MAX_RESPONSE_BYTES),
            "--config",
            "-",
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
        # Pass proxy URL (which may carry credentials) via stdin config so it never appears in ps/argv.
        curl_cfg = f'proxy = "{_escape_curl_config_value(curl_proxy_arg(proxy_url))}"\n'
        try:
            proc = subprocess.run(
                cmd,
                input=curl_cfg,
                capture_output=True,
                text=True,
                timeout=timeout + 5,
            )
        except subprocess.TimeoutExpired:
            return {"ok": False, "rc": 124, "error": f"curl subprocess timed out after {timeout + 5}s"}
        except FileNotFoundError as exc:
            return {"ok": False, "rc": 127, "error": f"curl executable not found: {exc}"}
        except OSError as exc:
            return {"ok": False, "rc": 126, "error": f"curl execution failed: {exc}"}
        if proc.returncode != 0:
            return {
                "ok": False,
                "rc": proc.returncode,
                "error": proc.stderr.strip()[:200],
            }
        parts = proc.stdout.strip().split()
        code = int(parts[0]) if parts and parts[0].isdigit() else 0
        try:
            elapsed = float(parts[1]) if len(parts) > 1 else 0.0
        except ValueError:
            elapsed = 0.0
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
            if fpath and os.path.exists(fpath):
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


def _curl_json(url: str, timeout: int = 6) -> dict[str, Any] | None:
    try:
        proc = subprocess.run(
            ["curl", "-sS", "-m", str(timeout), "--max-filesize", str(MAX_RESPONSE_BYTES), url],
            capture_output=True,
            text=True,
            timeout=timeout + 5,
        )
    except subprocess.TimeoutExpired:
        return None
    if proc.returncode != 0 or not proc.stdout.strip().startswith("{"):
        return None
    try:
        data = json.loads(proc.stdout)
        return data if isinstance(data, dict) else None
    except Exception:
        return None


def _extract_whois_fields(records: list[Any], keys: set[str]) -> dict[str, str]:
    found: dict[str, str] = {}
    for rec in records or []:
        if not isinstance(rec, list):
            continue
        for item in rec:
            if not isinstance(item, dict):
                continue
            k = str(item.get("key", "")).lower()
            v = str(item.get("value", "")).strip()
            if k in keys and v and k not in found:
                found[k] = v
    return found


def inspect_ip_reputation(ip: str) -> dict[str, Any]:
    info: dict[str, Any] = {"ip": ip}

    with ThreadPoolExecutor(max_workers=4) as pool:
        f_rdap = pool.submit(_curl_json, f"https://rdap.db.ripe.net/ip/{ip}")
        f_geo = pool.submit(
            _curl_json,
            f"http://ip-api.com/json/{ip}?fields=status,countryCode,city,isp,as,hosting,proxy",
        )
        f_net = pool.submit(_curl_json, f"https://stat.ripe.net/data/network-info/data.json?resource={ip}")
        f_rir = pool.submit(_curl_json, f"https://stat.ripe.net/data/rir-geo/data.json?resource={ip}")

        rdap = f_rdap.result()
        geo = f_geo.result()
        net = f_net.result()
        rir = f_rir.result()

    if rdap:
        info["ripe_type"] = rdap.get("type")
        info["ripe_country"] = rdap.get("country")
        info["ripe_name"] = rdap.get("name")
        info["ripe_range"] = f"{rdap.get('startAddress')}-{rdap.get('endAddress')}"

    if geo and geo.get("status") == "success":
        info["country"] = geo.get("countryCode")
        info["city"] = geo.get("city")
        info["as"] = geo.get("as")
        info["isp"] = geo.get("isp")

    if rir:
        locs = (rir.get("data") or {}).get("located_resources") or []
        if locs and isinstance(locs[0], dict):
            info["rir_geo_country"] = locs[0].get("location")

    prefix = None
    asn = None
    if net:
        ndata = net.get("data") or {}
        prefix = ndata.get("prefix")
        asns = ndata.get("asns") or []
        asn = str(asns[0]) if asns else None
        if prefix:
            info["bgp_prefix"] = prefix
        if asn:
            info["asn"] = f"AS{asn}"

    if prefix and asn:
        with ThreadPoolExecutor(max_workers=3) as pool:
            f_as_whois = pool.submit(
                _curl_json, f"https://stat.ripe.net/data/whois/data.json?resource=AS{asn}"
            )
            f_transfers = pool.submit(
                _curl_json,
                f"https://stat.ripe.net/data/transfer-history/data.json?resource={urllib.parse.quote(prefix, safe='')}",
            )
            f_rpki = pool.submit(
                _curl_json,
                f"https://stat.ripe.net/data/rpki-validation/data.json?resource={asn}&prefix={urllib.parse.quote(prefix, safe='')}",
            )
            as_whois = f_as_whois.result()
            transfers = f_transfers.result()
            rpki = f_rpki.result()

        if as_whois:
            wdata = as_whois.get("data") or {}
            org_fields = _extract_whois_fields(
                wdata.get("records") or [],
                {"country", "org", "org-name", "as-name", "descr"},
            )
            org_handle = org_fields.get("org")
            if org_handle:
                info["asn_org_handle"] = org_handle
                ent = _curl_json(
                    f"https://rdap.db.ripe.net/entity/{urllib.parse.quote(org_handle, safe='')}"
                )
                if ent:
                    if ent.get("country"):
                        info["asn_country"] = str(ent["country"]).upper()
                    vcard = (ent.get("vcardArray") or [None, []])[1]
                    for item in vcard if isinstance(vcard, list) else []:
                        if not isinstance(item, list) or len(item) < 4:
                            continue
                        if item[0] == "fn" and isinstance(item[3], str) and item[3].strip():
                            info["asn_org"] = item[3].strip()
                        elif item[0] == "adr" and isinstance(item[1], dict) and item[1].get("label"):
                            adr = " ".join(str(item[1]["label"]).split())
                            info["asn_address"] = adr
                            if "asn_country" not in info:
                                adr_up = adr.upper()
                                if "RUSSIAN FEDERATION" in adr_up or "RUSSIA" in adr_up:
                                    info["asn_country"] = "RU"
                                elif any(k in adr_up for k in ("LONDON", "UNITED KINGDOM", "GREAT BRITAIN")):
                                    info["asn_country"] = "GB"
                                elif any(k in adr_up for k in ("DUBAI", "UNITED ARAB EMIRATES", "UAE")):
                                    info["asn_country"] = "AE"
                                elif any(k in adr_up for k in ("BISHKEK", "KYRGYZ")):
                                    info["asn_country"] = "KG"
                                elif any(k in adr_up for k in ("CHISINAU", "MOLDOVA")):
                                    info["asn_country"] = "MD"
                                elif any(k in adr_up for k in ("AMSTERDAM", "NETHERLANDS")):
                                    info["asn_country"] = "NL"
            if "asn_country" not in info and org_fields.get("country"):
                info["asn_country"] = org_fields["country"].upper()
            if "asn_org" not in info:
                if org_fields.get("org-name"):
                    info["asn_org"] = org_fields["org-name"]
                elif org_fields.get("descr"):
                    info["asn_org"] = org_fields["descr"]

        if rpki:
            status = (rpki.get("data") or {}).get("status")
            if status:
                info["rpki_status"] = status

        if transfers:
            tdata = (transfers.get("data") or {}).get("transfers") or []
            cutoff = datetime.now(timezone.utc) - timedelta(days=730)
            recent_foreign: list[str] = []
            for tr in tdata:
                if not isinstance(tr, dict):
                    continue
                ts = str(tr.get("timestamp") or "")
                src_cc = str((tr.get("source_organization") or {}).get("country") or "").upper()
                dst_cc = str((tr.get("recipient_organization") or {}).get("country") or "").upper()
                try:
                    dt = datetime.fromisoformat(ts.replace("Z", "+00:00"))
                    if dt.tzinfo is None:
                        dt = dt.replace(tzinfo=timezone.utc)
                except Exception:
                    continue
                if dt >= cutoff and src_cc and src_cc != "RU" and dst_cc == "RU":
                    recent_foreign.append(f"{src_cc}->{dst_cc} ({ts[:10]})")
            if recent_foreign:
                info["recent_foreign_transfers"] = recent_foreign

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
    if len(sticky.get("ips", [])) > 1:
        report["verdict"] = "FAIL"
        report["issues"].append(f"Rotating IP detected ({sticky['ips']}): breaks session stickiness")
    elif not sticky.get("ok"):
        report["warnings"].append(f"Sticky IPv4 check incomplete/failed: {sticky}")

    # 3. RIPE RDAP, RIPEstat (ASN country, transfer-history, RPKI, rir-geo) & GeoIP reputation
    if sticky.get("ip"):
        rep = inspect_ip_reputation(sticky["ip"])
        report["reputation"] = rep
        if rep.get("country") and rep["country"] != "RU":
            report["verdict"] = "FAIL"
            report["issues"].append(f"Exit IP country is {rep['country']}, expected RU")
        if rep.get("rir_geo_country") and rep["rir_geo_country"] != "RU":
            report["verdict"] = "FAIL"
            report["issues"].append(f"RIPEstat rir-geo is {rep['rir_geo_country']}, expected RU")
        if rep.get("asn_country") and rep["asn_country"] != "RU":
            report["warnings"].append(
                f"Announcing ASN country is {rep['asn_country']} (non-RU LIR/org: {rep.get('asn_org', '-')}) — high risk of Rostelecom/EIS DROP"
            )
        if rep.get("ripe_type") in ("LEGACY", "EARLY-REGISTRATION"):
            report["warnings"].append(
                f"RIPE prefix status is {rep['ripe_type']} (higher risk of Rostelecom/EIS geo-DROP)"
            )
        if rep.get("recent_foreign_transfers"):
            report["warnings"].append(
                f"Recent foreign IPv4 transfer (<24m): {', '.join(rep['recent_foreign_transfers'])}"
            )
        if rep.get("rpki_status") == "invalid":
            report["verdict"] = "FAIL"
            report["issues"].append("RPKI validation status is INVALID")
        broker_blob = f"{rep.get('ripe_name', '')} {rep.get('asn_org', '')}".lower()
        if any(marker in broker_blob for marker in ("ipmarket", "fzco", "power-servers")):
            report["warnings"].append(
                f"Possible leased IP-broker range detected ({rep.get('ripe_name') or rep.get('asn_org')})"
            )

    # 4. Strict TLS check on rus-ssl.zakupki.gov.ru
    rus_ssl = curl_fetch(proxy_url, "https://rus-ssl.zakupki.gov.ru/", ca_path=ca_path, timeout=12)
    report["rus_ssl"] = {k: v for k, v in rus_ssl.items() if k not in ("body", "headers")}
    if not rus_ssl.get("ok"):
        code = rus_ssl.get("http_code")
        if isinstance(code, int) and code >= 500:
            # TLS handshake with Russian Trusted CA succeeded, diagnostic origin returned transient 5xx
            report["warnings"].append(f"rus-ssl.zakupki.gov.ru TLS OK, but origin returned HTTP {code}")
        else:
            report["verdict"] = "FAIL"
            report["issues"].append(
                f"rus-ssl.zakupki.gov.ru failed: {rus_ssl.get('error', code)}"
            )

    # 5. zakupki.gov.ru home + Anubis difficulty inspection
    home = curl_fetch(
        proxy_url,
        "https://zakupki.gov.ru/epz/main/public/home.html",
        ca_path=ca_path,
        timeout=12,
    )
    anubis = parse_anubis(home.get("body", "")) if home.get("body") else None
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
        proto = str(item.get("protocol") or "").strip().lower()
        host = str(item.get("host") or "").strip()
        port = item.get("port")
        if not proto or not host or port is None:
            raise ValueError(f"Proxy entry {label!r} in {list_path} is missing protocol, host, or port")
        raw_user = item.get("username")
        raw_pw = item.get("password")
        user = urllib.parse.quote(str(raw_user), safe="") if raw_user is not None else ""
        pw = urllib.parse.quote(str(raw_pw), safe="") if raw_pw is not None else ""
        auth = f"{user}:{pw}@" if (user or pw) else ""
        url = f"{proto}://{auth}{host}:{port}"
        out.append((label, url))
    return out


def main() -> int:
    parser = argparse.ArgumentParser(description="Agelto EIS proxy preflight checker")
    parser.add_argument("proxy_url", nargs="?", help="Proxy URL (http/https/socks5://user:pass@host:port) or '-' for stdin")
    parser.add_argument("--proxy-file", type=Path, help="Read proxy URL from a file (0600 recommended)")
    parser.add_argument("--proxy-env", help="Read proxy URL from the named environment variable")
    parser.add_argument("--from-list", type=Path, help="Read proxies from resources/proxies/list.json")
    parser.add_argument("--profile", help="Filter single browser_profile from --from-list")
    parser.add_argument("--ca", type=Path, default=DEFAULT_CA, help="Path to russian-trusted-ca.pem")
    parser.add_argument("--json", action="store_true", help="Output full JSON report")
    args = parser.parse_args()

    if not args.ca.is_file():
        print(f"ERROR: CA bundle not found: {args.ca}", file=sys.stderr)
        return 2

    targets: list[tuple[str, str]] = []
    if args.proxy_file:
        try:
            lines = [ln.strip() for ln in args.proxy_file.read_text(encoding="utf-8").splitlines() if ln.strip()]
        except OSError as exc:
            print(f"ERROR: cannot read --proxy-file {args.proxy_file}: {exc}", file=sys.stderr)
            return 2
        if not lines:
            print(f"ERROR: --proxy-file {args.proxy_file} is empty", file=sys.stderr)
            return 2
        targets.append(("proxy-file", lines[0]))
    elif args.proxy_env:
        val = os.environ.get(args.proxy_env, "").strip()
        if not val:
            print(f"ERROR: environment variable {args.proxy_env} is unset or empty", file=sys.stderr)
            return 2
        targets.append(("proxy-env", val))
    elif args.proxy_url == "-":
        val = sys.stdin.readline().strip()
        if not val:
            print("ERROR: stdin proxy URL is empty", file=sys.stderr)
            return 2
        targets.append(("stdin", val))
    elif args.proxy_url:
        if urllib.parse.urlsplit(args.proxy_url).password:
            print(
                "[WARN] Passing proxy credentials in CLI argv exposes them in process listings; "
                "prefer --proxy-file, --proxy-env, or '-' (stdin).",
                file=sys.stderr,
            )
        targets.append(("cli", args.proxy_url))
    elif args.from_list:
        targets = load_from_list(args.from_list, args.profile)
    else:
        parser.error("Specify proxy_url, --proxy-file, --proxy-env, or --from-list")

    if not targets:
        print("No matching proxies found.", file=sys.stderr)
        return 2

    reports = [run_preflight(label, url, args.ca) for label, url in targets]
    if args.json:
        print(json.dumps(reports, ensure_ascii=False, indent=2))
    else:
        for rep in reports:
            ip = rep.get("sticky_ip", {}).get("ip") or "-"
            rinfo = rep.get("reputation") or {}
            as_info = rinfo.get("as") or rinfo.get("asn") or "-"
            ripe_type = rinfo.get("ripe_type") or "-"
            rpki = rinfo.get("rpki_status") or "-"
            asn_cc = rinfo.get("asn_country") or "-"
            eis = rep.get("zakupki_home", {})
            anubis = eis.get("anubis") or {}
            diff = anubis.get("difficulty", "-")
            print(
                f"[{rep['verdict']}] {rep['label']} ({rep['proxy']}) | "
                f"exit={ip} ({ripe_type}, as_cc={asn_cc}, rpki={rpki}, {as_info}) | "
                f"eis={eis.get('http_code', 'ERR')} ({eis.get('time_s', '-')}s, anubis_d={diff})"
            )
            for issue in rep["issues"]:
                print(f"  ISSUE: {issue}")
            for warn in rep["warnings"]:
                print(f"  WARN:  {warn}")

    return 0 if all(r["verdict"] != "FAIL" for r in reports) else 1


if __name__ == "__main__":
    raise SystemExit(main())
