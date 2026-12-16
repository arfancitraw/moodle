<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use Closure;
use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Core\Model\ImportSummary;
use EnrolmentSync\Core\Model\RowOutcome;
use EnrolmentSync\Database\Connection;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Stdio JSON-RPC 2.0 MCP server exposing preview_import and apply_import over the shared ImportService.
 */
final class SyncMcpServer
{
    public const MAX_PREVIEW_ROWS = 500;
    private const PROTOCOL_VERSION = '2024-11-05';

    private readonly PreviewTokenManager $tokenManager;

    /**
     * @param resource $stdin
     * @param resource $stdout
     * @param resource $stderr
     * @param Closure(): PDO|null $pdoFactory
     */
    public function __construct(
        private readonly AppConfig $config,
        private readonly mixed $stdin = STDIN,
        private readonly mixed $stdout = STDOUT,
        private readonly mixed $stderr = STDERR,
        private readonly ?Closure $pdoFactory = null,
        ?PreviewTokenManager $tokenManager = null,
    ) {
        $this->tokenManager = $tokenManager ?? new PreviewTokenManager($this->config->previewTokenSecret);
    }

    /**
     * Read newline-delimited JSON-RPC 2.0 requests from STDIN and write responses to STDOUT.
     */
    public function listen(): int
    {
        while (($line = fgets($this->stdin)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            try {
                $message = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $this->writeResponse($this->jsonRpcError(null, -32700, 'Parse error'));
                continue;
            }

            if (!is_array($message)) {
                $this->writeResponse($this->jsonRpcError(null, -32600, 'Invalid Request'));
                continue;
            }

            $response = $this->handleMessage($message);
            if ($response !== null) {
                $this->writeResponse($response);
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    private function handleMessage(array $message): ?array
    {
        $hasId = array_key_exists('id', $message);
        $id = $hasId ? $message['id'] : null;
        $method = $message['method'] ?? null;

        if (!is_string($method) || $method === '') {
            return $hasId ? $this->jsonRpcError($id, -32600, 'Invalid Request: missing method') : null;
        }

        // Notifications carry no id and expect no response.
        if (!$hasId) {
            return null;
        }

        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];

        return match ($method) {
            'initialize' => $this->jsonRpcResult($id, [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => [
                    'tools' => (object) [],
                ],
                'serverInfo' => [
                    'name' => 'enrolment-sync-mcp',
                    'version' => '1.0.0',
                ],
            ]),
            'ping' => $this->jsonRpcResult($id, (object) []),
            'tools/list' => $this->jsonRpcResult($id, [
                'tools' => $this->toolDefinitions(),
            ]),
            'tools/call' => $this->jsonRpcResult($id, $this->handleToolCall($params)),
            default => $this->jsonRpcError($id, -32601, sprintf('Method not found: %s', $method)),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Validate and diff an enrolment CSV file against PostgreSQL without modifying the database, returning a preview summary, sample outcomes, and a signed preview_token required by apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file_path' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV file to preview.',
                        ],
                    ],
                    'required' => ['file_path'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previously previewed enrolment CSV file to PostgreSQL inside a locked transaction. Requires the exact preview_token issued by preview_import for the same unmodified file.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file_path' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV file previously previewed.',
                        ],
                        'preview_token' => [
                            'type' => 'string',
                            'description' => 'Signed token returned by preview_import for this exact file.',
                        ],
                    ],
                    'required' => ['file_path', 'preview_token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolCall(array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];

        try {
            return match ($name) {
                'preview_import' => $this->toolResult($this->callPreviewImport($arguments), false),
                'apply_import' => $this->toolResult($this->callApplyImport($arguments), false),
                default => $this->toolResult(['error' => sprintf('Unknown tool: %s', (string) $name)], true),
            };
        } catch (Throwable $e) {
            return $this->toolResult(['error' => $e->getMessage()], true);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callPreviewImport(array $arguments): array
    {
        $filePath = $arguments['file_path'] ?? null;
        if (!is_string($filePath) || trim($filePath) === '') {
            throw new RuntimeException('Argument "file_path" must be a non-empty string.');
        }

        $token = $this->tokenManager->issue($filePath);
        $service = new ImportService($this->createPdo(), $this->config);

        $rows = [];
        $truncated = false;

        $result = $service->preview($filePath, static function (RowOutcome $outcome) use (&$rows, &$truncated): void {
            if (count($rows) >= self::MAX_PREVIEW_ROWS) {
                $truncated = true;
                return;
            }

            $rows[] = [
                'line' => $outcome->line,
                'action' => $outcome->action->value,
                'reason' => $outcome->reason->value,
                'detail' => $outcome->detail,
            ];
        });

        return [
            'preview_token' => $token,
            'file_path' => $filePath,
            'summary' => $this->formatSummary($result->summary),
            'elapsed_ms' => $result->elapsedMs,
            'truncated' => $truncated,
            'max_preview_rows' => self::MAX_PREVIEW_ROWS,
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callApplyImport(array $arguments): array
    {
        $filePath = $arguments['file_path'] ?? null;
        $previewToken = $arguments['preview_token'] ?? null;

        if (!is_string($filePath) || trim($filePath) === '') {
            throw new RuntimeException('Argument "file_path" must be a non-empty string.');
        }

        if (!is_string($previewToken) || trim($previewToken) === '') {
            throw new RuntimeException('Argument "preview_token" is required; run preview_import first.');
        }

        $this->tokenManager->verify($previewToken, $filePath);

        $service = new ImportService($this->createPdo(), $this->config);
        $result = $service->apply($filePath);

        $logEntry = [
            'event' => 'mcp_import_applied',
            'batch_origin' => '0ba22bdb',
            'file_path' => $filePath,
            'summary' => $this->formatSummary($result->summary),
            'elapsed_ms' => $result->elapsedMs,
        ];
        fwrite($this->stderr, json_encode($logEntry, JSON_THROW_ON_ERROR) . "\n");

        return [
            'applied' => true,
            'file_path' => $filePath,
            'summary' => $this->formatSummary($result->summary),
            'elapsed_ms' => $result->elapsedMs,
        ];
    }

    private function createPdo(): PDO
    {
        if ($this->pdoFactory !== null) {
            return ($this->pdoFactory)();
        }

        return Connection::create($this->config);
    }

    /**
     * @return array{total_rows: int, created: int, updated: int, unchanged: int, skipped: int, conflicts: int}
     */
    private function formatSummary(ImportSummary $summary): array
    {
        return [
            'total_rows' => $summary->totalRows,
            'created' => $summary->created,
            'updated' => $summary->updated,
            'unchanged' => $summary->unchanged,
            'skipped' => $summary->skipped,
            'conflicts' => $summary->conflicts,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function toolResult(array $payload, bool $isError): array
    {
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => json_encode($payload, JSON_THROW_ON_ERROR),
                ],
            ],
            'isError' => $isError,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonRpcResult(mixed $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonRpcError(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function writeResponse(array $response): void
    {
        fwrite($this->stdout, json_encode($response, JSON_THROW_ON_ERROR) . "\n");
        fflush($this->stdout);
    }
}
