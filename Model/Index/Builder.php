<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use HashContext;
use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\DocumentReader;
use KramKit\ProfitMarginReports\Model\Period;
use KramKit\ProfitMarginReports\Model\Totals;
use Magento\Framework\Exception\LocalizedException;

/** Build independent editions from a single source snapshot. Readers keep their previous edition on failure. */
class Builder
{
    public const POLICY = 'recorded-recovery-v1';
    private const SKU_LIMIT = 8192;

    /**
     * @param Storage $storage
     * @param DocumentReader $reader
     * @param Calculator $calculator
     * @param BalanceWriter $writer
     * @param Book $book
     * @param Coverage $coverage
     * @param Parts $parts
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly DocumentReader $reader,
        private readonly Calculator $calculator,
        private readonly BalanceWriter $writer,
        private readonly Book $book,
        private readonly Coverage $coverage,
        private readonly Parts $parts
    ) {
    }

    /**
     * Create a fresh edition without changing any earlier report.
     *
     * @param int $store
     * @param string $from
     * @param string $to
     */
    public function build(int $store, string $from, string $to): array
    {
        return $this->publish($store, $from, $to, null);
    }

    /**
     * Recheck current inputs even when ledger IDs or Magento timestamps have not advanced.
     *
     * @param int $store
     * @param int $id
     */
    public function refresh(int $store, int $id): array
    {
        $parent = $this->book->header($store, $id);
        if ($parent['timezone'] !== $this->storage->timezone($store)) {
            throw new LocalizedException(__('The store timezone changed. Build a new report.'));
        }
        return $this->publish($store, $parent['from_day'], $parent['to_day'], $id);
    }

    /**
     * Publish a complete independent version, with optional reuse of verified input groups.
     *
     * @param int $store
     * @param string $from
     * @param string $to
     * @param int|null $parent
     */
    private function publish(int $store, string $from, string $to, ?int $parent): array
    {
        $zone = $this->storage->timezone($store);
        $period = new Period($from, $to, $zone);
        return $this->storage->atomic(function () use ($store, $from, $to, $zone, $period, $parent): array {
            /** @var \Magento\Framework\DB\Adapter\Pdo\Mysql $db */
            $db = $this->storage->db();
            $table = $this->storage->table('edition');
            $ledger = $db->fetchOne($db->select()->from(
                $this->storage->table('cost'),
                ['entry_id']
            )->where('store_id = ?', $store)->order('entry_id DESC')->limit(1));
            $db->insert($table, [
                'store_id' => $store, 'from_day' => $from, 'to_day' => $to, 'timezone' => $zone,
                'built_at' => gmdate('Y-m-d H:i:s'), 'ledger_id' => (int)$ledger, 'state' => 'building',
                'parent_id' => $parent
            ]);
            $id = (int)$db->lastInsertId($table);
            $data = $this->scan($store, $from, $to, $zone, $period, $id, $parent);
            $data['sku_count'] = (int)$db->fetchOne($db->select()->from(
                $this->storage->table('balance'),
                [new \Zend_Db_Expr('COUNT(*)')]
            )->where('edition_id = ?', $id)->where('kind = ?', 'sku'));
            foreach (['totals', 'required_days'] as $field) {
                $data[$field] = json_encode($data[$field], JSON_THROW_ON_ERROR);
            }
            $db->update($table, $data, ['edition_id = ?' => $id]);
            return $this->book->header($store, $id);
        });
    }

    /**
     * Re-read the exact source before approval. A replaced or backdated line must invalidate a preview.
     *
     * @param array $edition
     */
    public function validate(array $edition): void
    {
        $store = $edition['store_id'];
        $zone = $this->storage->timezone($store);
        $from = $edition['from_day'];
        $to = $edition['to_day'];
        $result = $this->scan($store, $from, $to, $zone, new Period($from, $to, $zone), null);
        if (!hash_equals($edition['digest'], $result['digest'])
            || $result['required_days'] !== $edition['required_days']
            || $result['totals'] !== $edition['totals'] || $result['state'] !== 'ready'
        ) {
            throw new LocalizedException(__('The source changed. Build and review a new report before closing.'));
        }
        // Verify completeness of the saved blocks independently of the current source.
        foreach ($this->book->trace($store, $edition['edition_id']) as $bytes) {
            unset($bytes);
        }
    }

