<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use Generator;
use InvalidArgumentException;
use KramKit\ProfitMarginReports\Model\Totals;
use RuntimeException;
use SplTempFileObject;

/** A read-only register of changes between complete, checksum-verified editions. */
class Corrections
{
    public const CATEGORIES = [
        'sales', 'refunds', 'net', 'shipping_income', 'adjustments', 'revenue', 'cogs',
        'shipping_cost', 'payment_cost', 'returns_cost', 'advertising_cost', 'profit',
        'after_fulfillment', 'contribution'
    ];

    private const COLUMNS = [
        'store_id', 'original', 'against', 'from', 'to', 'timezone', 'original_digest', 'against_digest',
        'original_state', 'against_state', 'original_ledger_id', 'against_ledger_id', 'level', 'materiality',
        'kind', 'document_id', 'row_id', 'change', 'currency_changed', 'old', 'new', 'deltas',
        'contribution_delta', 'material', 'ledger_evidence_changed', 'source_changed'
    ];

    /**
     * @param Book $book
     * @param CorrectionSource $source
     */
    public function __construct(private readonly Book $book, private readonly CorrectionSource $source)
    {
    }

    /**
     * Verify both complete streams before exposing the first row. Disk usage grows with changed rows.
     *
     * @param int $store
     * @param int $id
     * @param int $against
     * @param string $level
     * @param string $materiality
     */
    public function rows(
        int $store,
        int $id,
        int $against,
        string $level = 'document',
        string $materiality = '0'
    ): Generator {
        $this->validate($store, $id, $against, $level, $materiality);
        $old = $this->book->header($store, $id);
        $new = $this->book->header($store, $against);
        foreach (['store_id', 'from_day', 'to_day', 'timezone'] as $field) {
            if ($old[$field] !== $new[$field]) {
                throw new InvalidArgumentException('Select editions for the same store, local period and timezone.');
            }
        }
        $context = [
            'store_id' => $store, 'original' => $id, 'against' => $against,
            'from' => $old['from_day'], 'to' => $old['to_day'], 'timezone' => $old['timezone'],
            'original_digest' => $old['digest'], 'against_digest' => $new['digest'],
            'original_state' => $old['state'], 'against_state' => $new['state'],
            'original_ledger_id' => $old['ledger_id'], 'against_ledger_id' => $new['ledger_id'],
            'level' => $level, 'materiality' => bcadd($materiality, '0', 8)
        ];
        $left = $this->source->documents($this->book->trace($store, $id));
        $right = $this->source->documents($this->book->trace($store, $against));
        $file = new SplTempFileObject(0);
        while ($left->valid() || $right->valid()) {
            $a = $left->valid() ? $left->current() : null;
            $b = $right->valid() ? $right->current() : null;
            $order = $a === null ? 1 : ($b === null ? -1 : $this->key($a) <=> $this->key($b));
            foreach ($this->changes($order <= 0 ? $a : null, $order >= 0 ? $b : null, $level) as $pair) {
                [$previous, $current, $row] = $pair;
                $change = $this->change($previous, $current, $materiality);
                if ($change !== null) {
                    $this->append($file, json_encode($context + $row + $change, JSON_THROW_ON_ERROR) . "\n");
                }
            }
            if ($order <= 0) {
                $left->next();
            }
            if ($order >= 0) {
                $right->next();
            }
        }
        $file->rewind();
        while (!$file->eof()) {
            $bytes = $file->fgets();
            if ($bytes !== '') {
                yield json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
            }
        }
    }

    /**
     * Export complete JSONL or CSV. Nested CSV evidence is JSON, with spreadsheet-safe text cells.
     *
     * @param int $store
     * @param int $id
     * @param int $against
     * @param string $level
     * @param string $materiality
     * @param string $format
     */
    public function export(
        int $store,
        int $id,
        int $against,
        string $level = 'document',
        string $materiality = '0',
        string $format = 'jsonl'
    ): Generator {
        if (!in_array($format, ['jsonl', 'csv'], true)) {
            throw new InvalidArgumentException('Choose jsonl or csv for the correction export.');
        }
        $file = new SplTempFileObject(0);
        if ($format === 'csv') {
            $this->csv($file, self::COLUMNS);
        }
        foreach ($this->rows($store, $id, $against, $level, $materiality) as $row) {
            if ($format === 'jsonl') {
                $this->append($file, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n");
                continue;
            }
            $this->csv($file, $row);
        }
        $file->rewind();
        while (!$file->eof()) {
            $bytes = $file->fread(65536);
            if ($bytes !== '') {
                yield $bytes;
            }
        }
    }

    /**
     * Match line identities within a bounded document; absent sides retain their true absence.
     *
     * @param array|null $old
     * @param array|null $new
     * @param string $level
     */
    private function changes(?array $old, ?array $new, string $level): Generator
    {
        $document = $old ?? $new;
        $identity = ['kind' => $document['kind'], 'document_id' => $document['document_id']];
        if ($level === 'document') {
            yield [$this->snapshot($old), $this->snapshot($new), $identity + ['row_id' => null]];
            return;
        }
        $ids = array_keys(($old['lines'] ?? []) + ($new['lines'] ?? []));
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            yield [$this->snapshot($old, $id), $this->snapshot($new, $id), $identity + ['row_id' => $id]];
        }
    }

