<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use Generator;
use RuntimeException;

/**
 * Streams CSV rows lazily from disk in O(1) memory with BOM stripping and header validation.
 */
final class CsvStreamReader
{
    /** @var list<string> */
    public const REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /**
     * Stream data rows as 1-based line numbers (header excluded).
     *
     * @return Generator<int, array{fields: array<string, string>, malformed: bool}>
     */
    public function read(string $filePath): Generator
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException(sprintf('CSV file is missing or unreadable: %s', $filePath));
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Failed to open CSV file: %s', $filePath));
        }

        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if ($header === false || $header === [null]) {
                throw new RuntimeException('CSV file is empty or missing a header row.');
            }

            if (isset($header[0]) && is_string($header[0])) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]) ?? $header[0];
            }

            $columnMap = [];
            foreach ($header as $index => $name) {
                $normalized = strtolower(trim((string) $name));
                if ($normalized !== '' && !isset($columnMap[$normalized])) {
                    $columnMap[$normalized] = $index;
                }
            }

            $missingHeaders = [];
            foreach (self::REQUIRED_COLUMNS as $required) {
                if (!isset($columnMap[$required])) {
                    $missingHeaders[] = $required;
                }
            }

            if ($missingHeaders !== []) {
                throw new RuntimeException(
                    sprintf('CSV header is missing required columns: %s', implode(', ', $missingHeaders))
                );
            }

            $lineNumber = 0;
            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                $lineNumber++;
                $fields = [];
                $malformed = false;

                foreach (self::REQUIRED_COLUMNS as $col) {
                    $idx = $columnMap[$col];
                    if (!array_key_exists($idx, $row)) {
                        $malformed = true;
                        $fields[$col] = '';
                    } else {
                        $fields[$col] = (string) $row[$idx];
                    }
                }

                yield $lineNumber => [
                    'fields' => $fields,
                    'malformed' => $malformed,
                ];
            }
        } finally {
            fclose($handle);
        }
    }
}
