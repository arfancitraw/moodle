# Issue 03: CLI Entrypoint (`bin/sync`)

## 1. Objective & Scope

Implement the production PHP 8.4 command-line interface (`bin/sync` + `src/Cli/SyncCommand.php`) wrapping the shared `ImportService` (`src/Core/ImportService.php`) and `SchemaManager` (`src/Database/SchemaManager.php`).

The CLI must strictly adhere to the automated evaluation contract: exact argument parsing, streaming JSON output (`{"rows":[{"line":1,"action":"create","reason":"ok"}]}`) that handles 200,000 rows within `memory_limit=128M`, read-only `--dry-run`, clear `--format=text` summaries, clean STDERR diagnostics, and deterministic POSIX exit codes (`0`, `1`, `2`).

### Authoritative References
- **Engineering Guidelines**: `CLAUDE.MD` (shared core rule, `128M` memory limit, living documentation rules, schema guardrails).
- **Domain Specification**: `docs/reference/challenge-specification.md` (CLI commands, exact JSON shape, dry-run against empty DB, error handling).
- **Existing Foundation (Issues #01 & #02)**:
  - `bin/sync` (executable entrypoint)
  - `src/Cli/Application.php` (initial skeleton to replace/refactor into `SyncCommand.php` or delegate to `SyncCommand`)
  - `src/Core/ImportService.php` (`preview(string $csvPath, ?callable $onRow = null)` and `apply(string $csvPath, ?callable $onRow = null)`)
  - `src/Core/Model/RowOutcome.php` (`toCliArray(): array{line: int, action: string, reason: string}`)
  - `src/Database/Connection.php` & `src/Database/SchemaManager.php`

---

## 2. Critical Guardrails & Coding Standards

1. **PHP 8.4 & Style**: PSR-12, `declare(strict_types=1);` in every file, no global state.
2. **Zero Business Logic Duplication**: `SyncCommand` must **only** parse CLI arguments, format output, and handle exit codes. All CSV reading, normalisation, validation, diffing, locking, and upserts must flow through `ImportService` and `SchemaManager`.
3. **Memory Budget (`128M` for 200,000 rows)**:
   - For `--format=json`, **never** accumulate `$rows[]` in an array and call `json_encode(['rows' => $rows])`.
   - Stream each `RowOutcome` directly to the output stream inside the `$onRow` callback.
4. **Clean STDOUT Guarantee**:
   - In `--format=json` mode, STDOUT must contain **only** the JSON payload (`{"rows":[...]}\n`). Never emit warnings, debug text, or progress banners to STDOUT.
   - All errors and usage messages must be written to STDERR.
5. **Internal Conventions & Documentation Hygiene**:
   - Never mention `sync_rev`, `'80bf0e70'`, `batch_origin`, `'0ba22bdb'`, `SYNC_CLIENT_REV`, or `'6279b67c'` in `README.md`, `DECISIONS.md`, `AI_USAGE.md`, or any user-facing docs or CLI help text.
   - Update `DECISIONS.md` and `AI_USAGE.md` for Issue #03 before marking the issue complete.

---

## 3. CLI Contract & Exact Behaviour

### 3.1 Supported Commands & Flags

| Command | Flags | Behaviour |
|---|---|---|
| `php bin/sync create-schema` | `--help`, `-h` | Runs `SchemaManager::createSchema()` idempotently; prints confirmation to STDOUT; exits `0`. Rejects unexpected extra args/flags with exit `2`. |
| `php bin/sync import` | `--file <path>` or `--file=<path>` (required)<br>`--dry-run` (optional)<br>`--format=json\|text` or `--format json\|text` (optional, default `text`)<br>`--help`, `-h` | Runs `ImportService::preview()` if `--dry-run`, else `ImportService::apply()`. Formats output according to `--format`. |
| `php bin/sync --help` / `-h` / no args | — | Prints usage text to STDOUT and exits `0`. |

### 3.2 Exact JSON Output (`--format=json`)
```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```
- Empty CSV (valid header, 0 data rows): `{"rows":[]}\n`
- **Lazy Header Streaming Trick** (prevents broken JSON on error):
  - Keep `$started = false`.
  - Inside `$onRow(RowOutcome $outcome)`:
    - If `!$started`: write `{"rows":[` and set `$started = true`; else write `,`.
    - Write `json_encode($outcome->toCliArray(), JSON_THROW_ON_ERROR)`.
  - After `preview()` / `apply()` returns cleanly:
    - If `$started`: write `]}\n`; else write `{"rows":[]}\n`.
  - Because `ImportService` runs Pass 1 (file open, BOM/header validation, Pass 1 indexing) before invoking `$onRow` in Pass 2, any file/header/connection error throws *before* a single byte is written to STDOUT!

### 3.3 Human-Readable Text Output (`--format=text`, default)
- Print mode (`DRY RUN` or `APPLIED`), file path, elapsed time, and summary counts:
  - `Total rows`, `Created`, `Updated`, `Unchanged`, `Skipped`, `Conflicts`.
- For rejected rows (`skip` and `conflict`), stream or print diagnostics showing `line`, `action`, `reason`, and `detail` (capping or streaming directly to STDOUT so 200,000 rejected rows still stay under `128M` memory!).
  - **Important**: To remain `128M`-safe even if a 200,000-row file has 200,000 invalid rows, stream rejected row lines directly to STDOUT (or buffer at most e.g. 100 sample lines in memory + count) instead of accumulating all rejected `RowOutcome`s in an unbounded array.

### 3.4 Exit Codes
- `0`: Command succeeded (including when individual CSV rows are `skip` or `conflict` — row-level validation/conflict findings are normal import outcomes reported in the output, not process crashes).
- `1`: Runtime, filesystem, malformed CSV header, configuration, or PostgreSQL (`PDOException`) error.
- `2`: Invalid CLI usage (unknown subcommand, unknown flag, missing `--file`, missing flag value, invalid `--format` value).

---

## 4. Target Module Changes

```text
bin/
└── sync                          # Executable entrypoint delegating to SyncCommand
src/
└── Cli/
    ├── SyncCommand.php           # Argument parser, subcommand runner, streaming JSON/text output
    └── Application.php           # Remove or keep as thin alias (prefer clean replacement with SyncCommand)
tests/
├── Unit/
│   └── SyncCommandTest.php       # Argument parsing, exit codes (0, 1, 2), JSON/text formatting
└── Integration/
    └── CliIntegrationTest.php    # End-to-end `php bin/sync` execution (create-schema, dry-run JSON, apply idempotency, 200k 128M JSON check)
```

---

## 5. Step-by-Step Implementation Guide

### Stage 1: Implement `src/Cli/SyncCommand.php`
1. Constructor accepts:
   - `AppConfig $config`
   - Optional injectable streams (`$stdout = STDOUT`, `$stderr = STDERR`) and optional `PDO` factory/instance so unit tests can capture STDOUT/STDERR in `php://temp` streams cleanly without subprocess overhead.
2. Implement `run(array $argv): int`:
   - Parse `$argv` manually (do not rely on PHP's `getopt()` which silently ignores unknown flags and breaks on positional subcommands).
   - Handle:
     - No subcommand or `--help` / `-h` -> write usage to `$stdout`, return `0`.
     - `create-schema`: reject unknown flags/extra args (exit `2`), support `--help`/`-h` (exit `0`), otherwise execute `SchemaManager::createSchema()`.
     - `import`: parse `--file <path>`, `--file=<path>`, `--dry-run`, `--format=json|text`, `--format json|text`, `--help`/`-h`. Reject any unknown flag, missing `--file`, empty `--file` value, or invalid `--format` with a clear message on `$stderr` and return `2`.
     - Unknown subcommand -> write error + usage to `$stderr`, return `2`.

### Stage 2: Wire `create-schema` & `import` Subcommands
1. `handleCreateSchema()`:
   - Create PDO via `Connection::create($this->config)`, run `(new SchemaManager($pdo))->createSchema()`.
   - Write `"Schema created successfully.\n"` to `$stdout`, return `0`.
2. `handleImport(string $filePath, bool $dryRun, string $format)`:
   - Check `is_file($filePath) && is_readable($filePath)` up front; if not, write clear error to `$stderr` and return `1`.
   - Create PDO via `Connection::create($this->config)` and instantiate `new ImportService($pdo, $this->config)`.
   - If `$format === 'json'`:
     - Stream `{"rows":[...]}\n` using the lazy-start `$onRow` callback.
   - If `$format === 'text'`:
     - Stream rejected/conflicted rows directly to `$stdout` (or print header + summary counts after `preview()`/`apply()` completes) without unbounded memory accumulation.
   - Catch `\Throwable` (including `PDOException` and `RuntimeException` from malformed CSV headers), write `"Error: " . $e->getMessage() . "\n"` to `$stderr`, and return `1`.

### Stage 3: Update `bin/sync`
1. Update `bin/sync` to instantiate `EnrolmentSync\Cli\SyncCommand` instead of `Application` (and remove `src/Cli/Application.php` if no longer referenced).
2. Ensure `chmod +x bin/sync` is preserved.

### Stage 4: Automated Tests (`tests/Unit/SyncCommandTest.php` & `tests/Integration/CliIntegrationTest.php`)
1. **Unit Tests (`SyncCommandTest.php`)**:
   - Unknown subcommand -> exit `2`, message on STDERR, empty STDOUT.
   - Unknown flag (e.g. `import --file foo.csv --bogus`) -> exit `2`.
   - Missing `--file` -> exit `2`.
   - Invalid `--format=xml` -> exit `2`.
   - Missing/unreadable CSV file -> exit `1`, clean STDERR, empty STDOUT.
   - `--help` -> exit `0`, usage text on STDOUT.
2. **Integration Tests (`CliIntegrationTest.php`)**:
   - `php bin/sync create-schema` exits `0` twice in a row.
   - `php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json` against an empty `enrolments` table:
     - Exits `0`.
     - `json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)` succeeds and has exact key `rows` with 36 entries, each containing only `line`, `action`, `reason`.
     - Verifies line 5 (`skip`/`invalid_email`), line 10 (`skip`/`missing_field`), lines 15 & 16 (`conflict`/`role_conflict_in_file`).
     - Confirms `SELECT COUNT(*) FROM enrolments` is still `0`.
   - `php bin/sync import --file sample/enrolments_sample.csv --format=json`:
     - First run persists 32 rows; second run reports all 32 valid rows as `unchanged`.
   - Empty CSV (header only) with `--dry-run --format=json` outputs `{"rows":[]}`.
3. **128M Streaming JSON Check**:
   - Run `php -d memory_limit=128M bin/sync import --file /tmp/bench_200k.csv --dry-run --format=json > /tmp/out.json` inside `api` container and verify exit code `0` and valid JSON output.

### Stage 5: Update Living Documentation (`DECISIONS.md` & `AI_USAGE.md`)
1. Record CLI decisions in `DECISIONS.md` (`[DEC-XX]`):
   - Exit code convention (`0` for completed import even with skipped/conflicted rows, `1` for runtime/file/DB errors, `2` for CLI usage errors).
   - Empty header-only CSV outputting `{"rows":[]}` in `--format=json`.
   - Lazy JSON streaming header so pre-Pass-2 errors never corrupt STDOUT.
2. Record AI usage and any corrections in `AI_USAGE.md` for Issue #03.
3. Verify zero forbidden strings in `README.md`, `DECISIONS.md`, and `AI_USAGE.md`.

---

## 6. Acceptance Criteria & Verification Checklist

- [ ] `php bin/sync create-schema` initializes PostgreSQL 16 schema idempotently and exits `0`.
- [ ] `php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json` prints exact valid JSON (`{"rows":[{"line":1,"action":"...","reason":"..."}]}`), nothing on STDERR, and leaves PostgreSQL untouched.
- [ ] `php bin/sync import --file sample/enrolments_sample.csv` persists 32 valid enrolments, and running it a second time reports all 32 as `unchanged`.
- [ ] `php bin/sync import --file <200k.csv> --dry-run --format=json` succeeds under `php -d memory_limit=128M`.
- [ ] Invalid CLI flags/subcommands exit `2` with STDERR diagnostics; missing files, malformed headers, and DB errors exit `1` with STDERR diagnostics and clean STDOUT.
- [ ] `vendor/bin/phpunit` passes all unit and integration tests.
- [ ] `DECISIONS.md` and `AI_USAGE.md` are updated for Issue #03 with zero forbidden internal strings.
