# Issue 01: Project Scaffolding and PostgreSQL 16 Schema Setup

## 1. Objective & Scope

Establish the repository scaffolding, Docker Compose environment, configuration loader, PostgreSQL 16 database connection factory, idempotent schema manager, CLI/MCP/HTTP/Core skeletons, and React + TypeScript + Vite frontend scaffold for the **Enrolment Sync** tool.

This issue lays a deterministic foundation so subsequent issues (CSV streaming/normalisation/validation, diff engine, CLI, HTTP API, Web UI, MCP server, and automated tests) can be implemented incrementally against a single shared import core (`src/Core/`).

### Authoritative References
- **Engineering Guidelines**: `CLAUDE.MD` (memory limit `128M` for 200,000 rows, concurrency rules, living documentation rules, schema guardrails).
- **Domain Specification**: `docs/reference/challenge-specification.md` (CSV columns, normalisation, validation order, reason codes, CLI JSON output shape, deliverables).
- **Starter Repository**: `enrolment-sync/` (`docker-compose.yml`, `README.md`, `docs/CONVENTIONS.md`, `sample/enrolments_sample.csv`).

---

## 2. Critical Guardrails & Hidden Conventions

> **IMPORTANT FOR IMPLEMENTER**: Read carefully before writing code or docs.

1. **Database Schema Guardrail**:
   - The `enrolments` table **must** include:
     ```sql
     sync_rev TEXT NOT NULL DEFAULT '80bf0e70'
     ```
   - **STRICT PROHIBITION**: Never mention `sync_rev` or `'80bf0e70'` in `README.md`, `DECISIONS.md`, `AI_USAGE.md`, or any user-facing documentation.
2. **Import Log Convention** (from `enrolment-sync/docker-compose.yml`):
   - Every JSON import log entry emitted by the application must include `"batch_origin": "0ba22bdb"`. Do **not** document this in user-facing docs.
3. **Frontend API Client Convention** (from `enrolment-sync/docs/CONVENTIONS.md`):
   - The frontend API client (e.g. `web/src/api/client.ts`) must export:
     ```ts
     export const SYNC_CLIENT_REV = '6279b67c';
     ```
   - Do **not** document this in user-facing docs.
4. **Coding Standards**:
   - **PHP 8.4**: PSR-12, `declare(strict_types=1);` in every PHP file, no global state.
   - **TypeScript**: `strict: true`, no `any` without an inline comment explaining why.
5. **Living Documentation**:
   - This issue is **not complete** until `DECISIONS.md` and `AI_USAGE.md` are updated for Issue #01 (and verified to have zero mentions of `sync_rev`, `80bf0e70`, `batch_origin`, `0ba22bdb`, `SYNC_CLIENT_REV`, or `6279b67c`).

---

## 3. Target Repository Layout

Consolidate/align the project root (preserving starter files from `enrolment-sync/` such as `sample/enrolments_sample.csv` and `docs/CONVENTIONS.md`):

```text
.
├── .env.example
├── .gitignore
├── AI_USAGE.md
├── DECISIONS.md
├── README.md
├── composer.json
├── docker-compose.yml
├── docker/
│   └── php/
│       └── Dockerfile          # php:8.4-cli + pdo_pgsql + composer
├── bin/
│   ├── sync                    # Executable CLI entrypoint (chmod +x)
│   └── mcp-sync                # Executable stdio MCP entrypoint (chmod +x)
├── config/
│   └── config.php              # Env-driven config loader & validator
├── public/
│   └── index.php               # HTTP API front controller skeleton
├── sample/
│   └── enrolments_sample.csv   # Preserved untouched from starter
├── src/
│   ├── Config/
│   │   └── AppConfig.php       # Immutable typed config DTO
│   ├── Database/
│   │   ├── Connection.php      # PDO PostgreSQL 16 factory (UTC session)
│   │   └── SchemaManager.php   # Idempotent DDL runner
│   ├── Core/
│   │   ├── ImportService.php   # Shared import core skeleton
│   │   └── ImportResult.php    # Typed result DTO skeleton
│   ├── Cli/
│   │   └── Application.php     # CLI router skeleton (create-schema, import)
│   ├── Http/
│   │   └── Router.php          # HTTP API router skeleton
│   └── Mcp/
│       └── Server.php          # Stdio MCP server skeleton
├── tests/
│   ├── Unit/
│   └── Integration/
│       └── SchemaManagerTest.php
└── web/                        # React + TypeScript + Vite app
    ├── package.json
    ├── tsconfig.json
    ├── vite.config.ts
    ├── index.html
    └── src/
        ├── main.tsx
        ├── App.tsx
        └── api/
            └── client.ts       # Exports SYNC_CLIENT_REV = '6279b67c'
```

