<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use DateTimeZone;
use EnrolmentSync\Core\Normalizer;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    private Normalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new Normalizer(new DateTimeZone('Pacific/Auckland'));
    }

    public function testNormalizesEmailAndDisplayNamesPreservingDiacriticsAndCasing(): void
    {
        self::assertSame('alice.smith@example.com', $this->normalizer->normalizeEmail('  Alice.Smith@EXAMPLE.COM  '));
        self::assertSame("O'Brien", $this->normalizer->normalizeName("  O'Brien  "));
        self::assertSame('McDonald', $this->normalizer->normalizeName('  McDonald '));
        self::assertSame('Tāne Mahuta', $this->normalizer->normalizeName("  Tāne   \t  Mahuta  "));
    }

    public function testConvertsNzstAndNzdtLocalTimestampsToUtc(): void
    {
        // July is NZST (+12:00)
        $nzst = $this->normalizer->parseInstitutionTimestampToUtc('2026-07-15T09:00:00');
        self::assertNotNull($nzst);
        self::assertSame('2026-07-14T21:00:00+00:00', $nzst->format('c'));

        // January is NZDT (+13:00)
        $nzdt = $this->normalizer->parseInstitutionTimestampToUtc('2026-01-15T09:00:00');
        self::assertNotNull($nzdt);
        self::assertSame('2026-01-14T20:00:00+00:00', $nzdt->format('c'));
    }

    public function testRejectsCalendarOverflowAndOffsetTimestamps(): void
    {
        self::assertNull($this->normalizer->parseInstitutionTimestampToUtc('2026-02-30T09:00:00'));
        self::assertNull($this->normalizer->parseInstitutionTimestampToUtc('2026-03-11T09:00:00Z'));
        self::assertNull($this->normalizer->parseInstitutionTimestampToUtc('not-a-date'));
    }
}
