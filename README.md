# Enrolment sync

A SIS export CSV is loaded into PostgreSQL. The same import core serves a CLI, a small HTTP API, a React UI, and an MCP server.

Flow: upload, parse, validate, diff preview, apply. After an accepted row is applied, the stored enrolment matches the file. Rows that fail validation, clash, or are older than what is stored are reported and not written. Importing the same file again changes nothing.

## Setup

PostgreSQL 16, PHP 8.4, and Node 22. Docker Compose starts all three:

```bash
docker compose up --build
docker compose run --rm api php bin/sync create-schema
```

The UI is at http://localhost:5173 and the API is at http://localhost:8080.

To run it on the host instead, copy `.env.example` and point it at your database, then:

```bash
php bin/sync create-schema
php -d memory_limit=128M -d upload_max_filesize=64M -d post_max_size=64M -d max_execution_time=0 \
  -S 127.0.0.1:8080 -t public public/index.php
```

In another terminal:

```bash
cd web
npm install
npm run dev
```

## Configuration

Nothing is hard-coded. The connection is read from the environment:

| Variable | Default |
| --- | --- |
| `DB_HOST` | `localhost` |
| `DB_PORT` | `5432` |
| `DB_NAME` | `sync` |
| `DB_USER` | `sync` |
| `DB_PASSWORD` | `sync` |

Inside Compose, `DB_HOST` is `db`. The UI dev server proxies `/api` to `API_PROXY` (default `http://127.0.0.1:8080`, `http://api:8080` in Compose).

## CLI

```bash
php bin/sync create-schema
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
php bin/sync import --file sample/enrolments_sample.csv --format=text
```

`--dry-run` does not modify the database. `--format=json` prints `{"rows":[{"line":1,"action":"create","reason":"ok"}]}`. `line` is the 1-based data row, excluding the header. Text output is the same facts plus a count line. Errors go to stderr and the process exits 1.

## UI

Open the Vite app, choose a CSV, and press Preview. Filter the diff by action, then Apply import. Download `rejects.csv` for rows that were skipped or in conflict. The table shows the first 1000 rows; the counts cover the whole file.

## API

- `POST /api/preview` with a multipart `file` field. Optional `limit` (1–1000, default 300). Returns a token, summary counts, and rows.
- `POST /api/apply` with JSON `{"token":"..."}`. Refuses a missing, unknown, or already used token.
- `GET /api/rejects?token=...` downloads `rejects.csv`.

## MCP

```bash
php mcp/server.php
```

Stdio server with `preview_import` (`file` path) and `apply_import` (`token`). `apply_import` refuses to run without a token from `preview_import` for that file.

## Tests

The tests use the configured database and truncate it.

```bash
php tests/import_test.php
php tests/api_test.php
php tests/mcp_test.php
```

`import_test.php` includes a 200,000 row import under `memory_limit=128M`. It takes about a minute.
