<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use InvalidArgumentException;
use UnexpectedValueException;

/** Compare independent provider transactions with the accepted journal evidence. */
class TransactionStatement
{
    private const MAX_DISPLAY_TARGETS = 10;
    private const ZERO = '0.000000';

    /**
     * @param Journal $journal
     */
    public function __construct(private readonly Journal $journal)
    {
    }

    /**
     * Match each event by its exact provider ID and report differences on the supplied dates.
     *
     * @param int $store
     * @param string $provider
     * @param array $statement
     * @param bool $inline
     */
    public function compare(int $store, string $provider, array $statement, bool $inline = false): array
    {
        $submitted = array_merge(...array_values($statement));
        $dates = array_keys($statement);
        [$checkpoints, $events, $byDay] = $this->evidence(
            $store,
            $provider,
            $dates,
            array_column($submitted, 'external_id'),
            $inline
        );
        $balanced = true;
        $days = [];
        foreach ($dates as $day) {
            $checkpoint = $checkpoints[$day] ?? null;
            $saved = $byDay[$day] ?? [];
            $journalState = $checkpoint['state'] ?? 'unknown';
            $held = $checkpoint === null ? null : (int)$checkpoint['held_count'];
            $issues = $this->dayIssues($checkpoint, count($saved));
            if (!$issues && !$this->totalsMatch($checkpoint, $saved)) {
                $issues[] = 'journal_total_mismatch';
            }
            $dayBalanced = $issues === [];
            $keys = array_keys($statement[$day] + $saved);
            sort($keys, SORT_STRING);
            $rows = [];
            foreach ($keys as $key) {
                $row = $this->event($submitted[$key] ?? null, $events[$key] ?? null);
                $dayBalanced = $dayBalanced && $row['issues'] === [];
                $rows[] = $row;
            }
            $days[] = [
                'day' => $day,
                'state' => $dayBalanced ? 'balanced' : 'review',
                'journal_state' => $journalState,
                'held_count' => $held,
                'issues' => $issues,
                'fingerprint' => $this->fingerprint($store, $provider, $day, $checkpoint, $saved),
                'events' => $rows,
            ];
            $balanced = $balanced && $dayBalanced;
        }
        return [
            'mode' => 'transactions',
            'store_id' => $store,
            'provider' => $provider,
            'state' => $balanced ? 'balanced' : 'review',
            'days' => $days,
        ];
    }

    /**
     * Fingerprint each requested date, independently of statement rows and check timestamps.
     *
     * @param int $store
     * @param string $provider
     * @param array $days
     */
    public function fingerprints(int $store, string $provider, array $days): array
    {
        [$checkpoints, , $byDay] = $this->evidence($store, $provider, $days, [], false);
        $result = [];
        foreach ($days as $day) {
            $result[$day] = $this->fingerprint($store, $provider, $day, $checkpoints[$day] ?? null, $byDay[$day] ?? []);
        }
        return $result;
    }

    /**
     * Normalize journal events once for matching, display and fingerprinting.
     *
     * @param int $store
     * @param string $provider
     * @param array $days
     * @param array $ids
     * @param bool $inline
     */
    private function evidence(int $store, string $provider, array $days, array $ids, bool $inline): array
    {
        if ($store < 1 || $store > 65535 || !in_array($provider, Settings::PROVIDERS, true)) {
            throw new InvalidArgumentException((string)__('Select a store view ID and a supported provider.'));
        }
        $journal = $this->journal->transactionEvidence($store, $provider, $days, $ids, $inline);
        $events = $byDay = [];
        foreach ($journal['events'] as $event) {
            $key = ':' . $event['external_id'];
            if (isset($events[$key])) {
                throw new UnexpectedValueException('Duplicate saved transaction evidence.');
            }
            $events[$key] = [
                'external_id' => $event['external_id'],
                'day' => $event['report_day'],
                'category' => $event['category'],
                'kind' => $event['kind'],
                'currency' => $event['currency'],
                'observed' => $this->decimal($event['observed']),
                'posted' => $this->decimal($event['posted']),
                'rule' => $event['rule'],
                'reason' => $event['reason'],
                'targets' => $this->targets($event['targets']),
            ];
            $byDay[$event['report_day']][$key] = $events[$key];
        }
        return [$journal['checkpoints'], $events, $byDay];
    }

    /**
     * Keep only journal document references and shares in a stable order.
     *
     * @param array $targets
     */
    private function targets(array $targets): array
    {
        ksort($targets, SORT_STRING);
        $rows = [];
        foreach ($targets as $id => $target) {
            if (!is_array($target) || !is_string($target['document'] ?? null)) {
                throw new UnexpectedValueException('Invalid saved document target.');
            }
            $rows[] = [
                'document_id' => (string)$id,
                'document' => $target['document'],
                'amount' => $this->decimal($target['amount'] ?? null),
            ];
        }
        return $rows;
    }

    /**
     * Require a complete checkpoint, including its original event count.
     *
     * @param array|null $checkpoint
     * @param int $eventCount
     */
    private function dayIssues(?array $checkpoint, int $eventCount): array
    {
        if ($checkpoint === null) {
            return ['journal_day_missing'];
        }
        $issues = [];
        if ($checkpoint['state'] !== 'complete') {
            $issues[] = $checkpoint['state'] === 'failed' ? 'journal_day_failed' : 'journal_day_incomplete';
        }
        if ((int)$checkpoint['held_count'] !== 0) {
            $issues[] = 'journal_day_held';
        }
        if ((int)$checkpoint['event_count'] !== $eventCount) {
            $issues[] = 'journal_event_count_mismatch';
        }
        return $issues;
    }

