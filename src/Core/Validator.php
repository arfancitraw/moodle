<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use EnrolmentSync\Core\Model\NormalizedRow;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\RowAction;
use EnrolmentSync\Core\Model\RowOutcome;

/**
 * Validates and normalises a single CSV row in strict specification precedence order.
 */
final class Validator
{
    private const ALLOWED_ROLES = ['student', 'teacher', 'assistant'];
    private const ALLOWED_STATUSES = ['active', 'suspended'];

    public function __construct(
        private readonly Normalizer $normalizer,
    ) {
    }

    /**
     * Validate a raw CSV row and return either a NormalizedRow or a Skip RowOutcome.
     *
     * @param array{fields: array<string, string>, malformed: bool} $rawRow
     */
    public function validate(int $lineNumber, array $rawRow): NormalizedRow|RowOutcome
    {
        if ($rawRow['malformed']) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::MissingField,
                detail: 'Row is missing one or more required CSV columns.',
            );
        }

        $fields = $rawRow['fields'];
        $email = $this->normalizer->normalizeEmail($fields['email']);
        $firstName = $this->normalizer->normalizeName($fields['first_name']);
        $lastName = $this->normalizer->normalizeName($fields['last_name']);
        $courseCode = $this->normalizer->normalizeCourseCode($fields['course_code']);
        $role = $this->normalizer->normalizeEnum($fields['role']);
        $status = $this->normalizer->normalizeEnum($fields['status']);
        $startsAtRaw = trim($fields['starts_at']);
        $endsAtRaw = trim($fields['ends_at']);
        $sourceUpdatedAtRaw = trim($fields['source_updated_at']);

        if (
            $email === ''
            || $firstName === ''
            || $lastName === ''
            || $courseCode === ''
            || $role === ''
            || $status === ''
            || $startsAtRaw === ''
            || $endsAtRaw === ''
            || $sourceUpdatedAtRaw === ''
        ) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::MissingField,
                detail: 'One or more required fields are empty.',
            );
        }

        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::MissingField,
                detail: sprintf('Invalid role "%s"; expected student, teacher, or assistant.', $role),
            );
        }

        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::MissingField,
                detail: sprintf('Invalid status "%s"; expected active or suspended.', $status),
            );
        }

        if (!$this->isValidEmail($email)) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::InvalidEmail,
                detail: sprintf('Invalid email address "%s".', $email),
            );
        }

        $startsAtUtc = $this->normalizer->parseInstitutionTimestampToUtc($startsAtRaw);
        $endsAtUtc = $this->normalizer->parseInstitutionTimestampToUtc($endsAtRaw);
        $sourceUpdatedAtUtc = $this->normalizer->parseInstitutionTimestampToUtc($sourceUpdatedAtRaw);

        if ($startsAtUtc === null || $endsAtUtc === null || $sourceUpdatedAtUtc === null) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::BadDate,
                detail: 'One or more timestamps could not be parsed as valid local ISO-8601 dates.',
            );
        }

        if ($endsAtUtc < $startsAtUtc) {
            return new RowOutcome(
                line: $lineNumber,
                action: RowAction::Skip,
                reason: ReasonCode::EndsBeforeStart,
                detail: 'ends_at precedes starts_at.',
            );
        }

        return new NormalizedRow(
            line: $lineNumber,
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: $courseCode,
            role: $role,
            startsAtUtc: $startsAtUtc,
            endsAtUtc: $endsAtUtc,
            status: $status,
            sourceUpdatedAtUtc: $sourceUpdatedAtUtc,
        );
    }

    private function isValidEmail(string $email): bool
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $atPos = strrpos($email, '@');
        if ($atPos === false || $atPos === 0) {
            return false;
        }

        $domain = substr($email, $atPos + 1);
        return $domain !== '' && str_contains($domain, '.');
    }
}
