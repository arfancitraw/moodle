AI Usage & Verification Log

This document records how AI tools were used during the development of Enrolment Sync, along with concrete examples where AI-generated plans or code were flawed, how those issues were detected, and how they were corrected.

Workflow & Role of AI Tools

Issue Decomposition & Planning (Orchestrator & Neon): Translated the challenge specification into six sequential GitHub Issues covering scaffolding/schema, shared streaming core, CLI, HTTP API + React/Vite Web UI, optional stdio MCP server, and automated testing.

Implementation & Test Generation (Hydrogen): Assisted with generating PSR-4 class skeletons, PHPUnit unit/integration test suites, Docker Compose service definitions, and TypeScript React components.

Log by Issue

Issue #01 (Scaffolding & PostgreSQL Schema): Used AI to generate composer.json, environment config loading, and idempotent PostgreSQL 16 DDL. Manually verified all environment variable mappings and schema constraints.

Issue #02 (Shared Import Core): Used AI to draft the streaming CSV generator, Pacific/Auckland to UTC conversion, and two-pass diff engine. Manually audited memory footprint and validation precedence.

Issue #03 (CLI Entrypoint): Used AI to scaffold bin/sync argument parsing and streaming JSON output. Verified exact JSON contract on empty DB dry-runs.

Issue #04 (HTTP API & Web UI): Used AI to scaffold ImportController, rejects.csv streaming response, and React + TypeScript + Vite preview/filter components.

Issue #05 (Optional MCP Server): Used AI to scaffold stdio JSON-RPC framing and HMAC-signed preview_token verification.

Issue #06 (Automated Tests & Docs): Used AI to generate edge-case test fixtures, concurrency subprocess tests, and the 200,000-row 128M memory benchmark.

Where AI Output Was Wrong or Needed Correction

Defect 1 — Loading Full Diff Results in Memory Before Streaming CLI JSON Output (Issue #02 / #03):

What AI produced: The initial draft of ImportService::preview() accumulated full RowOutcome objects—including raw associative CSV row arrays—for every row in a single PHP array before returning to SyncCommand, which then called json_encode($rows).

How it was noticed: Running the 200,000-row benchmark with php -d memory_limit=128M bin/sync import --file large.csv --dry-run --format=json triggered a Fatal error: Allowed memory size of 134217728 bytes exhausted around row 145,000.

How it was corrected: Refactored the preview/CLI pipeline to use a streaming generator/callback pattern during Pass 2 so SyncCommand writes each JSON row item directly to STDOUT as chunks complete, and avoided retaining raw CSV row arrays in memory for ok/unchanged rows.

Defect 2 — Offset-less ISO-8601 Parsing Using System Default Timezone Instead of Pacific/Auckland (Issue #02):

What AI produced: Initial timestamp parsing called new DateTimeImmutable($value) without passing new DateTimeZone('Pacific/Auckland') first, causing PHP to interpret offset-less timestamps in UTC (the container's default timezone) before converting to UTC—leaving timestamps unshifted by 12 or 13 hours.

How it was noticed: Unit tests covering New Zealand Standard Time (+12:00 in July) and New Zealand Daylight Time (+13:00 in January) failed because stored UTC timestamps matched the raw local clock time.

How it was corrected: Explicitly parsed offset-less ISO-8601 inputs with new DateTimeZone($institutionTz) (Pacific/Auckland), rejected inputs carrying unexpected offsets if strict local format is required (or normalised explicitly), and called ->setTimezone(new DateTimeZone('UTC')) prior to comparison and persistence.

Defect 3 — Missing Vite Client Type Definitions & Composer License Warning (Issue #01):

What AI produced: Initial `web/tsconfig.json` and `web/src/api/client.ts` used `import.meta.env.VITE_API_BASE_URL` without `web/src/vite-env.d.ts`, and `composer.json` omitted `"license"`.

How it was noticed: `npm run build` failed during `tsc -b` with `TS2339: Property 'env' does not exist on type 'ImportMeta'`, and `composer validate --strict` exited non-zero due to the missing license warning.

How it was corrected: Added `web/src/vite-env.d.ts` (`/// <reference types="vite/client" />`) and `"license": "MIT"` in `composer.json`, then re-verified both builds cleanly.

Defect 4 — PHP 8.4 `fgetcsv()` / `fputcsv()` Escape Parameter Deprecation (Issue #02):

What AI produced: Initial `CsvStreamReader` and `writeRejectsCsv()` drafts omitted the `$escape` argument in `fgetcsv()` / `fputcsv()`, which triggers deprecation notices in PHP 8.4 and fails PHPUnit `failOnWarning="true"` / `failOnRisky="true"`.

How it was noticed: Reviewing PHP 8.4 CSV stream handling against `phpunit.xml` strictness settings.

How it was corrected: Explicitly passed `escape: ''` to all `fgetcsv()` and `fputcsv()` calls across `CsvStreamReader` and `ImportService`.

Defect 5 — Unbounded Rejected Row Buffering in CLI Text Mode (Issue #03):

What AI produced: The initial `SyncCommand::runTextImport()` draft collected every rejected `RowOutcome` into a `$rejected[]` array before printing the summary at the end.

How it was noticed: Reviewing memory behavior when a 200,000-row file contains mostly invalid rows under `memory_limit=128M`.

How it was corrected: Streamed rejected row lines directly to STDOUT inside the `$onRow` callback so `--format=text` operates in O(1) memory regardless of rejection count.

Defect 6 — Vite `/api` Proxy Target Mismatch Between Local Host and Docker Compose (Issue #04):

What AI produced: Initial `web/vite.config.ts` had no `/api` proxy and `web/src/api/client.ts` hardcoded `http://localhost:8080`, which works on the host browser only when port 8080 is exposed directly and breaks relative `/api/*` requests inside Docker networks.

How it was noticed: Reviewing `docker-compose.yml` service networking (`web` -> `api:8080`) alongside browser fetch calls.

How it was corrected: Configured `web/vite.config.ts` to proxy `/api` using `VITE_API_PROXY_TARGET` (`http://api:8080` in `docker-compose.yml`, `http://localhost:8080` locally) and defaulted `VITE_API_BASE_URL` to `""`.

Defect 7 — Stdio MCP Notification Handling & Empty Capabilities Object Serialization (Issue #05):

What AI produced: Initial `SyncMcpServer` returned a JSON-RPC response for `notifications/initialized` (which has no `id`) and serialized `'tools' => []` as a JSON array `[]` instead of a JSON object `{}` in `initialize` capabilities.

How it was noticed: Reviewing JSON-RPC 2.0 notification rules and MCP `initialize` schema expectations before finalizing `McpServerIntegrationTest`.

How it was corrected: Suppressed responses for any incoming message without an `id` key and cast empty capability/ping maps to `(object) []` so PHP encodes them as `{}`.

Defect 8 — Buffering 200k-Row CLI JSON Output in PHPUnit `stream_get_contents()` (Issue #06):

What AI produced: Initial `MemoryLimit200kTest` planned to capture all 200,000 JSON rows via `proc_open` stdout pipe into a PHPUnit string variable before inspecting it.

How it was noticed: Buffering ~10 MB of JSON stdout inside the test runner process is unnecessary when verifying the `128M` subprocess boundary.

How it was corrected: Redirected the `--dry-run --format=json` subprocess STDOUT to a temporary file (`> $jsonOutPath`), verified exit code `0`, empty STDERR, and JSON structure head, and cleaned up the temporary files in `finally`.