<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Unit\Model;

use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\ComparisonPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComparisonPeriodTest extends TestCase
{
    /**
     * Verify comparison ranges using store calendar days.
     *
     * @param string $from
     * @param string $to
     * @param string $timezone
     * @param string $mode
     * @param string $expectedFrom
     * @param string $expectedTo
     * @return void
     */
    #[DataProvider('comparisonRanges')]
    public function testResolvesRanges(
        string $from,
        string $to,
        string $timezone,
        string $mode,
        string $expectedFrom,
        string $expectedTo
    ): void {
        self::assertSame(
            ['from' => $expectedFrom, 'to' => $expectedTo],
            (new ComparisonPeriod())->resolve($from, $to, $timezone, $mode)
        );
    }

    /**
     * Supply calendar, timezone and leap-year cases.
     *
     * @return array
     */
    public static function comparisonRanges(): array
    {
        return [
            'spring DST' => ['2026-03-29', '2026-03-31', 'Europe/Berlin', 'previous', '2026-03-26', '2026-03-28'],
            'autumn DST' => ['2026-11-01', '2026-11-02', 'America/New_York', 'previous', '2026-10-30', '2026-10-31'],
            'leap month' => ['2024-03-01', '2024-03-31', 'Pacific/Auckland', 'previous', '2024-01-30', '2024-02-29'],
            'single day' => ['2025-01-01', '2025-01-01', 'Asia/Tokyo', 'previous', '2024-12-31', '2024-12-31'],
            'leap start' => ['2024-02-29', '2024-03-31', 'UTC', 'year', '2023-02-28', '2023-03-31'],
            'leap end' => ['2024-02-01', '2024-02-29', 'UTC', 'year', '2023-02-01', '2023-02-28'],
            'maximum previous' => ['2024-01-01', '2024-12-31', 'UTC', 'previous', '2022-12-31', '2023-12-31'],
            'maximum nonoverlapping year' => ['2024-01-01', '2024-12-31', 'UTC', 'year', '2023-01-01', '2023-12-31'],
        ];
    }

    /**
     * Reject invalid dates, ranges, modes, timezones and overlapping comparisons.
     *
     * @param string $from
     * @param string $to
     * @param string $timezone
     * @param string $mode
     * @return void
     */
    #[DataProvider('invalidRanges')]
    public function testRejectsInvalidRanges(string $from, string $to, string $timezone, string $mode): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ComparisonPeriod())->resolve($from, $to, $timezone, $mode);
    }

    /**
     * Supply invalid inputs and boundary cases.
     *
     * @return array
     */
    public static function invalidRanges(): array
    {
        return [
            'invalid date' => ['2026-02-30', '2026-03-01', 'UTC', 'previous'],
            'malformed date' => ['2026-1-01', '2026-01-02', 'UTC', 'previous'],
            'trailing time' => ['2026-01-01', '2026-01-02 00:00:00', 'UTC', 'previous'],
            'reverse range' => ['2026-01-02', '2026-01-01', 'UTC', 'previous'],
            'too many days' => ['2024-01-01', '2025-01-01', 'UTC', 'previous'],
            'year overlap' => ['2023-02-28', '2024-02-28', 'UTC', 'year'],
            'invalid mode' => ['2026-01-01', '2026-01-02', 'UTC', 'other'],
            'invalid timezone' => ['2026-01-01', '2026-01-02', 'Invalid/Zone', 'previous'],
            'input before minimum year' => ['0999-12-31', '1000-01-01', 'UTC', 'previous'],
            'previous before minimum year' => ['1000-01-01', '1000-01-01', 'UTC', 'previous'],
            'year before minimum year' => ['1000-12-01', '1000-12-31', 'UTC', 'year'],
        ];
    }
}
