<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

class ComparisonPeriod
{
    /**
     * Resolve an inclusive comparison range in store calendar days.
     *
     * @param string $from
     * @param string $to
     * @param string $timezone
     * @param string $mode
     * @return array{from: string, to: string}
     */
    public function resolve(string $from, string $to, string $timezone, string $mode): array
    {
        if (!in_array($mode, ['previous', 'year'], true)) {
            throw new InvalidArgumentException((string)__('Select a valid comparison period.'));
        }
        try {
            new DateTimeZone($timezone);
        } catch (Exception $exception) {
            throw new InvalidArgumentException((string)__('Select a valid store timezone.'), 0, $exception);
        }

        $this->validateYear($from);
        $this->validateYear($to);
        new Period($from, $to, $timezone);

        // Use UTC calendar dates for arithmetic so daylight saving changes cannot alter the day count.
        $utc = new DateTimeZone('UTC');
        $start = new DateTimeImmutable($from, $utc);
        $end = new DateTimeImmutable($to, $utc);
        if ($mode === 'previous') {
            $days = (int)$start->diff($end)->days + 1;
            $comparisonFrom = $start->modify('-' . $days . ' days')->format('Y-m-d');
            $comparisonTo = $start->modify('-1 day')->format('Y-m-d');
        } else {
            $comparisonFrom = $this->previousYear($from);
            $comparisonTo = $this->previousYear($to);
        }

        $this->validateYear($comparisonFrom);
        $this->validateYear($comparisonTo);
        new Period($comparisonFrom, $comparisonTo, $timezone);
        if ($comparisonTo >= $from) {
            throw new InvalidArgumentException((string)__('The periods must not overlap.'));
        }
        return ['from' => $comparisonFrom, 'to' => $comparisonTo];
    }

    /**
     * Map a validated date to the prior year, clamping leap day to February 28.
     *
     * @param string $date
     * @return string
     */
    private function previousYear(string $date): string
    {
        $year = (int)substr($date, 0, 4) - 1;
        $month = (int)substr($date, 5, 2);
        $day = (int)substr($date, 8, 2);
        if ($month === 2 && $day === 29 && !checkdate($month, $day, $year)) {
            $day = 28;
        }
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Reject dates outside the supported database year range.
     *
     * @param string $date
     * @return void
     */
    private function validateYear(string $date): void
    {
        if (!preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $date)) {
            throw new InvalidArgumentException((string)__('Enter YYYY-MM-DD from year 1000 onward.'));
        }
    }
}