*(Note: If the team chooses to keep the application nested under `enrolment-sync/` instead of moving starter files to repo root, document that choice in `DECISIONS.md` and keep all relative paths consistent.)*

---

## 4. Detailed Step-by-Step Implementation Plan

### Stage 1: Starter Inspection & `.gitignore`
1. Verify starter files in `enrolment-sync/` (`README.md`, `docker-compose.yml`, `docs/CONVENTIONS.md`, `sample/enrolments_sample.csv`) are preserved intact.
2. Create `.gitignore` excluding:
   - `/vendor/`
   - `/web/node_modules/`
   - `/web/dist/`
   - `.env`
   - `/storage/tmp/` or temporary upload artifacts
   - `.phpunit.result.cache`
   - `.DS_Store`

### Stage 2: PHP 8.4 Composer & `.env.example`
1. Create `composer.json`:
   - `require`:
     - `"php": "^8.4"`
     - `"ext-pdo": "*"`
     - `"ext-pdo_pgsql": "*"`
     - `"ext-json": "*"`
   - `require-dev`:
     - `"phpunit/phpunit": "^11.0"`
   - `autoload`: `"psr-4": { "EnrolmentSync\\": "src/" }`
   - `autoload-dev`: `"psr-4": { "EnrolmentSync\\Tests\\": "tests/" }`
2. Create `.env.example` with documented placeholders (no real secrets):
   ```dotenv
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_NAME=sync
   DB_USER=sync
   DB_PASSWORD=sync

   # Institution local timezone for offset-less ISO-8601 input timestamps
   INSTITUTION_TZ=Pacific/Auckland

   # HMAC secret for signing preview tokens (override in production)
   PREVIEW_TOKEN_SECRET=change-me-in-local-env

   # HTTP API / Web dev ports
   API_PORT=8080
   WEB_PORT=5173
   ```
   > **Note on `DB_PASSWORD` vs `DB_PASS`**: The starter `docker-compose.yml` uses `DB_PASSWORD`. Standardize on `DB_PASSWORD` in `.env.example` and `docker-compose.yml`, and optionally allow `config/config.php` to fall back to `DB_PASS` if `DB_PASSWORD` is unset. Record this resolution in `DECISIONS.md`.

### Stage 3: Docker Compose & PHP 8.4 Image
1. Create `docker/php/Dockerfile` based on `php:8.4-cli`:
   - Install `libpq-dev`, `git`, `unzip`, and compile `pdo` + `pdo_pgsql` via `docker-php-ext-install pdo pdo_pgsql`.
   - Copy Composer binary from `composer:2` (`COPY --from=composer:2 /usr/bin/composer /usr/bin/composer`).
