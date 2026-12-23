#!/bin/sh
# Copies file-backed Compose secrets into a private runtime directory for PHP-FPM workers and CLI processes.
set -eu

if [ "${AGELTO_SECRETS_LOADED:-0}" = "1" ]; then
    exit 0
fi

is_prepare_role=0
if [ "${HORIZON_ROLE:-}" = "prepare" ] || [ "${HORIZON_ENV:-}" = "prepare" ]; then
    is_prepare_role=1
    for forbidden_var in \
        GEMINI_API_KEY GEMINI_API_KEY_FILE OPENAI_API_KEY OPENAI_API_KEY_FILE \
        OPENAI_ADMIN_KEY OPENAI_ADMIN_KEY_FILE OPENAI_COMPATIBLE_API_KEY OPENAI_COMPATIBLE_API_KEY_FILE \
        TELEGRAM_BOT_TOKEN TELEGRAM_BOT_TOKEN_FILE TELEGRAM_CHAT_ID \
        AGENTHUB_CLIENT_TOKEN AGENTHUB_CLIENT_TOKEN_FILE AGENTHUB_WEBHOOK_SECRET AGENTHUB_WEBHOOK_SECRET_FILE \
        PROXYMA_WIRE_DIGEST_KEY PROXYMA_WIRE_DIGEST_KEY_FILE MINIO_ROOT_PASSWORD MINIO_ROOT_PASSWORD_FILE; do
        eval "forbidden_val=\${$forbidden_var:-}"
        if [ -n "$forbidden_val" ]; then
            echo "$forbidden_var is forbidden in Zero-Secrets horizon-prepare runtime" >&2
            exit 1
        fi
    done
    for forbidden_secret in \
        /run/secrets/minio_root_password \
        /run/secrets/proxyma_wire_digest_key \
        /run/secrets/telegram_bot_token \
        /run/secrets/browsehub_centrifugo_proxy_token; do
        if [ -e "$forbidden_secret" ]; then
            echo "forbidden secret mount $forbidden_secret detected in horizon-prepare runtime" >&2
            exit 1
        fi
    done
fi

if [ "${APP_ENV:-}" = "production" ]; then
    if [ "${APP_DEBUG:-false}" = "true" ] || [ "${APP_DEBUG:-0}" = "1" ]; then
        echo "APP_DEBUG must be false in production" >&2
        exit 1
    fi
    if [ "$is_prepare_role" = "1" ]; then
        required_secret_files="APP_KEY_FILE DB_PASSWORD_FILE REDIS_PASSWORD_FILE AWS_SECRET_ACCESS_KEY_FILE"
    else
        required_secret_files="APP_KEY_FILE PROXYMA_WIRE_DIGEST_KEY_FILE DB_PASSWORD_FILE REDIS_PASSWORD_FILE AWS_SECRET_ACCESS_KEY_FILE"
    fi
    for required_secret_file in $required_secret_files; do
        eval "secret_path=\${$required_secret_file:-}"
        if [ -z "$secret_path" ]; then
            echo "$required_secret_file is required in production" >&2
            exit 1
        fi
    done
    if [ "${AWS_SECRET_ACCESS_KEY_FILE:-}" = "/run/secrets/minio_root_password" ]; then
        echo "minio_root_password is forbidden for application runtime; use minio_app_password" >&2
        exit 1
    fi
fi

runtime_dir=/run/agelto-secrets
if [ "$(id -u)" = "0" ]; then
    install -d -m 0700 -o www-data -g www-data "$runtime_dir"
else
    mkdir -p "$runtime_dir"
    chmod 0700 "$runtime_dir"
fi

