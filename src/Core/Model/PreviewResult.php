<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

/**
 * Result returned by a read-only import preview.
 */
final readonly class PreviewResult
{
    public function __construct(
        public ImportSummary $summary,
        public int $elapsedMs,
    ) {
    }
}