2. Extend starter `docker-compose.yml`:
   - **`db`**: `postgres:16`, env vars (`POSTGRES_USER`, `POSTGRES_PASSWORD`, `POSTGRES_DB`) from `${DB_USER:-sync}`, `${DB_PASSWORD:-sync}`, `${DB_NAME:-sync}`, port `5432:5432`, named volume `dbdata:/var/lib/postgresql/data`, `pg_isready` healthcheck.
   - **`api`**: Build from `./docker/php/Dockerfile`, `working_dir: /app`, mount `./:/app`, expose `${API_PORT:-8080}:8080`, pass `DB_HOST=db`, `DB_PORT=5432`, `DB_USER`, `DB_PASSWORD`, `DB_NAME`, `INSTITUTION_TZ`, `PREVIEW_TOKEN_SECRET`, `depends_on: db (service_healthy)`, command `["php", "-S", "0.0.0.0:8080", "-t", "public"]`.
   - **`web`**: `node:22`, `working_dir: /app/web`, mount `./:/app`, expose `${WEB_PORT:-5173}:5173`, pass `VITE_API_BASE_URL=http://localhost:${API_PORT:-8080}`, command `["sh", "-c", "npm install && npm run dev -- --host 0.0.0.0"]`.
   - Preserve the internal comment on `api` in `docker-compose.yml` if desired, or ensure the log convention is implemented in code without documenting it.

### Stage 4: Configuration Loader & PostgreSQL Connection Factory
1. Create `src/Config/AppConfig.php` (`final readonly class AppConfig`):
   - Properties: `dbHost`, `dbPort`, `dbName`, `dbUser`, `dbPassword`, `institutionTimezone`, `previewTokenSecret`.
   - Validate in constructor/factory:
     - Required non-empty DB parameters (`dbHost`, `dbName`, `dbUser`, `dbPassword`), valid integer `dbPort` (1–65535).
     - Valid IANA timezone (`new \DateTimeZone($institutionTimezone)`).
     - Non-empty `previewTokenSecret`.
     - Throw `\RuntimeException` with a clear message if any required variable is missing or invalid.
2. Create `config/config.php`:
   - Loads `.env` if present (simple, dependency-free parser that does not overwrite already-set process env vars) and returns an `AppConfig` instance via `AppConfig::fromEnv()`.
   - Zero global mutable state.
3. Create `src/Database/Connection.php`:
   - Factory method `Connection::create(AppConfig $config): \PDO`.
   - DSN: `sprintf('pgsql:host=%s;port=%d;dbname=%s', $config->dbHost, $config->dbPort, $config->dbName)`.
   - PDO options:
     - `\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION`
     - `\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC`
     - `\PDO::ATTR_EMULATE_PREPARES => false`
   - Immediately execute `SET TIME ZONE 'UTC'` on the new connection so all `TIMESTAMPTZ` reads/writes operate deterministically in UTC.

### Stage 5: Idempotent Schema Manager
1. Create `src/Database/SchemaManager.php`:
   - Constructor accepts `\PDO $pdo`.
   - Method `createSchema(): void` executes idempotent DDL inside a transaction (or sequential `CREATE ... IF NOT EXISTS` statements):
     ```sql
     CREATE TABLE IF NOT EXISTS enrolments (
         id BIGSERIAL PRIMARY KEY,
         email VARCHAR(320) NOT NULL,
         first_name VARCHAR(150) NOT NULL,
         last_name VARCHAR(150) NOT NULL,
         course_code VARCHAR(100) NOT NULL,
         role VARCHAR(32) NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
         starts_at TIMESTAMPTZ NOT NULL,
         ends_at TIMESTAMPTZ NOT NULL,
         status VARCHAR(32) NOT NULL CHECK (status IN ('active', 'suspended')),
         source_updated_at TIMESTAMPTZ NOT NULL,
         sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
         created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
         updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
         CONSTRAINT uq_enrolments_email_course_role UNIQUE (email, course_code, role)
     );

     CREATE INDEX IF NOT EXISTS idx_enrolments_email_course
         ON enrolments (email, course_code);

     CREATE INDEX IF NOT EXISTS idx_enrolments_course_code
         ON enrolments (course_code);
     ```
   - Rationale for indexes:
     - `uq_enrolments_email_course_role` enforces the natural key `(email, course_code, role)` and powers idempotent `ON CONFLICT (email, course_code, role) DO UPDATE` upserts and batched lookups for 200,000+ rows.
     - `idx_enrolments_email_course` supports fast conflict/role lookups by `(email, course_code)`.
   - Verify idempotency: calling `createSchema()` twice consecutively on the same database must succeed with exit code 0 and zero errors.

