<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

/**
 * Result returned after applying an import transaction to PostgreSQL.
 */
final readonly class ApplyResult
{
    public function __construct(
        public ImportSummary $summary,
        public int $elapsedMs,
    ) {
    }
}
