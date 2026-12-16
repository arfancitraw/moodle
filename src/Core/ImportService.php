<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Core\Model\ApplyResult;
use EnrolmentSync\Core\Model\NormalizedRow;
use EnrolmentSync\Core\Model\PreviewResult;
use EnrolmentSync\Core\Model\RowOutcome;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Shared enrolment import service used by CLI, HTTP API, and MCP server.
 */
final class ImportService
{
    private const ADVISORY_LOCK_KEY = 782341902341;
    private const PG_TIMESTAMP_FORMAT = 'Y-m-d H:i:s.uP';

    private readonly DiffEngine $diffEngine;

    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
    ) {
        $reader = new CsvStreamReader();
        $normalizer = new Normalizer($this->config->getInstitutionDateTimeZone());
        $validator = new Validator($normalizer);
        $this->diffEngine = new DiffEngine($this->pdo, $reader, $validator);
    }

    /**
     * Preview an enrolment CSV import without modifying the database.
     *
     * @param callable(RowOutcome): void|null $onRow
     */
    public function preview(string $csvPath, ?callable $onRow = null): PreviewResult
    {
        $start = hrtime(true);
        $summary = $this->diffEngine->evaluate($csvPath, $onRow);
        $elapsedMs = (int) round((hrtime(true) - $start) / 1_000_000);

        return new PreviewResult($summary, $elapsedMs);
    }

    /**
     * Apply an enrolment CSV import to PostgreSQL within a locked transaction.
     *
     * @param callable(RowOutcome): void|null $onRow
     */
    public function apply(string $csvPath, ?callable $onRow = null): ApplyResult
    {
        $start = hrtime(true);

        $this->pdo->beginTransaction();

        try {
            $lockStmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(?)');
            $lockStmt->execute([self::ADVISORY_LOCK_KEY]);

            $summary = $this->diffEngine->evaluate(
                $csvPath,
                $onRow,
                fn (array $batch) => $this->upsertBatch($batch),
            );

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $elapsedMs = (int) round((hrtime(true) - $start) / 1_000_000);

        return new ApplyResult($summary, $elapsedMs);
    }

    /**
     * Stream all rejected rows (skip and conflict) as CSV to the given output stream.
     *
     * @param resource $outputStream
     */
    public function writeRejectsCsv(string $csvPath, mixed $outputStream): int
    {
        if (!is_resource($outputStream)) {
            throw new InvalidArgumentException('Output stream must be a valid PHP resource.');
        }

        fputcsv(
            $outputStream,
            [
                'line',
                'action',
                'reason',
                'error_detail',
                'email',
                'first_name',
                'last_name',
                'course_code',
                'role',
                'starts_at',
                'ends_at',
                'status',
                'source_updated_at',
            ],
            ',',
            '"',
            ''
        );

        $count = 0;
        $this->preview($csvPath, static function (RowOutcome $outcome) use ($outputStream, &$count): void {
            if (!$outcome->action->isRejected()) {
                return;
            }

            $fields = $outcome->rawFields;
            fputcsv(
                $outputStream,
                [
                    (string) $outcome->line,
                    $outcome->action->value,
                    $outcome->reason->value,
                    $outcome->detail,
                    $fields['email'] ?? ($outcome->row?->email ?? ''),
                    $fields['first_name'] ?? ($outcome->row?->firstName ?? ''),
                    $fields['last_name'] ?? ($outcome->row?->lastName ?? ''),
                    $fields['course_code'] ?? ($outcome->row?->courseCode ?? ''),
                    $fields['role'] ?? ($outcome->row?->role ?? ''),
                    $fields['starts_at'] ?? '',
                    $fields['ends_at'] ?? '',
                    $fields['status'] ?? ($outcome->row?->status ?? ''),
                    $fields['source_updated_at'] ?? '',
                ],
                ',',
                '"',
                ''
            );
            $count++;
        });

        return $count;
    }

    /**
     * @param list<NormalizedRow> $batch
     */
    private function upsertBatch(array $batch): void
    {
        if ($batch === []) {
            return;
        }

        $placeholders = [];
        $params = [];

        foreach ($batch as $row) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())';
            $params[] = $row->email;
            $params[] = $row->firstName;
            $params[] = $row->lastName;
            $params[] = $row->courseCode;
            $params[] = $row->role;
            $params[] = $row->startsAtUtc->format(self::PG_TIMESTAMP_FORMAT);
            $params[] = $row->endsAtUtc->format(self::PG_TIMESTAMP_FORMAT);
            $params[] = $row->status;
            $params[] = $row->sourceUpdatedAtUtc->format(self::PG_TIMESTAMP_FORMAT);
        }

        $sql = sprintf(
            'INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at, updated_at
             ) VALUES %s
             ON CONFLICT (email, course_code, role) DO UPDATE SET
                first_name = EXCLUDED.first_name,
                last_name = EXCLUDED.last_name,
                starts_at = EXCLUDED.starts_at,
                ends_at = EXCLUDED.ends_at,
                status = EXCLUDED.status,
                source_updated_at = EXCLUDED.source_updated_at,
                updated_at = NOW()
             WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at',
            implode(', ', $placeholders)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }
}
