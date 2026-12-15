#!/usr/bin/env bash
set -euo pipefail
umask 077

root=""
rotate=""
stage_prepare_only=false
while (($#)); do
    case "$1" in
        --root) [ $# -ge 2 ] || { echo "--root requires a value" >&2; exit 2; }; root="$2"; shift 2 ;;
        --rotate) [ $# -ge 2 ] || { echo "--rotate requires a value" >&2; exit 2; }; rotate="$2"; shift 2 ;;
        --stage-prepare) stage_prepare_only=true; shift ;;
        *) echo "usage: $0 --root <repository> [--rotate <secret-name> | --stage-prepare]" >&2; exit 2 ;;
    esac
done
[ -n "$root" ] || { echo "--root is required" >&2; exit 2; }
if [ -n "$rotate" ] && "$stage_prepare_only"; then
    echo "--rotate and --stage-prepare cannot be combined" >&2
    exit 2
fi
root="$(cd "$root" && pwd -P)"
secrets_dir="$root/local/secrets"
contract="$root/docker/secrets.contract"
[ -f "$contract" ] || { echo "secret contract is missing" >&2; exit 1; }

if [ -L "$secrets_dir" ] || { [ -e "$secrets_dir" ] && [ ! -d "$secrets_dir" ]; }; then
    echo 'secret root must be a real directory' >&2
    exit 1
fi

if "$stage_prepare_only" && [ ! -d "$secrets_dir" ]; then
    echo 'secret root directory is missing' >&2
    exit 1
fi

mkdir -p "$secrets_dir"
chmod 700 "$secrets_dir"

declare -A allowed_names=(
    [app_key]=1
    [proxyma_wire_digest_key]=1
    [db_password]=1
    [redis_password]=1
    [redis_acl]=1
    [minio_root_password]=1
    [minio_app_password]=1
    [admin_initial_password]=1
)
declare -A declared_names=()

while IFS= read -r name; do
    [ -n "$name" ] && [ "${name#\#}" = "$name" ] || continue
    [[ "$name" =~ ^[a-z][a-z0-9_]*$ ]] && [ -n "${allowed_names[$name]:-}" ] || {
        echo 'secret contract contains an unsafe or unknown name' >&2
        exit 2
    }
    [ -z "${declared_names[$name]:-}" ] || {
        echo 'secret contract contains a duplicate name' >&2
        exit 2
    }
    declared_names[$name]=1
done < "$contract"

for name in "${!allowed_names[@]}"; do
    [ -n "${declared_names[$name]:-}" ] || {
        echo 'secret contract is incomplete' >&2
        exit 2
    }
done

random_value() { openssl rand -base64 48 | tr -d '\n' | tr '+/' '-_' | tr -d '='; }
write_new() {
    local name="$1" value="$2" target="$3" temp
    [ -f "$target" ] && [ ! -L "$target" ] && return 0
    [ ! -e "$target" ] && [ ! -L "$target" ] || {
        echo "secret target is not a regular file: $name" >&2
        return 1
    }
    temp="$(mktemp "$secrets_dir/.${name}.XXXXXX")"
    [ -f "$temp" ] && [ ! -L "$temp" ] || { echo 'unable to create a safe temporary secret file' >&2; return 1; }
    printf '%s\n' "$value" > "$temp"
    chmod 600 "$temp"
    if ! mv -n "$temp" "$target" 2>/dev/null; then
        rm -f "$temp"
        return 1
    fi
    if [[ -e "$temp" ]]; then
        rm -f "$temp"
    fi
    [ -f "$target" ] && [ ! -L "$target" ] || { echo "secret target is unsafe: $name" >&2; return 1; }
}
generate() {
    local name="$1" value
    case "$name" in
        app_key) value="base64:$(openssl rand -base64 32 | tr -d '\n')" ;;
        redis_acl) return 0 ;;
        *) value="$(random_value)" ;;
    esac
    write_new "$name" "$value" "$secrets_dir/$name"
}

prepare_dir="$secrets_dir/prepare"
readonly PREPARE_SECRETS=(app_key db_password redis_password minio_app_password)

grant_uid33_file_read() {
    local target="$1"
    chmod 640 "$target"
    if [ "$(id -u)" = "0" ]; then
        chown 0:33 "$target"
    elif grep -qx '33' < <(id -G | tr ' ' '\n'); then
        chgrp 33 "$target"
    fi
    if command -v setfacl >/dev/null 2>&1; then
        setfacl -m u:33:r "$target" 2>/dev/null || true
    fi
}

grant_uid33_dir_access() {
    local target="$1"
    chmod 750 "$target"
    if [ "$(id -u)" = "0" ]; then
        chown 0:33 "$target"
    elif grep -qx '33' < <(id -G | tr ' ' '\n'); then
        chgrp 33 "$target"
    fi
    if command -v setfacl >/dev/null 2>&1; then
        setfacl -m u:33:rx "$target" 2>/dev/null || true
    fi
}

