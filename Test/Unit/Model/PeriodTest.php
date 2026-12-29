<?php

declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Period;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PeriodTest extends TestCase
{
    #[DataProvider('dstDays')]
    public function testLocalCalendarDaysRespectDst(string $day, string $start, string $end, string $local): void
    {
        $period = new Period($day, $day, 'Europe/Berlin');
        self::assertSame($start, $period->startUtc);
        self::assertSame($end, $period->endUtc);
        self::assertSame($local, $period->localTime($start));
    }

    public static function dstDays(): array
    {
        return [
            'spring 23 hours' => ['2026-03-29', '2026-03-28 23:00:00', '2026-03-29 22:00:00', '2026-03-29 00:00:00 +01:00'],
            'autumn 25 hours' => ['2026-10-25', '2026-10-24 22:00:00', '2026-10-25 23:00:00', '2026-10-25 00:00:00 +02:00'],
        ];
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDatesAndRangesAreRejected(string $from, string $to): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Period($from, $to, 'UTC');
    }

    public static function invalidDates(): array
    {
        return [
            ['2026-02-30', '2026-03-01'], ['2026-1-01', '2026-01-02'],
            ['2026-01-02', '2026-01-01'], ['2025-01-01', '2026-01-02'],
            ['2026-01-01', '2026-01-02 00:00:00'],
        ];
    }

    public function testMaximumInclusiveRangeAndLeapDay(): void
    {
        $period = new Period('2024-01-01', '2024-12-31', 'UTC');
        self::assertSame('2024-01-01 00:00:00', $period->startUtc);
        self::assertSame('2025-01-01 00:00:00', $period->endUtc);
        $leap = new Period('2024-02-29', '2024-02-29', 'UTC');
        self::assertSame('2024-03-01 00:00:00', $leap->endUtc);
    }
}
