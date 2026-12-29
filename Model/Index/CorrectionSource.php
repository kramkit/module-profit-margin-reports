<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Model\Index;

use Generator;
use KramKit\ProfitMarginReports\Model\Calculator;
use KramKit\ProfitMarginReports\Model\Totals;
use Magento\Framework\Exception\LocalizedException;

/** Decode verified book streams while bounding the largest in-memory document. */
class CorrectionSource
{
    private const MAX_DOCUMENT_BYTES = 33554432;
    private const MAX_LINE_BYTES = 4194304;
    private const MAX_LINES = 10000;

    /**
     * @param Calculator $calculator
     */
    public function __construct(private readonly Calculator $calculator)
    {
    }

    /**
     * Keep one document at a time. Composite products can place line IDs out of numeric order.
     *
     * @param iterable $chunks
     */
    public function documents(iterable $chunks): Generator
    {
        $previous = null;
        $document = null;
        $size = 0;
        foreach ($this->lines($chunks) as $line) {
            $key = [$line['kind'] === 'invoice' ? 0 : 1, $line['document_id']];
            if ($key !== $previous) {
                if ($previous !== null && $key <= $previous) {
                    $this->damaged();
                }
                if ($document !== null) {
                    yield $this->finish($document);
                }
                $previous = $key;
                $size = 0;
                $document = [
                    'kind' => $line['kind'], 'document_id' => $line['document_id'],
                    'currency' => $line['currency'], 'number' => $line['number'], 'order' => $line['order'],
                    'lines' => [], 'totals' => new Totals(), 'revision_ids' => [], 'provider_days' => []
                ];
            }
            $size += strlen(json_encode($line, JSON_THROW_ON_ERROR));
            if ($size > self::MAX_DOCUMENT_BYTES || count($document['lines']) >= self::MAX_LINES) {
                throw new LocalizedException(__('Stored document exceeds the correction comparison size limit.'));
            }
            foreach ($line['revision_ids'] ?? [] as $revision) {
                $document['revision_ids'][$revision] = true;
            }
            foreach ($line['provider_days'] ?? [] as $day) {
                $document['provider_days'][$day['provider'] . "\0" . $day['day']] = $day;
            }
            $id = $line['row_id'];
            if (isset($document['lines'][$id]) || $line['currency'] !== $document['currency']
                || $line['number'] !== $document['number'] || $line['order'] !== $document['order']
            ) {
                $this->damaged();
            }
            $total = new Totals();
            $args = $this->calculator->arguments($line, 'actual');
            $total->add(...$args);
            $document['totals']->add(...$args);
            unset($line['revision_ids'], $line['provider_days']);
            $document['lines'][$id] = ['source' => $line, 'metrics' => $total->metrics()];
        }
        if ($document !== null) {
            yield $this->finish($document);
        }
    }

    /**
     * Require newline termination and complete JSON objects, even across trace block boundaries.
     *
     * @param iterable $chunks
     */
    private function lines(iterable $chunks): Generator
    {
        $pending = '';
        foreach ($chunks as $chunk) {
            if (!is_string($chunk) || strlen($chunk) > self::MAX_LINE_BYTES) {
                $this->damaged();
            }
            $pending .= $chunk;
            while (($end = strpos($pending, "\n")) !== false) {
                if ($end > self::MAX_LINE_BYTES) {
                    $this->damaged();
                }
                $line = json_decode(substr($pending, 0, $end), true, 32, JSON_THROW_ON_ERROR);
                $pending = substr($pending, $end + 1);
                $this->validate($line);
                yield $line;
            }
            if (strlen($pending) > self::MAX_LINE_BYTES) {
                $this->damaged();
            }
        }
        if ($pending !== '') {
            $this->damaged();
        }
    }

    /**
     * Reject incomplete or malformed source values instead of guessing missing financial amounts.
     *
     * @param mixed $line
     */
    private function validate(mixed $line): void
    {
        if (!is_array($line) || !in_array($line['kind'] ?? null, ['invoice', 'creditmemo'], true)
            || !is_int($line['document_id'] ?? null) || $line['document_id'] < 1
            || !is_int($line['row_id'] ?? null) || $line['row_id'] < 0
            || !is_string($line['currency'] ?? null) || preg_match('/\A[A-Z]{3}\z/', $line['currency']) !== 1
        ) {
            $this->damaged();
        }
        foreach (['number', 'order', 'sku', 'date', 'source', 'reason'] as $field) {
            if (!is_string($line[$field] ?? null)) {
                $this->damaged();
            }
        }
        foreach (['qty', 'subtotal', 'discount', 'compensation', 'unit_cost', 'shipping_income', 'adjustments',
            'shipping_cost', 'payment_cost', 'advertising_cost', 'returns_cost', 'recovered_qty'] as $field) {
            $nullable = in_array($field, ['unit_cost', 'recovered_qty'], true);
            if ($nullable && array_key_exists($field, $line) && $line[$field] === null) {
                continue;
            }
            if (!is_string($line[$field] ?? null)
                || preg_match('/\A-?\d{1,20}(?:\.\d{1,8})?\z/', $line[$field]) !== 1
            ) {
                $this->damaged();
            }
        }
        foreach (['missing_costs', 'revision_ids', 'provider_days', 'cost_events'] as $field) {
            if (($field === 'missing_costs' || array_key_exists($field, $line))
                && !is_array($line[$field] ?? null)
            ) {
                $this->damaged();
            }
        }
        foreach ($line['revision_ids'] ?? [] as $id) {
            if (!is_int($id) || $id < 1) {
                $this->damaged();
            }
        }
        foreach ($line['provider_days'] ?? [] as $day) {
            if (!is_array($day) || !is_string($day['provider'] ?? null)
                || !is_string($day['day'] ?? null)
            ) {
                $this->damaged();
            }
        }
        foreach ($line['missing_costs'] as $category) {
            if (!is_string($category)) {
                $this->damaged();
            }
        }
    }

    /**
     * Normalize row order and retain exact document-level ledger evidence.
     *
     * @param array $document
     */
    private function finish(array $document): array
    {
        ksort($document['lines'], SORT_NUMERIC);
        $document['revision_ids'] = array_keys($document['revision_ids']);
        sort($document['revision_ids'], SORT_NUMERIC);
        $document['provider_days'] = array_values($document['provider_days']);
        usort($document['provider_days'], static fn (array $a, array $b): int =>
            [$a['provider'], $a['day']] <=> [$b['provider'], $b['day']]);
        $document['metrics'] = $document['totals']->metrics();
        unset($document['totals']);
        return $document;
    }

    /**
     * Fail closed on damaged evidence.
     */
    private function damaged(): never
    {
        throw new LocalizedException(__('Stored source evidence is not valid for correction comparison.'));
    }
}
