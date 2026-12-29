<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use Generator;
use HashContext;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Csv;
use Magento\Framework\Exception\LocalizedException;
use SplTempFileObject;

/** Read a specific published edition. Never substitute live or partially built totals. */
class Book
{
    private const PAGE_SIZE = 50;

    /**
     * @param Storage $storage
     */
    public function __construct(private readonly Storage $storage)
    {
    }

    /**
     * Bind the digest to currency and return treatment, store, calendar and exact ordered financial lines.
     *
     * @param int $store
     * @param string $from
     * @param string $to
     * @param string $zone
     */
    public function sourceHash(int $store, string $from, string $to, string $zone): HashContext
    {
        $ctx = hash_init('sha256');
        $policy = [Builder::POLICY, 'base', $store, $from, $to, $zone];
        hash_update($ctx, json_encode($policy, JSON_THROW_ON_ERROR) . "\n");
        return $ctx;
    }

    /**
     * List the last thirty published editions in one store.
     *
     * @param int $store
     */
    public function recent(int $store): array
    {
        $this->storage->timezone($store);
        $db = $this->storage->db();
        $query = $db->select()->from($this->storage->table('edition'), [
            'edition_id', 'store_id', 'from_day', 'to_day', 'timezone', 'built_at', 'ledger_id', 'state',
            'lines', 'sku_count', 'parent_id', 'built_parts', 'reused_parts',
            'digest', 'closed_at', 'approved_by', 'note', 'totals'
        ])->where('store_id = ?', $store)->where('state <> ?', 'building')
            ->order('edition_id DESC')->limit(30);
        return array_map($this->decode(...), $db->fetchAll($query));
    }

    /**
     * Require an exact store and edition pair.
     *
     * @param int $store
     * @param int $id
     */
    public function header(int $store, int $id): array
    {
        $this->storage->timezone($store);
        $db = $this->storage->db();
        $row = $db->fetchRow($db->select()->from($this->storage->table('edition'))
            ->where('store_id = ?', $store)->where('edition_id = ?', $id)->where('state <> ?', 'building'));
        if (!$row) {
            throw new InvalidArgumentException((string)__('Choose a published report in this store view.'));
        }
        return $this->decode($row);
    }

    /**
     * Fetch one keyset page without traversing earlier balances.
     *
     * @param int $store
     * @param int $id
     * @param string $group
     * @param int $after
     * @param string $sku
     */
    public function read(int $store, int $id, string $group = 'day', int $after = 0, string $sku = ''): array
    {
        return $this->page($this->header($store, $id), $group, $after, $sku, self::PAGE_SIZE);
    }

    /**
     * Discard disposable calculations only. Source records and published balances are never deleted here.
     *
     * @param int $store
     * @param int $id
     * @param string $digest
     */
    public function prune(int $store, int $id, string $digest): array
    {
        $edition = $this->header($store, $id);
        if (!hash_equals($edition['digest'], $digest)) {
            throw new InvalidArgumentException((string)__('Check the snapshot digest before removing cached data.'));
        }
        $count = $this->storage->db()->delete($this->storage->table('part'), ['edition_id = ?' => $id]);
        return ['store_id' => $store, 'edition_id' => $id, 'removed_parts' => $count];
    }

    /**
     * Stream each frozen SKU balance once, including currency and row identity.
     *
     * @param int $store
     * @param int $id
     */
    public function balances(int $store, int $id): Generator
    {
        $edition = $this->header($store, $id);
        $cursor = 0;
        do {
            $page = $this->page($edition, 'sku', $cursor, '', 500);
            foreach ($page['rows'] as $row) {
                yield $row;
            }
            $cursor = $page['next'];
        } while ($cursor !== null);
    }

    /**
     * Stream many rows with one frozen header, bounded database reads and no offset scans.
     *
     * @param int $store
     * @param int $id
     * @param string $group
     * @param string $sku
     */
    public function export(int $store, int $id, string $group, string $sku = ''): Generator
    {
        $edition = $this->header($store, $id);
        $cursor = 0;
        do {
            $page = $this->page($edition, $group, $cursor, $sku, 500);
            yield $this->csv($page, $cursor === 0);
            $cursor = $page['next'];
        } while ($cursor !== null);
    }