    /**
     * Include a source fingerprint even when a changed source happens to preserve contribution.
     *
     * @param array|null $document
     * @param int|null $line
     */
    private function snapshot(?array $document, ?int $line = null): ?array
    {
        if ($document === null || ($line !== null && !isset($document['lines'][$line]))) {
            return null;
        }
        $source = $line === null ? $document['lines'] : $document['lines'][$line]['source'];
        return [
            'currency' => $document['currency'], 'number' => $document['number'], 'order' => $document['order'],
            'metrics' => $line === null ? $document['metrics'] : $document['lines'][$line]['metrics'],
            'revision_ids' => $document['revision_ids'], 'provider_days' => $document['provider_days'],
            'source_digest' => hash('sha256', json_encode($source, JSON_THROW_ON_ERROR)),
            'source' => $line === null ? null : $source
        ];
    }

    /**
     * Unknown evidence and changed currencies never turn into zero deltas or immaterial decisions.
     *
     * @param array|null $old
     * @param array|null $new
     * @param string $materiality
     */
    private function change(?array $old, ?array $new, string $materiality): ?array
    {
        if ($old === $new) {
            return null;
        }
        $empty = (new Totals())->metrics();
        $currencyChanged = $old !== null && $new !== null && $old['currency'] !== $new['currency'];
        $deltas = [];
        $material = false;
        $unknown = false;
        foreach (self::CATEGORIES as $field) {
            $a = $old === null ? $empty[$field] : $old['metrics'][$field];
            $b = $new === null ? $empty[$field] : $new['metrics'][$field];
            $delta = $currencyChanged || $a === null || $b === null ? null : bcsub($b, $a, 8);
            $deltas[$field] = $delta;
            $unknown = $unknown || $delta === null;
            if ($delta !== null && bccomp(ltrim($delta, '-'), '0', 8) > 0
                && bccomp(ltrim($delta, '-'), $materiality, 8) >= 0
            ) {
                $material = true;
            }
        }
        return [
            'change' => $old === null ? 'added' : ($new === null ? 'removed' : 'changed'),
            'currency_changed' => $currencyChanged, 'old' => $old, 'new' => $new, 'deltas' => $deltas,
            'contribution_delta' => $deltas['contribution'], 'material' => $material ? true : ($unknown ? null : false),
            'ledger_evidence_changed' => ($old['revision_ids'] ?? []) !== ($new['revision_ids'] ?? [])
                || ($old['provider_days'] ?? []) !== ($new['provider_days'] ?? []),
            'source_changed' => ($old['source_digest'] ?? null) !== ($new['source_digest'] ?? null)
        ];
    }

    /**
     * Compare document identities in the frozen reader's order.
     *
     * @param array $document
     */
    private function key(array $document): array
    {
        return [$document['kind'] === 'invoice' ? 0 : 1, $document['document_id']];
    }

    /**
     * Validate the complete comparison request before reading any saved source.
     *
     * @param int $store
     * @param int $id
     * @param int $against
     * @param string $level
     * @param string $materiality
     */
    private function validate(int $store, int $id, int $against, string $level, string $materiality): void
    {
        if ($store < 1 || $store > 65535 || $id < 1 || $against < 1
            || !in_array($level, ['document', 'line'], true)
            || preg_match('/\A\d{1,20}(?:\.\d{1,8})?\z/', $materiality) !== 1
        ) {
            throw new InvalidArgumentException('Check the store, edition IDs, level and non-negative materiality.');
        }
    }

    /**
     * Require successful writes before exposing the completed spool.
     *
     * @param SplTempFileObject $file
     * @param string $bytes
     */
    private function append(SplTempFileObject $file, string $bytes): void
    {
        if ($file->fwrite($bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot spool the complete correction register.');
        }
    }

    /**
     * Encode spreadsheet-safe cells, including nested evidence JSON.
     *
     * @param SplTempFileObject $file
     * @param array $values
     */
    private function csv(SplTempFileObject $file, array $values): void
    {
        $cells = [];
        foreach ($values as $field => $value) {
            $text = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                : ($value === null ? '' : (is_bool($value) ? ($value ? 'true' : 'false') : (string)$value));
            if (preg_match('/\A(?:[\t\r\n]|[\s\p{C}\p{Z}]*[=+@＝＋＠－-])/u', $text)
                && !($field === 'contribution_delta' && preg_match('/\A-[0-9]+\.[0-9]{8}\z/', $text))
            ) {
                $text = "'" . $text;
            }
            $cells[] = $text;
        }
        if ($file->fputcsv($cells, ',', '"', '') === false) {
            throw new RuntimeException('Cannot spool the complete correction register.');
        }
    }
}
