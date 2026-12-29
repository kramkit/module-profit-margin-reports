<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class Period
{
    /**
     * Inclusive start in UTC.
     *
     * @var string
     */
    public readonly string $startUtc;

    /**
     * Exclusive end in UTC.
     *
     * @var string
     */
    public readonly string $endUtc;

    /**
     * Store timezone used for calendar boundaries.
     *
     * @var DateTimeZone
     */
    private readonly DateTimeZone $zone;

    /**
     * Build an inclusive local date range with UTC boundaries.
     *
     * @param string $from
     * @param string $to
     * @param string $timezone
     */
    public function __construct(string $from, string $to, string $timezone)
    {
        $this->zone = new DateTimeZone($timezone);
        $start = $this->midnight($from);
        $last = $this->midnight($to);
        if ($start > $last || $last > $start->modify('+365 days')) {
            throw new InvalidArgumentException((string)__('Select 1 to 366 consecutive calendar days.'));
        }
        $utc = new DateTimeZone('UTC');
        $this->startUtc = $start->setTimezone($utc)->format('Y-m-d H:i:s');
        $this->endUtc = $last->modify('+1 day')->setTime(0, 0)->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    /**
     * Convert a UTC timestamp to the store timezone.
     *
     * @param string $utc
     */
    public function localTime(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone($this->zone)->format('Y-m-d H:i:s P');
    }

    /**
     * Validate a calendar date and return local midnight.
     *
     * @param string $value
     */
    private function midnight(string $value): DateTimeImmutable
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->zone);
            if ($date && $date->format('Y-m-d') === $value) {
                return $date;
            }
        }
        throw new InvalidArgumentException((string)__('Enter a valid calendar date in YYYY-MM-DD format.'));
    }
}
