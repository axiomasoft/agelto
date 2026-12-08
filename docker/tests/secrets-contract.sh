#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd -P)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
repo="$tmp/repo"
mkdir -p "$repo/docker/scripts" "$repo/local/secrets"
cp "$root/docker/secrets.contract" "$repo/docker/secrets.contract"
cp "$root/docker/scripts/secrets-init.sh" "$repo/docker/scripts/secrets-init.sh"
cp "$root/local/secrets/.gitignore" "$repo/local/secrets/.gitignore"

bash -n "$root/docker/scripts/secrets-init.sh"
bash -n "$root/docker/php/entrypoint.d/10-secrets.sh"

expect_failure() {
    set +e
    "$@" >/dev/null 2>&1
    status=$?
    set -e

    test "$status" -ne 0
}

rm -rf "$repo/local/secrets"
ln -s "$tmp" "$repo/local/secrets"
expect_failure bash "$repo/docker/scripts/secrets-init.sh" --root "$repo"
rm "$repo/local/secrets"
mkdir -p "$repo/local/secrets"

printf 'app_key\napp_key\n' > "$repo/docker/secrets.contract"
expect_failure bash "$repo/docker/scripts/secrets-init.sh" --root "$repo"
cp "$root/docker/secrets.contract" "$repo/docker/secrets.contract"

bash "$repo/docker/scripts/secrets-init.sh" --root "$repo" >/dev/null
first="$(sha256sum "$repo/local/secrets"/{app_key,proxyma_wire_digest_key,db_password,redis_password,redis_acl,minio_root_password,minio_app_password,admin_initial_password})"
bash "$repo/docker/scripts/secrets-init.sh" --root "$repo" >/dev/null
test "$first" = "$(sha256sum "$repo/local/secrets"/{app_key,proxyma_wire_digest_key,db_password,redis_password,redis_acl,minio_root_password,minio_app_password,admin_initial_password})"
test "$(stat -c %a "$repo/local/secrets/app_key")" = 600
test "$(stat -c %a "$repo/local/secrets/proxyma_wire_digest_key")" = 600
test "$(wc -c < "$repo/local/secrets/proxyma_wire_digest_key")" -gt 32
test "$(stat -c %a "$repo/local/secrets/prepare")" = 750
for prepare_secret in app_key db_password redis_password minio_app_password; do
    test "$(stat -c %a "$repo/local/secrets/prepare/$prepare_secret")" = 640
    cmp -s "$repo/local/secrets/$prepare_secret" "$repo/local/secrets/prepare/$prepare_secret"
    if command -v getfacl >/dev/null 2>&1; then
        getfacl -n -p "$repo/local/secrets/prepare/$prepare_secret" | grep -Eq '^user:33:r'
    fi
done
for forbidden_prepare_secret in proxyma_wire_digest_key minio_root_password admin_initial_password redis_acl; do
    test ! -e "$repo/local/secrets/prepare/$forbidden_prepare_secret"
done

# Pre-P6.4 upgrade path (--stage-prepare) stages & verifies UID 33 access from existing local/secrets
rm -rf "$repo/local/secrets/prepare"
bash "$repo/docker/scripts/secrets-init.sh" --root "$repo" --stage-prepare >/dev/null
for prepare_secret in app_key db_password redis_password minio_app_password; do
    test "$(stat -c %a "$repo/local/secrets/prepare/$prepare_secret")" = 640
    cmp -s "$repo/local/secrets/$prepare_secret" "$repo/local/secrets/prepare/$prepare_secret"
done

# Fail closed when neither UID 0/GID 33 ownership nor setfacl can grant UID 33 read access
mkdir -p "$tmp/noacl-bin"
cat > "$tmp/noacl-bin/id" <<'EOF'
#!/usr/bin/env bash
if [[ "${1:-}" == "-u" ]]; then
    echo 1000
elif [[ "${1:-}" == "-G" ]]; then
    echo 1000
else
    /usr/bin/id "$@"
