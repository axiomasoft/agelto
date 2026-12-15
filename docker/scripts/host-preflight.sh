#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIR
readonly PROVISIONER="$SCRIPT_DIR/host-provision.sh"
[[ "${1:-}" == --profile && -n "${2:-}" && $# -eq 2 ]] || { printf 'Usage: host-preflight.sh --profile /absolute/path\n' >&2; exit 2; }

# shellcheck source=docker/scripts/production-profile-check.sh
source "$SCRIPT_DIR/production-profile-check.sh"
declare -A PROFILE=()
production_profile_read "$2" PROFILE
ssh_port=$((10#${PROFILE[SSH_PORT]}))
http_port=$((10#${PROFILE[PUBLIC_HTTP_PORT]}))
https_port=$((10#${PROFILE[PUBLIC_HTTPS_PORT]}))

bash "$PROVISIONER" check --profile "$2"
command -v sshd >/dev/null || { printf '[FAIL] PREFLIGHT sshd missing\n' >&2; exit 1; }
sshd -t
systemctl is-active --quiet ufw || { printf '[FAIL] PREFLIGHT UFW inactive\n' >&2; exit 1; }
ufw_out=$(ufw status) || { printf '[FAIL] PREFLIGHT ufw status failed\n' >&2; exit 1; }
grep -q "${http_port}/tcp" <<< "$ufw_out" && grep -q "${https_port}/tcp" <<< "$ufw_out" || { printf '[FAIL] PREFLIGHT UFW web rules missing\n' >&2; exit 1; }
systemctl is-active --quiet docker || { printf '[FAIL] PREFLIGHT Docker inactive\n' >&2; exit 1; }
ctx_out=$(docker context inspect default --format '{{.Endpoints.docker.Host}}') || { printf '[FAIL] PREFLIGHT Docker context inspect failed\n' >&2; exit 1; }
grep -qx 'unix:///var/run/docker.sock' <<< "$ctx_out" || { printf '[FAIL] PREFLIGHT Docker must use Unix socket\n' >&2; exit 1; }
info_out=$(docker info --format '{{.LoggingDriver}}') || { printf '[FAIL] PREFLIGHT Docker info failed\n' >&2; exit 1; }
grep -qx local <<< "$info_out" || { printf '[FAIL] PREFLIGHT Docker local log rotation missing\n' >&2; exit 1; }
ss_out=$(ss -lntH) || { printf '[FAIL] PREFLIGHT ss failed\n' >&2; exit 1; }
if [[ -n "$ss_out" ]] && grep -Eq '(:2375|:2376)$' < <(printf '%s\n' "$ss_out" | awk 'NF >= 4 {print $4}'); then
    printf '[FAIL] PREFLIGHT Docker TCP listener\n' >&2
    exit 1
fi
if [[ -n "$ss_out" ]] && printf '%s\n' "$ss_out" | awk 'NF >= 4 && $4 !~ /^(127\.0\.0\.1|\[::1\]|::1):/ {print $4}' | awk -F: '{print $NF}' | grep -Ev "^(${ssh_port}|${http_port}|${https_port})$" >/dev/null; then
    printf '[FAIL] PREFLIGHT unexpected public listener\n' >&2
    exit 1
fi
iptables_out=$(iptables -S DOCKER-USER) || { printf '[FAIL] PREFLIGHT iptables DOCKER-USER failed\n' >&2; exit 1; }
grep -q -- '-j DROP' <<< "$iptables_out" || { printf '[FAIL] PREFLIGHT DOCKER-USER drop rule missing\n' >&2; exit 1; }
ntp_out=$(timedatectl show -p NTPSynchronized --value) || { printf '[FAIL] PREFLIGHT timedatectl failed\n' >&2; exit 1; }
grep -qx yes <<< "$ntp_out" || { printf '[FAIL] PREFLIGHT time is not synchronized\n' >&2; exit 1; }
systemctl is-enabled --quiet apt-daily-upgrade.timer || { printf '[FAIL] PREFLIGHT unattended updates timer disabled\n' >&2; exit 1; }
printf '[PASS] PREFLIGHT effective SSH, UFW, Docker socket/firewall/logging, listeners, time and updates\n'
