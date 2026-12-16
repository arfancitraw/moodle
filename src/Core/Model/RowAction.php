<?php

declare(strict_types=1);

namespace EnrolmentSync\Core\Model;

/**
 * Classification action for an evaluated CSV enrolment row.
 */
enum RowAction: string
{
    case Create = 'create';
    case Update = 'update';
    case Unchanged = 'unchanged';
    case Skip = 'skip';
    case Conflict = 'conflict';

    public function isRejected(): bool
    {
        return $this === self::Skip || $this === self::Conflict;
    }
}