verify_uid33_readable() {
    local target="$1" label="$2" mode uid gid mode_oct readable=1 acl_output user33_line group33_line eff
    if [ ! -f "$target" ] || [ -L "$target" ] || [ ! -s "$target" ]; then
        echo "prepare secret is missing, symlinked, or empty: $label" >&2
        return 1
    fi

    mode="$(stat -c '%a' "$target")"
    mode_oct=$((8#${mode: -3}))
    if (( (mode_oct & 8#007) != 0 )); then
        echo "prepare secret must not have world permissions: $label" >&2
        return 1
    fi

    if [ "$(id -u)" = "33" ]; then
        [ -r "$target" ] && head -c 0 "$target" 2>/dev/null || {
            echo "prepare secret is not readable by UID 33: $label" >&2
            return 1
        }
        return 0
    fi

    uid="$(stat -c '%u' "$target")"
    gid="$(stat -c '%g' "$target")"
    if [ "$uid" = "33" ]; then
        (( (mode_oct & 8#400) != 0 )) && readable=0
    elif command -v getfacl >/dev/null 2>&1; then
        acl_output="$(getfacl -n -p "$target" 2>/dev/null || true)"
        user33_line="$(printf '%s\n' "$acl_output" | grep -E '^user:33:' | head -n 1 || true)"
        group33_line="$(printf '%s\n' "$acl_output" | grep -E '^group:33:' | head -n 1 || true)"
        if [ -n "$user33_line" ]; then
            if [[ "$user33_line" == *'#effective:'* ]]; then
                eff="${user33_line##*#effective:}"
            else
                eff="${user33_line##*:}"
            fi
            [[ "${eff:0:1}" == "r" ]] && readable=0
        elif [ -n "$group33_line" ]; then
            if [[ "$group33_line" == *'#effective:'* ]]; then
                eff="${group33_line##*#effective:}"
            else
                eff="${group33_line##*:}"
            fi
            [[ "${eff:0:1}" == "r" ]] && readable=0
        elif [ "$gid" = "33" ] && (( (mode_oct & 8#040) != 0 )); then
            readable=0
        fi
    elif [ "$gid" = "33" ] && (( (mode_oct & 8#040) != 0 )); then
        readable=0
    fi

    if [ "$readable" -ne 0 ]; then
        echo "prepare secret is not effectively readable by UID 33: $label (install acl/setfacl or run as root/gid 33)" >&2
        return 1
    fi

    if [ "$(id -u)" = "0" ] && command -v setpriv >/dev/null 2>&1; then
        if setpriv --reuid=33 --regid=33 --clear-groups test -x "$prepare_dir" 2>/dev/null; then
            setpriv --reuid=33 --regid=33 --clear-groups head -c 0 "$target" 2>/dev/null || {
                echo "UID 33 read probe failed for prepare secret: $label" >&2
                return 1
            }
        fi
    fi

    return 0
}

stage_prepare_secret() {
    local name="$1" source_file="$2" target_file="$3" temp_file
    if [ ! -f "$source_file" ] || [ -L "$source_file" ] || [ ! -s "$source_file" ]; then
        echo "source secret is missing, symlinked, or empty: $name" >&2
        return 1
    fi
    if [ -f "$target_file" ] && [ ! -L "$target_file" ] && cmp -s "$source_file" "$target_file"; then
        grant_uid33_file_read "$target_file"
        verify_uid33_readable "$target_file" "$name"
        return 0
    fi
    temp_file="$(mktemp "$prepare_dir/.${name}.XXXXXX")"
    [ -f "$temp_file" ] && [ ! -L "$temp_file" ] || { echo 'unable to create a safe temporary prepare secret file' >&2; return 1; }
    cat "$source_file" > "$temp_file"
    grant_uid33_file_read "$temp_file"
    mv -f "$temp_file" "$target_file"
    [ -f "$target_file" ] && [ ! -L "$target_file" ] || { echo "prepare secret target is unsafe: $name" >&2; return 1; }
    verify_uid33_readable "$target_file" "$name"
}

ensure_prepare_dir() {
    if [ -L "$prepare_dir" ] || { [ -e "$prepare_dir" ] && [ ! -d "$prepare_dir" ]; }; then
        echo 'prepare secret staging root must be a real directory' >&2
        exit 1
    fi
    mkdir -p "$prepare_dir"
    grant_uid33_dir_access "$prepare_dir"
}

is_prepare_secret() {
    local candidate="$1" item
    for item in "${PREPARE_SECRETS[@]}"; do
        [ "$item" = "$candidate" ] && return 0
    done
    return 1
}

if "$stage_prepare_only"; then
    ensure_prepare_dir
    for name in "${PREPARE_SECRETS[@]}"; do
        stage_prepare_secret "$name" "$secrets_dir/$name" "$prepare_dir/$name"
    done
    exit 0
fi

if [ -n "$rotate" ]; then
    [ -n "${declared_names[$rotate]:-}" ] || { echo "unknown secret name" >&2; exit 2; }
    [ "$rotate" != "redis_acl" ] || { echo "redis_acl is derived" >&2; exit 2; }
    if [ "$rotate" = "app_key" ]; then
        value="base64:$(openssl rand -base64 32 | tr -d '\n')"
    else
        value="$(random_value)"
    fi
    target="$secrets_dir/$rotate.next"
    [ ! -e "$target" ] || { echo "staged secret already exists" >&2; exit 1; }
    write_new "$rotate.next" "$value" "$target"
    if is_prepare_secret "$rotate"; then
        ensure_prepare_dir
        stage_prepare_secret "$rotate.next" "$target" "$prepare_dir/$rotate.next"
    fi
    exit 0
fi

while IFS= read -r name; do
    [ -n "$name" ] && [ "${name#\#}" = "$name" ] || continue
    generate "$name"
done < "$contract"
redis_password="$(cat "$secrets_dir/redis_password")"
redis_hash="$(printf '%s' "$redis_password" | sha256sum | awk '{print $1}')"
write_new redis_acl $'user default on #'"$redis_hash"$' ~* +@all\nuser health on nopass ~* +ping' "$secrets_dir/redis_acl"

ensure_prepare_dir
for name in "${PREPARE_SECRETS[@]}"; do
    stage_prepare_secret "$name" "$secrets_dir/$name" "$prepare_dir/$name"
done
