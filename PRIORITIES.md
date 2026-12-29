# Catalog SKU priorities

The priorities report scans every frozen SKU balance in a published edition and returns a small, ranked work list for each base currency. It supports catalogs with more than 200,000 SKU balances without loading the catalog into memory. It does not create tables, write ledger entries, change an edition or adjust catalog prices.

```sh
# Twenty rows per ranking and currency, using a 20 percent contribution margin target.
bin/magento kramkit:profit:priorities --store=1 --id=15 --target=20 > priorities.json

# Five rows per ranking and currency, using a 25.50 percent target.
bin/magento kramkit:profit:priorities --store=1 --id=15 --target=25.50 --limit=5 > priorities.json
```

Use `kramkit:profit:book --action=list --store=1` to find edition IDs. The target is required, accepts 0 through 99.99, and permits up to two decimal places. `--limit` defaults to 20 and accepts integers from 1 through 1000. Store and edition IDs must be positive integers; the store view must be at most 65535. Leading-zero integer options, scientific notation and truncated decimal IDs are rejected.

## Three independent work lists

Each currency has `rankings.evidence_gaps`, `rankings.contribution_losses` and `rankings.target_shortfalls`. Every list includes `count` for all qualifying SKU balances, their complete `amount` sum, a limited `rows` array, and `shown`/`omitted` counts. A top row contains its full frozen metrics, SKU `key`, currency, internal balance `row_id`, `rank_amount` and target assessment. All amounts remain decimal strings.

- **Evidence gaps:** SKUs with missing COGS, unresolved settlement requirements or other recorded cost gaps. The score is the edition's recorded `exposure`, which measures merchandise revenue without usable COGS evidence. Resolve the missing evidence before using pricing scenarios. A settlement-only gap can have zero recorded exposure; it still counts and can appear in the list. Zero exposure does not mean an unknown settlement costs zero. The report does not invent an exposure estimate for an unknown expense.
- **Contribution losses:** complete, verified historical SKU balances with negative contribution, ranked by the absolute loss. Inspect COGS and shipping, payment, returns and advertising costs to understand the loss. This descriptive ranking includes negative balances with refunds, mixed sale/return activity or zero revenue. Those cases retain `target_status: "ineligible"` and null pricing amounts; a historical loss alone does not authorize a pricing recommendation.
- **Target shortfalls:** eligible SKUs below the requested contribution margin, ranked by `price_gap`, the additional revenue needed at fixed quantities and recorded costs. The existing `MarginTarget` calculator rounds required revenue upward at the edition's precision. These scenarios exclude missing evidence, zero or negative net/revenue and any credit memo activity. They are revenue requirements, rather than unit price changes or predicted results. Changing prices can also change demand, fees and cost allocations; those effects are not modeled.

The work lists overlap and their amounts must not be added together. A SKU with a verified contribution loss can also have a target shortfall. Evidence gaps are a separate remediation list and do not become financial decisions through zero substitution.

Ranks use exact decimal comparisons, descending by score. Equal amounts sort by case-sensitive, binary SKU ascending, then internal row ID ascending. This order is deterministic across page sizes and does not depend on a database's locale collation. A limit reduces returned detail only; the scan, counts, sums and reconciliation still include every SKU.

## Provider incidents and frozen approvals

For editions that are not closed, the report checks `Journal::latestIssue()` both before and after the scan. Any open store-level provider issue at either checkpoint sets `provider_review: true` and `state: "review"`. Contribution-loss and target-shortfall work lists are withheld, every target status becomes `review`, and all scenario amounts are null. Evidence-gap work remains available with its recorded metrics. A cleared issue during the scan does not erase the initial review requirement; run the report again after completing provider review.

A closed edition uses its frozen accepted evidence and does not consult current provider issues. Its historical balances and decisions therefore remain reproducible after an unrelated later provider failure.

Incomplete rows preserve null COGS, profit or contribution metrics. `counts.unknown_contribution` identifies unknown SKU contributions. `known_contribution_sum` sums only known SKU contributions and is explicitly a partial sum when that count is nonzero. It is not a replacement for the currency's `totals.contribution`, which remains null when evidence is incomplete. `target_status_counts` counts all SKU balances as `below`, `met`, `review`, `incomplete` or `ineligible`.

## Totals, reconciliation and resource use

`currencies` keeps each currency's original frozen `totals` and separate work lists. The report never converts or combines currencies. Source metadata includes the edition ID, state, dates, timezone and digest. The `basis` object states the actual recovery policy, fixed historical-cost scenario, tie order and preservation of unknown values.

Before returning any result, the scan checks all of the following:

- Every balance row has a strictly increasing internal row ID, a valid SKU and a currency present in the edition totals.
- Every required count and decimal metric is present with its expected type; nullable financial values stay null.
- The total SKU count and financial line count match the edition's `sku_count` and `lines` exactly.
- Each currency's streamed additive metrics match its independently stored totals. These include source/missing/unsettled/credit line counts, units, sales, refunds, net, shipping income, adjustments, revenue, COGS, category expenses, profit, contribution before advertising, contribution, covered profit, exposure and recorded credit cost. Any unknown component propagates to null and must match the frozen total.

Per-currency `reconciliation.streamed` exposes those additive sums and `matched` confirms the comparison. The top-level reconciliation exposes expected and scanned SKU/line counts. Non-additive ratios, such as margin and coverage, are shown from the frozen totals rather than added across SKUs. Reconciliation verifies balances against the frozen edition totals; it does not replay the compressed source trace or query current sales documents.

Missing pages, repeated cursors, unknown currencies, changed financial totals, malformed values, null-to-zero substitutions and iterator failures abort the report. No partial result is returned. The scanner reads `Book::balances()` through bounded 500-row pages and maintains three heaps with at most `limit` selected rows per currency. Its memory grows with the requested detail and number of currencies, rather than total SKU count. The complete result is encoded only after the full scan succeeds.

## Exit codes and PHP API

Exit code 0 means a complete reconciled report with `state: "ready"`. A reconciled report with incomplete cost evidence returns 3 and `state: "incomplete"`; a provider review requirement also returns 3. Both include useful evidence-gap work. Invalid arguments return 2. Source or operational failures return 1 and an `error` JSON object on stderr, with no result on stdout. Accept a redirected file only after checking its exit code and state.

Inject `KramKit\ProfitMarginReports\Model\Index\Priorities`:

```php
$result = $priorities->rank(1, 15, '20.00', 20);
foreach ($result['currencies'] as $currency => $dataset) {
    foreach ($dataset['rankings']['evidence_gaps']['rows'] as $row) {
        // Review the recorded missing evidence for this SKU and currency.
    }
}
```

The service depends on `Book`, `Journal` and `MarginTarget`; the CLI depends only on `Priorities`. No external provider calls, persistent job, schema installation or price changes occur during ranking.
