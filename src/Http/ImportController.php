<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Core\Model\ImportSummary;
use EnrolmentSync\Core\Model\RowOutcome;
use EnrolmentSync\Database\Connection;
use PDO;
use RuntimeException;

/**
 * HTTP API controller delegating all import work to the shared ImportService.
 */
final class ImportController
{
    public const MAX_PREVIEW_ROWS = 5000;

    /**
     * @param Closure(): PDO|null $pdoFactory
     */
    public function __construct(
        private readonly AppConfig $config,
        private readonly UploadStorage $storage,
        private readonly ?Closure $pdoFactory = null,
    ) {
    }

    /**
     * @return array{status: string, database: string, timezone: string}
     */
    public function health(): array
    {
        $pdo = $this->createPdo();
        $pdo->query('SELECT 1')->fetchColumn();

        return [
            'status' => 'ok',
            'database' => 'connected',
            'timezone' => $this->config->institutionTimezone,
        ];
    }

    /**
     * Handle POST /api/imports/preview multipart upload.
     *
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    public function preview(array $files): array
    {
        if (!isset($files['file']) || !is_array($files['file'])) {
            throw new HttpException(400, 'Missing multipart file field "file".');
        }

        $upload = $files['file'];
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpException(400, sprintf('File upload failed with error code %d.', $error));
        }

        $tmpPath = (string) ($upload['tmp_name'] ?? '');
        $originalName = (string) ($upload['name'] ?? 'upload.csv');
        $size = (int) ($upload['size'] ?? 0);

        if ($tmpPath === '' || $size <= 0) {
            throw new HttpException(400, 'Uploaded CSV file is empty.');
        }

        if (!str_ends_with(strtolower($originalName), '.csv')) {
            throw new HttpException(400, 'Only .csv files are accepted.');
        }

        $token = $this->storage->stageFile($tmpPath, $originalName);
        $staged = $this->storage->resolveToken($token);

        $pdo = $this->createPdo();
        $service = new ImportService($pdo, $this->config);

        $rows = [];
        $truncated = false;

        try {
            $result = $service->preview($staged['path'], static function (RowOutcome $outcome) use (&$rows, &$truncated): void {
                if (count($rows) >= self::MAX_PREVIEW_ROWS) {
                    $truncated = true;
                    return;
                }

                $rows[] = [
                    'line' => $outcome->line,
                    'action' => $outcome->action->value,
                    'reason' => $outcome->reason->value,
                    'detail' => $outcome->detail,
                    'email' => $outcome->row?->email ?? ($outcome->rawFields['email'] ?? ''),
                    'first_name' => $outcome->row?->firstName ?? ($outcome->rawFields['first_name'] ?? ''),
                    'last_name' => $outcome->row?->lastName ?? ($outcome->rawFields['last_name'] ?? ''),
                    'course_code' => $outcome->row?->courseCode ?? ($outcome->rawFields['course_code'] ?? ''),
                    'role' => $outcome->row?->role ?? ($outcome->rawFields['role'] ?? ''),
                    'status' => $outcome->row?->status ?? ($outcome->rawFields['status'] ?? ''),
                    'changes' => $outcome->changes,
                ];
            });
        } catch (RuntimeException $e) {
            throw new HttpException(400, $e->getMessage(), $e);
        }

        return [
            'import_token' => $token,
            'filename' => $staged['filename'],
            'summary' => $this->formatSummary($result->summary),
            'elapsed_ms' => $result->elapsedMs,
            'truncated' => $truncated,
            'max_preview_rows' => self::MAX_PREVIEW_ROWS,
            'rows' => $rows,
        ];
    }

    /**
     * Handle POST /api/imports/apply JSON payload.
     *
     * @return array<string, mixed>
     */
    public function apply(string $rawBody): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['import_token']) || !is_string($payload['import_token'])) {
            throw new HttpException(400, 'Request body must be JSON containing "import_token".');
        }

        $token = trim($payload['import_token']);
        if ($token === '') {
            throw new HttpException(400, 'import_token must not be empty.');
        }

        $staged = $this->storage->resolveToken($token);
        if ($staged['applied']) {
            throw new HttpException(409, 'This import_token has already been applied.');
        }

        $pdo = $this->createPdo();
        $service = new ImportService($pdo, $this->config);

        try {
            $result = $service->apply($staged['path']);
        } catch (RuntimeException $e) {
            throw new HttpException(400, $e->getMessage(), $e);
        }

        $this->storage->markApplied($token);

        $logEntry = [
            'event' => 'import_applied',
            'batch_origin' => '0ba22bdb',
            'filename' => $staged['filename'],
            'summary' => $this->formatSummary($result->summary),
            'elapsed_ms' => $result->elapsedMs,
        ];
        error_log(json_encode($logEntry, JSON_THROW_ON_ERROR));

        return [
            'import_token' => $token,
            'applied' => true,
            'elapsed_ms' => $result->elapsedMs,
            'summary' => $this->formatSummary($result->summary),
        ];
    }

    /**
     * Stream rejects.csv for a staged import token.
     *
     * @param resource|null $outputStream
     */
    public function downloadRejects(string $token, mixed $outputStream = null): int
    {
        $staged = $this->storage->resolveToken($token);
        $pdo = $this->createPdo();
        $service = new ImportService($pdo, $this->config);

        $ownsStream = false;
        if ($outputStream === null) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="rejects.csv"');
            $outputStream = fopen('php://output', 'wb');
            if ($outputStream === false) {
                throw new HttpException(500, 'Unable to open output stream for rejects.csv.');
            }
            $ownsStream = true;
        }

        try {
            return $service->writeRejectsCsv($staged['path'], $outputStream);
        } finally {
            if ($ownsStream) {
                fclose($outputStream);
            }
        }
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
}
