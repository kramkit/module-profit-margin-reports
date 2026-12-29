<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Sync;

use KramKit\ProfitMarginReports\Model\Cost\Ledger;
use Magento\Framework\Exception\LocalizedException;

/** Reconcile one complete provider snapshot. A held record never partially changes the ledger. */
class Reconciler
{
    /**
     * Reuse the same validation, revision and audit rules as manual settlement.
     *
     * @param Journal $journal
     * @param Resolver $resolver
     * @param Ledger $ledger
     */
    public function __construct(
        private readonly Journal $journal,
        private readonly Resolver $resolver,
        private readonly Ledger $ledger
    ) {
    }

    /**
     * Return the proposed or applied financial position, retaining prior shares on ambiguous changes.
     *
     * @param int $store
     * @param string $provider
     * @param string $day
     * @param array $config
     * @param array $events
     * @param bool $apply
     */
    public function reconcile(
        int $store,
        string $provider,
        string $day,
        #[\SensitiveParameter] array $config,
        array $events,
        bool $apply
    ): array {
        $previous = $this->journal->previous($store, $provider, $day, array_keys($events));
        $sales = null;
        $records = [];
        $remaining = 5000;
        foreach ($events as $id => $event) {
            $old = $previous[$id] ?? [];
            unset($previous[$id]);
            if ($old && ($old['currency'] !== $event['currency'] || $old['category'] !== $event['category']
                || $old['kind'] !== $event['type'])
            ) {
                throw new LocalizedException(__('The provider changed an event currency, category or document type.'));
            }
            $record = [
                'external_id' => $event['id'], 'category' => $event['category'], 'kind' => $event['type'],
                'currency' => $event['currency'], 'observed' => $event['observed'], 'reason' => '',
                'rule' => $old['rule'] ?? 'unassigned', 'targets' => $old['targets'] ?? [],
                'posted' => $old['posted'] ?? '0.0000'
            ];
            try {
                $plan = $this->resolver->resolve($store, $config, $event, $sales);
            } catch (LocalizedException $error) {
                $record['reason'] = mb_substr($error->getMessage(), 0, 255);
                $records[] = $record;
                continue;
            }
            $postings = $this->postings($provider, $event, $plan['targets'], $record['targets'], $config['allocation']);
            $remaining -= count($postings);
            if (count($postings) > 500 || $remaining < 0) {
                throw new LocalizedException(__('Too many cost allocations. Narrow the campaign attribution rules.'));
            }
            $batch = $this->ledger->process($store, $postings, $apply, 'sync:' . $provider);
            if ($batch['valid']) {
                $record['targets'] = $plan['targets'];
                $record['rule'] = $plan['rule'];
                $record['posted'] = $event['amount'];
            } else {
                foreach ($batch['rows'] as $row) {
                    if ($row['status'] === 'rejected') {
                        $record['reason'] = mb_substr($row['message'], 0, 255);
                        break;
                    }
                }
            }
            $records[] = $record;
        }
        foreach ($previous as $row) {
            // Missing from an API response is not proof of a refund.
            $row['reason'] = (string)__('Missing on refresh. Last known amounts were retained.');
            $records[] = $row;
        }
        return $this->summary($records);
    }

    /**
     * Void retired shares in the same transaction as replacement shares.
     *
     * @param string $provider
     * @param array $event
     * @param array $targets
     * @param array $previous
     * @param string $allocation
     */
    private function postings(
        string $provider,
        array $event,
        array $targets,
        array $previous,
        string $allocation
    ): array {
        $rows = [];
        $sum = '0';
        foreach ($targets + $previous as $id => $target) {
            $void = !isset($targets[$id]);
            $amount = $void ? '0.0000' : $target['amount'];
            $sum = bcadd($sum, $amount, 4);
            $reference = $event['id'] . '#' . $id;
            $rows[] = [
                'category' => $event['category'], 'type' => $event['type'], 'amount' => $amount,
                'source' => 'api.' . $provider, 'document' => $target['document'],
                'reference' => strlen($reference) > 96 ? hash('sha256', $reference) : $reference,
                'currency' => $event['currency'], 'date' => $event['date'], 'allocation' => $allocation,
                'action' => $void ? 'void' : 'post', 'row' => count($rows) + 1
            ];
        }
        if (!$rows || bccomp($sum, $event['amount'], 4) !== 0) {
            throw new LocalizedException(__('The allocated amount does not balance to its source.'));
        }
        return $rows;
    }

    /**
     * Keep currencies separate and expose the source precision difference.
     *
     * @param array $records
     */
    private function summary(array $records): array
    {
        $totals = [];
        $held = 0;
        foreach ($records as $record) {
            $held += $record['reason'] !== '' ? 1 : 0;
            $currency = $record['currency'];
            $totals[$currency] ??= ['observed' => '0', 'posted' => '0'];
            $total = $totals[$currency];
            $total['observed'] = bcadd($total['observed'], $record['observed'], 6);
            $total['posted'] = bcadd($total['posted'], $record['posted'], 4);
            $total['variance'] = bcsub($total['observed'], $total['posted'], 6);
            $totals[$currency] = $total;
        }
        return [
            'events' => $records, 'held_count' => $held, 'state' => $held ? 'review' : 'complete', 'totals' => $totals
        ];
    }
}
