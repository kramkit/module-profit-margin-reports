# Changelog

## 1.0.0-rc.1 · 2026-12-29

- Compare one closed day directly with an independent transaction file using `kramkit:profit:check-api`. The comparison leaves Magento financial data unchanged. Live merchant qualification is pending.
- Include Stripe fees for completed sources while funds are pending. Support opaque Shippo page tokens and reuse shipment classification within one fetch. Reject invalid Meta pagination data.

- Prepare reports from Admin or CLI. Queue a build, refresh or approved close and check the worker result. Magento cron picks one job per run. Duplicate active requests share a receipt.
- Refresh just the calculations whose source inputs changed. Every refresh checks the selected documents and revisions. Every close recalculates the original source. Older 0.6 reports remain readable.
- Compare two editions by document or line. Export changes in contributions, cost categories and revision evidence. Rank SKU losses, cost gaps and revenue shortfalls per currency.
- Restrict Admin store access in deployment configuration. The optional store map supplements the native role permissions. Record a receipt for each generated Admin CSV. Remove disposable calculations without touching financial evidence.
- Run the schema upgrade for report groups, the job queue, export receipts and new version metadata. Deploy Admin assets, check store grants and grant the new queue permission only to report operators. Review [operations](FINANCIAL-PERIODS.md) before enabling scheduled work.

## 0.6.0-alpha.1 · 2026-12-29

- Added individual event reconciliation for all six cost connectors. The existing Admin and CLI statement check accepts transaction IDs, detects missing or mismatched entries and reports differences that cancel out in daily totals.
- Added the Financial Periods page, a separate approval permission and the `kramkit:profit:book` command. Save matched statement receipts, approve a reviewed report and compare a later version without changing the close. Archived CSV balances and source records remain available after corrections.
- Added bounded document streaming, exact SKU and daily aggregates, cursor paging and incremental CSV output. Each build covers the full requested range. Live report limits remain in place.
- Upgrade the database to add the four reporting tables and widen stored provider targets. Rebuild dependency injection and Admin assets. Enable zlib and review close permissions before rollout.

## 0.5.0-alpha.1 · 2026-12-29

- Compare SKU contribution against the preceding period or previous calendar year. See the effect of volume, price, discounts, unit cost, refunds, delivery income, adjustments and four expense categories. Open the source lines for either period from Admin.
- Reconcile every available SKU and currency change at eight decimal places. Keep new and inactive SKUs visible. Withhold changes for missing evidence or unresolved provider days. Add comparison fields to the CLI, JSON and CSV.
- Check an independent statement against saved API and posting totals for all six providers in Cost Synchronization or through `kramkit:profit:statement`. Check up to 31 dates in one journal query. The comparison writes no costs.
- Narrow exact SKU queries to candidate documents while retaining complete sibling lines. Share the bounded file reader across CLI commands. No database schema changes from 0.4. Rebuild dependency injection and Admin assets.

## 0.4.0-alpha.1 · 2026-12-29

- Added missing evidence and loss-making invoice views. Each view ranks the affected lines and totals its own selection. The loss view identifies the first negative subtotal.
- Added historical unit cost revisions, evidence notes, explicit free items and a separate Admin approval permission. Use the new 16-column CSV for corrections. The 15-column input continues to work for existing costs. Run `setup:upgrade` for the nullable ledger note.
- Added a target contribution margin to Admin, CLI and exports. See break-even revenue, additional revenue needed and discount room at fixed costs. Unresolved provider days suspend these scenarios across the store view.
- Reused allocation weights within each document and reduced the data loaded for grouped reports. Kept the existing reporting limits and allocation precision.

## 0.3.0-alpha.1 · 2026-12-29

- Added direct read integrations for EasyPost, Shippo, Stripe, PayPal, Google Ads and Meta Ads. All are disabled by default. Credentials and attribution rules live in deployment configuration.
- Preview a closed day with `kramkit:profit:sync`, apply it explicitly, or enable scheduled synchronization per connection. Unmatched events, stale data and precision differences are visible under **Reports → Sales → Cost Synchronization**.
- Added exact transaction and tracking matches, explicit document assignments and opt-in daily campaign allocation by store or coupon. Changed allocations reverse retired shares. The ledger rejects overlapping manual and API postings in the same document category and reserves the `api.` source prefix.
- Run `setup:upgrade` for two additional sales tables. Review the [connection guide](API-CONNECTIONS.md) before enabling any account. Provider responses were simulated in local tests. Live account reconciliation is pending.

## 0.2.0-alpha.1 · 2026-12-29

- Record delivery charges, provider fees and rebates, attributed advertising spend, returns processing and recovered units. Match by paid invoice, refunded credit memo, order, shipment or document transaction.
- Added Admin manual entry, pasted CSV, preview and approval permissions. Added the preview-first CLI command `kramkit:profit:costs` and immutable per-store revisions with corrections, voids and duplicate handling.
- Added customer shipping, refund adjustments, contribution before and after advertising, margin and missing inputs. Direct and allocated costs reconcile before SKU filtering. Line details and exports include revision evidence.
- Admin now defaults to recorded recovery. The CLI retains its previous default. Choose `--returns=actual` to require recovery evidence.
- Upgrade with `setup:upgrade` to create two module tables on the sales connection. Back up the ledger before removing the module. The release remains a local evaluation build.

## 0.1.0-alpha.1 · 2026-12-29

- Added read-only merchandise profitability reports for paid invoices and refunded credit memos by SKU, order, day and document line.
- Added cost evidence, line and value coverage, weighted gross margin, separate currency totals and a comparison of recovery and write-off assumptions.
- Added Admin permissions for viewing and exporting, CSV downloads and a CLI with table, JSON and CSV output.
- Added unit and Magento integration tests. This local alpha has a 10,000-source-row limit. Fixed-price bundles and unverified costs need review. Actual fulfillment, payment and acquisition costs remain outside this version.
