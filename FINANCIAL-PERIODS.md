# Financial periods and large reports

Use an indexed report for large ranges and for a financial close. Each **snapshot** is one version of one store view and an inclusive range of store calendar dates. It uses paid invoices, refunded credit memos, recorded recovery and historical base currency. Different currencies stay separate. Contribution excludes overhead and sales tax. This is an internal financial control for the module. It leaves Magento sales, external accounting systems and the ability to post later corrections unchanged.

## 1. Prepare the snapshot

Complete the [installation](README.md#install-on-an-isolated-store), including the database upgrade. Run jobs as a trusted Magento command-line operator with access to the sales connection. Protect terminal logs and exports as financial data. Start with a completed period and include a small sample you can check independently.

```sh
php bin/magento kramkit:profit:book --action=build --store=1 --from=2025-08-01 --to=2025-08-31
php bin/magento kramkit:profit:book --action=list --store=1
php bin/magento kramkit:profit:book --action=show --store=1 --id=42 --group=day
php bin/magento kramkit:profit:book --action=show --store=1 --id=42 --group=sku --sku='MUG-BIRCH'
```

Replace 42 with the returned `edition_id`. Keep the `digest` from the version actually reviewed. The header includes the store timezone, UTC build time, highest visible ledger entry ID, line count, SKU and currency bucket count, required provider dates and per-currency totals. The ledger ID is a store-wide watermark. Individual revision IDs live in the source export.

Open **Reports → Sales → Financial Periods** with the report view permission. With **Queue financial reports and refreshes**, enter the local dates and choose **Queue report**. Check **Recent report jobs** for the worker result. The job ID is distinct from the resulting snapshot ID. Use **Queue refresh** on a reviewed snapshot to keep the same dates. See [job operations](JOBS.md) for retries, cancellation and the cron worker. Select the store and review a snapshot. The history shows the newest 30 versions. Use the day view for a control total and the SKU view to check an item. The totals always cover the entire snapshot. The grid shows 50 balances at a time. Use **Next page** or pass the returned `next` as `--after` for the next CLI page. Entering an exact SKU selects the SKU view automatically. Clear the case-sensitive filter to return to daily results. A document-only adjustment can have a blank SKU.

- **Incomplete evidence** means the period has no financial lines or a required cost or recovery is unresolved. Follow up in the live report, record the missing evidence and build a new version.
- **Ready for review** means contribution is calculable for every currency. Verification and approval checks are still required.
- **Closed** identifies the approved version for the dates. The operator, UTC time, note, report identity and verified receipts are preserved.

## 2. Verify transaction statements

Follow the [provider guide](API-CONNECTIONS.md#6-reconcile-an-independent-statement). Obtain one independent, complete export per account and reporting day or a group of days. Retain the original file securely. Do not use the API journal itself as the independent source. The [four-column example](examples/transactions.csv) uses the exact API event identifier for each supported cost. Keep leading zeros and the original letter case. The daily three-column format can check totals but cannot approve a transaction day.

```sh
php bin/magento kramkit:profit:statement --store=1 --provider=stripe --file=/private/stripe.csv
php bin/magento kramkit:profit:book --action=verify --store=1 --provider=stripe \
  --file=/private/stripe.csv --actor=finance
```

The first command is read-only. The second records a dated receipt for each day when the complete file matches. It records the file digest, reviewer and a fingerprint of the compared evidence. It stores no original CSV. An unsuccessful comparison with a discrepancy cancels earlier receipts on the affected days. A new receipt requires a fresh match. Correct the source or replay the provider day, then repeat verification. A change to a matched document, rule, currency, event, amount, account binding or held status can invalidate a receipt.

Review the required calendar in the snapshot. Every enabled connection must cover the full selected period. Carrier and payment days are UTC, so a local day can span two provider dates. Ad days follow the store calendar. Historical checkpoints in the range count even for disabled connections. All referenced API costs also contribute their settlement dates, including dates outside the report window. A missing day blocks approval. A completed journal day with zero saved events and empty totals needs no transaction CSV. A provider issue anywhere in the store blocks approval because a delayed charge can refer to an earlier financial document.

## 3. Approve a past period

Grant **Approve and close financial periods** separately from report access. In Financial Periods, review the store, dates, totals and digest. Enter a control reference, confirm the exact version and submit the approval. Use **Queue approval and close** or the CLI for large periods. Wait for the job to complete and check the closed state. Submission alone grants no closed status. The worker uses the original operator identity and rechecks the reviewed version.

```sh
php bin/magento kramkit:profit:book --action=close --store=1 --id=42 \
  --digest=REVIEWED_64_CHARACTER_DIGEST --actor=finance --note='August reconciliation reviewed'
```

The operation validates the source again against a consistent sales database read. It rejects incomplete, current, future, overlapping, stale or unverified periods. The module serializes approval with its own ledger writers for the selected store. Schedule large closes apart from cost imports. Magento sales activity may continue. The cutoff refers to the selected database snapshot. A change after that cutoff belongs in a later comparison. A retry with the same ID and digest returns the original approval without replacing the operator or note. There is no reopen or overwrite operation.

## 4. Export and investigate late changes

The Admin export requires report view and export permissions and covers the displayed page. The CLI streams the full selected group in bounded chunks. The source export is newline-delimited JSON. Each financial line contains its source document, financial row, SKU, cost evidence and allocated amounts. The first financial line of a document also carries its ledger revision IDs and provider days. Source exports can be large. Keep them outside web-accessible paths and restrict access. Accept an output file only if the command exits successfully. The source reader validates block checksums and the final digest.

```sh
umask 077
php bin/magento kramkit:profit:book --action=export --store=1 --id=42 --group=sku > /private/august.csv
php bin/magento kramkit:profit:book --action=source --store=1 --id=42 > /private/august.jsonl
php bin/magento kramkit:profit:book --action=build --store=1 --from=2025-08-01 --to=2025-08-31
php bin/magento kramkit:profit:book --action=compare --store=1 --id=42 --against=43
```

Use the second returned ID for `--against`. Comparison reports the second version minus the first, by currency, for the same store, timezone and dates. Unavailable contributions remain null. Review open costs before interpreting differences. A later build never replaces the approved period. CSV text that could be interpreted as a spreadsheet formula is prefixed with an apostrophe. Use the source export for original text.

Commands return 0 on completion, including a successfully built incomplete snapshot. Check the state before using it. A transaction discrepancy returns 3 for verification, invalid input returns 2 and a failed operation returns 1. CLI operator references are supplied by the trusted operating system user. Admin approvals record the authenticated user ID. Configure [store grants](STORE-ACCESS.md) for restricted Admin users.

## 5. Manage receipts and disposable calculations

For an approved report with late information, first create a separate version. The new snapshot shows the amount changed in each category and currency from its parent. Use the [correction register](CORRECTIONS.md) to inspect the underlying documents.

```sh
php bin/magento kramkit:profit:book --action=refresh --store=1 --id=42
php bin/magento kramkit:profit:book --action=exports --store=1
php bin/magento kramkit:profit:book --action=exports --store=1 --before=101
```

The export log records each Admin CSV generated by the live report or a snapshot. It retains the administrator ID, store, optional edition ID, time in UTC, byte count, and fingerprints of the selection and generated file. A receipt confirms generation. It cannot establish whether the download completed. Access to the history is limited to trusted CLI operators. Pages contain up to 100 receipts in descending ID order. Use the final ID as the next cursor. CLI output goes directly to the operator and is outside this Admin receipt log.

To reclaim space used for recalculation, review an exact version and its digest, then run the following command.

```sh
php bin/magento kramkit:profit:book --action=prune --store=1 --id=42 --digest=REVIEWED_64_CHARACTER_DIGEST
```

Pruning removes only the intermediate calculation cache. The next refresh recomputes those parts. Source lines, balances, signed receipts, job history and approval records remain available. Apply your financial retention and backup rules separately. The module never schedules automatic deletion of financial history.

## Capacity and operation

- Each build scans a selected range of up to 366 days. Keyset queries load whole documents in bounded batches. An oversized batch splits on document boundaries. A single document over 10,000 raw items, 20,000 revisions or 60,000 allocated shares stops the build. The live report retains its existing request limits.
- The build computes daily, SKU and currency balances with decimal arithmetic. Large SKU sets merge unrounded components in the sales database. The report also stores compressed source evidence. A successful commit publishes a new edition atomically. An interrupted transaction leaves previous editions available. A retry creates an independent version.
- Allow space for versioned data, database undo and recovery logs. Full builds and incremental refreshes read a consistent database snapshot. A refresh scans the financial fields and cost revisions for the entire window in stable document ID ranges. It recalculates changed groups and reuses validated components and source blocks for unchanged groups. It checks raw item values even if a parent timestamp is stale. This saves calculation and allocation work. Source reads and writing the independent new version still scale with period size. A first refresh of a 0.6 edition recalculates everything. A timezone change requires a full build. The report stays fixed until another job runs. Large reviews require a suitable CLI worker, time limits and database capacity.
- Back up the sales database, including all report tables, before upgrading or removing the module. Protect backups and exports as financial records. Editions accumulate until the operator applies a separately reviewed retention policy. Application approval prevents edits through this module. Database administrators retain control of the underlying data.
