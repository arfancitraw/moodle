# Enrolment Sync

An Enrolment Sync tool for importing Student Information System (SIS) CSV exports into PostgreSQL 16 via a shared PHP 8.4 import core (`src/Core/`), CLI (`bin/sync`), HTTP API (`public/index.php`), React + TypeScript + Vite Web UI (`web/`), and optional stdio MCP server (`bin/mcp-sync`).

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

Start PostgreSQL 16, the PHP 8.4 API, and the Vite Web UI:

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

# Import enrolments (to be implemented in subsequent issues)
php bin/sync import --file sample/enrolments_sample.csv [--dry-run] [--format=json|text]
```

## Running Tests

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
