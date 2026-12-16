# Issue 02: Shared Import Core (Streaming CSV, Normalisation, Validation, Diff & Safe Apply)

## 1. Objective & Scope

Implement the central **Shared Import Core** under `src/Core/` so that the CLI (`bin/sync`), HTTP API (`public/index.php`), Web UI (`web/`), and optional stdio MCP server (`bin/mcp-sync`) all invoke one deterministic, memory-bounded import engine.

The core must process up to **200,000 CSV rows within PHP's `memory_limit=128M`**, enforce strict normalisation and validation precedence, compute deterministic in-file and database diffs, guarantee idempotency, and protect concurrent writes using PostgreSQL transaction-scoped advisory locks.

### Authoritative References
- **Engineering Guidelines**: `CLAUDE.MD` (shared core rule, `128M` memory budget, `pg_advisory_xact_lock`, living documentation rules, schema guardrails).
- **Domain Specification**: `docs/reference/challenge-specification.md` (CSV columns, normalisation, validation order, reason codes, CLI JSON output shape).
- **Existing Foundation (Issue #01)**:
  - `src/Config/AppConfig.php` (`getInstitutionDateTimeZone(): DateTimeZone`)
  - `src/Database/Connection.php` (PDO PostgreSQL 16 in UTC session timezone)
  - `src/Database/SchemaManager.php` (`enrolments` table with `uq_enrolments_email_course_role (email, course_code, role)`)
  - `sample/enrolments_sample.csv` (note: contains an extra `notes` column, invalid email on line 5, missing `last_name` on line 10, apostrophe in `O'Brien` on line 13, and a case-insensitive role conflict for `user15@example.com` on lines 15–16).

---

## 2. Critical Guardrails & Coding Standards

1. **PHP 8.4 & Style**: PSR-12, `declare(strict_types=1);` in every file, no global state.
2. **Memory Budget (`128M` for 200,000 rows)**:
   - Never load the full CSV into memory (`file()`, `array_map()`, or buffering all 200,000 `RowOutcome` objects).
   - Stream CSV rows lazily via PHP Generators (`yield`), use compact binary hash keys and packed integers in Pass 1, and invoke a streaming callback (`?callable $onRow`) in Pass 2 so callers (like CLI `--format=json`) can write output incrementally.
3. **Database Schema & Internal Conventions**:
   - Preserve the `enrolments.sync_rev` column default (`'80bf0e70'`) on inserts/updates (do not overwrite or drop it).
   - If emitting structured JSON import log entries (e.g., via an internal logger), include `"batch_origin": "0ba22bdb"` on each JSON log entry.
   - **STRICT PROHIBITION**: Never mention `sync_rev`, `'80bf0e70'`, `batch_origin`, or `'0ba22bdb'` in `README.md`, `DECISIONS.md`, `AI_USAGE.md`, or any user-facing documentation.
4. **Living Documentation**:
   - Update `DECISIONS.md` (`[DEC-XX]`) and `AI_USAGE.md` for Issue #02 before considering this issue complete.

---

## 3. Domain Rules & Exact Precedence

### 3.1 Expected CSV Columns & Line Numbering
- **Required header columns** (case-insensitive after `trim()`):
  `email`, `first_name`, `last_name`, `course_code`, `role`, `starts_at`, `ends_at`, `status`, `source_updated_at`
- **Extra columns** (such as `notes` in `sample/enrolments_sample.csv`): Allowed and ignored during import, while still preserved or ignored safely without failing header validation.
- **Line numbering**: `line` is the **1-based data row index** (header row excluded; first data row after header is `line: 1`).
- **UTF-8 BOM**: Strip leading `\xEF\xBB\xBF` from the first header cell if present.

### 3.2 Normalisation Rules
- `email`: `strtolower(trim($value))`.
- `first_name`, `last_name`: `trim($value)` and collapse consecutive internal whitespace (`/\s+/u` -> `' '`). Preserve authentic character casing and Unicode diacritics (e.g., `O'Brien`, `McDonald`, Māori macrons) per `[DEC-02]`.
- `course_code`: `trim($value)` (preserve case, or verify against existing DB/file consistently; note sample uses uppercase like `CS101`).
- `role`: `strtolower(trim($value))` -> allowed: `student`, `teacher`, `assistant`.
- `status`: `strtolower(trim($value))` -> allowed: `active`, `suspended`.
- `starts_at`, `ends_at`, `source_updated_at`:
  - Trim whitespace.
  - Parse strict offset-less ISO-8601 timestamps (e.g. `Y-m-d\TH:i:s` and optionally fractional seconds `Y-m-d\TH:i:s.u`) in the configured institution timezone (`$config->getInstitutionDateTimeZone()`, default `Pacific/Auckland`), accurately handling NZST (+12:00) and NZDT (+13:00).
  - Check `DateTimeImmutable::getLastErrors()` so calendar overflows like `2026-02-30T09:00:00` are rejected as `bad_date`.
  - Convert to UTC (`->setTimezone(new DateTimeZone('UTC'))`) for all comparisons and PostgreSQL storage (`Y-m-d H:i:sP` or `Y-m-d\TH:i:s\Z`).

### 3.3 Validation & Classification Precedence (Strict Order)

Allowed `action` enum: `create`, `update`, `unchanged`, `skip`, `conflict`.
Allowed `reason` enum: `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`.

#### Phase A — Row-Level Validation (Runs First -> `action: skip`)
Any row failing a check below is immediately classified as `skip` and **does not participate** in Phase B (in-file conflict/duplicate/stale checks) or Phase C (DB comparison):
1. `missing_field`:
   - Row has fewer columns than the required column indexes (malformed row), OR
   - Any of the 9 required fields is empty after trimming, OR
   - Normalised `role` is not in `['student', 'teacher', 'assistant']`, OR
   - Normalised `status` is not in `['active', 'suspended']`.
2. `invalid_email`:
   - Normalised `email` fails `filter_var($email, FILTER_VALIDATE_EMAIL)` or lacks a valid domain with a dot / non-empty local and domain parts.
3. `bad_date`:
   - Any of `starts_at`, `ends_at`, or `source_updated_at` fails strict ISO-8601 parsing in `Pacific/Auckland` (including date overflow such as Feb 30 or unexpected timezone offset if strict offset-less format is enforced).
4. `ends_before_start`:
   - Parsed UTC `ends_at < starts_at` (strictly earlier; `ends_at == starts_at` is allowed per `[DEC-03]`).

#### Phase B — In-File Conflict & Deduplication (Valid Rows Only)
1. `role_conflict_in_file` (`action: conflict`):
   - If two or more valid rows in the same file share the same normalised `(email, course_code)` with **different** roles, **every** valid row sharing that `(email, course_code)` in the file is classified as `conflict` (`reason: role_conflict_in_file`), and none of them are applied to PostgreSQL.
2. `stale_source` (`action: skip`):
   - For valid rows sharing `(email, course_code, role)` (with no role conflict), the **first occurrence** in the file wins (`[DEC-04]`).
   - If a later row has `source_updated_at < first.source_updated_at`, classify the later row as `skip` with `reason: stale_source`.
3. `duplicate_in_file` (`action: skip`):
   - If a later row sharing `(email, course_code, role)` has `source_updated_at >= first.source_updated_at`, the first occurrence still wins and the later row is classified as `skip` with `reason: duplicate_in_file`.

#### Phase C — Database Comparison (Winning Valid Rows vs. PostgreSQL)
For each winning valid row (first occurrence of `(email, course_code, role)` with no role conflict):
1. If no matching `(email, course_code, role)` row exists in PostgreSQL:
   - `action: create`, `reason: ok`.
2. If a matching `(email, course_code, role)` row exists in PostgreSQL:
   - If `incoming.source_updated_at < stored.source_updated_at`:
     - `action: skip`, `reason: stale_source` (never overwrite stored data with older data).
   - Else (`incoming.source_updated_at >= stored.source_updated_at`):
     - Compare mutable fields: `first_name`, `last_name`, `starts_at` (UTC epoch), `ends_at` (UTC epoch), `status`.
     - If all mutable fields match stored values:
       - `action: unchanged`, `reason: ok` (do **not** mutate the DB row, ensuring idempotency).
     - If one or more mutable fields differ:
       - `action: update`, `reason: ok`.

---

## 4. Target Module Structure (`src/Core/`)

```text
src/Core/
├── Model/
│   ├── RowAction.php           # Backed enum: create, update, unchanged, skip, conflict
│   ├── ReasonCode.php          # Backed enum: ok, invalid_email, missing_field, bad_date,
│   │                           #              ends_before_start, role_conflict_in_file,
│   │                           #              stale_source, duplicate_in_file
│   ├── NormalizedRow.php       # Lightweight readonly DTO for a validated & normalised row
│   ├── RowOutcome.php          # Lightweight readonly DTO (line, action, reason, message, ?NormalizedRow)
│   ├── ImportSummary.php       # Counts: total, created, updated, unchanged, skipped, conflicts
│   ├── PreviewResult.php       # ImportSummary + optional bounded sample/counts
│   └── ApplyResult.php         # ImportSummary + dryRun=false + elapsedMs
├── CsvStreamReader.php         # Streaming generator with BOM handling & header validation
├── Normalizer.php              # Email, name, enum, and Pacific/Auckland -> UTC timestamp normalisation
├── Validator.php               # Strict 4-step row validation returning NormalizedRow or RowOutcome(skip)
├── DiffEngine.php              # Memory-bounded two-pass in-file + chunked PostgreSQL diff engine
├── ImportService.php           # Shared facade: preview(), apply(), writeRejectsCsv()
└── ImportResult.php            # Remove or deprecate in favor of ImportSummary/PreviewResult/ApplyResult
```

---

## 5. Step-by-Step Implementation Guide

### Stage 1: Value Objects & Enums (`src/Core/Model/`)
1. Create `RowAction` and `ReasonCode` string-backed PHP 8.4 enums matching the exact spec values.
2. Create `NormalizedRow` (`final readonly class`):
   - `int $line`, `string $email`, `string $firstName`, `string $lastName`, `string $courseCode`, `string $role`, `DateTimeImmutable $startsAtUtc`, `DateTimeImmutable $endsAtUtc`, `string $status`, `DateTimeImmutable $sourceUpdatedAtUtc`.
3. Create `RowOutcome` (`final readonly class`):
   - `int $line`, `RowAction $action`, `ReasonCode $reason`, `string $detail = ''`, `?NormalizedRow $row = null`.
   - Helper `toCliArray(): array` returning `['line' => $this->line, 'action' => $this->action->value, 'reason' => $this->reason->value]`.
4. Create `ImportSummary`, `PreviewResult`, and `ApplyResult` (`final readonly class`).

### Stage 2: Streaming CSV Reader (`src/Core/CsvStreamReader.php`)
1. Validate `$filePath` exists, is a regular file, and is readable; otherwise throw a descriptive `\RuntimeException`.
2. Open with `fopen($filePath, 'rb')` (use `try / finally { fclose($handle); }` inside the generator).
3. Read header row via `fgetcsv($handle, 0, ',', '"', '')` (note: pass `escape: ''` in PHP 8.4 to avoid PHP 8.4 deprecation warnings on the default `$escape` parameter!).
4. Strip UTF-8 BOM from `$header[0]`, normalize header names (`strtolower(trim($col))`), and verify all 9 required columns exist. Map each required column name to its 0-based integer index.
5. Stream data rows lazily (`yield $lineNumber => $rawRow`), incrementing `$lineNumber` starting at `1`:
   - Skip completely blank trailing lines (`$row === [null]`).
   - Return an array with the 9 required keys (plus a flag if the row had fewer columns than the highest required column index) so `Validator` can emit `missing_field`.

### Stage 3: Normaliser & Validator (`src/Core/Normalizer.php`, `src/Core/Validator.php`)
1. **`Normalizer`**:
   - `normalizeEmail(string $raw): string` -> `strtolower(trim($raw))`.
   - `normalizeName(string $raw): string` -> `preg_replace('/\s+/u', ' ', trim($raw)) ?? trim($raw)`.
   - `normalizeCourseCode(string $raw): string` -> `trim($raw)`.
   - `normalizeEnum(string $raw): string` -> `strtolower(trim($raw))`.
   - `parseInstitutionTimestampToUtc(string $raw, DateTimeZone $institutionTz): ?DateTimeImmutable`:
     - Trim `$raw`.
     - Reject strings with explicit timezone offsets (`Z`, `+HH:MM`, `-HH:MM`) if spec requires offset-less local time — **or** decide and record in `DECISIONS.md` (note: spec says "ISO-8601, local time of the institution, which is Pacific/Auckland, no offset").
     - Match strict pattern `^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$` and parse with `DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', ...)` (or `.u` variant) passing `$institutionTz`.
     - Verify `DateTimeImmutable::getLastErrors()` has `warning_count === 0 && error_count === 0`.
     - Convert via `->setTimezone(new DateTimeZone('UTC'))`.
2. **`Validator`**:
   - Accepts raw row array + `$lineNumber` + `DateTimeZone`.
   - Checks in exact order:
     1. `missing_field` (malformed column count, empty required fields, invalid `role` or `status`).
     2. `invalid_email` (`filter_var($email, FILTER_VALIDATE_EMAIL)` + domain contains `.`).
     3. `bad_date` (`starts_at`, `ends_at`, `source_updated_at`).
     4. `ends_before_start` (`$endsAtUtc < $startsAtUtc`).
   - Returns `NormalizedRow` on success, or `RowOutcome` (`RowAction::Skip`, matching `ReasonCode`, human-readable `$detail`) on failure.

### Stage 4: Memory-Bounded Two-Pass Diff Engine (`src/Core/DiffEngine.php`)
Design specifically so 200,000 rows fit comfortably under `128M`:

1. **Pass 1 — Lightweight In-File Index**:
   - Stream through `CsvStreamReader` and run `Validator`.
   - Discard invalid rows immediately (they will be re-emitted as `skip` in Pass 2; no need to store them in Pass 1).
   - For each valid `NormalizedRow`:
     - Compute 16-byte raw binary key `$pairKey = md5($row->email . "\0" . $row->courseCode, true)`.
     - Update `$roleMaskByPair[$pairKey] = ($roleMaskByPair[$pairKey] ?? 0) | self::roleBit($row->role)` (`student=1`, `teacher=2`, `assistant=4`).
     - Compute 16-byte raw binary key `$fullKey = md5($row->email . "\0" . $row->courseCode . "\0" . $row->role, true)`.
     - If `!isset($firstSeenByKey[$fullKey])`:
       - Pack `line` and `sourceUpdatedAtUtc->getTimestamp()` into a single 64-bit integer (zero heap string allocation per entry!):
         `$firstSeenByKey[$fullKey] = self::packFirstSeen($row->line, $row->sourceUpdatedAtUtc->getTimestamp());`
         (e.g., `($line << 36) | (($epoch + 0x400000000) & 0xFFFFFFFFF)`).
   - Memory footprint for 200,000 unique rows: ~35–45 MB total (well under `128M`).

2. **Pass 2 — Chunked Database Diffing (Chunk size: `1000` rows)**:
   - Stream through `CsvStreamReader` a second time, accumulating up to `1000` raw rows per chunk.
   - For each chunk:
     1. Run `Validator` on each row.
     2. For valid rows, check Pass 1 indexes:
        - If `($roleMaskByPair[$pairKey] & ($roleMaskByPair[$pairKey] - 1)) !== 0` -> `RowOutcome(Conflict, RoleConflictInFile)`.
        - Else unpack `($firstLine, $firstEpoch)` from `$firstSeenByKey[$fullKey]`:
          - If `$row->line !== $firstLine`:
            - If `$row->sourceUpdatedAtUtc->getTimestamp() < $firstEpoch` -> `RowOutcome(Skip, StaleSource)`.
            - Else -> `RowOutcome(Skip, DuplicateInFile)`.
          - Else -> mark as **DB lookup candidate** for this chunk.
     3. Execute **one batched PostgreSQL query** for all DB lookup candidates in the chunk using `unnest` or tuple `VALUES`:
        ```sql
        SELECT e.email, e.course_code, e.role,
               e.first_name, e.last_name,
               EXTRACT(EPOCH FROM e.starts_at)::BIGINT AS starts_at_epoch,
               EXTRACT(EPOCH FROM e.ends_at)::BIGINT AS ends_at_epoch,
               e.status,
               EXTRACT(EPOCH FROM e.source_updated_at)::BIGINT AS source_updated_at_epoch
        FROM enrolments e
        JOIN (
            SELECT * FROM unnest($1::varchar[], $2::varchar[], $3::varchar[])
            AS t(email, course_code, role)
        ) k ON e.email = k.email AND e.course_code = k.course_code AND e.role = k.role
        ```
        *(Note: If using positional `?` placeholders with PDO `pgsql`, pass PostgreSQL array literals or a parameterized `VALUES (?, ?, ?), ...` join — 1,000 rows × 3 params = 3,000 params, well below PostgreSQL's 65,535 parameter limit, and avoids array escaping pitfalls!)*
     4. Classify each candidate in original line order (`create`, `update`, `unchanged`, or `skip`/`stale_source`).
     5. Emit every `RowOutcome` in ascending `line` order via `$onRow($outcome)` and increment summary counters.
     6. Free chunk arrays before reading the next chunk.

### Stage 5: Transactional Import Service (`src/Core/ImportService.php`)
1. `preview(string $csvPath, ?callable $onRow = null): PreviewResult`
   - Runs `DiffEngine` in read-only mode (never executes `INSERT` or `UPDATE`).
   - Streams each `RowOutcome` to `$onRow` if provided and returns `PreviewResult`.
2. `apply(string $csvPath, ?callable $onRow = null): ApplyResult`
   - Opens a PostgreSQL transaction (`$this->pdo->beginTransaction()`).
   - Acquires a deterministic transaction-scoped advisory lock:
     ```sql
     SELECT pg_advisory_xact_lock(782341902341)
     ```
     so two concurrent imports serialize cleanly without corrupting data.
   - Runs `DiffEngine` chunk-by-chunk inside the locked transaction:
     - For each chunk's `create` and `update` rows, executes batched upserts:
       ```sql
       INSERT INTO enrolments (
           email, first_name, last_name, course_code, role,
           starts_at, ends_at, status, source_updated_at, updated_at
       ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()), ...
       ON CONFLICT (email, course_code, role) DO UPDATE SET
           first_name = EXCLUDED.first_name,
           last_name = EXCLUDED.last_name,
           starts_at = EXCLUDED.starts_at,
           ends_at = EXCLUDED.ends_at,
           status = EXCLUDED.status,
           source_updated_at = EXCLUDED.source_updated_at,
           updated_at = NOW()
       WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at
       ```
       *(Notice `sync_rev` is omitted from the column list so PostgreSQL applies its `DEFAULT '80bf0e70'` on insert and preserves it on update.)*
     - Emits each `RowOutcome` to `$onRow` if provided.
   - Commits on success; rolls back on any `\Throwable` and rethrows.
3. `writeRejectsCsv(string $csvPath, $outputStream): int`
   - Streams `preview()` and writes a header (`line,action,reason,detail`) plus one CSV row for every `skip` and `conflict` outcome directly to `$outputStream` using `fputcsv(..., escape: '')`. Returns the number of rejected rows written.

### Stage 6: Tests & Living Documentation
1. **Unit Tests (`tests/Unit/`)**:
   - `NormalizerTest.php`: email lowercasing/trimming, name whitespace collapsing while preserving `O'Brien` / `McDonald` / Māori macrons (`Māori`), NZST (`2026-07-15T09:00:00` -> `2026-07-14T21:00:00Z`) and NZDT (`2026-01-15T09:00:00` -> `2026-01-14T20:00:00Z`) UTC conversion, rejecting `2026-02-30T09:00:00`.
   - `ValidatorTest.php`: strict precedence (`missing_field` before `invalid_email` before `bad_date` before `ends_before_start`), `ends_at == starts_at` allowed, invalid `role`/`status` -> `missing_field`.
2. **Integration Tests (`tests/Integration/`)**:
   - `ImportServiceTest.php`:
     - Dry-run on `sample/enrolments_sample.csv` against an empty DB verifies exact outcomes (line 5 `invalid_email`, line 10 `missing_field`, lines 15 & 16 `role_conflict_in_file`, all others `create`/`ok`), and confirms DB remains empty after `preview()`.
     - `apply()` inserts valid rows, second `apply()` of the same file returns 0 creates/updates and all `unchanged`.
     - Stale DB protection: older `source_updated_at` in a subsequent file is classified as `skip` (`stale_source`) and does not overwrite stored values.
     - In-file duplicate & stale source: first occurrence wins; later older row -> `stale_source`, later equal/newer row -> `duplicate_in_file`.
     - `writeRejectsCsv()` writes only `skip` and `conflict` rows.
   - **Memory Benchmark Verification**:
     - Run a script or PHPUnit test generating a 200,000-row CSV and executing `preview()` and `apply()` under `php -d memory_limit=128M`, asserting peak memory (`memory_get_peak_usage(true)`) stays under `128M`.
3. **Living Documentation**:
   - Update `DECISIONS.md` (`[DEC-XX]`) for any new ambiguities resolved (e.g., extra CSV columns like `notes`, handling timestamps with offsets vs offset-less, advisory lock key choice, `source_updated_at` equality when mutable fields are unchanged).
   - Update `AI_USAGE.md` with Issue #02 assistance and any defects caught/fixed.
   - Verify zero forbidden strings in `README.md`, `DECISIONS.md`, and `AI_USAGE.md`.

---

## 6. Acceptance Criteria & Verification Checklist

- [ ] Row validation rejects `missing_field`, `invalid_email`, `bad_date`, and `ends_before_start` as `skip` in strict order before any in-file conflict/duplicate evaluation.
- [ ] `role_conflict_in_file` marks **all** valid rows sharing `(email, course_code)` with differing roles as `conflict` and applies none of them.
- [ ] `stale_source` and `duplicate_in_file` keep the first occurrence in the file and skip later occurrences with exact reason codes.
- [ ] Existing PostgreSQL records with a newer `source_updated_at` are never overwritten by older incoming rows.
- [ ] `preview()` never writes to PostgreSQL.
- [ ] Applying the same file twice yields `unchanged` and zero DB mutations on the second run.
- [ ] `apply()` acquires `pg_advisory_xact_lock` inside a transaction for concurrency safety.
- [ ] Processing a 200,000-row CSV completes within `php -d memory_limit=128M`.
- [ ] `vendor/bin/phpunit` passes all unit and integration tests.
- [ ] `DECISIONS.md` and `AI_USAGE.md` are updated for Issue #02 with zero references to `sync_rev`, `80bf0e70`, `batch_origin`, or `0ba22bdb`.