    /**
     * Reconcile each currency back to the checkpoint before accepting an independent statement.
     *
     * @param array $checkpoint
     * @param array $events
     */
    private function totalsMatch(array $checkpoint, array $events): bool
    {
        $totals = json_decode($checkpoint['totals'] ?? 'null', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($totals)) {
            return false;
        }
        $amounts = [];
        foreach ($events as $event) {
            $code = $event['currency'];
            foreach (['observed', 'posted'] as $field) {
                $amounts[$code][$field] = bcadd($amounts[$code][$field] ?? '0', $event[$field], 6);
            }
        }
        foreach ($amounts as $code => $pair) {
            $pair['variance'] = bcsub($pair['observed'], $pair['posted'], 6);
            foreach ($pair as $field => $amount) {
                if (!isset($totals[$code][$field]) || $this->decimal($totals[$code][$field]) !== $amount) {
                    return false;
                }
            }
        }
        return count($totals) === count($amounts);
    }

    /**
     * Report individual differences and avoid arithmetic across different currencies.
     *
     * @param array|null $statement
     * @param array|null $journal
     */
    private function event(?array $statement, ?array $journal): array
    {
        $issues = [];
        $sameCurrency = false;
        if ($statement === null) {
            $issues[] = 'statement_event_missing';
        } elseif ($journal === null) {
            $issues[] = 'journal_event_missing';
        } else {
            $sameCurrency = $statement['currency'] === $journal['currency'];
            if ($statement['day'] !== $journal['day']) {
                $issues[] = 'day_mismatch';
            }
            if (!$sameCurrency) {
                $issues[] = 'currency_mismatch';
            }
        }
        $observed = $journal['observed'] ?? null;
        $posted = $journal['posted'] ?? null;
        $submittedAmount = $statement['amount'] ?? null;
        $statementObserved = $sameCurrency ? bcsub($submittedAmount, $observed, 6) : null;
        $observedPosted = $journal !== null ? bcsub($observed, $posted, 6) : null;
        $statementPosted = $sameCurrency ? bcsub($submittedAmount, $posted, 6) : null;
        foreach ([$statementObserved, $observedPosted, $statementPosted] as $variance) {
            if ($variance !== null && $variance !== self::ZERO) {
                $issues[] = 'amount_variance';
                break;
            }
        }
        $targets = $journal['targets'] ?? [];
        if ($journal !== null) {
            if ($journal['reason'] !== '') {
                $issues[] = 'event_held';
            }
            if ($journal['rule'] === 'unassigned' || $targets === []) {
                $issues[] = 'event_unresolved';
            } else {
                $sum = '0';
                foreach ($targets as $target) {
                    $sum = bcadd($sum, $target['amount'], 6);
                }
                if (bccomp($sum, $posted, 6) !== 0) {
                    $issues[] = 'allocation_mismatch';
                }
            }
        }
        return [
            'external_id' => $statement['external_id'] ?? $journal['external_id'],
            'statement_day' => $statement['day'] ?? null,
            'journal_day' => $journal['day'] ?? null,
            'statement_currency' => $statement['currency'] ?? null,
            'journal_currency' => $journal['currency'] ?? null,
            'statement' => $submittedAmount,
            'observed' => $observed,
            'posted' => $posted,
            'statement_observed_variance' => $statementObserved,
            'observed_posted_variance' => $observedPosted,
            'statement_posted_variance' => $statementPosted,
            'category' => $journal['category'] ?? null,
            'kind' => $journal['kind'] ?? null,
            'rule' => $journal['rule'] ?? null,
            'reason' => $journal['reason'] ?? null,
            'targets' => array_slice($targets, 0, self::MAX_DISPLAY_TARGETS),
            'target_count' => count($targets),
            'issues' => $issues,
        ];
    }

    /**
     * Bind the account, day state and all compared saved evidence without returning the account ID.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param array|null $checkpoint
     * @param array $events
     */
    private function fingerprint(int $store, string $provider, string $day, ?array $checkpoint, array $events): string
    {
        ksort($events, SORT_STRING);
        $summary = null;
        if ($checkpoint !== null) {
            $totals = json_decode($checkpoint['totals'] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
            ksort($totals, SORT_STRING);
            foreach ($totals as $currency => $amounts) {
                $totals[$currency] = [
                    'observed' => $this->decimal($amounts['observed'] ?? null),
                    'posted' => $this->decimal($amounts['posted'] ?? null),
                    'variance' => isset($amounts['variance']) ? $this->decimal($amounts['variance']) : null,
                ];
            }
            $summary = [
                'account_id' => $checkpoint['account_id'],
                'state' => $checkpoint['state'],
                'event_count' => (int)$checkpoint['event_count'],
                'held_count' => (int)$checkpoint['held_count'],
                'totals' => isset($checkpoint['totals']) ? $totals : null,
            ];
        }
        return hash('sha256', json_encode([
            'transaction-evidence-v1', $store, $provider, $day, $summary, array_values($events),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Preserve signed six-decimal precision in amounts and hash inputs.
     *
     * @param mixed $amount
     */
    private function decimal(mixed $amount): string
    {
        if (!is_string($amount) || !preg_match('/\A[+-]?[0-9]{1,18}(?:\.[0-9]{1,6})?\z/', $amount)) {
            throw new UnexpectedValueException('Invalid saved transaction amount.');
        }
        return bcadd($amount, '0', 6);
    }
}