    /**
     * Build from exact components. A close always recalculates from the original sales connection.
     *
     * @param int $store
     * @param string $from
     * @param string $to
     * @param string $zone
     * @param Period $period
     * @param int|null $id
     * @param int|null $parent
     */
    private function scan(
        int $store,
        string $from,
        string $to,
        string $zone,
        Period $period,
        ?int $id,
        ?int $parent = null
    ): array {
        $hash = $this->book->sourceHash($store, $from, $to, $zone);
        $skus = $days = $currencies = $required = [];
        $sequence = $count = $built = $reused = 0;
        $merge = false;
        foreach ($this->reader->parts($store, $period) as $part) {
            $part['signature'] = hash('sha256', self::POLICY . '/parts-1/' . $zone . '/' . $part['signature']);
            $start = $sequence + 1;
            $summary = $id !== null && $parent !== null
                ? $this->parts->reuse($parent, $id, $part, $hash, $sequence) : null;
            if ($summary === null) {
                $summary = $this->calculate($part['batches'], $id, $hash, $sequence);
                ++$built;
            } else {
                ++$reused;
            }
            if ($id !== null) {
                $this->parts->save($id, $part, $start, $sequence, $summary);
                foreach ($summary['skus'] as $key => $components) {
                    $this->combine($skus, $key, $components);
                    if (count($skus) >= self::SKU_LIMIT) {
                        $this->writer->write($id, 'sku', $skus, $merge);
                        $skus = [];
                        $merge = true;
                    }
                }
            }
            foreach ($summary['days'] as $key => $components) {
                $this->combine($days, $key, $components);
            }
            foreach ($summary['required'] as $provider => $dates) {
                $required[$provider] = ($required[$provider] ?? []) + $dates;
            }
            $count += $summary['lines'];
            unset($part, $summary);
        }
        ksort($days, SORT_STRING);
        if ($id !== null) {
            $this->writer->write($id, 'day', $days, false);
            $this->writer->write($id, 'sku', $skus, $merge);
        }
        foreach ($days as $key => $day) {
            $this->combine($currencies, substr($key, 0, 3), $day->components());
        }
        $totals = [];
        $state = $count ? 'ready' : 'incomplete';
        foreach ($currencies as $currency => $total) {
            $totals[$currency] = $total->metrics();
            if ($totals[$currency]['contribution'] === null) {
                $state = 'incomplete';
            }
        }
        return [
            'lines' => $count, 'state' => $state, 'totals' => $totals, 'digest' => hash_final($hash),
            'required_days' => $this->coverage->calendar($store, $from, $to, $period, $required),
            'built_parts' => $built, 'reused_parts' => $reused
        ];
    }

    /**
     * Add one group, preserving the order of first missing-cost observations.
     *
     * @param array $buckets
     * @param string $key
     * @param array $components
     */
    private function combine(array &$buckets, string $key, array $components): void
    {
        $total = new Totals();
        $total->merge($components);
        if (isset($buckets[$key])) {
            $total->merge($buckets[$key]->components());
        }
        $buckets[$key] = $total;
    }

    /**
     * Calculate one bounded group. Never cache line-level evidence as a monetary approximation.
     *
     * @param iterable $batches
     * @param int|null $id
     * @param HashContext $hash
     * @param int $sequence
     */
    private function calculate(iterable $batches, ?int $id, HashContext $hash, int &$sequence): array
    {
        $skus = $days = $required = $checks = [];
        $buffer = '';
        $lines = 0;
        foreach ($batches as $batch) {
            foreach ($batch as $line) {
                ++$lines;
                foreach ($line['provider_days'] ?? [] as $reference) {
                    $required[$reference['provider']][$reference['day']] = true;
                }
                $buffer .= json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
                if (strlen($buffer) >= 1048576) {
                    $this->flush($id, $hash, $sequence, $checks, $buffer);
                }
                $currency = $line['currency'];
                $args = $this->calculator->arguments($line, 'actual');
                $day = $currency . substr($line['date'], 0, 10);
                ($days[$day] ??= new Totals())->add(...$args);
                if ($id !== null) {
                    $sku = $currency . $line['sku'];
                    ($skus[$sku] ??= new Totals())->add(...$args);
                }
            }
        }
        if ($buffer !== '') {
            $this->flush($id, $hash, $sequence, $checks, $buffer);
        }
        $components = static fn (Totals $total): array => $total->components();
        return [
            'skus' => array_map($components, $skus), 'days' => array_map($components, $days),
            'required' => $required, 'lines' => $lines, 'checks' => $checks
        ];
    }

    /**
     * Keep one source digest across all groups and copies.
     *
     * @param int|null $id
     * @param HashContext $hash
     * @param int $sequence
     * @param array $checks
     * @param string $buffer
     */
    private function flush(?int $id, HashContext $hash, int &$sequence, array &$checks, string &$buffer): void
    {
        hash_update($hash, $buffer);
        if ($id !== null) {
            $checks[] = $this->writer->trace($id, ++$sequence, $buffer);
        }
        $buffer = '';
    }
}
