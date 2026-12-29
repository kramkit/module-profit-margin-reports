# KramKit Profit & Margin Reports

**1.0.0-rc.1** · Magento Open Source · Release candidate

Find orders that made a gross profit but lost money after delivery, payment processing, advertising and returns. Follow each amount to a financial document, a cost reference and its corrections. All calculations run in Magento.

This is a contribution report. It excludes overhead and sales tax. Enter costs manually, import CSV or [connect EasyPost, Shippo, Stripe, PayPal, Google Ads and Meta Ads](API-CONNECTIONS.md). The ledger uses the historical document base currency. The module leaves sales data, accounting periods and stock unchanged. The provider tests use simulated responses. Verify each connected account against independent statements before relying on its totals.

## Install on an isolated store

The package targets Magento framework 103.0.8 or later in the 103.x series, PHP 8.3+ within PHP 8 and compatible platform dependencies. Enable BCMath, intl, mbstring and zlib. Check the [Composer requirements](composer.json), including Magento Cron, Guzzle 7.6+ within 7.x and PSR-7 2.5+ within 2.x. The local integration run used Magento Open Source 2.4.9 with PHP 8.4 and 8.5 and MySQL 8.4. Test other combinations before use.

Extract the contents of the archive into `app/code/KramKit/ProfitMarginReports/`. The file `registration.php` belongs directly in that directory. From the Magento root, run the following as the deployment user.

```sh
php bin/magento module:enable KramKit_ProfitMarginReports
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f --area adminhtml en_US
php bin/magento cache:clean config layout block_html
php bin/magento module:status KramKit_ProfitMarginReports
```

Include installed Admin locales in static deployment as appropriate. Rebuild generated code when replacing a previous build. If Magento retains older interceptors after the schema upgrade, finish dependency injection compilation and verify that all report commands load with `php bin/magento list kramkit:profit` before running jobs. Back up the database before upgrading from 0.1 through 0.6 and follow the same installation steps. The sales connection holds the cost ledger (`kramkit_profit_cost`), the import lock (`kramkit_profit_cost_lock`) and two tables for daily checks and source evidence (`kramkit_profit_sync_day`, `kramkit_profit_sync_event`). Version 0.4 adds a nullable evidence note to the ledger. Review the new **Approve historical unit costs** permission after upgrading. Version 0.6 widens stored provider document evidence to MEDIUMTEXT and adds four tables for report versions, balances, compressed sources and verified transaction receipts. Version 1.0 adds refresh metadata and three tables for cached calculations, report jobs and export receipts. Run the database upgrade before starting imports or reports. The new **Approve and close financial periods** permission is independent of report viewing. Recompile and redeploy the Admin assets. The module runs no storefront or checkout requests.

## Automate actual costs

