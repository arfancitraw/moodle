<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

/**
 * Aggregate counts across all data rows in an import run.
 */
final readonly class ImportSummary
{
    public function __construct(
        public int $totalRows,
        public int $created,
        public int $updated,
        public int $unchanged,
        public int $skipped,
        public int $conflicts,
    ) {
    }
}
