<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

/**
 * Typed summary result returned by the shared import core.
 */
final readonly class ImportResult
{
    public function __construct(
        public int $created = 0,
        public int $updated = 0,
        public int $unchanged = 0,
        public int $skipped = 0,
        public int $conflicts = 0,
        public bool $dryRun = true,
    ) {
    }
}
