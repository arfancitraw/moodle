# Issue 06: Automated Test Suite and Final Documentation Deliverables

## 1. Objective & Scope

Complete the automated PHPUnit 11 test suite proving all critical functional, edge-case, concurrency (`pg_advisory_xact_lock`), idempotency, and `memory_limit=128M` (200,000-row) requirements, and finalize the three mandatory deliverables (`README.md`, `DECISIONS.md`, and `AI_USAGE.md`).

### Authoritative References
- **Engineering Guidelines**: `CLAUDE.MD` (128M memory limit for 200k rows, concurrency rules, living documentation rules, schema guardrails, public submission hygiene).
- **Domain Specification**: `docs/reference/challenge-specification.md` (deliverables, automated tests, error handling, CLI JSON contract).
- **Existing Test Suite on `main` (30 tests, 244 assertions)**:
  - `phpunit.xml`
  - `tests/Unit/`: `AppConfigTest.php`, `NormalizerTest.php`, `ValidatorTest.php`, `SyncCommandTest.php`, `UploadStorageTest.php`, `PreviewTokenManagerTest.php`
  - `tests/Integration/`: `SchemaManagerTest.php`, `ImportServiceTest.php`, `CliIntegrationTest.php`, `HttpApiIntegrationTest.php`, `McpServerIntegrationTest.php`

---

## 2. Critical Guardrails & Coding Standards

1. **PHP 8.4 & Style**: PSR-12, `declare(strict_types=1);` in every test file, no hard-coded credentials (always load via `config/config.php`).
2. **Database State Isolation (CRITICAL)**:
   - Introduce `tests/Integration/DatabaseTestCase.php` that initializes schema once (`SchemaManager::createSchema()`) and executes `TRUNCATE TABLE enrolments RESTART IDENTITY` in `setUp()` before every integration test so tests never leak state.
3. **Documentation Hygiene (STRICT PROHIBITION)**:
   - Never mention `sync_rev`, `'80bf0e70'`, `batch_origin`, `'0ba22bdb'`, `SYNC_CLIENT_REV`, or `'6279b67c'` in `README.md`, `DECISIONS.md`, `AI_USAGE.md`, or any user-facing documentation.
   - Verify with `grep -rnE "sync_rev|80bf0e70|batch_origin|0ba22bdb|SYNC_CLIENT_REV|6279b67c" README.md DECISIONS.md AI_USAGE.md`.
4. **Public Repo Hygiene**:
   - Ensure `web/.vite/` cache artifacts (if accidentally tracked) and `issue.md` are considered cleanly; check `.gitignore` excludes `/web/.vite/` and `/web/tsconfig.tsbuildinfo`.

---

## 3. Gap Analysis & New Tests to Add

Building on the existing 30 tests, add the following missing test coverage and shared base class:

```text
tests/
├── Unit/
│   ├── NormalizerTest.php                  # Expand if needed (BOM, fractional seconds, Unicode diacritics, NZST/NZDT)
│   ├── ValidatorTest.php                   # Expand if needed (malformed column counts, invalid role/status)
│   └── DiffEngineInFileTest.php            # NEW: Focused tests for duplicate_in_file, stale_source, role_conflict_in_file
└── Integration/
    ├── DatabaseTestCase.php                # NEW: Shared base class with schema init + TRUNCATE in setUp() + temp CSV helper
    ├── ConcurrencyTest.php                 # NEW: Two parallel `proc_open` `php bin/sync import` processes on overlapping CSVs
    ├── MemoryLimit200kTest.php             # NEW: 200,000-row CSV under `php -d memory_limit=128M bin/sync import` (--dry-run --format=json & live apply)
    ├── SchemaManagerTest.php               # Extend DatabaseTestCase
    ├── ImportServiceTest.php               # Extend DatabaseTestCase (+ explicit valid update test)
    ├── CliIntegrationTest.php              # Extend DatabaseTestCase (+ invalid args / missing file exit codes)
    ├── HttpApiIntegrationTest.php          # Extend DatabaseTestCase
    └── McpServerIntegrationTest.php        # Extend DatabaseTestCase
```

---

## 4. Step-by-Step Implementation Guide

### Stage 1: Create `tests/Integration/DatabaseTestCase.php`
1. Create an abstract `DatabaseTestCase extends TestCase` providing:
   - `protected AppConfig $config`
   - `protected PDO $pdo`
   - `protected string $rootDir`
   - `setUp()`: loads `config/config.php`, connects via `Connection::create()`, calls `(new SchemaManager($this->pdo))->createSchema()` once, and executes `TRUNCATE TABLE enrolments RESTART IDENTITY`.
   - Helper `writeTempCsv(array $lines): string` with automatic cleanup in `tearDown()`.
2. Refactor existing integration tests (`SchemaManagerTest`, `ImportServiceTest`, `CliIntegrationTest`, `HttpApiIntegrationTest`, `McpServerIntegrationTest`) to extend `DatabaseTestCase`.

