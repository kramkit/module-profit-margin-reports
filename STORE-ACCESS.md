# Admin store access

Magento Admin ACL controls the actions an administrator may perform. The optional deployment-only store grant map additionally limits which store views that administrator may read or modify through this module's Admin pages. Configure it in `app/etc/env.php`, alongside the existing top-level entries:

```php
'kramkit_profit_admin_stores' => [
    42 => [1, 2],
    73 => [2],
    85 => [],
],
```

Use Magento Admin user IDs as keys. Each value is a PHP list of unique positive integer store-view IDs. In this example, user 42 may use stores 1 and 2, user 73 may use store 2, and user 85 has no access. Every other administrator has no report-store access while this map is configured, including users with an unrestricted Magento ACL role. Grant only the store views the person needs. There is no wildcard, implicit administrator exception, website inheritance or access through store ID 0.

Remove the entire `kramkit_profit_admin_stores` key to retain the backward-compatible policy under which authenticated administrators with the relevant Magento ACL permissions may access every existing non-Admin store view. An explicitly configured empty map, `null`, `false`, malformed map or missing user entry does **not** select that policy. These configurations deny access. The configuration is validated as a whole: a malformed user ID, a non-list grant, a string or duplicate store ID, or a reference to a removed store makes the map invalid and denies all Admin report-store access until corrected. Use unquoted integers for the store IDs. Add newly created store views explicitly and remove deleted store IDs from the map.

Deploy the reviewed `env.php` change using the installation's deployment process and refresh Magento configuration as required by that process. Do not edit module source or expose this configuration in cacheable Admin system configuration forms. Keep the file's normal restricted permissions. Existing PHP processes may hold a deployment-configuration snapshot; begin acceptance checks with a fresh request after the deployment/configuration refresh.

## Enforced boundaries

The report, actual-cost, synchronization and financial-period store selectors expose only accessible store views. Omitting `store_id` selects the first accessible view. An explicit invalid or inaccessible selection returns an error without silently switching to another store. Empty strings, arrays, fractional values, leading zeroes, Admin store zero and overflowing integers are rejected. An administrator with no accessible store views receives no financial data.

The same grant check runs before live report CSV export, financial-period CSV export, cost preview, editing a saved cost preview, applying a saved preview, report job submission, and period closure. These checks use the current authenticated user and deployment map, not a store ID trusted from a URL or a preview token. A preview created before a grant is revoked cannot be approved for that store after revocation. Denied export requests return HTTP 403; malformed filters return HTTP 400. Export responses retain private, no-store cache headers. Existing action ACLs, form-key validation, actor-bound previews, revision checks and financial approval checks still apply.

The map governs this module's Admin HTTP workflows. CLI commands and cron jobs run under the installation's trusted operating-system and deployment permissions. This map does not convert those processes into an Admin session or constrain their store scope. The map is not a replacement for Magento account, role or infrastructure controls, and does not change other modules' access policies.

## Verification exercises

Use an isolated Magento installation with two store views, realistic synthetic financial documents in each store, and two separate Admin users. Do not edit a production deployment solely to run these exercises.

1. Leave the map absent. With the required action ACLs, verify both stores are available on Reports, Actual Costs, Synchronization and Financial Periods. Check a report and each CSV export.
2. Configure user A for store 1 and user B for store 2. Sign in separately and verify each page lists only that user's store. Verify an omitted selection chooses that store and reports show only its documents, provider journal entries and snapshots.
3. For user A, open each page with `store_id=2`, then try `store_id=02`, `store_id[]=1`, `store_id=0` and an overflowing integer. Confirm no financial data is shown and no input is silently replaced with store 1. Repeat both export routes: inaccessible store 2 must return 403 with no CSV; malformed IDs must fail without a CSV.
4. Submit valid form-key POSTs directly to cost preview, cost approval and period closure using store 2 as user A. Confirm no preview with store-2 financial data is saved, no cost is posted and no period is closed. Submit a statement comparison for store 2 and confirm no journal comparison is shown.
5. Temporarily allow user A store 2 and create a valid cost preview. Revoke that grant through the deployment process before applying or editing the preview in a fresh request. Confirm approval does not post the cost and the revoked preview is not displayed. Confirm the same restriction for direct snapshot export, report job submission and period closure.
6. Configure an empty map, omit user A, use an explicitly empty user grant, and test a malformed map or removed store reference. Confirm all applicable access fails closed. Restore the reviewed map and verify the intended store's report, preview/approval and exports still work.
7. Remove the entire key and verify the documented compatibility behavior returns. Restore the installation's intended policy and remove the synthetic test data and temporary accounts.

Focused unit coverage is in `Test/Unit/Model/Access/StoreAccessTest.php` and `Test/Unit/Controller/Access/StoreRoutesTest.php`. Run it with the module's existing test bootstrap and the Magento installation's PHPUnit executable. The route tests exercise denial before financial services run; the isolated-installation exercises additionally check Magento request dispatch, DI, session handling, form-key enforcement and rendered selectors.
