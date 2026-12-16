<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use EnrolmentSync\Core\Model\ImportSummary;
use EnrolmentSync\Core\Model\NormalizedRow;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\RowAction;
use EnrolmentSync\Core\Model\RowOutcome;
use PDO;

/**
 * Memory-bounded two-pass diff engine for streaming CSV evaluation against PostgreSQL 16.
 */
final class DiffEngine
{
    private const CHUNK_SIZE = 1000;
    private const EPOCH_BIAS = 0x400000000;
    private const EPOCH_MASK = 0xFFFFFFFFF;

    public function __construct(
        private readonly PDO $pdo,
        private readonly CsvStreamReader $reader,
        private readonly Validator $validator,
    ) {
    }

    /**
     * Evaluate a CSV file in two streaming passes without buffering all rows in memory.
     *
     * @param callable(RowOutcome): void|null $onRow
     * @param callable(list<NormalizedRow>): void|null $onWriteBatch
     */
    public function evaluate(
        string $csvPath,
        ?callable $onRow = null,
        ?callable $onWriteBatch = null,
    ): ImportSummary {
        [$roleMaskByPair, $firstSeenByKey] = $this->runPassOne($csvPath);

        $totalRows = 0;
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $skipped = 0;
        $conflicts = 0;

        $chunk = [];
        foreach ($this->reader->read($csvPath) as $lineNumber => $rawRow) {
            $chunk[$lineNumber] = $rawRow;
            if (count($chunk) >= self::CHUNK_SIZE) {
                $counts = $this->processChunk(
                    $chunk,
                    $roleMaskByPair,
                    $firstSeenByKey,
                    $onRow,
                    $onWriteBatch,
                );
                $totalRows += $counts['total'];
                $created += $counts['created'];
                $updated += $counts['updated'];
                $unchanged += $counts['unchanged'];
                $skipped += $counts['skipped'];
                $conflicts += $counts['conflicts'];
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $counts = $this->processChunk(
                $chunk,
                $roleMaskByPair,
                $firstSeenByKey,
                $onRow,
                $onWriteBatch,
            );
            $totalRows += $counts['total'];
            $created += $counts['created'];
            $updated += $counts['updated'];
            $unchanged += $counts['unchanged'];
            $skipped += $counts['skipped'];
            $conflicts += $counts['conflicts'];
        }

        return new ImportSummary(
            totalRows: $totalRows,
            created: $created,
            updated: $updated,
            unchanged: $unchanged,
            skipped: $skipped,
            conflicts: $conflicts,
        );
    }

    /**
     * Pass 1: Build compact in-file indexes for role conflicts and first-seen winners.
     *
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private function runPassOne(string $csvPath): array
    {
        $roleMaskByPair = [];
        $firstSeenByKey = [];

        foreach ($this->reader->read($csvPath) as $lineNumber => $rawRow) {
            $validated = $this->validator->validate($lineNumber, $rawRow);
            if ($validated instanceof RowOutcome) {
                continue;
            }

            $pairKey = md5($validated->email . "\0" . $validated->courseCode, true);
            $roleMaskByPair[$pairKey] = ($roleMaskByPair[$pairKey] ?? 0) | self::roleBit($validated->role);

            $fullKey = md5($validated->email . "\0" . $validated->courseCode . "\0" . $validated->role, true);
            if (!isset($firstSeenByKey[$fullKey])) {
                $firstSeenByKey[$fullKey] = self::packFirstSeen(
                    $validated->line,
                    $validated->sourceUpdatedAtUtc->getTimestamp(),
                );
            }
        }

        return [$roleMaskByPair, $firstSeenByKey];
    }

    /**
     * @param array<int, array{fields: array<string, string>, malformed: bool}> $chunk
     * @param array<string, int> $roleMaskByPair
     * @param array<string, int> $firstSeenByKey
     * @param callable(RowOutcome): void|null $onRow
     * @param callable(list<NormalizedRow>): void|null $onWriteBatch
     * @return array{total: int, created: int, updated: int, unchanged: int, skipped: int, conflicts: int}
     */
    private function processChunk(
        array $chunk,
        array $roleMaskByPair,
        array $firstSeenByKey,
        ?callable $onRow,
        ?callable $onWriteBatch,
    ): array {
        /** @var array<int, RowOutcome> $resolvedByLine */
        $resolvedByLine = [];
        /** @var array<int, NormalizedRow> $dbCandidatesByLine */
        $dbCandidatesByLine = [];

        foreach ($chunk as $lineNumber => $rawRow) {
            $validated = $this->validator->validate($lineNumber, $rawRow);
            if ($validated instanceof RowOutcome) {
                $resolvedByLine[$lineNumber] = new RowOutcome(
                    line: $validated->line,
                    action: $validated->action,
                    reason: $validated->reason,
                    detail: $validated->detail,
                    rawFields: $rawRow['fields'],
                );
                continue;
            }

            $pairKey = md5($validated->email . "\0" . $validated->courseCode, true);
            $mask = $roleMaskByPair[$pairKey] ?? 0;
            if (($mask & ($mask - 1)) !== 0) {
                $resolvedByLine[$lineNumber] = new RowOutcome(
                    line: $lineNumber,
                    action: RowAction::Conflict,
                    reason: ReasonCode::RoleConflictInFile,
                    detail: sprintf(
                        'Multiple roles specified in file for (%s, %s).',
                        $validated->email,
                        $validated->courseCode,
                    ),
                    row: $validated,
                    rawFields: $rawRow['fields'],
                );
                continue;
            }

            $fullKey = md5($validated->email . "\0" . $validated->courseCode . "\0" . $validated->role, true);
            $packed = $firstSeenByKey[$fullKey];
            [$firstLine, $firstEpoch] = self::unpackFirstSeen($packed);

            if ($lineNumber !== $firstLine) {
                if ($validated->sourceUpdatedAtUtc->getTimestamp() < $firstEpoch) {
                    $resolvedByLine[$lineNumber] = new RowOutcome(
                        line: $lineNumber,
                        action: RowAction::Skip,
                        reason: ReasonCode::StaleSource,
                        detail: sprintf('Older source_updated_at than line %d.', $firstLine),
                        row: $validated,
                        rawFields: $rawRow['fields'],
                    );
                } else {
                    $resolvedByLine[$lineNumber] = new RowOutcome(
                        line: $lineNumber,
                        action: RowAction::Skip,
                        reason: ReasonCode::DuplicateInFile,
                        detail: sprintf('Duplicate of line %d in the same file.', $firstLine),
                        row: $validated,
                        rawFields: $rawRow['fields'],
                    );
                }
                continue;
            }

            $dbCandidatesByLine[$lineNumber] = $validated;
        }

        $existingByKey = $this->fetchExistingEnrolments(array_values($dbCandidatesByLine));
        $toWrite = [];

        foreach ($dbCandidatesByLine as $lineNumber => $row) {
            $lookupKey = $row->email . "\0" . $row->courseCode . "\0" . $row->role;
            if (!isset($existingByKey[$lookupKey])) {
                $resolvedByLine[$lineNumber] = new RowOutcome(
                    line: $lineNumber,
                    action: RowAction::Create,
                    reason: ReasonCode::Ok,
                    row: $row,
                );
                $toWrite[] = $row;
                continue;
            }

            $stored = $existingByKey[$lookupKey];
            $incomingUpdatedEpoch = $row->sourceUpdatedAtUtc->getTimestamp();
            $storedUpdatedEpoch = (int) $stored['source_updated_at_epoch'];

            if ($incomingUpdatedEpoch < $storedUpdatedEpoch) {
                $resolvedByLine[$lineNumber] = new RowOutcome(
                    line: $lineNumber,
                    action: RowAction::Skip,
                    reason: ReasonCode::StaleSource,
                    detail: 'Incoming source_updated_at is older than stored record.',
                    row: $row,
                    rawFields: $chunk[$lineNumber]['fields'],
                );
                continue;
            }

            if ($this->matchesStored($row, $stored)) {
                $resolvedByLine[$lineNumber] = new RowOutcome(
                    line: $lineNumber,
                    action: RowAction::Unchanged,
                    reason: ReasonCode::Ok,
                    row: $row,
                );
                continue;
            }

            $resolvedByLine[$lineNumber] = new RowOutcome(
                line: $lineNumber,
                action: RowAction::Update,
                reason: ReasonCode::Ok,
                row: $row,
                changes: $this->computeChanges($row, $stored),
            );
            $toWrite[] = $row;
        }

        if ($onWriteBatch !== null && $toWrite !== []) {
            $onWriteBatch($toWrite);
        }

        $counts = [
            'total' => 0,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'conflicts' => 0,
        ];

        foreach ($chunk as $lineNumber => $_) {
            $outcome = $resolvedByLine[$lineNumber];
            $counts['total']++;

            match ($outcome->action) {
                RowAction::Create => $counts['created']++,
                RowAction::Update => $counts['updated']++,
                RowAction::Unchanged => $counts['unchanged']++,
                RowAction::Skip => $counts['skipped']++,
                RowAction::Conflict => $counts['conflicts']++,
            };

            if ($onRow !== null) {
                $onRow($outcome);
            }
        }

        return $counts;
    }

    /**
     * Fetch existing enrolments for a batch of candidate rows in a single PostgreSQL query.
     *
     * @param list<NormalizedRow> $candidates
     * @return array<string, array<string, mixed>>
     */
    private function fetchExistingEnrolments(array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($candidates as $row) {
            $placeholders[] = '(?, ?, ?)';
            $params[] = $row->email;
            $params[] = $row->courseCode;
            $params[] = $row->role;
        }

        $sql = sprintf(
            'SELECT e.email, e.course_code, e.role,
                    e.first_name, e.last_name,
                    EXTRACT(EPOCH FROM e.starts_at)::BIGINT AS starts_at_epoch,
                    EXTRACT(EPOCH FROM e.ends_at)::BIGINT AS ends_at_epoch,
                    e.status,
                    EXTRACT(EPOCH FROM e.source_updated_at)::BIGINT AS source_updated_at_epoch
             FROM enrolments e
             JOIN (VALUES %s) AS k(email, course_code, role)
               ON e.email = k.email AND e.course_code = k.course_code AND e.role = k.role',
            implode(', ', $placeholders)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $key = $row['email'] . "\0" . $row['course_code'] . "\0" . $row['role'];
            $result[$key] = $row;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $stored
     */
    private function matchesStored(NormalizedRow $incoming, array $stored): bool
    {
        return $incoming->firstName === $stored['first_name']
            && $incoming->lastName === $stored['last_name']
            && $incoming->startsAtUtc->getTimestamp() === (int) $stored['starts_at_epoch']
            && $incoming->endsAtUtc->getTimestamp() === (int) $stored['ends_at_epoch']
            && $incoming->status === $stored['status'];
    }

    /**
     * @param array<string, mixed> $stored
     * @return array<string, array{old: string, new: string}>
     */
    private function computeChanges(NormalizedRow $incoming, array $stored): array
    {
        $changes = [];

        if ($incoming->firstName !== $stored['first_name']) {
            $changes['first_name'] = ['old' => (string) $stored['first_name'], 'new' => $incoming->firstName];
        }
        if ($incoming->lastName !== $stored['last_name']) {
            $changes['last_name'] = ['old' => (string) $stored['last_name'], 'new' => $incoming->lastName];
        }
        if ($incoming->startsAtUtc->getTimestamp() !== (int) $stored['starts_at_epoch']) {
            $changes['starts_at'] = [
                'old' => gmdate('Y-m-d\TH:i:s\Z', (int) $stored['starts_at_epoch']),
                'new' => $incoming->startsAtUtc->format('Y-m-d\TH:i:s\Z'),
            ];
        }
        if ($incoming->endsAtUtc->getTimestamp() !== (int) $stored['ends_at_epoch']) {
            $changes['ends_at'] = [
                'old' => gmdate('Y-m-d\TH:i:s\Z', (int) $stored['ends_at_epoch']),
                'new' => $incoming->endsAtUtc->format('Y-m-d\TH:i:s\Z'),
            ];
        }
        if ($incoming->status !== $stored['status']) {
            $changes['status'] = ['old' => (string) $stored['status'], 'new' => $incoming->status];
        }

        return $changes;
    }

    private static function roleBit(string $role): int
    {
        return match ($role) {
            'student' => 1,
            'teacher' => 2,
            'assistant' => 4,
            default => 0,
        };
    }

    private static function packFirstSeen(int $line, int $epoch): int
    {
        $biasedEpoch = ($epoch + self::EPOCH_BIAS) & self::EPOCH_MASK;
        return ($line << 36) | $biasedEpoch;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function unpackFirstSeen(int $packed): array
    {
        $line = $packed >> 36;
        $epoch = ($packed & self::EPOCH_MASK) - self::EPOCH_BIAS;
        return [$line, $epoch];
    }
}