1. Follow the [API connection guide](API-CONNECTIONS.md) to enable one store view and provider. Each connection starts disabled. No credentials are entered in Admin.
2. [Compare a closed day directly with an independent transaction file](API-CONNECTIONS.md#compare-a-live-api-day-without-writing-costs), preview the document allocations and use `--apply` to post matched events. The Magento cron job requires an additional explicit opt-in. Campaigns stay on hold until you choose a distribution rule or assign an invoice.
3. Grant **View cost synchronization evidence** alongside report access. Follow **Review API costs** or open **Reports → Sales → Cost Synchronization**. Check held items, failed refreshes and per-currency differences before using the report. A posted contribution may still exclude a charge that has no document match.
4. Resolve a held item in deployment configuration and replay the original provider day. Review the profit report for the matched document date. Shippo evidence uses the purchased label price. Reconcile later carrier adjustments separately.
5. From **Cost Synchronization**, select a store and provider, click **Show results** and expand **Compare a provider statement**. Paste [daily totals](examples/statement.csv) or [individual transactions](examples/transactions.csv). Use the four-column format to find offsetting differences with an unchanged daily total. Follow a date to its saved events. See [how to prepare comparable amounts](API-CONNECTIONS.md#6-reconcile-an-independent-statement).

## Prepare and close a large period

Open **Reports → Sales → Financial Periods** to review indexed reports. Queue a snapshot from Admin or generate one from the CLI, inspect totals by currency, check the daily and SKU pages and compare the required independent transaction statements. Approve an exact past version with a control note. Later revisions continue to affect live results. A separate build and comparison show the difference against the approved figures.

```sh
php bin/magento kramkit:profit:book --action=build --store=1 --from=2025-08-01 --to=2025-08-31
php bin/magento kramkit:profit:book --action=list --store=1
```

The [financial period guide](FINANCIAL-PERIODS.md) explains approval checks, provider calendars, optional exact SKU lookup, streamed CSV and source exports, and late-charge comparisons. The indexed path processes whole documents in batches and retains historical base currencies and recorded recovery. The live report below keeps its request limits. Plan database capacity and a maintenance window for large builds and approval checks.

## Run a finance review

| Task | Workflow |
|---|---|
| Restrict an operator to selected stores | [Configure Admin grants](STORE-ACCESS.md) before assigning the role. |
| Prepare long reports and check progress | [Queue work](JOBS.md) or use **Financial Periods**. Review the result ID before distributing figures. |
| Find the largest verified losses or gaps across the catalog | [Rank SKU priorities](PRIORITIES.md) for one frozen report with a target margin. |
| Investigate a late provider charge | Refresh the approved edition. Review the currency deltas and [export the correction register](CORRECTIONS.md). |
| Inspect past CSV generation | Check the [export receipts](FINANCIAL-PERIODS.md#5-manage-receipts-and-disposable-calculations) by store. |

## Explain a change by SKU

Select **Previous period by SKU** or **Previous year by SKU** in **Reports → Sales → Profit & Margin Reports**. The previous period ends the day before the selected start and covers the same number of store calendar days. The year view moves both endpoints back one year and maps February 29 to February 28. Year windows may differ in length. Overlapping windows are rejected. Both reads use the same store, order, exact SKU and recovery policy.

For each currency, check the two date ranges, contribution amounts, absolute change and change in margin. Margin change uses the difference between the two displayed margins in percentage points. Each margin requires positive adjusted revenue. The chart shows nonzero effects in order of absolute size. Positive effects raise contribution. The table puts incomplete SKUs first, then sorts from the largest decline to the largest gain. Expand **Show breakdown** to see all effects. Use **Previous** or **Current** in Documents to inspect the underlying lines. The target scenario, when supplied, applies to current amounts.

- Value changes in invoiced units at the previous average pre-discount price less the previous average invoice unit cost for that SKU. With no previous invoiced units, include the full gross sale less its cost under volume. Selling price and unit cost capture the remaining rate differences. Discount impact includes changes in tax compensation.
- Deduct the change in credited merchandise, offset by the change in recovered cost under the selected policy. Show changes in customer shipping and credit adjustments separately. For delivery, payment, returns and advertising, increases in expense reduce contribution.
- Sum SKU effects within each base currency. The sum must equal the current contribution less the previous contribution at eight decimal places. The calculation stops on a discrepancy. It describes arithmetic effects. A change in average selling price can include a change in product mix within a SKU.
- Missing activity contributes zero. Missing evidence withholds the affected change and the currency change. Complete rows remain inspectable. A provider day awaiting review anywhere in the store pauses all changes. Both periods use the latest saved costs, so late revisions can change earlier results. Each period is read separately. Rerun after concurrent posting finishes.

For example, two units at €50 with €20 unit cost and €10 expenses leave €50. Three units at €55 with €21 cost, a €5 discount and €14 expenses leave €83. The €33 increase consists of €30 from volume, €15 from price, −€3 from unit cost, −€5 from discounts and −€4 from expenses. Margin rises from 50.00% to 51.88%, a gain of 1.88 percentage points.

## Review a loss

1. Grant a trusted Admin role **Reports → Sales → View costs and profit for permitted store views**. The default role covers all stores. Configure [store grants](STORE-ACCESS.md) before delegating to a restricted operator. Grant **Export cost and profit reports** separately to download CSV files. Export requires both permissions.
2. Open **Reports → Sales → Profit & Margin Reports**. Choose a store view and inclusive local dates. The initial view uses the first available store and the most recent 30 calendar days including today.
3. Group by SKU, order or day. SKU and order results put unresolved COGS first by absolute exposure. Other rows sort by contribution when available, then by the most complete profit measure available on each row. A negative number in a credit-only period can be a reversal of a prior sale.
4. Select a row to see document numbers, store-local timestamps, sales amounts, discounts, discount tax compensation, order numbers, SKUs, unit cost and cost source. A variant uses its own SKU. The order filter takes a displayed order number, including leading zeros.
5. **Use recorded recovery** is the Admin default. Record each credited line's recovered units, including zero when nothing is recoverable. **Assume full recovery** and **Assume full write-off** show the two extreme scenarios. All three policies include the same actual fees. Switching scenarios changes only the displayed calculation.
6. Export all matching rows for the current grouping. The download runs the report again. A document posted between viewing and exporting may change the result. Files contain sensitive order references and cost data. Restrict storage and access.

A dash denotes an unavailable result. Review the exact reason in **Document line**. A missing cost can only be corrected using trusted historical evidence. Editing today's product cost will not change the report.

### Triage exceptions and losses

- **Missing cost evidence** lists financial lines with unresolved product costs, recovery or operating expenses for the chosen return policy. The largest absolute adjusted revenue comes first. Open a line’s cost history, correct the unit cost, record recovery or enter the outstanding expense. Verify unassigned provider events separately under **Review API costs**.
- **Loss-making invoice lines** selects merchandise lines with negative contribution and complete required inputs. The most negative contribution appears first. A label identifies whether gross profit, contribution before advertising or final contribution first fell below zero. Credits and shipping-only adjustments are excluded from this view. Check the whole order for the eventual return economics.
- Both views aggregate only their selected rows. Switch to **By SKU** for the full filtered report. All allocations use the complete document before filtering.

### Correct a historical unit cost

1. Choose **Correct unit cost** on the financial line. Check the store, invoice or credit memo, financial row ID and base currency. Enter the source, a stable reference, a reason and the supported cost **per unit**. The correction is local to that document line. Review related invoices and credit memos independently. For a fixed-price bundle use a supported cost for the whole parent unit.
2. In the allocation field use **Sales / unit cost** for a positive amount. To confirm an item was free, enter zero and select **Confirm zero unit cost**. Automatic zeroes still need review. A receipt number or supplier record belongs in the reason. Never include credentials or customer details.
3. Review the old and proposed amounts, SKU and quantity. The Admin role applying a batch containing any unit correction needs **Approve historical unit costs** in addition to view, entry and approval access. The approval rechecks the selected line and current revision. A changed preview requires another review.
4. Reuse the original source and reference with a higher revision to revise the cost. To restore original evidence, use a higher revision with `void`, zero and `sales`. Recheck the document’s reporting period. The ledger preserves the history. Catalog, order and invoice data remain unchanged.

For batch entry, start with [the unit cost example](examples/unit-costs.csv). Replace its sample numbers and line IDs. The final `note` field is required for unit costs. Existing 15-column files for operating costs and recoveries remain valid.

### Check a discount before a promotion

Enter a **Target contribution margin (%)** from 0 through 99.99 with up to two decimals. The scenario holds quantities, shipping income, historical COGS and posted expenses fixed. Break-even revenue equals nonnegative total cost. Divide that cost by one minus the target fraction to calculate the minimum adjusted revenue. Round the threshold up to four decimal places. Discount room is capped at net merchandise and always leaves positive adjusted revenue. Additional revenue needed is the shortfall to the threshold. Values apply to the entire row.

For €100 in revenue and €30 contribution, costs are €70. At 20% target margin, revenue must stay at or above €87.50. The row has **€12.50 discount room**. At €80 revenue and €85 costs the same target requires €106.25, an increase of €26.25.

Credit activity, nonpositive revenue or net sales, and missing costs prevent a scenario on the affected row. An unresolved or failed provider day suspends the scenario for the whole store view. Actual recorded figures remain visible. Verify payment fee changes, demand, rounding in the selling currency and new campaign costs before changing prices. The module never reprices items.

## Record actual costs

Grant **Enter and preview actual costs** together with report access. A user applying a preview also needs **Approve cost entries and corrections**. These permissions apply within the configured store grants. The approving user must create their own preview. The preview expires after 15 minutes and a new preview replaces it.

1. Open **Reports → Sales → Actual Costs** or follow **Add cost** on a document line. **Record recovery** fills in the credit memo and financial line ID. Check the selected store and historical base currency.
2. Enter a single record or paste UTF-8 CSV including the exact header below. Use at most 50 rows and 32 KiB in Admin. For larger batches use the CLI with up to 500 rows and 512 KiB. Preserve leading zeros in identifiers. Exclude customer details, payment credentials and access tokens.
3. Preview the matched document, reference, revision and prior amount. A rejected record blocks the entire batch. Correct the inputs and preview again. Editing invalidates the earlier approval token. Approval rechecks the documents and revisions and uses the saved rows.
4. Run the report for the **document creation date**. **Cost history** includes the supplier date, original amount, allocated share, method, reference, revision, status and operator. Only the latest posted state of a reference contributes. Later corrections change earlier reports.

### Input contract

| Field | Meaning |
|---|---|
| `type` | `invoice` for a paid invoice or `creditmemo` for a refunded credit memo. |
| `document`, `order`, `shipment`, `transaction` | Supply one or more exact identifiers. Use the displayed document, order or shipment number or the transaction ID on the financial document. A shipment identifies its order. All supplied fields must agree on one eligible document in the selected store. Supply the document number when an order has multiple invoices or credits. Split supplier bills across documents before importing. |
| `category` | `shipping` for outbound freight, `payment` for processing fees and reversals, `advertising` for spend attributed to this document, `returns` for return freight, handling or disposal. Use `recovery` for recovered units on a credit line or `unit_cost` for historical cost per unit. |
| `amount`, `currency` | Use a decimal point and up to four fractional digits. Positive amounts are expenses, negative amounts are rebates. Enter zero to confirm no charge. Use the historical three-letter base currency even for recovery rows. Unit costs must be nonnegative. Recovered quantities must be between zero and credited quantity. |
| `source`, `reference` | A stable source identifier and event reference, unique together per store and case-sensitive. The prefix `api.` is reserved. Manual and API costs cannot overlap on the same document and category. Assign a different reference to each distinct charge. For an apportioned campaign, use a distinct event per document, such as the campaign and invoice number together. Keep the source bill and check its total against the split. |
| `revision`, `action` | Defaults are `1` and `post`. Replaying identical data is harmless. Older revisions are skipped. Different data for the same revision is rejected. Submit one revision per event in a batch. A higher revision replaces the full amount. To cancel, use a higher revision with `void` and zero. To change a target or category, void the previous reference and post a new one. Unit costs and recovery each keep their own original reference per line. |
| `allocation`, `line` | Leave `line` empty to split by `sales` (default), `qty` or `weight`. Alternatively enter the positive invoice or credit memo **item ID** shown on the report, never the order item ID. A line ID is mandatory for `recovery` and `unit_cost`. The `free` allocation is reserved for posting a confirmed zero unit cost. |
| `date` | Supplier or warehouse date as YYYY-MM-DD. This is audit evidence. The report follows the matched sales document's local date. |
| `note` | Optional final column for legacy cost imports. Required for all unit cost entries including voids. Use up to 255 characters. |

### Worked example

Start with [the example CSV](examples/actual-costs.csv). Replace its identifiers, including credit memo item ID 9, with real document values. Each amount represents one posting in EUR except the final quantity.

```csv
type,document,order,shipment,transaction,category,amount,currency,source,reference,revision,allocation,line,date,action
invoice,INV-100,,,,shipping,6,EUR,carrier,parcel-001,1,weight,,2026-12-29,post
invoice,INV-100,,,,payment,3,EUR,psp,capture-001,1,sales,,2026-12-29,post
invoice,INV-100,,,,advertising,5,EUR,media,campaign-001,1,sales,,2026-12-29,post
creditmemo,CM-100,,,,payment,-1,EUR,psp,refund-001,1,sales,,2026-12-29,post
creditmemo,CM-100,,,,returns,4,EUR,warehouse,return-001,1,qty,,2026-12-29,post
creditmemo,CM-100,,,,recovery,0.5,EUR,warehouse,receipt-001,1,sales,9,2026-12-29,post
```

```sh
php bin/magento kramkit:profit:costs --store=1 --file=/private/costs.csv --format=json
php bin/magento kramkit:profit:costs --store=1 --file=/private/costs.csv --apply
php bin/magento kramkit:profit:report --store=1 --from=2026-12-29 --to=2026-12-29 \
  --group=line --returns=actual --format=json
```

The CLI previews by default. Review a trusted local file before applying it. With `--apply` the CLI reads the file again and validates against the latest records. Use an unchanged file under restricted access. CLI postings identify the actor as `cli`. Admin postings include the user ID.

With two €50 units costing €30 each, one €50 credit and 0.5 recovered units, net merchandise is €50, COGS is €45 and gross profit is €5. Customer shipping of €8 brings adjusted revenue to €58. Subtract €6 freight, €2 net payment fees and €4 returns to get €1 before advertising. After €5 advertising, contribution is **−€4** and contribution margin is **−6.90%**.

## Calculation rules

| Measure | Rule |
|---|---|
| Selection | Paid invoices and refunded credit memos in their current state. Use each document's creation time, including the first local midnight and excluding the midnight after the last date. A credit belongs to its own period. An unpaid or canceled invoice contributes nothing. |
| Money | Group by document base currency, falling back to the order base currency if the document code is empty. Conflicting currencies stop the report. No conversion or cross-currency grand total. |
| Merchandise | Base row total excluding tax less base item discount plus base discount tax compensation. The last term restores the tax portion of a tax-inclusive discount. Credits subtract the same expression. Shipping-only documents use a separate row without a SKU and are excluded by an exact SKU filter. |
| Net sales and units | Invoiced merchandise less credited merchandise. Use signed financial quantities, including fractions. |
| Unit cost | Use the recorded document item base cost. Only a null field falls back to the matching order item base cost. Missing, zero or negative values require review. A zero can be a Magento default. An approved correction overrides the unit cost for its financial line. Confirmed free items contribute zero COGS. |
| COGS | Sum unit cost times invoice quantity. Deduct unit cost times the recorded recovered quantity in actual mode. Full recovery deducts cost for every credited unit. A write-off reverses no cost. |
| Gross profit and margin | Subtract COGS from net sales. Divide that result by positive net sales and multiply by 100. Recalculate from sums for every group and currency. A zero or negative denominator has no margin. |
| Adjusted revenue | Net merchandise plus customer shipping and credit memo adjustments. Shipping uses base shipping plus shipping discount tax compensation and the negative remainder of document discount after item discounts. Credits reverse shipping. A credit memo adjustment fee increases revenue and an additional refund reduces it. |
| Allocation | Split the whole document before SKU filtering. Weight uses historical unit weight times quantity. Missing or nonpositive weights and all-zero positive sales fall back to quantity. Zero total quantity falls back to equal shares. Assign four-place residuals by largest remainder then lowest line ID. Customer shipping and adjustments use net sales. |
| Contribution | Add customer shipping and adjustments to gross profit. Subtract delivery, payment and return costs for `after_fulfillment`. Subtract advertising for `contribution`. Provider signs are preserved on credits. Divide by positive adjusted revenue for contribution margin. |
| Evidence gaps | Invoice lines require delivery, payment and advertising evidence. Credit memo lines require returns and payment evidence, plus recovered units in actual mode for merchandise. A document-wide zero covers all lines. A direct zero covers just its line. Other charges are also included when supplied. Expense fields sum recorded amounts only. Read `unsettled` and `missing_costs` alongside them. Missing advertising withholds final contribution. Missing operational costs withhold both contribution levels. |
| Precision | Preserve four decimal places on monetary inputs and quantities and eight on extended costs and gross profit. Percentages round to two decimal places, with ties away from zero. |
| Coverage | Resolved lines divided by all lines. Value coverage uses absolute post-discount amounts of invoices and credits to prevent cancellations hiding the gap. With no absolute value, value coverage is undefined. A retained credit has a known zero reversal even if its recovery cost is unknown. |
| Incomplete costs | Withhold total COGS, profit and margin for affected groups. Show absolute unresolved activity and profit on resolved lines separately. A covered subtotal is not a total for the store. |
| Composite items | Configurable revenue and quantity come from the parent. The single unpriced variant supplies SKU and cost. Dynamically priced bundle components carry their own amounts and quantities. Fixed-price or ambiguous bundles require review. Conflicting priced parents and children or broken document links stop the report. |
| Integrity | Sum source item subtotals before filtering by SKU. If a recorded document subtotal disagrees, stop and name the document. This check covers merchandise subtotals, with no assertion that the grand total equals merchandise revenue. |

For a €100 invoice with two units costing €30 each and a €50 credit for one, net sales are €50. Recovery yields €30 COGS, €20 profit and 40% margin. A write-off yields €60 COGS, −€10 profit and −20% margin. A later catalog cost change has no effect on either calculation.

## Command line and exports

CLI access is controlled by the operating system. Restrict the Magento CLI to trusted operators.

```sh
php bin/magento kramkit:profit:report --store=1 --from=2026-03-01 --to=2026-03-31
php bin/magento kramkit:profit:report --store=1 --from=2026-03-01 --to=2026-03-31 \
  --group=line --order=000000002 --returns=retain --format=json
php bin/magento kramkit:profit:report --store=1 --from=2026-03-01 --to=2026-03-31 \
  --group=day --sku='Café-東京' --format=csv
php bin/magento kramkit:profit:report --store=1 --from=2026-03-01 --to=2026-03-31 \
  --group=previous --returns=actual --format=json
```

- Required options are a positive store view ID and both dates. Groups are `sku` (default), `order`, `day`, `line`, `issues`, `loss`, `previous` and `year`. Add `--target=20` to model a 20% contribution margin. Refund policies are `actual`, `reverse` (CLI default for compatibility) and `retain`. Formats are `table`, `json` and `csv`. Combine SKU and order filters to narrow the result.
- JSON preserves decimal strings, nulls, selected filters, local timezone, currency totals and rows. Each line has a key based on document type and item ID. In line mode `cost_events` contains the history, encoded as a JSON array in CSV. Only active shares count. Document-only rows use the document ID and have no product. A comparison includes any currency present in either period. JSON adds `baseline` and a `comparison` object on each currency and SKU. CSV adds baseline dates, state, activity, previous metrics, `delta`, `margin_points` and one `impact_*` column per effect.
- CSV includes `row_type`, `provider_review`, the selected target and scenario fields. Inspect the review flag even when a row has a known contribution. Sum only `row` records to avoid double counting `total` records. Blank numeric cells indicate unavailable results. Text that resembles a spreadsheet formula is prefixed with an apostrophe. Import SKUs and order numbers as text to preserve leading zeros. Use JSON to retain exact source text.
- Exit statuses are 0 for a completed report including an empty or partially covered period, 2 for invalid options and 1 for a failed report. Inspect coverage before automating decisions.
- The live report limit is 366 calendar days and 10,000 raw source rows per period, including dummy items. A selected order or exact SKU narrows the candidate documents first. Every item in those documents counts toward the limit. Costs are allocated across all financial siblings before the final exact SKU filter. Run without filters to check the entire period. The report also caps matching cost revisions at 20,000 and allocated evidence rows at 60,000. Above a limit, shorten the period or select one order. The Admin lists 50 rows per page and exports every matching page.

## Verification and removal

From a Magento installation with development dependencies and this local module copy, run the unit suite as follows.

```sh
module=app/code/KramKit/ProfitMarginReports
vendor/bin/phpunit --do-not-cache-result --bootstrap "$module/Test/bootstrap.php" "$module/Test/Unit"
```

The [period](Test/Integration/BookTest.php), [document streaming](Test/Integration/DocumentStreamTest.php), [transaction](Test/Integration/TransactionStatementTest.php), [comparison](Test/Integration/ComparisonTest.php), [statement](Test/Integration/StatementTest.php), [report](Test/Integration/ReportTest.php), [unit correction](Test/Integration/UnitCostTest.php), [synchronization](Test/Integration/SyncTest.php) and [provider pipeline](Test/Integration/ProviderPipelineTest.php) integration suite requires the Magento Admin area, store view 1, a disposable integration database and a rollback transaction. It inserts synthetic sales documents and checks their effect on the report, template and export. Run it only in an isolated Magento test installation.

Before removal, stop scheduling reports and automatic imports, settle or cancel pending jobs, let active work finish and remove connection secrets. To remove the module, disable `KramKit_ProfitMarginReports`, remove its package through the deployment workflow, rebuild generated code and clear relevant caches. Archive the ledger and verify a restore before disabling or uninstalling. The eleven module tables contain persistent data and are subject to Magento declarative schema handling. Sales documents are unchanged. Protect or dispose of downloaded exports separately. See the [changelog](CHANGELOG.md).
