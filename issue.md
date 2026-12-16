# Issue 04: Small HTTP API and React + TypeScript + Vite Web UI

## 1. Objective & Scope

Build the lightweight PHP 8.4 HTTP API (`public/index.php` + `src/Http/`) and the React + TypeScript + Vite Web UI (`web/`) directly on top of the shared `ImportService` (`src/Core/ImportService.php`).

Together they deliver the full browser workflow:
**Upload -> Parse -> Validate -> Diff Preview (with filters & field diffs) -> Apply -> Download `rejects.csv`**.

### Authoritative References
- **Engineering Guidelines**: `CLAUDE.MD` (shared import core, `128M` memory budget, living documentation rules, schema guardrails).
- **Domain Specification**: `docs/reference/challenge-specification.md` (Web UI workflow, diff preview clarity, `rejects.csv` download, error handling).
- **Existing Foundation (Issues #01–#03)**:
  - `src/Core/ImportService.php` (`preview()`, `apply()`, `writeRejectsCsv()`)
  - `src/Core/DiffEngine.php` & `src/Core/Model/RowOutcome.php`
  - `public/index.php` & `src/Http/Router.php` (initial skeleton)
  - `web/` (Vite + React 19 + TypeScript strict mode scaffold, `web/src/api/client.ts`)
  - `docker-compose.yml` (`db`, `api`, `web` services)

---

## 2. Critical Guardrails & Coding Standards

1. **PHP 8.4 & TypeScript Strictness**:
   - PHP: PSR-12, `declare(strict_types=1);` in every file, no global state.
   - TypeScript: `strict: true`, no `any` without an inline comment explaining why.
2. **Single Shared Import Core**:
   - All CSV parsing, normalisation, validation, diffing, locking, and upserts must run through `ImportService`. Never duplicate validation or diff rules in HTTP controllers or React components.
3. **Memory-Bounded HTTP Preview**:
   - For very large CSV uploads (e.g., 200,000 rows), cap the number of preview rows returned in a single JSON payload (e.g., `MAX_PREVIEW_ROWS = 5000` with `truncated: bool` + `total_rows` metadata, or server-side pagination/filtering) so neither PHP (`128M`) nor the browser DOM crashes.
4. **Internal Conventions (Do Not Document)**:
   - Keep `export const SYNC_CLIENT_REV = '6279b67c';` exported from the frontend API client (`web/src/api/client.ts` / `web/src/api/syncApi.ts`).
   - Any structured JSON import log entry emitted by the API must include `"batch_origin": "0ba22bdb"`.
   - **STRICT PROHIBITION**: Never mention `sync_rev`, `'80bf0e70'`, `batch_origin`, `'0ba22bdb'`, `SYNC_CLIENT_REV`, or `'6279b67c'` in `README.md`, `DECISIONS.md`, `AI_USAGE.md`, or UI text.
5. **Living Documentation**:
   - Update `DECISIONS.md` (`[DEC-XX]`) and `AI_USAGE.md` for Issue #04 before marking the issue complete.

---

## 3. HTTP API Contract (`src/Http/`)

### 3.1 Endpoints

1. **`GET /api/health`** (keep `/health` alias for backward compatibility)
   - Verifies PostgreSQL connectivity (`SELECT 1`).
   - Returns `200 OK`: `{"status":"ok","database":"connected","timezone":"Pacific/Auckland"}` (or `500` JSON error if DB is unreachable).

2. **`POST /api/imports/preview`**
   - Accepts `multipart/form-data` with field `file` (`.csv`).
   - Validates upload presence, upload error code, non-empty size, and `.csv` extension/content.
   - Stages the uploaded file in `UploadStorage` (`storage/tmp/`), generating an HMAC-signed `import_token` (signed with `$config->previewTokenSecret` bound to the staged upload ID and SHA-256 file hash).
   - Runs `ImportService::preview()` (read-only — never mutates PostgreSQL).
   - Returns `200 OK`:
     ```json
     {
       "import_token": "<signed-token>",
       "filename": "enrolments_sample.csv",
       "summary": {
         "total_rows": 36,
         "created": 32,
         "updated": 0,
         "unchanged": 0,
         "skipped": 2,
         "conflicts": 2
       },
       "truncated": false,
       "max_preview_rows": 5000,
       "rows": [
         {
           "line": 1,
           "action": "create",
           "reason": "ok",
           "detail": "",
           "email": "user1@example.com",
           "first_name": "Linh",
           "last_name": "Nakamura",
           "course_code": "PHY210",
           "role": "student",
           "status": "active",
           "changes": {}
         }
       ]
     }
     ```
   - For `update` rows, `changes` contains `{ "<field>": { "old": "<stored>", "new": "<incoming>" } }` so the UI can show exact field-level diffs (`old -> new`).

3. **`POST /api/imports/apply`**
   - Accepts JSON body: `{"import_token": "<signed-token>"}`.
   - Verifies the HMAC signature and staged file integrity (SHA-256 match).
   - Rejects unknown/expired tokens with `404 Not Found` and already-applied tokens with `409 Conflict` (preventing accidental double-submission).
   - Runs `ImportService::apply()` inside the `pg_advisory_xact_lock` transaction.
   - Marks the token metadata as `applied: true` (while keeping the staged file available briefly for `rejects.csv` download).
   - Emits a structured JSON import log entry to `error_log` (including `"batch_origin": "0ba22bdb"`).
   - Returns `200 OK`:
     ```json
     {
       "import_token": "<signed-token>",
       "applied": true,
       "elapsed_ms": 42,
       "summary": {
         "total_rows": 36,
         "created": 32,
         "updated": 0,
         "unchanged": 0,
         "skipped": 2,
         "conflicts": 2
       }
     }
     ```

4. **`GET /api/imports/{token}/rejects.csv`**
   - Verifies the signed `import_token` and locates the staged file (or returns `404` JSON error if invalid/expired).
   - Streams `Content-Type: text/csv; charset=utf-8` and `Content-Disposition: attachment; filename="rejects.csv"`.
   - Delegates to `ImportService::writeRejectsCsv()` so rejected/conflicted rows stream directly to `php://output` with columns:
     `line,action,reason,error_detail,email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at`.

### 3.2 Error Handling
- Return clean JSON `{"error": "<message>"}` with appropriate HTTP status codes:
  - `400 Bad Request`: missing/invalid upload, invalid JSON body, malformed CSV header.
  - `404 Not Found`: unknown route or unknown/expired `import_token`.
  - `409 Conflict`: `import_token` already applied.
  - `500 Internal Server Error`: unexpected DB or filesystem failure.

---

## 4. Target Module Structure

```text
src/
├── Core/
│   ├── Model/RowOutcome.php       # Add optional `array $changes = []` and `array $rawFields = []` for rejected/diff display
│   ├── DiffEngine.php             # Populate `$changes` for `update` rows and `$rawFields` for `skip`/`conflict` rows
│   └── ImportService.php          # Enhance `writeRejectsCsv()` to include original CSV columns + `error_detail`
└── Http/
    ├── Router.php                 # Route /api/health, /api/imports/preview, /api/imports/apply, /api/imports/{token}/rejects.csv
    ├── UploadStorage.php          # Staged temp file storage, HMAC token signing/verification, applied-state tracking, stale cleanup
    └── ImportController.php       # Endpoint handlers calling ImportService
tests/
├── Unit/
│   └── UploadStorageTest.php      # Token signing, tampering rejection, double-apply 409 state, stale cleanup
└── Integration/
    └── HttpApiIntegrationTest.php # End-to-end tests for /api/health, preview, apply, double-apply 409, rejects.csv
web/
├── vite.config.ts                 # Proxy `/api` -> VITE_API_PROXY_TARGET (http://api:8080 in Docker, http://localhost:8080 locally)
└── src/
    ├── types/sync.ts              # Strict TS interfaces for ActionType, ReasonCode, PreviewRow, ImportSummary, PreviewResponse, ApplyResponse
    ├── api/
    │   ├── client.ts              # Keep SYNC_CLIENT_REV = '6279b67c' export
    │   └── syncApi.ts             # previewImport(), applyImport(), getRejectsDownloadUrl()
    ├── components/
    │   ├── UploadPanel.tsx        # File picker + drag-and-drop with .csv validation
    │   ├── SummaryBar.tsx         # Interactive action count cards acting as quick filters
    │   ├── DiffPreviewTable.tsx   # Filter by action, reason, search query + pagination + old->new field diffs
    │   └── ResultBanner.tsx       # Apply result summary + Download rejects.csv button
    └── App.tsx                    # State machine: idle -> uploading -> preview -> applying -> applied
```

---

## 5. Step-by-Step Implementation Guide

### Stage 1: Small Core Enhancements for Field Diffs & `rejects.csv`
1. In `src/Core/Model/RowOutcome.php`:
   - Add optional `public array $changes = []` (`array<string, array{old: string, new: string}>`) and `public array $rawFields = []` (`array<string, string>`).
   - Keep `toCliArray()` unchanged so the Issue #03 CLI JSON contract remains 100% intact.
2. In `src/Core/DiffEngine.php`:
   - For `RowAction::Update` rows, compute the changed field map (`first_name`, `last_name`, `starts_at`, `ends_at`, `status`) with `old` and `new` strings.
   - For `RowAction::Skip` and `RowAction::Conflict` rows, attach `$rawRow['fields']` to `$rawFields` (only for rejected rows, keeping memory negligible for valid rows).
3. In `src/Core/ImportService.php`:
   - Update `writeRejectsCsv()` header to:
     `['line', 'action', 'reason', 'error_detail', 'email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at']`
     and output the corresponding raw field values for each rejected/conflicted row.

### Stage 2: HTTP Router, Upload Storage & Controller (`src/Http/`)
1. Create `src/Http/UploadStorage.php`:
   - Stores uploaded CSVs under `<projectRoot>/storage/tmp/<id>.csv` plus `<id>.meta.json` (`filename`, `sha256`, `created_at`, `applied`).
   - Signs `import_token` as `<id>.<hmac_sha256(id . '|' . sha256, previewTokenSecret)>` using `hash_hmac` and verifies with `hash_equals`.
   - Purges staged files older than 2 hours on new uploads.
   - Provides `stageUploadedFile()`, `resolveToken()`, and `markApplied()`.
2. Create `src/Http/ImportController.php`:
   - `health()`: executes `SELECT 1` via `Connection::create()` and returns status + timezone.
   - `preview()`: validates `$_FILES['file']`, stages file via `UploadStorage`, runs `ImportService::preview()` collecting up to `5000` preview rows, returns JSON payload.
   - `apply()`: parses JSON body, validates token, rejects already-applied token with `409`, calls `ImportService::apply()`, marks token applied, logs structured JSON entry (including `"batch_origin": "0ba22bdb"`), returns JSON result.
   - `downloadRejects(string $token)`: resolves token, emits CSV headers, streams `ImportService::writeRejectsCsv($path, fopen('php://output', 'wb'))`.
3. Update `src/Http/Router.php` and `public/index.php`:
   - Route `/api/health`, `/health`, `/api/imports/preview`, `/api/imports/apply`, and `/api/imports/{token}/rejects.csv`.
   - Support CORS headers and `OPTIONS` preflight cleanly.

### Stage 3: React + TypeScript + Vite Web UI (`web/`)
1. Update `web/vite.config.ts` to proxy `/api` to `process.env.VITE_API_PROXY_TARGET ?? 'http://localhost:8080'`.
2. Update `docker-compose.yml` `web` service environment to set `VITE_API_PROXY_TARGET: http://api:8080`.
3. Create `web/src/types/sync.ts` with strict TypeScript types (no `any`).
4. Create `web/src/api/syncApi.ts` (re-exporting or using `SYNC_CLIENT_REV` from `client.ts`) with `previewImport(file: File)`, `applyImport(importToken: string)`, and `getRejectsDownloadUrl(importToken: string)`.
5. Create modular components:
   - `UploadPanel.tsx`: file input + drag-and-drop zone, `.csv` validation, loading state, error banner.
   - `SummaryBar.tsx`: clickable cards for Total, Create, Update, Unchanged, Skip, Conflict.
   - `DiffPreviewTable.tsx`: action filter dropdown, reason code filter dropdown, text search (email/name/course), client-side pagination (e.g. 50 rows/page), clear visual badges and `old -> new` diff rendering for `update` rows.
   - `ResultBanner.tsx`: displays applied counts + "Download rejects.csv" link/button whenever `skipped + conflicts > 0`.
6. Wire full workflow state machine (`idle -> uploading -> preview -> applying -> applied`) in `web/src/App.tsx`, disabling "Apply Import" if `created + updated === 0` or already applied, and allowing "Upload Another File" reset.

### Stage 4: Automated Tests & Docker Verification
1. Add `tests/Unit/UploadStorageTest.php` and `tests/Integration/HttpApiIntegrationTest.php` covering:
   - `GET /api/health`
   - `POST /api/imports/preview` with `sample/enrolments_sample.csv` (asserts 32 create, 2 skip, 2 conflict, DB untouched)
   - `POST /api/imports/apply` (asserts 32 created in DB) + second apply with same token returning `409 Conflict`
   - `GET /api/imports/{token}/rejects.csv` (asserts `text/csv`, 4 rejected rows with original columns + `error_detail`)
   - Update diff payload (`old -> new` in `changes` when updating an existing enrolment)
2. Verify `cd web && npm run build` (`tsc -b && vite build`) passes with zero TypeScript errors.
3. Verify `vendor/bin/phpunit` passes all existing and new tests.

### Stage 5: Update Living Documentation (`DECISIONS.md` & `AI_USAGE.md`)
1. Record API/UI decisions in `DECISIONS.md` (`[DEC-XX]`):
   - Preview row cap (`5000` rows with `truncated` flag) for browser responsiveness on 200,000-row uploads.
   - Signed `import_token` lifecycle (one-time apply with `409` on replay, file retained temporarily for `rejects.csv` download).
   - `rejects.csv` schema (original CSV columns + `line`, `action`, `reason`, `error_detail`).
2. Record AI usage and any corrections made during Issue #04 in `AI_USAGE.md`.
3. Verify zero forbidden internal strings in `README.md`, `DECISIONS.md`, and `AI_USAGE.md`.

---

## 6. Acceptance Criteria & Verification Checklist

- [ ] `GET /api/health` confirms API and PostgreSQL 16 connectivity.
- [ ] Uploading `sample/enrolments_sample.csv` via `POST /api/imports/preview` (and the Web UI) displays 36 total rows (32 create, 2 skip, 2 conflict) without modifying PostgreSQL.
- [ ] Filtering preview rows by action, reason code, and search text works cleanly, and `update` rows clearly display `old -> new` field diffs.
- [ ] Clicking **Apply Import** (`POST /api/imports/apply`) persists valid `create`/`update` rows, returns the applied summary, and rejects duplicate applies with `409 Conflict`.
- [ ] Clicking **Download rejects.csv** (`GET /api/imports/{token}/rejects.csv`) downloads a valid CSV containing only `skip` and `conflict` rows with `line`, `action`, `reason`, `error_detail`, and original row columns.
- [ ] `cd web && npm run build` passes with strict TypeScript checking.
- [ ] `vendor/bin/phpunit` passes all unit and integration tests.
- [ ] `DECISIONS.md` and `AI_USAGE.md` are updated for Issue #04 with zero forbidden internal strings.
