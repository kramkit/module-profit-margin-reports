# Edition correction register

The correction register explains differences between two published editions for the same store view, inclusive local dates and timezone. It reads saved source evidence only. Building or exporting a register does not change either edition, an approval, a ledger entry or current sales data. The original edition can remain closed while a later edition records a correction.

## CLI examples

Use edition IDs from `kramkit:profit:book --action=list --store=1`. The original edition is `--id`; the comparison edition is `--against`. Deltas always mean comparison minus original, regardless of the numeric or chronological order of their IDs.

```sh
# Export changed documents, including evidence-only changes.
bin/magento kramkit:profit:corrections --store=1 --id=12 --against=15 > corrections.jsonl

# Export changed financial lines with a base-currency materiality threshold.
bin/magento kramkit:profit:corrections --store=1 --id=12 --against=15 \
  --level=line --materiality=10.00 --format=csv > corrections.csv
```

`--level` accepts `document` (default) or `line`. `--format` accepts `jsonl` (default) or `csv`. Materiality defaults to `0` and accepts an unsigned decimal with up to eight fractional digits; scientific notation, negative amounts and excess precision are rejected. Store and edition IDs must be positive decimal integers. The store view must be at most 65535.

An unsuccessful command returns nonzero and writes an `error` JSON object to stderr. Invalid options or incomparable periods return exit code 2; unreadable, damaged, incomplete or oversized stored evidence returns 1. Successful exports return 0, including a register with no changes. Redirected files should be accepted only when the command exits successfully. Empty JSONL has no records; empty CSV has a header row.

## Identity and values

A document's stable identity is its kind (`invoice` or `creditmemo`) and internal `document_id`. Line identity adds the internal `row_id`; zero denotes a genuine header-only financial line. Document numbers, order references and SKUs remain evidence, rather than identity. Duplicate line identities or documents outside the required invoice-then-credit-memo, ascending-document-ID order stop the export. Composite product lines are sorted by row ID within each document before matching.

Each changed record carries both edition IDs, states, source digests and ledger cutoffs, the store/calendar context, identity, `old` and `new` snapshots, category `deltas`, `contribution_delta` and flags. A missing side is JSON `null`, preserving additions and removals. An `added` document or line was absent from the original snapshot; a `removed` one was absent from the comparison snapshot. These represent late source changes without claiming why a source appeared or disappeared.

Snapshots include currency, document number, order reference, financial metrics, all recorded document revision IDs and provider days, and a source fingerprint. Line snapshots also include their saved source fields, such as SKU, quantity, unit cost, recovery quantity and allocated expenses. Document fingerprints cover all included financial lines, including changes that leave the document's contribution unchanged. Changed revision IDs or provider days set `ledger_evidence_changed`; evidence-only corrections are retained. Document evidence is copied onto its line records, so the same ledger change can appear on multiple affected lines. Do not count these repeated revision references as distinct ledger entries.

Category deltas cover sales, refunds, net merchandise, shipping income, adjustments, revenue, COGS, shipping/payment/returns/advertising expense, merchandise profit, contribution before advertising and final contribution. The calculations use the same frozen `actual` recovery policy and decimal precision as the edition builder. Expense deltas retain their accounting sign: a payment expense increase of 3 yields `payment_cost: "3.00000000"` and, with other values unchanged, `contribution_delta: "-3.00000000"`.

Amounts are base-currency values. An absent side contributes known zero, while a side with missing cost or recovery evidence retains unknown metrics. Unknown metric deltas are `null`. If a document's currency changed, all deltas are `null`: the register never subtracts amounts across currencies.

`material` is true when at least one known category delta has a nonzero absolute value greater than or equal to the threshold. It is false when every category delta is known and below the threshold (or zero). It is null when no known category reaches the threshold and at least one delta is unknown. The flag annotates records and never filters them. A zero threshold therefore still marks evidence-only changes as immaterial. Category deltas overlap, so they must not be summed together. For reconciliation, sum one category across either the document register or the line register for each currency; avoid combining the two levels.

## Integrity and resource limits

Both complete `Book::trace()` streams must pass their block checksums, source digests and expected line counts before any register data is exposed. Malformed JSON, an unterminated final line, malformed financial values, duplicate identities or invalid ordering fail the comparison. A failure at the end of either source discards all earlier candidate corrections.

The merge retains one document from each edition at a time. Each document is limited to 10,000 financial lines and 32 MiB of encoded source data; a source line or block may not exceed 4 MiB. Comparison output is spooled to automatically removed system temporary files, then exported only after the full comparison and encoding succeed. Temporary disk capacity grows with changed records; the entire period is not accumulated in memory. Documents beyond these limits require correcting or reducing the saved source through the normal edition workflow; the register never silently truncates them.

JSONL contains one complete object per line. CSV contains the same fields, with nested snapshots and deltas encoded as JSON; null scalar values become empty cells and booleans become `true`/`false`. The calculated contribution delta retains its numeric sign and eight decimal places. Text cells that could start spreadsheet formulas are prefixed with an apostrophe. Nested JSON cells begin with `{` and preserve the original evidence text inside the object.

## PHP API

Inject `KramKit\ProfitMarginReports\Model\Index\Corrections` and iterate either method:

```php
foreach ($corrections->rows(1, 12, 15, 'line', '10.00') as $record) {
    // Consume one verified record.
}
foreach ($corrections->export(1, 12, 15, 'document', '0', 'jsonl') as $bytes) {
    // Write one verified output chunk.
}
```

Both methods defer all yields until their sources have been fully verified. Complete consumption is required to read all returned records or bytes. These APIs do not query current source documents or rebuild editions.