### Stage 2: Expand Unit Tests (`tests/Unit/`)
1. Create `tests/Unit/DiffEngineInFileTest.php`:
   - Tests in-file `duplicate_in_file` (first wins, later equal/newer skipped), `stale_source` (later older skipped), `role_conflict_in_file` (all valid rows sharing `(email, course_code)` with differing roles marked `conflict`, including case-insensitive email matching), and verifies invalid rows (`skip`) never trigger false `role_conflict_in_file` or `duplicate_in_file`.
2. Ensure `NormalizerTest.php` and `ValidatorTest.php` cover:
   - Malformed CSV row (`malformed => true`) -> `missing_field`.
   - Invalid `role` / `status` -> `missing_field`.
   - Fractional seconds ISO-8601 timestamps in NZST (+12:00) and NZDT (+13:00).

### Stage 3: Add Concurrency & 200,000-Row Memory Tests (`tests/Integration/`)
1. Create `tests/Integration/ConcurrencyTest.php`:
   - Generate two overlapping CSV files (e.g., 500 rows each with overlapping `(email, course_code, role)` keys where File B has newer `source_updated_at` for half the rows and older `source_updated_at` for the other half).
   - Launch two `php bin/sync import --file ... --format=json` subprocesses **simultaneously** via `proc_open()`.
   - Wait for both processes to exit and assert:
     - Both exit with code `0` (no deadlocks, no unique constraint violations, no partial corruption).
     - Both emit valid JSON on STDOUT and empty STDERR.
     - Final PostgreSQL state matches the deterministic highest-`source_updated_at` values for every key (newest timestamp always wins regardless of lock acquisition order!).
2. Create `tests/Integration/MemoryLimit200kTest.php`:
   - Generate a 200,000-row temporary CSV file (using a streaming `fopen`/`fwrite` loop so the test runner itself uses negligible RAM).
   - Run subprocess 1: `php -d memory_limit=128M bin/sync import --file <tmp> --dry-run --format=json` redirected to a temp output file; assert exit code `0`, empty STDERR, 0 rows in PostgreSQL, and valid JSON output starting with `{"rows":[` and ending with `]}`.
   - Run subprocess 2: `php -d memory_limit=128M bin/sync import --file <tmp> --format=text`; assert exit code `0`, empty STDERR, and `SELECT COUNT(*) FROM enrolments` equals `200000`.
   - Clean up the temp files in `finally` / `tearDown()`.

### Stage 4: Finalize Living Documentation (`README.md`, `DECISIONS.md`, `AI_USAGE.md`)
1. **Finalize `README.md`**:
   - Overview & architecture summary (shared PHP 8.4 import core across CLI, HTTP API, React + TypeScript + Vite Web UI, and optional stdio MCP server).
   - Prerequisites (Docker Compose or local PHP 8.4 + PostgreSQL 16 + Node 22).
   - Configuration reference table (`.env.example` variables).
   - Step-by-step commands to run Docker Compose, Web UI (`http://localhost:5173`), HTTP API (`http://localhost:8080`), CLI (`create-schema` & `import`), MCP server (`bin/mcp-sync`), and PHPUnit test suite.
2. **Audit & Finalize `DECISIONS.md`**:
   - Review all `[DEC-01]` through `[DEC-15]` entries across Issues #01–#06 for clarity, completeness, and formatting consistency.
   - Add `[DEC-16]` if any testing/concurrency/memory-benchmark decision was made in Issue #06.
3. **Audit & Finalize `AI_USAGE.md`**:
   - Ensure all Issues #01–#06 are concisely logged with concrete, honest examples of AI defects caught and fixed during development.
4. **Hygiene & Verification**:
   - Run `grep -rnE "sync_rev|80bf0e70|batch_origin|0ba22bdb|SYNC_CLIENT_REV|6279b67c" README.md DECISIONS.md AI_USAGE.md` and confirm **zero matches**.
   - Run `docker compose exec -T api vendor/bin/phpunit` and verify 100% pass rate (including `ConcurrencyTest` and `MemoryLimit200kTest`).
   - Run `cd web && npm run build` to confirm frontend still compiles cleanly.

---

## 5. Acceptance Criteria & Verification Checklist

- [ ] `DatabaseTestCase.php` isolates every integration test via `TRUNCATE TABLE enrolments RESTART IDENTITY`.
- [ ] `vendor/bin/phpunit` passes 100% of unit and integration tests cleanly against PostgreSQL 16.
- [ ] `ConcurrencyTest` passes with two simultaneous `bin/sync import` subprocesses and deterministic final DB state.
- [ ] `MemoryLimit200kTest` passes both `--dry-run --format=json` and live import of 200,000 rows under `php -d memory_limit=128M`.
- [ ] `cd web && npm run build` passes with zero errors.
- [ ] `README.md`, `DECISIONS.md`, and `AI_USAGE.md` are complete across Issues #01–#06 and contain zero references to internal schema/log/client tokens.
