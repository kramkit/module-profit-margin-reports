# Background profit report jobs

Queue long builds, refreshes and period approvals from Magento CLI or **Reports → Sales → Financial Periods** in Admin. The command returns a JSON job receipt immediately. Magento's default cron group processes one job per invocation when work is queued. A store-scoped CLI worker can run a single job on demand. Receipt timestamps are in UTC.

## Queue and run a build

```sh
bin/magento kramkit:profit:jobs --action=build --store=2 --from=2026-01-01 --to=2026-01-31
bin/magento kramkit:profit:jobs --action=list --store=2
bin/magento kramkit:profit:jobs --action=run --store=2 --id=19
bin/magento kramkit:profit:jobs --action=status --store=2 --id=19
```

Replace the example store and job IDs with the values from your installation. The date window is inclusive in the store timezone. Omit `--id` from `run` to pick the oldest queued or interrupted job for that store. A worker prints JSON `null` when it finds no work or another worker holds the queue lock. Each list page contains up to 50 jobs, newest first. To page through older jobs, pass the final job ID as `--before`.

Use the receipt's `result_edition_id` to inspect the published report with `kramkit:profit:book --action=show --store=2 --id=<edition-id>`. A successful build can publish an incomplete report if some financial data is missing. Review the edition state before approving it.

## Refresh a published report

```sh
bin/magento kramkit:profit:jobs --action=refresh --store=2 --edition=23
```

Refresh creates a new version for the date window of the named edition using the financial data visible at execution time. Previously published reports and their approval evidence are preserved.

## Close a reviewed period

1. Inspect the published edition, totals and provider statements as described in [Financial periods](FINANCIAL-PERIODS.md).
2. Set `reviewed_digest` to the full digest from that edition. Supply your account reference and a meaningful review note.

```sh
bin/magento kramkit:profit:jobs --action=close --store=2 --edition=23 \
  --digest="$reviewed_digest" --actor=finance.reviewer --note="January reconciliation reviewed"
```

The worker applies the same source, coverage, date and overlap checks as synchronous approval. Changed source data can cause a close to fail after enqueue. Build or refresh, review the new edition and queue a close with its exact digest. A repeated approval of an already closed edition with its matching digest preserves the original approval.

## Status, cancellation and recovery

- `queued` is waiting for a worker. Equivalent active requests return the same job.
- `running` shows the current attempt and its start time.
- `succeeded` shows the resulting edition ID and finish time.
- `failed` shows a finish time and a failure category. `report_rejected` means the report inputs or preconditions were rejected. `execution_error` means processing failed. `interrupted` means the previous worker stopped before the report and receipt could commit.
- `canceled` is terminal. The `cancel` action applies only to queued jobs.

```sh
bin/magento kramkit:profit:jobs --action=retry --store=2 --id=19
bin/magento kramkit:profit:jobs --action=cancel --store=2 --id=20
```

Check the failure category before retrying. A retry preserves the original inputs and attempt count. The next worker increments the count. Interrupted jobs are marked failed when another worker next selects them. They require an explicit retry. The queue serializes workers through a sales-database lock without an execution timeout. The report changes and successful job receipt commit together. Job output and cron messages contain status and identifiers. Approving account references and notes are stored with the approval.