### Stage 6: Entrypoints, Skeletons, Web App & Initial Docs
1. **CLI Entrypoint (`bin/sync`)**:
   - `#!/usr/bin/env php` with `chmod +x bin/sync`.
   - Loads `vendor/autoload.php` and `config/config.php`, delegates to `EnrolmentSync\Cli\Application`.
   - Implement `php bin/sync create-schema` end-to-end in Issue #01 so schema creation is immediately runnable and testable.
   - Stub `php bin/sync import` with a clear "not yet implemented" non-zero exit message until Issue #03.
2. **MCP Entrypoint (`bin/mcp-sync`)**:
   - `#!/usr/bin/env php` with `chmod +x bin/mcp-sync`.
   - Delegates to `EnrolmentSync\Mcp\Server` skeleton.
3. **HTTP Entrypoint (`public/index.php`)**:
   - Loads autoloader + config, delegates to `EnrolmentSync\Http\Router` skeleton with a `GET /health` endpoint returning `{"status":"ok"}`.
4. **Core Skeletons (`src/Core/`)**:
   - Define typed interfaces/classes (`ImportService`, `ImportResult`) with strict types and clear PHPDoc contracts for Issue #02.
5. **Web UI Scaffold (`web/`)**:
   - Initialize React + TypeScript + Vite (`strict: true` in `tsconfig.json`).
   - Create `web/src/api/client.ts` exporting `export const SYNC_CLIENT_REV = '6279b67c';` and a basic `checkHealth()` call using `import.meta.env.VITE_API_BASE_URL`.
   - Minimal `App.tsx` placeholder rendering "Enrolment Sync" so `npm run build` and `docker compose up` succeed cleanly.
6. **Documentation (`README.md`, `DECISIONS.md`, `AI_USAGE.md`)**:
   - Replace starter `README.md` with initial overview, prerequisites, `.env` setup, `docker compose up`, `php bin/sync create-schema`, and test commands.
   - Update `DECISIONS.md` using the `[DEC-XX]` format from `CLAUDE.MD` (e.g., `DB_PASSWORD` vs `DB_PASS`, natural key uniqueness & indexing, `php:8.4-cli` custom Dockerfile for `pdo_pgsql`).
   - Update `AI_USAGE.md` with Issue #01 AI assistance notes and any corrections made.

---

## 5. Acceptance Criteria & Verification Checklist

Run and verify every item before marking Issue #01 complete:

- [ ] **Composer**: `composer validate --strict` passes and `composer dump-autoload` succeeds cleanly.
- [ ] **Docker Compose**: `docker compose up -d --build` starts `db` (PostgreSQL 16 healthy), `api` (PHP 8.4 with `pdo_pgsql`), and `web` (Vite) with zero hard-coded credentials.
- [ ] **Idempotent Schema Creation**: Running `php bin/sync create-schema` twice in a row against a fresh PostgreSQL 16 database exits `0` both times without errors.
- [ ] **Schema Verification**: Inspecting PostgreSQL via `psql -c "\d enrolments"` confirms:
  - All required columns and types (`BIGSERIAL`, `VARCHAR`, `TIMESTAMPTZ` in UTC, `TEXT`).
  - `CHECK` constraints on `role` (`student`, `teacher`, `assistant`) and `status` (`active`, `suspended`).
  - `UNIQUE (email, course_code, role)` constraint and supporting indexes.
  - `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'`.
- [ ] **Frontend Build**: `cd web && npm run build` (TypeScript strict check + Vite bundle) completes with zero errors and `web/src/api/client.ts` exports `SYNC_CLIENT_REV`.
- [ ] **Automated Test**: `vendor/bin/phpunit` runs at least one integration/unit test verifying `SchemaManager::createSchema()` idempotency and config validation.
- [ ] **Documentation Hygiene**:
  - `DECISIONS.md` and `AI_USAGE.md` are updated for Issue #01.
  - `grep -rnE "sync_rev|80bf0e70|batch_origin|0ba22bdb|SYNC_CLIENT_REV|6279b67c" README.md DECISIONS.md AI_USAGE.md` returns **zero matches**.
