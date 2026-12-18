# P1 — Минимальный стек MCP для экономии токенов (Read-Only PostgreSQL + Context7)

## Цель
Ускорить работу AI-исполнителей (Codex / Astra, Antigravity / Opus) и сократить расход токенов за счёт точечных легковесных MCP-серверов без перегрузки системного контекста.

## Задачи
1. **Read-Only PostgreSQL MCP** — подобрать лучший стабильный пакет (например, `@modelcontextprotocol/server-postgres` или `postgres-mcp` в строго read-only режиме) для интроспекции схемы, индексов, `EXPLAIN` и безопасных `SELECT`-запросов к dev БД `agelto_dev-postgres-1` (без права `UPDATE`/`DELETE`).
2. **Context7 MCP** (`@upstash/context7-mcp`) — актуальная документация по версиям библиотек (Laravel, Filament, Pest, Spatie Settings, Rust `sqlx`/`tokio`).
3. **Аудит кандидатов** — проверить, есть ли ещё максимум 1 действительно полезный легковесный MCP для стека Agelto (без комбайнов на 30+ тулов).
4. **Подключение и проверка** — прописать конфиги в **Codex** (`~/.codex/config.toml`) и **Antigravity** (`~/.gemini/config/mcp_config.json`), проверить работоспособность и зафиксировать в документации/бэклоге.

## Критерии приёмки
- Read-Only PostgreSQL MCP и Context7 MCP установлены, настроены в Codex и Antigravity и отвечают на тестовые запросы.
- PostgreSQL MCP гарантированно read-only (мутации невозможны).
- Контекст не перегружен лишними инструментами.

## Решение и конфиги

**Рекомендация на 18.12.2026** — оставить CodeGraph для кода, добавить PostgreSQL и Context7 по stdio. Это четыре новых инструмента на клиент. Инструкции ниже подготовлены для этой машины. Установка, выдача прав и проверка на живом стенде остаются открытыми.

| Где проверено | Что уже объявлено |
| --- | --- |
| `~/.codex/config.toml`, раздел `mcp_servers` | `figma`, `node_repl`, `playwright`, `codegraph` |
| `~/.gemini/config/mcp_config.json`, раздел `mcpServers` | `figma`, `codegraph` |
| Проектные `.codex/config.toml` и `.mcp.json` | `maind`, `codegraph`, `perplexity`, `skm` |

