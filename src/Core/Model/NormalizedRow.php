<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

use DateTimeImmutable;

/**
 * Validated and normalised enrolment row with UTC timestamps.
 */
final readonly class NormalizedRow
{
    public function __construct(
        public int $line,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAtUtc,
        public DateTimeImmutable $endsAtUtc,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAtUtc,
    ) {
    }
}
