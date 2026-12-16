# Issue 05: Optional MCP Server (stdio with Preview-First Token Guardrail)

## 1. Objective & Scope

Implement the optional **Model Context Protocol (MCP) server over stdio** (`bin/mcp-sync` + `src/Mcp/`), exposing the shared `ImportService` (`src/Core/ImportService.php`) to AI agents and MCP clients via two tools:
1. `preview_import`
2. `apply_import`

To enforce human/agent review before any database mutation, `apply_import` **must strictly refuse to run** without a valid HMAC-signed `preview_token` issued by `preview_import` for the **exact same canonical file path and unmodified file content** (SHA-256 hash).

### Authoritative References
- **Engineering Guidelines**: `CLAUDE.MD` (shared import core rule, `128M` memory budget, living documentation rules, schema guardrails).
- **Domain Specification**: `docs/reference/challenge-specification.md` (Optional Extra: MCP Server over stdio, `preview_import` and `apply_import`, token requirement).
- **Existing Foundation (Issues #01–#04)**:
  - `bin/mcp-sync` (executable entrypoint skeleton)
  - `src/Mcp/Server.php` (skeleton to replace with `SyncMcpServer.php`)
  - `src/Config/AppConfig.php` (`$previewTokenSecret`, `getInstitutionDateTimeZone()`)
  - `src/Core/ImportService.php` (`preview()`, `apply()`)
  - `src/Database/Connection.php`

---

## 2. Critical Guardrails & Coding Standards

1. **PHP 8.4 & Style**: PSR-12, `declare(strict_types=1);` in every file, no global state.
2. **Clean STDOUT Protocol Framing**:
   - STDOUT is strictly reserved for newline-delimited JSON-RPC 2.0 responses (one JSON object per line, flushed immediately).
   - Never print warnings, debug text, or logs to STDOUT; route all diagnostics and structured logs exclusively to STDERR.
3. **Single Shared Import Core**:
   - Both `preview_import` and `apply_import` must delegate directly to `ImportService::preview()` and `ImportService::apply()`.
   - Bound preview rows returned in `preview_import` (e.g. `MAX_PREVIEW_ROWS = 500` with `truncated: bool` + full `summary`) so large 200,000-row CSVs stay well within `memory_limit=128M` and MCP response size limits.
4. **Internal Conventions (Do Not Document)**:
   - If emitting a structured JSON log entry to STDERR on `apply_import`, include `"batch_origin": "0ba22bdb"`.
   - **STRICT PROHIBITION**: Never mention `sync_rev`, `'80bf0e70'`, `batch_origin`, `'0ba22bdb'`, `SYNC_CLIENT_REV`, or `'6279b67c'` in `README.md`, `DECISIONS.md`, `AI_USAGE.md`, or MCP tool descriptions.
5. **Living Documentation**:
   - Update `README.md`, `DECISIONS.md` (`[DEC-XX]`), and `AI_USAGE.md` for Issue #05 before marking the issue complete.

---

## 3. MCP Protocol & Tool Specification

### 3.1 JSON-RPC 2.0 over stdio
- Read newline-delimited JSON-RPC 2.0 messages from `$stdin` (`STDIN`) until EOF.
- Support:
  - `initialize` -> return `{ protocolVersion: "2024-11-05", capabilities: { tools: {} }, serverInfo: { name: "enrolment-sync-mcp", version: "1.0.0" } }`.
  - `notifications/initialized` -> notification (no `id`), no response written.
  - `ping` -> return `{}`.
  - `tools/list` -> return `{ tools: [preview_import, apply_import] }` with JSON Schema `inputSchema`.
  - `tools/call` -> invoke matching tool and return `{ content: [{ type: "text", text: "<json>" }], isError: false|true }`.
- Unknown methods with an `id` return JSON-RPC error `-32601` (`Method not found`).
- Malformed JSON lines return JSON-RPC error `-32700` (`Parse error`) without crashing the stdio loop.

### 3.2 Tool Definitions

#### `preview_import`
- **Input Schema**:
  ```json
  {
    "type": "object",
    "properties": {
      "file_path": {
        "type": "string",
        "description": "Absolute or workspace-relative path to the CSV file to preview."
      }
    },
    "required": ["file_path"],
    "additionalProperties": false
  }
  ```
- **Behavior**:
  1. Validate `file_path` is a non-empty string pointing to a readable regular file.
  2. Run `ImportService::preview($filePath, $onRow)` (read-only; zero DB writes), capturing up to `500` sample row outcomes plus full `summary` counts.
  3. Issue an HMAC-signed `preview_token` via `PreviewTokenManager::issue($filePath)`.
  4. Return tool result (`isError: false`) containing `preview_token`, `file_path`, `summary`, `elapsed_ms`, `truncated`, and `rows`.

#### `apply_import`
- **Input Schema**:
  ```json
  {
    "type": "object",
    "properties": {
      "file_path": {
        "type": "string",
        "description": "Path to the CSV file previously previewed."
      },
      "preview_token": {
        "type": "string",
        "description": "Signed token returned by preview_import for this exact file."
      }
    },
    "required": ["file_path", "preview_token"],
    "additionalProperties": false
  }
  ```
- **Behavior**:
  1. Verify `file_path` and `preview_token` are non-empty strings.
  2. Call `PreviewTokenManager::verify($previewToken, $filePath)`:
     - Checks base64url payload + HMAC-SHA256 signature (`hash_equals`) using `PREVIEW_TOKEN_SECRET`.
     - Checks TTL expiration (e.g. `ttlSeconds = 1800` / 30 minutes).
     - Checks canonical `realpath($filePath)` matches the token's `canonical_path`.
     - Checks current `hash_file('sha256', $filePath)` matches the token's `file_hash` (rejects if the file was modified after `preview_import` ran).
  3. If verification fails, return an MCP tool error (`isError: true`) with a clear explanation and perform **zero** database writes.
  4. When valid, execute `ImportService::apply($filePath)`, emit structured JSON log to STDERR, and return `isError: false` with `applied: true`, `summary`, and `elapsed_ms`.

---

## 4. Target Module Structure

```text
bin/
└── mcp-sync                             # Executable stdio MCP entrypoint (chmod +x)
src/
└── Mcp/
    ├── PreviewTokenManager.php          # Stateless HMAC-SHA256 signer/verifier bound to (canonical_path, sha256, issued_at, nonce)
    ├── SyncMcpServer.php                # JSON-RPC 2.0 stdio server (injectable stdin/stdout/stderr/pdoFactory for testing)
    └── Server.php                       # Remove placeholder skeleton after updating bin/mcp-sync
tests/
├── Unit/
│   └── PreviewTokenManagerTest.php      # Issue/verify happy path, forged token, wrong file, modified file, expired TTL
└── Integration/
    └── McpServerIntegrationTest.php     # Full stdio JSON-RPC flow: initialize -> tools/list -> apply without token -> apply wrong/edited file -> preview -> apply
```

---

## 5. Step-by-Step Implementation Guide

### Stage 1: Implement `src/Mcp/PreviewTokenManager.php`
1. Constructor: `string $secret`, `int $ttlSeconds = 1800`, `?Closure $clock = null` (injectable clock for deterministic TTL expiry tests).
2. `issue(string $filePath): string`:
   - Resolve `$realPath = realpath($filePath)`; throw `RuntimeException` if unreadable/non-existent.
   - Compute `$fileHash = hash_file('sha256', $realPath)`.
   - Construct payload: `['v' => 1, 'path' => $realPath, 'hash' => $fileHash, 'iat' => $now, 'nonce' => bin2hex(random_bytes(8))]`.
   - Encode payload with base64url (`rtrim(strtr(base64_encode($json), '+/', '-_'), '=')`).
   - Compute `$sig = hash_hmac('sha256', $encodedPayload, $this->secret)`.
   - Return `$encodedPayload . '.' . $sig`.
3. `verify(string $token, string $filePath): void`:
   - Split `$token` on `.`; verify exact 2 parts and 64-hex-char signature.
   - Recompute HMAC and compare with `hash_equals`.
   - Decode JSON payload; verify `v`, `path`, `hash`, `iat`.
   - Check `($now - $iat) <= $this->ttlSeconds` and `$iat <= $now + 60`.
   - Resolve `realpath($filePath)` and verify `hash_equals($payload['path'], $realPath)`.
   - Compute current `hash_file('sha256', $realPath)` and verify `hash_equals($payload['hash'], $currentHash)`.
   - Throw descriptive `RuntimeException` on any failure.

### Stage 2: Implement `src/Mcp/SyncMcpServer.php`
1. Constructor accepts `AppConfig $config`, injectable `$stdin = STDIN`, `$stdout = STDOUT`, `$stderr = STDERR`, `?Closure $pdoFactory = null`, `?PreviewTokenManager $tokenManager = null`.
2. `listen(): int`:
   - Loop `while (($line = fgets($this->stdin)) !== false)`:
     - Trim line; skip blank lines.
     - Decode JSON; on decode error write JSON-RPC `-32700` error response and continue.
     - Dispatch via `handleMessage(array $message): ?array`:
       - If notification (no `id` key, e.g., `notifications/initialized`), return `null`.
       - Route `initialize`, `ping`, `tools/list`, `tools/call`, or return `-32601`.
     - If response is non-null, write `json_encode($response, JSON_THROW_ON_ERROR) . "\n"` to `$this->stdout` and `fflush($this->stdout)`.
   - Return `0` on clean EOF.
3. Tool execution in `tools/call`:
   - Catch `\Throwable` inside tool handlers and return `{ content: [{ type: "text", text: json_encode(['error' => $e->getMessage()]) }], isError: true }` so the server never crashes mid-session.

### Stage 3: Update `bin/mcp-sync` & `README.md`
1. Update `bin/mcp-sync` to instantiate `SyncMcpServer` and call `exit($server->listen())`; remove `src/Mcp/Server.php`.
2. Add an "MCP Server (Optional)" section to `README.md` showing how to run `php bin/mcp-sync` (or via `docker compose exec -i api php bin/mcp-sync`) and explaining the `preview_import` -> `apply_import` workflow.

### Stage 4: Automated Tests & Living Documentation
1. Write `tests/Unit/PreviewTokenManagerTest.php` covering:
   - Valid issue + verify.
   - Tampered signature / malformed token rejected.
   - Token for File A rejected when verifying File B.
   - Token rejected after modifying File A's contents.
   - Expired token rejected using injected clock.
2. Write `tests/Integration/McpServerIntegrationTest.php` driving `SyncMcpServer` via in-memory `php://temp` streams (and/or subprocess `php bin/mcp-sync`):
   - `initialize` + `notifications/initialized` + `tools/list` (verifies `preview_import` and `apply_import` schemas).
   - `apply_import` without `preview_token` -> `isError: true`, 0 rows in DB.
   - `apply_import` with token from File A targeting File B -> `isError: true`, 0 rows in DB.
   - `preview_import` on `sample/enrolments_sample.csv` -> `isError: false`, returns `preview_token`, 0 rows in DB.
   - `apply_import` with issued `preview_token` -> `isError: false`, 32 rows persisted in PostgreSQL.
3. Update `DECISIONS.md` (`[DEC-XX]`) and `AI_USAGE.md` for Issue #05, and verify zero forbidden internal strings.

---

## 6. Acceptance Criteria & Verification Checklist

- [ ] `tools/list` advertises `preview_import` and `apply_import` with accurate JSON Schemas.
- [ ] Calling `apply_import` without a `preview_token` returns `isError: true` and performs zero database writes.
- [ ] Calling `apply_import` with a token from File A targeting File B (or after editing File A) returns `isError: true` and performs zero database writes.
- [ ] Calling `preview_import` followed by `apply_import` with the issued token succeeds and commits valid rows via `ImportService`.
- [ ] `bin/mcp-sync` is executable and communicates cleanly over stdio without polluting STDOUT.
- [ ] `vendor/bin/phpunit` passes all unit and integration tests.
- [ ] `README.md`, `DECISIONS.md`, and `AI_USAGE.md` are updated for Issue #05 with zero forbidden internal strings.
