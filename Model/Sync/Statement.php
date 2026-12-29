<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use InvalidArgumentException;
use Magento\Framework\Locale\Bundle\CurrencyBundle;
use ResourceBundle;
use UnexpectedValueException;

/** Compare an independent provider statement with locally recorded API totals. */
class Statement
{
    public const MAX_BYTES = 65536;
    public const MAX_DAYS = 31;
    public const MAX_ROWS = 500;
    public const MAX_TRANSACTION_BYTES = 2097152;
    public const MAX_TRANSACTION_ROWS = 5000;

    private const ZERO = '0.000000';
    private const AMOUNT = '/\A[+-]?[0-9]{1,15}(?:\.[0-9]{1,6})?\z/';

    /**
     * Initialize the statement service.
     *
     * @param Journal $journal
     */
    public function __construct(private readonly Journal $journal)
    {
    }

    /**
     * Read one signed provider-cost total per calendar day and currency.
     *
     * @param string $csv
     * @return array<string, array<string, string>>
     */
    public function parse(string $csv): array
    {
        return $this->input($csv, false, false)[1];
    }

    /**
     * Read one nonempty transaction day before requesting data from a provider.
     *
     * @param string $csv
     */
    public function transactionDay(#[\SensitiveParameter] string $csv): array
    {
        $days = $this->input($csv, true, false)[1];
        if (count($days) !== 1 || count(reset($days)) > self::MAX_ROWS) {
            throw new InvalidArgumentException((string)__('Use one day with up to %1 transactions.', self::MAX_ROWS));
        }
        return ['day' => array_key_first($days), 'rows' => reset($days)];
    }

    /**
     * Compare either supported statement format against saved evidence.
     *
     * @param int $store
     * @param string $provider
     * @param string $csv
     * @param bool $inline
     */
    public function reconcile(int $store, string $provider, string $csv, bool $inline = false): array
    {
        [$transaction, $days] = $this->input($csv, null, $inline);
        return $transaction
            ? (new TransactionStatement($this->journal))->compare($store, $provider, $days, $inline)
            : $this->compare($store, $provider, $days);
    }

    /**
     * Require a fresh transaction statement and compare it with the saved provider evidence.
     *
     * @param int $store
     * @param string $provider
     * @param string $csv
     */
    public function verifyTransactions(int $store, string $provider, string $csv): array
    {
        $days = $this->input($csv, true, false)[1];
        return (new TransactionStatement($this->journal))->compare($store, $provider, $days);
    }

    /**
     * Return the same evidence fingerprints for saved days, including days with no transactions.
     *
     * @param int $store
     * @param string $provider
     * @param array $days
     */
    public function transactionFingerprints(int $store, string $provider, array $days): array
    {
        if ($days === [] || count($days) > self::MAX_DAYS) {
            throw new InvalidArgumentException((string)__('Provide 1 to %1 provider dates.', self::MAX_DAYS));
        }
        foreach ($days as $day) {
            if (!is_string($day) || !$this->validDay($day)) {
                throw new InvalidArgumentException((string)__('Enter a valid date in YYYY-MM-DD.'));
            }
        }
        return (new TransactionStatement($this->journal))->fingerprints($store, $provider, $days);
    }

    /**
     * Parse and validate a daily or transaction statement with the selected size limits.
     *
     * @param string $csv
     * @param bool|null $expectedTransaction
     * @param bool $inline
     */
    private function input(string $csv, ?bool $expectedTransaction, bool $inline): array
    {
        $bytes = strlen($csv);
        if ($bytes > ($expectedTransaction === false || $inline ? self::MAX_BYTES : self::MAX_TRANSACTION_BYTES)) {
            throw new InvalidArgumentException((string)__('The statement CSV exceeds the size limit.'));
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $csv = str_replace("\r\n", "\n", $csv);
        $lines = explode(
            "\n",
            str_ends_with($csv, "\n") ? substr($csv, 0, -1) : $csv,
            self::MAX_TRANSACTION_ROWS + 2
        );
        $header = $this->fields(array_shift($lines), 1, null);
        $dailyHeader = ['day', 'currency', 'amount'];
        $transactionHeader = [...$dailyHeader, 'external_id'];
        $transaction = $header === $transactionHeader;
        if ((!$transaction && $header !== $dailyHeader) || ($expectedTransaction === true && !$transaction)
            || ($expectedTransaction === false && $transaction)) {
            $message = match ($expectedTransaction) {
                true => __('Use the transaction CSV header day,currency,amount,external_id.'),
                false => __('Use the statement CSV header day,currency,amount.'),
                default => __('Use the CSV header day,currency,amount or day,currency,amount,external_id.'),
            };
            throw new InvalidArgumentException((string)$message);
        }
        if (!$transaction && $bytes > self::MAX_BYTES) {
            throw new InvalidArgumentException((string)__('The statement CSV exceeds the size limit.'));
        }
        $maxRows = $transaction && !$inline ? self::MAX_TRANSACTION_ROWS : self::MAX_ROWS;
        if ($lines === [] || count($lines) > $maxRows) {
            throw new InvalidArgumentException((string)__('Provide 1 to %1 statement CSV records.', $maxRows));
        }

        $knownCurrencies = (new CurrencyBundle())->get('en_US')->get('Currencies');
        if (!$knownCurrencies instanceof ResourceBundle) {
            throw new UnexpectedValueException('Currency data is unavailable.');
        }
        $days = [];
        $ids = [];
        foreach ($lines as $index => $line) {
            $number = $index + 2;
            $fields = $this->fields($line, $number, $transaction ? 4 : 3);
            [$day, $currency, $amount] = $fields;
            if (!$this->validDay($day)) {
                throw new InvalidArgumentException((string)__('Row %1: enter a valid date in YYYY-MM-DD.', $number));
            }
            if (!preg_match('/\A[A-Z]{3}\z/', $currency) || $knownCurrencies->get($currency) === null) {
                throw new InvalidArgumentException(
                    (string)__('Row %1: enter an uppercase ISO currency code.', $number)
                );
            }
            if (!preg_match(self::AMOUNT, $amount)) {
                throw new InvalidArgumentException(
                    (string)__('Row %1: enter an amount with up to 15 integer and 6 fractional digits.', $number)
                );
            }
            if ($transaction) {
                $externalId = $fields[3];
                if (!preg_match('/\A[A-Za-z0-9_.:-]{1,180}\z/', $externalId)) {
                    throw new InvalidArgumentException((string)__('Row %1: enter a valid provider event ID.', $number));
                }
                $key = ':' . $externalId;
                if (isset($ids[$key])) {
                    throw new InvalidArgumentException((string)__('Row %1: the event ID already appears.', $number));
                }
                $ids[$key] = true;
                $days[$day][$key] = [
                    'external_id' => $externalId, 'day' => $day, 'currency' => $currency,
                    'amount' => bcadd($amount, '0', 6),
                ];
                continue;
            }
            if (isset($days[$day][$currency])) {
                throw new InvalidArgumentException((string)__('Row %1: the day and currency already appear.', $number));
            }
            $days[$day][$currency] = bcadd($amount, '0', 6);
        }
        if (count($days) > self::MAX_DAYS) {
            throw new InvalidArgumentException((string)__('Provide at most %1 provider dates.', self::MAX_DAYS));
        }
        ksort($days, SORT_STRING);
        return [$transaction, $days];
    }

    /**
     * Compare only the dates in the parsed statement, without converting currencies.
     *
     * A failed journal refresh may retain evidence from the previous snapshot.
     *
     * @param int $store
     * @param string $provider
     * @param array $statement Parsed day and currency totals.
     * @return array
     */
    public function compare(int $store, string $provider, array $statement): array
    {
        $journal = $this->journal->dayTotals($store, $provider, array_keys($statement));
        $days = [];
        $balanced = true;
        foreach ($statement as $day => $amounts) {
            $record = $journal[$day] ?? null;
            $journalState = $record['state'] ?? 'unknown';
            $held = $record === null ? null : (int)$record['held_count'];
            $totals = $record['totals'] ?? [];
            $codes = array_keys($amounts + $totals);
            sort($codes, SORT_STRING);

            $dayBalanced = $journalState === 'complete' && $held === 0;
            $currencies = [];
            foreach ($codes as $currency) {
                $row = $this->currency($currency, $amounts[$currency] ?? null, $totals[$currency] ?? []);
                $currencies[] = $row;
                $dayBalanced = $dayBalanced && $row['issues'] === [];
            }
            $days[] = [
                'day' => $day,
                'state' => $dayBalanced ? 'balanced' : 'review',
                'journal_state' => $journalState,
                'held_count' => $held,
                'currencies' => $currencies,
            ];
            $balanced = $balanced && $dayBalanced;
        }
        return [
            'store_id' => $store,
            'provider' => $provider,
            'state' => $balanced ? 'balanced' : 'review',
            'days' => $days,
        ];
    }

    /**
     * Report only the differences for which both source amounts are known.
     *
     * @param string $currency
     * @param string|null $statement
     * @param array $journal
     * @return array
     */
    private function currency(string $currency, ?string $statement, array $journal): array
    {
        $observed = $this->journalAmount($journal['observed'] ?? null);
        $posted = $this->journalAmount($journal['posted'] ?? null);
        $statementObserved = $this->difference($statement, $observed);
        $observedPosted = $this->difference($observed, $posted);
        $statementPosted = $this->difference($statement, $posted);

        $issues = [];
        if ($statement === null) {
            $issues[] = 'statement_currency_missing';
        }
        if ($observed === null || $posted === null) {
            $issues[] = 'journal_currency_missing';
        }
        foreach ([$statementObserved, $observedPosted, $statementPosted] as $variance) {
            if ($variance !== null && $variance !== self::ZERO) {
                $issues[] = 'amount_variance';
                break;
            }
        }

        return [
            'currency' => $currency,
            'statement' => $statement,
            'observed' => $observed,
            'posted' => $posted,
            'statement_observed_variance' => $statementObserved,
            'observed_posted_variance' => $observedPosted,
            'statement_posted_variance' => $statementPosted,
            'issues' => $issues,
        ];
    }

    /**
     * Preserve absent evidence in both directions.
     *
     * @param string|null $left
     * @param string|null $right
     */
    private function difference(?string $left, ?string $right): ?string
    {
        return $left === null || $right === null ? null : bcsub($left, $right, 6);
    }

    /**
     * Validate stored decimal totals before comparing them.
     *
     * @param mixed $amount
     */
    private function journalAmount(mixed $amount): ?string
    {
        if ($amount === null) {
            return null;
        }
        if (!is_string($amount) || !preg_match(self::AMOUNT, $amount)) {
            throw new UnexpectedValueException('Invalid journal total.');
        }
        return bcadd($amount, '0', 6);
    }

    /**
     * Accept quoted and unquoted fields without embedded delimiters or line breaks.
     *
     * @param string $line
     * @param int $number
     * @param int|null $count
     * @return array
     */
    private function fields(string $line, int $number, ?int $count): array
    {
        $field = '(?:"[^",\r\n]*"|[^",\r\n]*)';
        $repeat = $count === null ? '2,3' : (string)($count - 1);
        if (!preg_match('/\A' . $field . '(?:,' . $field . '){' . $repeat . '}\z/', $line)) {
            throw new InvalidArgumentException((string)__(
                'Row %1: check the number and format of CSV fields.',
                $number
            ));
        }
        return str_getcsv($line, ',', '"', '');
    }

    /**
     * Validate the full date against the journal's database date range.
     *
     * @param string $day
     */
    private function validDay(string $day): bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $day, $date)
            && (int)$date[1] >= 1000 && checkdate((int)$date[2], (int)$date[3], (int)$date[1]);
    }
}
