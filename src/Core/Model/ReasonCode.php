<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

/**
 * Reason code explaining why a CSV enrolment row received its action.
 */
enum ReasonCode: string
{
    case Ok = 'ok';
    case InvalidEmail = 'invalid_email';
    case MissingField = 'missing_field';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case RoleConflictInFile = 'role_conflict_in_file';
    case StaleSource = 'stale_source';
    case DuplicateInFile = 'duplicate_in_file';
}
