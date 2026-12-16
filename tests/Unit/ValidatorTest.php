<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use DateTimeZone;
use EnrolmentSync\Core\Model\NormalizedRow;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\RowAction;
use EnrolmentSync\Core\Model\RowOutcome;
use EnrolmentSync\Core\Normalizer;
use EnrolmentSync\Core\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    private Validator $validator;

    protected function setUp(): void
    {
        $this->validator = new Validator(new Normalizer(new DateTimeZone('Pacific/Auckland')));
    }

    public function testMissingFieldTakesPrecedenceOverInvalidEmailAndBadDate(): void
    {
        $outcome = $this->validator->validate(1, [
            'malformed' => false,
            'fields' => [
                'email' => 'not-an-email',
                'first_name' => '   ',
                'last_name' => 'Doe',
                'course_code' => 'CS101',
                'role' => 'student',
                'starts_at' => 'bad-date',
                'ends_at' => 'bad-date',
                'status' => 'active',
                'source_updated_at' => 'bad-date',
            ],
        ]);

        self::assertInstanceOf(RowOutcome::class, $outcome);
        self::assertSame(RowAction::Skip, $outcome->action);
        self::assertSame(ReasonCode::MissingField, $outcome->reason);
    }

    public function testInvalidEmailTakesPrecedenceOverBadDate(): void
    {
        $outcome = $this->validator->validate(2, [
            'malformed' => false,
            'fields' => [
                'email' => 'john@example.com@example.com',
                'first_name' => 'John',
                'last_name' => 'Doe',
                'course_code' => 'CS101',
                'role' => 'student',
                'starts_at' => 'bad-date',
                'ends_at' => '2026-03-01T09:00:00',
                'status' => 'active',
                'source_updated_at' => '2026-02-01T09:00:00',
            ],
        ]);

        self::assertInstanceOf(RowOutcome::class, $outcome);
        self::assertSame(RowAction::Skip, $outcome->action);
        self::assertSame(ReasonCode::InvalidEmail, $outcome->reason);
    }

    public function testEndsBeforeStartIsRejectedWhileEqualTimestampsAreAllowed(): void
    {
        $before = $this->validator->validate(3, [
            'malformed' => false,
            'fields' => [
                'email' => 'a@example.com',
                'first_name' => 'Alice',
                'last_name' => 'Smith',
                'course_code' => 'CS101',
                'role' => 'student',
                'starts_at' => '2026-05-01T10:00:00',
                'ends_at' => '2026-05-01T09:59:59',
                'status' => 'active',
                'source_updated_at' => '2026-04-01T08:00:00',
            ],
        ]);

        self::assertInstanceOf(RowOutcome::class, $before);
        self::assertSame(ReasonCode::EndsBeforeStart, $before->reason);

        $equal = $this->validator->validate(4, [
            'malformed' => false,
            'fields' => [
                'email' => 'a@example.com',
                'first_name' => 'Alice',
                'last_name' => 'Smith',
                'course_code' => 'CS101',
                'role' => 'student',
                'starts_at' => '2026-05-01T10:00:00',
                'ends_at' => '2026-05-01T10:00:00',
                'status' => 'active',
                'source_updated_at' => '2026-04-01T08:00:00',
            ],
        ]);

        self::assertInstanceOf(NormalizedRow::class, $equal);
    }
}