- [DBHub 2.2.0](https://github.com/bytebase/dbhub/releases/tag/v2.2.0) даёт `search_objects` для схемы и индексов, `execute_sql` для выборок и обычного `EXPLAIN`. [Режим PostgreSQL](https://dbhub.ai/config/read-only-mode) проверяет синтаксическое дерево SQL и выполняет запрос в `BEGIN READ ONLY`. [Эталонный server-postgres](https://github.com/modelcontextprotocol/servers-archived/tree/main/src/postgres) в архиве. С [postgres-mcp](https://pypi.org/project/postgres-mcp/) пришли бы лишние средства диагностики.
- [Context7 4.9.14](https://github.com/upstash/context7/releases/tag/%40upstash%2Fcontext7-mcp%404.9.14) — только `resolve-library-id` и `query-docs`. Версию брать из lock-файла. В `composer.lock` сейчас Laravel 13.46.0, Filament 5.12.1, Pest 5.3.7 и Spatie Settings 3.10.2. В `tools/agelto-supervisor/Cargo.lock` Tokio 1.54.1. В проверенных `tools/**/Cargo.lock` нет `sqlx`. Во внешний сервис отправлять только публичные названия, версии и вопросы об API, без кода проекта, данных БД и секретов.
- Четвёртый сервер не добавлять. [Laravel Boost](https://laravel.com/php/docs/13.x/boost) уже объявлен в `.vscode/mcp.json`. Документация и схема пересекаются с выбранными инструментами, а выполнение PHP через Tinker выходит за рамки чтения.

### 1. Подключение только к dev

Из корня проекта проверить `docker port agelto_dev-postgres-1 5432/tcp`. По [Compose](../docker-compose.yml) и локальному `.env` ожидается `127.0.0.1:55435`, БД `agelto`. В сети Compose адрес `postgres:5432`, оба MCP запускаются на хосте. При несовпадении порта сначала установить, какой контейнер слушает адрес.

**Однократная подготовка администратором после отдельного согласования изменения dev БД.** Ниже минимальный доступ к `public.migrations` для проверки. Для рабочих выборок добавлять `GRANT SELECT` поимённо на согласованные таблицы или представления. Не выдавать доступ ко всем текущим и будущим таблицам, не использовать логин приложения.

```bash
docker exec -it agelto_dev-postgres-1 sh -c 'exec psql -X -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d agelto'
```

В открывшемся psql выполнить следующий блок для **новой** роли. Для `\password` сгенерировать в менеджере паролей 32 случайных латинских буквы и цифры. Сохранить пароль для шага 2.

```sql
BEGIN;
CREATE ROLE agelto_mcp_ro LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE
    NOINHERIT NOREPLICATION NOBYPASSRLS;
GRANT CONNECT ON DATABASE agelto TO agelto_mcp_ro;
GRANT USAGE ON SCHEMA public TO agelto_mcp_ro;
GRANT SELECT ON TABLE public.migrations TO agelto_mcp_ro;
ALTER ROLE agelto_mcp_ro SET default_transaction_read_only = on;
ALTER ROLE agelto_mcp_ro SET statement_timeout = '5s';
ALTER ROLE agelto_mcp_ro SET lock_timeout = '1s';
COMMIT;
\password agelto_mcp_ro
\q
```

**До включения MCP** войти через `psql -X -W -h 127.0.0.1 -p 55435 -U agelto_mcp_ro -d agelto`. Проверить [эффективные права](https://www.postgresql.org/docs/current/functions-info.html), включая [PUBLIC](https://www.postgresql.org/docs/current/ddl-priv.html). Ожидаются `on`, `t` для чтения и нули в четырёх счётчиках.

```sql
SELECT current_setting('transaction_read_only') AS ro,
       has_table_privilege('public.migrations', 'SELECT') AS can_read,
       (SELECT count(*) FROM pg_auth_members WHERE member = 'agelto_mcp_ro'::regrole) AS memberships,
       (SELECT count(*) FROM pg_namespace WHERE has_schema_privilege(oid, 'CREATE')) AS writable_schemas,
       (SELECT count(*) FROM pg_class WHERE relkind IN ('r','p','v','m','f') AND
          (has_any_column_privilege(oid, 'INSERT,UPDATE') OR
           has_table_privilege(oid, 'DELETE,TRUNCATE,TRIGGER'))) AS writable_relations,
       (SELECT count(*) FROM pg_class WHERE relkind = 'S' AND
          has_sequence_privilege(oid, 'USAGE,UPDATE')) AS writable_sequences;
```

При расхождении остановиться. Роль не должна владеть объектами. Перед подключением проверить доступные функции с побочными эффектами, особенно `SECURITY DEFINER`. Список таких функций с правами владельца даёт запрос ниже.

```sql
SELECT p.oid::regprocedure AS review_before_use
FROM pg_proc p
WHERE p.prosecdef AND has_schema_privilege(p.pronamespace, 'USAGE')
  AND has_function_privilege(p.oid, 'EXECUTE');
```

Выйти из psql через `\q`. Не менять глобальные права `PUBLIC` на общем стенде. [Настройка по умолчанию](https://www.postgresql.org/docs/current/sql-set-transaction.html) изменяема. Защиту данных Agelto обеспечивают вместе права роли и транзакция DBHub. Если исключить побочные эффекты на основном экземпляре нельзя, для строгой изоляции подключать только физическую реплику в режиме чтения.

### 2. Установка на хосте и секреты

Оба пакета из npm, `uvx` не требуется. На этом хосте Node.js 26.13.1 из nvm. Абсолютный путь в конфигурациях позволяет запускать его из графического клиента без загрузки nvm. При смене Node обновить путь в обоих клиентах.

```bash
(
  set -e
  umask 077
  prefix="$HOME/.local/share/agelto-mcp"
  mkdir -p "$prefix"
  npm install --prefix "$prefix" --save-exact --no-audit --no-fund \
    @bytebase/dbhub@2.2.0 @upstash/context7-mcp@4.9.14
  npm ls --prefix "$prefix" --depth=0
)
```

При первой настройке в Bash ввести пароль роли и [ключ Context7](https://context7.com/dashboard) скрытым вводом. [Context7 для stdio](https://context7.com/docs/resources/developer) читает `CONTEXT7_API_KEY`. [Node](https://nodejs.org/api/cli.html#--env-filefile) загрузит каждому процессу свой файл вне репозитория. Не вставлять значения в аргументы, клиентские конфиги или чат.

```bash
(
  set +x
  set -eC
  umask 077
  dir="$HOME/.config/agelto/mcp"
  mkdir -p "$dir"
  chmod 700 "$dir"
  read -rsp 'Пароль agelto_mcp_ro: ' pw
  printf '\n'
  read -rsp 'Ключ Context7: ' key
  printf '\n'
  [[ "$pw" =~ ^[a-zA-Z0-9]{32}$ && -n "$key" ]] || exit 1
  printf 'AGELTO_MCP_PASSWORD=%s\n' "$pw" > "$dir/postgres.env"
  printf "CONTEXT7_API_KEY='%s'\n" "$key" > "$dir/context7.env"
)
```

Сохранить [конфигурацию DBHub](https://dbhub.ai/config/toml) в `~/.config/agelto/mcp/dbhub.toml`. Оставить `${AGELTO_MCP_PASSWORD}` буквально. Лимит времени указан в секундах, пул рассчитан на один процесс.

```toml
[[sources]]
id = "agelto"
type = "postgres"
host = "127.0.0.1"
port = 55435
database = "agelto"
user = "agelto_mcp_ro"
password = "${AGELTO_MCP_PASSWORD}"
connection_timeout = 5
query_timeout = 5
pool_max_connections = 2

[[tools]]
name = "execute_sql"
source = "agelto"
readonly = true
max_rows = 50

[[tools]]
name = "search_objects"
source = "agelto"
```

### 3. Конфиги клиентов

Добавить в конец [конфига Codex](https://developers.openai.com/codex/config-reference) `~/.codex/config.toml`, сохранив текущие секции.

```toml
[mcp_servers.agelto_postgres]
command = "/home/vostrikov/.nvm/versions/node/v26.13.1/bin/node"
args = [
  "--env-file=/home/vostrikov/.config/agelto/mcp/postgres.env",
  "/home/vostrikov/.local/share/agelto-mcp/node_modules/@bytebase/dbhub/dist/index.js",
  "--transport", "stdio", "--config", "/home/vostrikov/.config/agelto/mcp/dbhub.toml"
]
enabled_tools = ["search_objects", "execute_sql"]

[mcp_servers.context7]
command = "/home/vostrikov/.nvm/versions/node/v26.13.1/bin/node"
args = [
  "--env-file=/home/vostrikov/.config/agelto/mcp/context7.env",
  "/home/vostrikov/.local/share/agelto-mcp/node_modules/@upstash/context7-mcp/dist/index.js",
  "--transport", "stdio"
]
enabled_tools = ["resolve-library-id", "query-docs"]
```

В [Antigravity](https://antigravity.google/docs/mcp/) `~/.gemini/config/mcp_config.json` объединить **внутренние** поля `mcpServers` с существующими `figma` и `codegraph`. Не создавать второй ключ `mcpServers`.

```json
{
  "mcpServers": {
    "agelto_postgres": {
      "command": "/home/vostrikov/.nvm/versions/node/v26.13.1/bin/node",
      "args": [
        "--env-file=/home/vostrikov/.config/agelto/mcp/postgres.env",
        "/home/vostrikov/.local/share/agelto-mcp/node_modules/@bytebase/dbhub/dist/index.js",
        "--transport", "stdio", "--config", "/home/vostrikov/.config/agelto/mcp/dbhub.toml"
      ],
      "enabledTools": ["search_objects", "execute_sql"]
    },
    "context7": {
      "command": "/home/vostrikov/.nvm/versions/node/v26.13.1/bin/node",
      "args": [
        "--env-file=/home/vostrikov/.config/agelto/mcp/context7.env",
        "/home/vostrikov/.local/share/agelto-mcp/node_modules/@upstash/context7-mcp/dist/index.js",
        "--transport", "stdio"
      ],
      "enabledTools": ["resolve-library-id", "query-docs"]
    }
  }
}
```

Оба файла пользовательские. Другие проекты этого пользователя тоже смогут обращаться к dev через MCP. Отключать `agelto_postgres` вне доверенных рабочих пространств.

### 4. Проверка после подключения

Перезапустить оба клиента. В каждом проверить статус серверов и по два инструмента (в Codex — `/mcp`), затем выполнить вызовы без записи.

1. `search_objects` с `{"object_type":"index","schema":"public","table":"migrations","limit":5}` должен вернуть индексы таблицы.
2. Через `execute_sql` по одному выполнить запросы ниже. Ожидаются `agelto`, `agelto_mcp_ro`, `on`, затем до пяти строк и план без выполнения запроса. Для проверки фильтра отдельно передать `BEGIN READ WRITE` — DBHub должен отклонить команду. При успехе отключить сервер и проверить конфигурацию. Не пробовать запись в рабочие таблицы.

   ```sql
   SELECT current_database(), current_user, current_setting('transaction_read_only');
   SELECT id, batch FROM public.migrations ORDER BY id DESC LIMIT 5;
   EXPLAIN SELECT id FROM public.migrations WHERE id = 1;
   ```

3. Вызвать `resolve-library-id` с `{"libraryName":"Laravel","query":"Laravel 13 Eloquent eager loading"}`. Передать выбранный ID документации Laravel в `query-docs` как `libraryId`, указать `version` равной `"13.46.0"` и `query` равным `"Eloquent eager loading with()"`. Проверить пример и ссылку на документацию нужной ветки. Совпадение точной версии в индексе не гарантировано.
