Architectural & Domain Decisions

This document captures every ambiguity identified in the Enrolment Sync specification and records the technical and domain decisions made throughout development. Every issue updates this log as edge cases and design trade-offs are resolved.

Decision Log

[DEC-01] Shared Core Architecture Across CLI, HTTP API, Web UI, and MCP (Issue #01)

Context / Ambiguity: The brief requires a Web UI, CLI, small HTTP API, and optional stdio MCP server sharing one import core, without prescribing framework or IPC boundaries.

Options Considered:

Invoking the CLI binary (bin/sync) via shell subprocess from the HTTP API and MCP server.

Implementing a pure PHP 8.4 domain service (EnrolmentSync\Core\ImportService) invoked directly in-process by CLI, HTTP controllers, and the MCP server.

Decision & Rationale: Chose option 2 (in-process shared ImportService). Direct invocation avoids shell-escaping vulnerabilities, eliminates subprocess startup overhead, provides typed domain objects for HTTP/MCP responses, and keeps streaming memory bounds predictable.

[DEC-02] Email and Display Name Normalisation Rules (Issue #02)

Context / Ambiguity: The brief states "Normalise display names before saving" and "Email addresses identify people. Store them normalised", without defining exact string transformations.

Options Considered:

Force Title Case (mb_convert_case(..., MB_CASE_TITLE)) on first_name and last_name.

Trim outer whitespace and collapse consecutive internal whitespace into a single space while preserving authentic character casing and Unicode diacritics (such as Māori macrons common in New Zealand institutions), while trimming and lowercasing email.

Decision & Rationale: Chose option 2. Forced Title Case corrupts names like McDonald, O'Connor, van der Berg, or de Silva. Collapsing internal whitespace and trimming handles messy SIS exports cleanly while respecting legitimate name casing.

[DEC-03] Boundary Equality for starts_at and ends_at (Issue #02)

Context / Ambiguity: Reason code ends_before_start specifies rejecting rows where ends_at precedes starts_at, leaving ends_at == starts_at unspecified.

Options Considered:

Reject ends_at <= starts_at.

Reject only strict ends_at < starts_at, allowing zero-duration single-day/instantaneous enrolments (ends_at == starts_at).

Decision & Rationale: Chose option 2 (ends_at < starts_at triggers ends_before_start), matching the literal wording "ends before start" while allowing same-timestamp single-session enrolments.

[DEC-04] Tie-Breaking Between duplicate_in_file and stale_source (Issue #02)

Context / Ambiguity: For rows in the same file sharing (email, course_code, role), the brief specifies that the first occurrence wins, a later row with an older source_updated_at is stale_source, and a duplicate row is duplicate_in_file. It does not explicitly distinguish equal timestamps vs. newer timestamps on a later duplicate row.

Options Considered:

Classify later rows with source_updated_at < first.source_updated_at as stale_source, and later rows with source_updated_at >= first.source_updated_at as duplicate_in_file (with the first occurrence still winning per the rule "The first occurrence wins and the later row is skipped").

Allow a later row with a newer source_updated_at to override an earlier row in the same file.

Decision & Rationale: Chose option 1 to strictly satisfy the explicit CLI rule: "duplicate_in_file: a later row with the same email, course and role as an earlier row in the same file. The first occurrence wins and the later row is skipped."

[DEC-05] Interaction Between role_conflict_in_file and Existing Database Records (Issue #02)

Context / Ambiguity: Within a single file, rows sharing (email, course_code) with different roles are all marked conflict (role_conflict_in_file). What if a file contains a single valid row for (email, course_code) with role teacher, while PostgreSQL already has an active student enrolment for that same (email, course_code)?

Options Considered:

Allow multiple roles per (email, course_code) across separate imports, restricting role_conflict_in_file strictly to intra-file conflicts as named.

Also flag cross-database role differences for the same (email, course_code) as conflict (or evaluate against the full reason code enum).

Decision & Rationale: Chose option 1 for role_conflict_in_file because every available reason code in the brief (ok, invalid_email, missing_field, bad_date, ends_before_start, role_conflict_in_file, stale_source, duplicate_in_file) explicitly names role_conflict_in_file as an in-file condition, and unique identity on enrolments is (email, course_code, role).

### [DEC-06] Repository Root Consolidation & Starter Layout (Issue #01)

Context / Ambiguity: Starter files were provided under a nested `enrolment-sync/` directory, while engineering guidelines and reference docs sat at the repository root.

Options Considered:
- Keep all application files nested inside `enrolment-sync/`.
- Consolidate starter assets (`sample/enrolments_sample.csv`, `docs/CONVENTIONS.md`, `docker-compose.yml`) to the repository root so `composer.json`, `bin/sync`, `src/`, `web/`, and `README.md` share a single root.

Decision & Rationale: Consolidated to the repository root so `docker compose up`, `composer`, and `php bin/sync` work directly from the root without extra path prefixes.

### [DEC-07] Database Password Environment Variable Alignment (Issue #01)

Context / Ambiguity: The starter `docker-compose.yml` uses `DB_PASSWORD`, whereas some configuration specs refer to `DB_PASS`.

Options Considered:
- Standardize strictly on `DB_PASSWORD` or strictly on `DB_PASS`.
- Standardize on `DB_PASSWORD` in `.env.example` and `docker-compose.yml`, while allowing `AppConfig::fromEnv()` to fall back to `DB_PASS` if `DB_PASSWORD` is unset.

Decision & Rationale: Chose the fallback approach so both `docker-compose.yml` conventions and `DB_PASS`-based environments work seamlessly without hard-coding credentials.

### [DEC-08] Custom PHP 8.4 Dockerfile for PostgreSQL PDO Support (Issue #01)

Context / Ambiguity: The starter `docker-compose.yml` used `php:8.4-cli`, which does not include `pdo_pgsql` or `composer` by default.

Options Considered:
- Install `pdo_pgsql` at container startup on every run.
- Add `docker/php/Dockerfile` extending `php:8.4-cli` with `libpq-dev`, `pdo_pgsql`, and `composer:2`.

Decision & Rationale: Added `docker/php/Dockerfile` so `docker compose up --build` produces a reproducible PHP 8.4 runtime with PostgreSQL 16 support out of the box.

### [DEC-09] Extra CSV Columns and Offset-Less Timestamp Strictness (Issue #02)

Context / Ambiguity: The sample CSV (`sample/enrolments_sample.csv`) includes an extra `notes` column not listed in the 9 required columns, and the specification states timestamps are "ISO-8601, local time of the institution, which is Pacific/Auckland, no offset".

Options Considered:
- Reject CSV files containing extra columns or accept timestamps with explicit offsets.
- Allow extra columns (ignoring them during import while validating all 9 required columns exist in the header) and strictly require offset-less ISO-8601 timestamps (`YYYY-MM-DDTHH:MM:SS[.ffffff]`) interpreted in `INSTITUTION_TZ`.

Decision & Rationale: Chose option 2 so real-world SIS exports with auxiliary columns like `notes` work out of the box, while offset-carrying or overflow calendar dates (e.g. `2026-02-30`) are deterministically rejected as `bad_date`.

### [DEC-10] Compact Two-Pass Indexing & Transaction Advisory Lock Key (Issue #02)

Context / Ambiguity: Processing 200,000 rows within `memory_limit=128M` requires detecting intra-file `role_conflict_in_file`, `stale_source`, and `duplicate_in_file` without holding 200,000 full row objects in RAM, while serializing concurrent imports.

Options Considered:
- Store full `NormalizedRow` objects in Pass 1 or use temporary SQLite/disk tables.
- Store 16-byte raw `md5` keys mapped to a role bitmask and a packed 64-bit `(line, epoch)` integer in Pass 1, then stream Pass 2 in 1,000-row chunks inside a `pg_advisory_xact_lock(782341902341)` transaction.

Decision & Rationale: Chose compact in-memory Pass 1 indexing + 1,000-row chunked PostgreSQL `VALUES` joins and batched upserts. Verified 200,000 rows complete in ~12s at 48 MB peak memory.

### [DEC-11] CLI Exit Code Convention & Empty CSV JSON Output (Issue #03)

Context / Ambiguity: The specification requires `bin/sync` to handle invalid arguments, missing/malformed files, and DB errors gracefully, and to output `{"rows":[...]}` for `--format=json`, without specifying exact exit codes for row-level rejections vs. process failures or empty header-only CSVs.

Options Considered:
- Exit non-zero whenever any CSV row is `skip` or `conflict`.
- Exit `0` when the import/preview completes normally (even if individual rows are `skip` or `conflict`), exit `1` for runtime/file/CSV-header/DB errors, and exit `2` for invalid CLI arguments/usage; emit `{"rows":[]}` for valid header-only CSVs.

Decision & Rationale: Chose option 2 so automated evaluation scripts can reliably parse `--format=json` output on messy files with `skip`/`conflict` rows while distinguishing CLI syntax errors (`2`) from operational failures (`1`).

### [DEC-12] Lazy JSON Streaming Header for Clean STDERR Errors (Issue #03)

Context / Ambiguity: Streaming JSON row-by-row in `--format=json` must never emit partial/broken JSON to STDOUT if an error occurs before Pass 2 begins.

Options Considered:
- Write `{"rows":[` before calling `ImportService::preview()` / `apply()`.
- Defer writing `{"rows":[` until the first `RowOutcome` arrives in Pass 2 (`$onRow` callback), and emit `{"rows":[]}` only after `preview()` / `apply()` returns without throwing.

Decision & Rationale: Chose lazy header emission so missing files, malformed headers, or DB connection failures throw before any bytes are written to STDOUT, keeping STDOUT completely empty on error.

### [DEC-13] Bounded HTTP Preview Payload & Staged Token Lifecycle (Issue #04)

Context / Ambiguity: Returning 200,000 full row objects in a single `/api/imports/preview` JSON response would exceed PHP's 128M memory budget and freeze the browser DOM. Additionally, `/api/imports/apply` needs to prevent accidental double-submission while still allowing `rejects.csv` download after apply.

Options Considered:
- Buffer all preview rows in PHP memory and delete the staged file immediately on apply.
- Cap `/api/imports/preview` at `MAX_PREVIEW_ROWS = 5000` (with `truncated: true` and full `summary` counts), sign `import_token` with HMAC-SHA256 bound to file SHA-256, mark the token `applied: true` on apply (`409 Conflict` on replay), and retain the staged file for TTL-based cleanup so `rejects.csv` remains downloadable.

Decision & Rationale: Chose option 2 so large files preview safely within 128M, double-clicks return `409 Conflict`, and `rejects.csv` streams directly from disk for the full file.

### [DEC-14] `rejects.csv` Column Schema (Issue #04)

Context / Ambiguity: The brief asks for a downloadable `rejects.csv` of rows that need fixing without prescribing exact column names.

Options Considered:
- Export only `line,action,reason,detail`.
- Export `line,action,reason,error_detail` followed by all 9 original CSV columns (`email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at`).

Decision & Rationale: Chose option 2 so an administrator can open `rejects.csv`, see both why each row failed and the original values, fix them, and re-upload.

### [DEC-15] Stateless HMAC Preview Token Binding for MCP `apply_import` (Issue #05)

Context / Ambiguity: The brief requires `apply_import` to refuse execution without a token that `preview_import` issued for the same file, without specifying whether tokens should be stored in PostgreSQL or signed statelessly, or whether file edits after preview should invalidate the token.

Options Considered:
- Store issued preview tokens in an in-memory array inside `SyncMcpServer` (lost across stdio restarts) or add a new database table.
- Issue stateless base64url + HMAC-SHA256 tokens signed with `PREVIEW_TOKEN_SECRET`, binding `(canonical_path, sha256_file_hash, issued_at, nonce)` with a 30-minute TTL.

Decision & Rationale: Chose stateless HMAC-SHA256 tokens bound to both canonical path and SHA-256 content hash. This works cleanly across stdio process restarts without extra schema tables, rejects cross-file reuse, and detects if the CSV file was modified between `preview_import` and `apply_import`.

### [DEC-16] Deterministic Integration Test Isolation via `DatabaseTestCase` (Issue #06)

Context / Ambiguity: Running unit, CLI, HTTP, MCP, concurrency, and 200k-row tests in a single PHPUnit run requires guaranteed database isolation without leaking rows between test cases.

Options Considered:
- Wrap each test in a rolled-back PDO transaction (which prevents testing `proc_open` CLI subprocesses and `pg_advisory_xact_lock` concurrency).
- Share a `DatabaseTestCase` base class that ensures the schema exists and runs `TRUNCATE TABLE enrolments RESTART IDENTITY` in `setUp()`.

Decision & Rationale: Chose `TRUNCATE TABLE enrolments RESTART IDENTITY` in `DatabaseTestCase::setUp()` so subprocess CLI tests and parallel `proc_open` concurrency tests observe real committed PostgreSQL transactions cleanly.