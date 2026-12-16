<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Normalises CSV fields and converts local institution timestamps to UTC.
 */
final class Normalizer
{
    private readonly DateTimeZone $utcZone;

    public function __construct(
        private readonly DateTimeZone $institutionTimezone,
    ) {
        $this->utcZone = new DateTimeZone('UTC');
    }

    public function normalizeEmail(string $raw): string
    {
        return strtolower(trim($raw));
    }

    public function normalizeName(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        return preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
    }

    public function normalizeCourseCode(string $raw): string
    {
        return trim($raw);
    }

    public function normalizeEnum(string $raw): string
    {
        return strtolower(trim($raw));
    }

    /**
     * Parse an offset-less ISO-8601 timestamp in the institution timezone and convert to UTC.
     */
    public function parseInstitutionTimestampToUtc(string $raw): ?DateTimeImmutable
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.(\d{1,6}))?$/', $trimmed, $matches) !== 1) {
            return null;
        }

        $format = isset($matches[1]) ? '!Y-m-d\TH:i:s.u' : '!Y-m-d\TH:i:s';
        $dt = DateTimeImmutable::createFromFormat($format, $trimmed, $this->institutionTimezone);
        if ($dt === false) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $dt->setTimezone($this->utcZone);
    }
}