    /**
     * Keep exact lookup and page selection identical in Admin and CLI.
     *
     * @param array $edition
     * @param string $group
     * @param int $after
     * @param string $sku
     * @param int $size
     */
    private function page(array $edition, string $group, int $after, string $sku, int $size): array
    {
        $id = $edition['edition_id'];
        if (!in_array($group, ['sku', 'day'], true) || $after < 0
            || mb_strlen($sku) > 255 || preg_match('/[[:cntrl:]]/u', $sku) !== 0
        ) {
            throw new InvalidArgumentException((string)__('Check the report view, SKU and page cursor.'));
        }
        $db = $this->storage->db();
        if ($sku !== '') {
            $group = 'sku';
        }
        $table = $this->storage->table('balance');
        if ($sku === '') {
            // Without the paging index MySQL can sort every SKU or scan earlier versions for each page.
            $index = $db->getIndexName($table, ['edition_id', 'kind', 'row_id']);
            $from = $db->quoteIdentifier($table) . ' FORCE INDEX (' . $db->quoteIdentifier($index) . ')';
            // The select builder has no index hint API. Only quoted schema identifiers and the internal limit vary.
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql
            $query = 'SELECT row_id, bucket, currency, payload FROM ' . $from
                . ' WHERE edition_id = ? AND kind = ? AND row_id > ? ORDER BY row_id LIMIT ' . ($size + 1);
            $records = $db->fetchAll($query, [$id, $group, $after]);
        } else {
            $query = $db->select()->from($table, ['row_id', 'bucket', 'currency', 'payload'])
                ->where('edition_id = ?', $id)->where('kind = ?', $group)->where('row_id > ?', $after)
                ->where('bucket_hash = ?', hash('sha256', $sku))->where('CAST(bucket AS BINARY) = ?', $sku)
                ->order('row_id ASC')->limit($size + 1);
            $records = $db->fetchAll($query);
        }
        $rows = [];
        $next = null;
        foreach ($records as $row) {
            if (count($rows) === $size) {
                $next = $rows[$size - 1]['row_id'];
                break;
            }
            $rows[] = [
                'row_id' => (int)$row['row_id'], 'key' => $row['bucket'], 'currency' => $row['currency']
            ] + json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR)['metrics'];
        }
        return compact('edition', 'group', 'sku', 'rows', 'next');
    }

    /**
     * Compare like-for-like snapshots without rewriting the original signed amounts.
     *
     * @param int $store
     * @param int $id
     * @param int $against
     */
    public function difference(int $store, int $id, int $against): array
    {
        $old = $this->header($store, $id);
        $new = $this->header($store, $against);
        foreach (['from_day', 'to_day', 'timezone'] as $field) {
            if ($old[$field] !== $new[$field]) {
                throw new InvalidArgumentException((string)__('Select the same local period and timezone.'));
            }
        }
        $changes = [];
        foreach (array_keys($old['totals'] + $new['totals']) as $currency) {
            foreach (['revenue', 'cogs', 'shipping_cost', 'payment_cost', 'advertising_cost',
                'returns_cost', 'profit', 'contribution'] as $field) {
                $a = isset($old['totals'][$currency]) ? $old['totals'][$currency][$field] : '0';
                $b = isset($new['totals'][$currency]) ? $new['totals'][$currency][$field] : '0';
                $changes[$currency][$field] = $a === null || $b === null ? null : bcsub($b, $a, 8);
            }
        }
        return [
            'store_id' => $store, 'original' => $id, 'against' => $against, 'changes' => $changes,
            'original_state' => $old['state'], 'against_state' => $new['state'],
            'source_changed' => !hash_equals($old['digest'], $new['digest'])
        ];
    }

    /**
     * Export balances, each with its frozen period, policy and source identity.
     *
     * @param array $page
     * @param bool $headings
     */
    public function csv(array $page, bool $headings = true): string
    {
        $info = $page['edition'];
        $context = [
            'edition_id' => $info['edition_id'], 'store_id' => $info['store_id'],
            'from' => $info['from_day'], 'to' => $info['to_day'], 'timezone' => $info['timezone'],
            'returns' => 'actual', 'digest' => $info['digest'], 'group' => $page['group']
        ];
        $columns = [...array_keys($context), 'currency', 'key', ...Csv::METRICS];
        $file = new SplTempFileObject(-1);
        if ($headings) {
            $file->fputcsv($columns, ',', '"', '');
        }
        foreach ($page['rows'] as $row) {
            $values = $context + $row;
            $cells = [];
            foreach ($columns as $column) {
                $value = (string)($values[$column] ?? '');
                if (!in_array($column, Csv::METRICS, true)
                    && preg_match('/\A(?:[\t\r\n]|[\s\p{C}\p{Z}]*[=+@＝＋＠－-])/u', $value)
                ) {
                    $value = "'" . $value;
                }
                $cells[] = $value;
            }
            $file->fputcsv($cells, ',', '"', '');
        }
        $length = $file->ftell();
        $file->rewind();
        return $length ? $file->fread($length) : '';
    }

    /**
     * Return checksum-verified source blocks as newline-delimited JSON.
     *
     * @param int $store
     * @param int $id
     */
    public function trace(int $store, int $id): Generator
    {
        $edition = $this->header($store, $id);
        $db = $this->storage->db();
        $lines = $cursor = 0;
        $digest = $this->sourceHash($store, $edition['from_day'], $edition['to_day'], $edition['timezone']);
        do {
            $query = $db->select()->from($this->storage->table('trace'))
                ->where('edition_id = ?', $id)->where('sequence_id > ?', $cursor)
                ->order('sequence_id ASC')->limit(4);
            $blocks = $db->fetchAll($query);
            foreach ($blocks as $block) {
                $bytes = zlib_decode($block['payload'], 4194304);
                if (++$cursor !== (int)$block['sequence_id'] || $bytes === false
                    || !hash_equals($block['checksum'], hash('sha256', $bytes))
                ) {
                    throw new LocalizedException(__('Stored source evidence is damaged.'));
                }
                hash_update($digest, $bytes);
                $lines += substr_count($bytes, "\n");
                yield $bytes;
            }
        } while (count($blocks) === 4);
        if ($lines !== $edition['lines'] || !hash_equals($edition['digest'], hash_final($digest))) {
            throw new LocalizedException(__('Stored source evidence is incomplete.'));
        }
    }

    /**
     * Restore a public header without any current sales or journal data.
     *
     * @param array $row
     */
    private function decode(array $row): array
    {
        foreach (['edition_id', 'store_id', 'ledger_id', 'lines', 'sku_count'] as $field) {
            $row[$field] = (int)$row[$field];
        }
        $row['parent_id'] = isset($row['parent_id']) ? (int)$row['parent_id'] : null;
        $row['built_parts'] = (int)($row['built_parts'] ?? 0);
        $row['reused_parts'] = (int)($row['reused_parts'] ?? 0);
        foreach (['totals', 'required_days', 'evidence'] as $field) {
            $row[$field] = json_decode($row[$field] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
        }
        return $row;
    }
}