for secret_var in APP_KEY PROXYMA_WIRE_DIGEST_KEY DB_PASSWORD INTEL_DB_PASSWORD REDIS_PASSWORD REDIS_CACHE_PASSWORD REDIS_SESSION_PASSWORD AWS_SECRET_ACCESS_KEY MINIO_APP_PASSWORD BROWSEHUB_CENTRIFUGO_PROXY_TOKEN DESKTOP_CENTRIFUGO_PROXY_TOKEN TELEGRAM_BOT_TOKEN; do
    case "$secret_var" in
        APP_KEY) file_path="${APP_KEY_FILE:-}" ;;
        PROXYMA_WIRE_DIGEST_KEY) file_path="${PROXYMA_WIRE_DIGEST_KEY_FILE:-}" ;;
        DB_PASSWORD) file_path="${DB_PASSWORD_FILE:-}" ;;
        INTEL_DB_PASSWORD) file_path="${INTEL_DB_PASSWORD_FILE:-}" ;;
        REDIS_PASSWORD) file_path="${REDIS_PASSWORD_FILE:-}" ;;
        REDIS_CACHE_PASSWORD) file_path="${REDIS_CACHE_PASSWORD_FILE:-}" ;;
        REDIS_SESSION_PASSWORD) file_path="${REDIS_SESSION_PASSWORD_FILE:-}" ;;
        AWS_SECRET_ACCESS_KEY) file_path="${AWS_SECRET_ACCESS_KEY_FILE:-}" ;;
        MINIO_APP_PASSWORD) file_path="${MINIO_APP_PASSWORD_FILE:-}" ;;
        BROWSEHUB_CENTRIFUGO_PROXY_TOKEN) file_path="${BROWSEHUB_CENTRIFUGO_PROXY_TOKEN_FILE:-}" ;;
        DESKTOP_CENTRIFUGO_PROXY_TOKEN) file_path="${DESKTOP_CENTRIFUGO_PROXY_TOKEN_FILE:-}" ;;
        TELEGRAM_BOT_TOKEN) file_path="${TELEGRAM_BOT_TOKEN_FILE:-}" ;;
    esac

    [ -n "$file_path" ] || continue
    [ -f "$file_path" ] && [ ! -L "$file_path" ] || { echo "${secret_var}_FILE points to a missing secret file" >&2; exit 1; }
    [ -r "$file_path" ] || { echo "${secret_var}_FILE is not readable by uid $(id -u)" >&2; exit 1; }
    [ -s "$file_path" ] || { echo "${secret_var}_FILE points to an empty secret file" >&2; exit 1; }
    runtime_file="$runtime_dir/$secret_var"
    (umask 077 && cp "$file_path" "$runtime_file")
    if [ "$(id -u)" = "0" ]; then
        chown www-data:www-data "$runtime_file"
    fi
    chmod 0600 "$runtime_file"
    export "${secret_var}_FILE=$runtime_file"
done

export AGELTO_SECRETS_LOADED=1

if [ "${AGELTO_ENTRYPOINT_PRELOAD:-0}" = "1" ]; then
    if [ "$(id -u)" = "0" ]; then
        www_uid=$(id -u www-data 2>/dev/null || echo 33)
        for writable_dir in \
            /var/www/html/storage \
            /var/www/html/storage/app \
            /var/www/html/storage/app/private \
            /var/www/html/storage/app/private/pipeline-tmp \
            /var/www/html/storage/app/private/documents \
            /var/www/html/storage/app/private/documents/uploads \
            /var/www/html/storage/logs \
            /var/www/html/storage/framework \
            /var/www/html/storage/framework/sessions \
            /var/www/html/storage/framework/views \
            /var/www/html/storage/framework/cache \
            /var/www/html/bootstrap/cache; do
            if [ ! -d "$writable_dir" ]; then
                mkdir -p "$writable_dir" 2>/dev/null || true
            fi
            if [ -d "$writable_dir" ] && [ "$(stat -c '%u' "$writable_dir" 2>/dev/null || echo '')" != "$www_uid" ]; then
                chown www-data:www-data "$writable_dir" 2>/dev/null || true
            fi
        done
        for extra_secret in initial_admin_password e2e_password; do
            if [ -f "/run/secrets/$extra_secret" ] && [ ! -L "/run/secrets/$extra_secret" ]; then
                (umask 077 && cp "/run/secrets/$extra_secret" "$runtime_dir/$extra_secret")
                chown www-data:www-data "$runtime_dir/$extra_secret"
                chmod 0600 "$runtime_dir/$extra_secret"
            fi
        done
        if [ -f "$runtime_dir/initial_admin_password" ] || [ -f "$runtime_dir/e2e_password" ]; then
            first_arg=1
            for arg in "$@"; do
                if [ "$first_arg" = "1" ]; then
                    set --
                    first_arg=0
                fi
                case "$arg" in
                    */run/secrets/initial_admin_password*|*/run/secrets/e2e_password*)
                        arg=$(printf '%s' "$arg" | sed "s#/run/secrets/initial_admin_password#$runtime_dir/initial_admin_password#g; s#/run/secrets/e2e_password#$runtime_dir/e2e_password#g")
                        ;;
                esac
                set -- "$@" "$arg"
            done
        fi
    fi
    if [ "$#" -gt 0 ] && [ "$1" != "/init" ] && [ "$1" != "php-fpm" ] && [ "$(id -u)" = "0" ]; then
        export HOME=/var/www
        exec setpriv --reuid=www-data --regid=www-data --init-groups /usr/local/bin/docker-php-serversideup-entrypoint "$@"
    else
        exec /usr/local/bin/docker-php-serversideup-entrypoint "$@"
    fi
fi