fi
EOF
cat > "$tmp/noacl-bin/setfacl" <<'EOF'
#!/usr/bin/env bash
exit 1
EOF
cat > "$tmp/noacl-bin/getfacl" <<'EOF'
#!/usr/bin/env bash
/usr/bin/getfacl "$@" | grep -v '^user:33:'
EOF
chmod +x "$tmp/noacl-bin/id" "$tmp/noacl-bin/setfacl" "$tmp/noacl-bin/getfacl"
rm -rf "$repo/local/secrets/prepare"
expect_failure env PATH="$tmp/noacl-bin:$PATH" bash "$repo/docker/scripts/secrets-init.sh" --root "$repo" --stage-prepare
rm -rf "$repo/local/secrets/prepare"
bash "$repo/docker/scripts/secrets-init.sh" --root "$repo" --stage-prepare >/dev/null
grep -Fq 'cp "$source_acl" "$runtime_acl"' "$root/docker/redis/entrypoint.sh"
grep -Fq 'chown redis:redis "$runtime_dir" "$runtime_acl"' "$root/docker/redis/entrypoint.sh"
grep -Fq 'exec /usr/local/bin/docker-entrypoint.sh redis-server --aclfile "$runtime_acl" "$@"' "$root/docker/redis/entrypoint.sh"
grep -Fq './docker/redis/entrypoint.sh:/usr/local/bin/agelto-redis-entrypoint:ro' "$root/docker-compose.yml"
grep -Fq './docker/redis/entrypoint.sh:/usr/local/bin/agelto-redis-entrypoint:ro' "$root/docker-compose.prod.yml"
grep -Fq 'CMD ["/init"]' "$root/docker/php/Dockerfile"
grep -Fq 'docker-php-serversideup-entrypoint.real' "$root/docker/php/Dockerfile"
grep -Fq 'exec /usr/local/bin/docker-php-serversideup-entrypoint "$@"' "$root/docker/php/entrypoint.d/10-secrets.sh"
grep -Fq 'exec setpriv --reuid=www-data --regid=www-data --init-groups /usr/local/bin/docker-php-serversideup-entrypoint "$@"' "$root/docker/php/entrypoint.d/10-secrets.sh"
! grep -Fq 'exec setpriv --reuid=33' "$root/docker/php/entrypoint.d/10-secrets.sh"
grep -Fq 'runtime_dir=/run/agelto-secrets' "$root/docker/php/entrypoint.d/10-secrets.sh"
grep -Fq 'export "${secret_var}_FILE=$runtime_file"' "$root/docker/php/entrypoint.d/10-secrets.sh"
grep -Fq 'export AGELTO_SECRETS_LOADED=1' "$root/docker/php/entrypoint.d/10-secrets.sh"
expect_failure env -i PATH="$PATH" APP_ENV=production APP_DEBUG=true sh "$root/docker/php/entrypoint.d/10-secrets.sh"
expect_failure env -i PATH="$PATH" APP_ENV=production APP_DEBUG=false sh "$root/docker/php/entrypoint.d/10-secrets.sh"
expect_failure env -i PATH="$PATH" APP_ENV=production APP_DEBUG=false HORIZON_ROLE=prepare GEMINI_API_KEY=leaked sh "$root/docker/php/entrypoint.d/10-secrets.sh"
expect_failure env -i PATH="$PATH" APP_ENV=production APP_DEBUG=false HORIZON_ROLE=prepare PROXYMA_WIRE_DIGEST_KEY_FILE="$repo/local/secrets/proxyma_wire_digest_key" sh "$root/docker/php/entrypoint.d/10-secrets.sh"
env -i PATH="$PATH" AGELTO_SECRETS_LOADED=1 sh "$root/docker/php/entrypoint.d/10-secrets.sh"
grep -Fq 'public static function resolve(string $name, mixed $default = null): mixed' "$root/app/Support/SecretValue.php"
grep -Fq '[SecretValue::class, '\''resolve'\'']' "$root/config/app.php"
bash "$repo/docker/scripts/secrets-init.sh" --root "$repo" --rotate db_password >/dev/null
test -f "$repo/local/secrets/db_password.next"
rm "$repo/local/secrets/db_password.next"
rm "$repo/local/secrets/db_password"
ln -s "$tmp/not-a-secret" "$repo/local/secrets/db_password"
expect_failure bash "$repo/docker/scripts/secrets-init.sh" --root "$repo"
! grep -R --exclude='.gitignore' -E 'change-me|MINIO_ROOT_PASSWORD=' "$root/.env.docker.example" "$root/.env.docker.production.example"
grep -q 'POSTGRES_PASSWORD_FILE: /run/secrets/db_password' "$root/docker-compose.yml"
grep -q 'MINIO_ROOT_PASSWORD_FILE: /run/secrets/minio_root_password' "$root/docker-compose.prod.yml"
grep -q 'AWS_SECRET_ACCESS_KEY_FILE: /run/secrets/minio_app_password' "$root/docker-compose.yml"
grep -q 'AWS_SECRET_ACCESS_KEY_FILE: /run/secrets/minio_app_password' "$root/docker-compose.prod.yml"
! grep -q 'AWS_SECRET_ACCESS_KEY_FILE: /run/secrets/minio_root_password' "$root/docker-compose.yml"
! grep -q 'AWS_SECRET_ACCESS_KEY_FILE: /run/secrets/minio_root_password' "$root/docker-compose.prod.yml"
grep -q 'file: ./local/secrets/app_key' "$root/docker-compose.yml"
grep -q 'file: ./local/secrets/app_key' "$root/docker-compose.prod.yml"
for compose in docker-compose.yml docker-compose.prod.yml; do
    grep -Fq 'file: ./local/secrets/proxyma_wire_digest_key' "$root/$compose"
    grep -Fq 'PROXYMA_WIRE_DIGEST_KEY_FILE: /run/secrets/proxyma_wire_digest_key' "$root/$compose"
done
grep -q 'file: ./local/secrets/minio_app_password' "$root/docker-compose.yml"
grep -q 'file: ./local/secrets/minio_app_password' "$root/docker-compose.prod.yml"
grep -q '/local/secrets/\*' "$root/.gitignore"
grep -q 'local/secrets/' "$root/.dockerignore"
git -C "$root" check-ignore local/secrets/not-a-secret >/dev/null
git -C "$root" check-ignore local/secrets/.gitignore >/dev/null && exit 1 || true
echo 'Secrets contract passed'
