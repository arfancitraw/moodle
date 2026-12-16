# Enrolment Sync

An Enrolment Sync tool for importing Student Information System (SIS) CSV exports into PostgreSQL 16 via a shared PHP 8.4 import core (`src/Core/`), CLI (`bin/sync`), HTTP API (`public/index.php`), React + TypeScript + Vite Web UI (`web/`), and optional stdio MCP server (`bin/mcp-sync`).

## Architecture

- **Shared Import Core (`src/Core/`)**: Single streaming CSV reader, normaliser (`Pacific/Auckland` -> UTC), strict validator, two-pass memory-bounded diff engine (200,000 rows within `memory_limit=128M`), and `pg_advisory_xact_lock`-protected transactional upserts.
- **CLI (`bin/sync`)**: Supports `create-schema` and `import --file <csv> [--dry-run] [--format=json|text]`.
- **HTTP API (`public/index.php`, `src/Http/`)**: Serves `/api/health`, `/api/imports/preview`, `/api/imports/apply`, and `/api/imports/{token}/rejects.csv`.
- **Web UI (`web/`)**: React + TypeScript + Vite interface for uploading CSVs, filtering diff previews, applying imports, and downloading `rejects.csv`.
- **MCP Server (`bin/mcp-sync`, `src/Mcp/`)**: Optional stdio JSON-RPC 2.0 server exposing `preview_import` and `apply_import` with preview-first token verification.

## Prerequisites

- Docker & Docker Compose
- Or locally: PHP 8.4 (`pdo`, `pdo_pgsql`, `json`), Composer 2, Node.js 22+, and PostgreSQL 16

## Configuration

Copy `.env.example` to `.env` and adjust values as needed:

```bash
cp .env.example .env
```

| Variable | Description | Default |
|---|---|---|
| `DB_HOST` | PostgreSQL hostname | `127.0.0.1` (or `db` in Docker) |
| `DB_PORT` | PostgreSQL port | `5432` |
| `DB_NAME` | Database name | `sync` |
| `DB_USER` | Database user | `sync` |
| `DB_PASSWORD` | Database password (`DB_PASS` also supported) | `sync` |
| `INSTITUTION_TZ` | IANA timezone for offset-less input timestamps | `Pacific/Auckland` |
| `PREVIEW_TOKEN_SECRET` | Secret used to sign preview tokens | `change-me-in-local-env` |
| `API_PORT` | Host port for the PHP HTTP API | `8080` |
| `WEB_PORT` | Host port for the Vite Web UI | `5173` |

## Running with Docker Compose

Start PostgreSQL 16, the PHP 8.4 API (`http://localhost:8080`), and the Vite Web UI (`http://localhost:5173`):

```bash
docker compose up -d --build
```

Install PHP dependencies and initialize the database schema:

```bash
docker compose exec api composer install
docker compose exec api php bin/sync create-schema
```

## CLI Usage

```bash
# Create or verify the PostgreSQL 16 schema (idempotent)
php bin/sync create-schema

# Dry-run with exact JSON output
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Apply import to PostgreSQL
php bin/sync import --file sample/enrolments_sample.csv
```

## Running Tests

Run the full PHPUnit 11 unit and integration test suite (including concurrency and 200,000-row `128M` memory tests):

```bash
docker compose exec api vendor/bin/phpunit
```

To type-check and build the frontend:

```bash
cd web && npm install && npm run build
```

## MCP Server (Optional)

An optional stdio Model Context Protocol (MCP) server is provided at `bin/mcp-sync`, exposing two tools over the shared import core:

- `preview_import` (`{ "file_path": "..." }`): Runs a read-only preview and issues a signed `preview_token` bound to the canonical file path and SHA-256 content hash.
- `apply_import` (`{ "file_path": "...", "preview_token": "..." }`): Refuses to run without a valid, unexpired `preview_token` issued for that exact unmodified file, then applies the import inside a locked transaction.

Run locally or via Docker Compose:

```bash
php bin/mcp-sync
# or via Docker Compose
docker compose exec -i api php bin/mcp-sync
```
