# Connecting cost providers

Use this guide after [installing the module](README.md). Start with a single closed day and a known set of documents. Compare against the provider dashboard or statement before enabling unattended posting. The installation starts with all six integrations off. The bundled regression tests use simulated responses. Verify your live accounts separately.

## 1. Choose the evidence

| Provider | What the module reads | Matching and limits |
|---|---|---|
| EasyPost | Production shipments created on the UTC day. [Charged fees](https://docs.easypost.com/docs/fees) in USD include postage and associated insurance. Confirmed postage refunds remove postage. Insurance follows its own refund flag. | Event ID is the shipment ID. Set `reference` or use tracking. Direct carrier billing without a postage fee is skipped. |
| Shippo | [Label transactions](https://docs.goshippo.com/api-reference/transactions/list-all-shipping-labels) created on the UTC day, using API version `2018-02-08`. A successful purchase uses the [selected rate](https://docs.goshippo.com/api-reference/rates/retrieve-a-rate) and its currency. Confirmed refunds set the label cost to zero. | Event ID is the transaction object ID. Set `metadata` or use tracking. [Return labels](https://docs.goshippo.com/shipments/returns) identified by shipment `extra.is_return` require transit, delivery or return evidence before charging. Check later carrier adjustments and surcharges separately. |
| Stripe | The signed `fee` of a [balance transaction](https://docs.stripe.com/api/balance_transactions/object) created on the UTC day. Supports charge, payment, refund and payment refund. Counts completed charges even while their funds are pending. Skips expanded payment or refund sources before they succeed. Converts [minor units](https://docs.stripe.com/currencies) to decimal amounts. | Event ID is the balance transaction ID. Match the source ID or the expanded payment intent on the invoice. Match refunds by refund ID on the credit memo. Standalone fees, payouts and disputes are excluded. |
| PayPal | [Transaction Search](https://developer.paypal.com/docs/api/transaction-search/v1/) by UTC initiation day. For successful seller transactions with an explicit fee, a fee debit increases expense and a credit reduces it. | Match the PayPal transaction ID. Supported [event codes](https://developer.paypal.com/reports/reference/t-codes/) are T0000, T0002, T0003, T0005, T0006, T0007, T0011, T0012 and T0019 for payments and T1107 and T1120 for refunds. Unrelated transfers and separate fee reversals are excluded. |
| Google Ads | Campaign and account day from Google Ads Search. [Cost in micros](https://developers.google.com/google-ads/api/fields/v26/metrics) is divided by 1,000,000. | Event ID is `campaignID:YYYY-MM-DD`. Uses the reporting customer ID and currency. Manager accounts can supply a separate login customer ID. |
| Meta Ads | Campaign-level [Ads Insights](https://developers.facebook.com/docs/graph-api/reference/adaccount/insights/) for one account day using `spend` and `account_currency`. | Event ID is `campaignID:YYYY-MM-DD`. The configured account must match each row. |

Provider totals cover supported records only. A successful empty day supplies no evidence of free shipping, free processing or zero advertising on any invoice. Compare actual billed amounts to the supported data before using the report for financial decisions. Neither advertising adapter sends conversions, customer information or Magento sales data to an ad network.

## 2. Configure a connection

Add the following entry to the existing return array in Magento's protected `app/etc/env.php` through the deployment process. Keep only the connections you need. Replace the example store view ID, accounts, timezones and start dates. Supply the named environment variables through the deployment secret manager for both the CLI and cron worker. Protect the resulting deployment file and any backups, including when Magento rewrites its configuration. Never put secrets in CSV, command arguments, source control or screenshots.

```php
'kramkit_profit_sync' => [
    1 => [
        'easypost' => [
            'enabled' => false, 'automatic' => false, 'start_date' => '2026-12-27',
            'account_id' => 'postal-us', 'api_key' => getenv('PROFIT_EASYPOST_KEY'),
            'allocation' => 'weight',
        ],
        'shippo' => [
            'enabled' => false, 'automatic' => false, 'start_date' => '2026-12-27',
            'account_id' => 'labels-eu', 'api_key' => getenv('PROFIT_SHIPPO_KEY'),
        ],
        'stripe' => [
            'enabled' => false, 'automatic' => false, 'start_date' => '2026-12-27',
            'account_id' => 'acct_example', 'api_key' => getenv('PROFIT_STRIPE_KEY'),
            'lag_days' => 1, 'lookback' => 7, 'matches' => [],
        ],
        'paypal' => [
            'enabled' => false, 'automatic' => false, 'start_date' => '2026-12-27',
            'account_id' => 'merchant-example',
            'client_id' => getenv('PROFIT_PAYPAL_CLIENT'),
            'client_secret' => getenv('PROFIT_PAYPAL_SECRET'),
        ],
        'google_ads' => [
            'enabled' => false, 'automatic' => false, 'start_date' => '2026-12-27',
            'account_id' => '1234567890', 'account_timezone' => 'Europe/Amsterdam',
            'client_id' => getenv('PROFIT_GOOGLE_CLIENT'),
            'client_secret' => getenv('PROFIT_GOOGLE_SECRET'),
            'refresh_token' => getenv('PROFIT_GOOGLE_REFRESH'),
            'developer_token' => getenv('PROFIT_GOOGLE_DEVELOPER'),
            'version' => 'v26', 'ad_rule' => 'hold', 'campaigns' => [],
        ],
        'meta_ads' => [
            'enabled' => false, 'automatic' => false, 'start_date' => '2026-12-27',
            'account_id' => '123456789012345', 'account_timezone' => 'Europe/Amsterdam',
            'access_token' => getenv('PROFIT_META_TOKEN'),
            'version' => 'v27.0', 'ad_rule' => 'hold', 'campaigns' => [],
        ],
    ],
],
```

- Set `enabled` to the boolean `true` on one connection for a CLI preview. Leave `automatic` false. Use live reporting access with the narrowest available privileges. These adapters use production API hosts. No labels are purchased and no payments or refunds are initiated.
- Use the EasyPost production key or a Shippo live token for shipment reads. Prefer a restricted Stripe live key with balance transaction and expanded source read access. For PayPal, enable Transaction Search and use the live application's [OAuth credentials](https://developer.paypal.com/api/rest/authentication/).
- Use a Google Ads developer token and [OAuth refresh credentials](https://developers.google.com/google-ads/api/docs/oauth/single-user-authentication). Add `login_customer_id` as a numeric string for manager access. For Meta, supply a token with `ads_read` and access to the ad account. Rotate tokens before expiry. Check [Google Ads version support](https://developers.google.com/google-ads/api/docs/sunset-dates) and the [Meta changelog](https://developers.facebook.com/docs/graph-api/changelog/) before changing either version.
- Each provider accepts one dedicated account per store view. For ads, use the actual account ID as a string of digits without hyphens or the `act_` prefix. Verify the account timezone independently and set `account_timezone` to that exact Magento store timezone. Other providers use a merchant-supplied stable account identifier with 1–64 letters, digits, periods, underscores or hyphens. Confirm which account owns the key before use. The first successful apply binds that provider and account to this store view, even for an empty day. Keep the ID unchanged when rotating credentials. Shared provider accounts spanning store views are unsupported.

### Compare a live API day without writing costs

Export one closed day of supported transactions from the provider. Prepare the [four-column CSV](examples/transactions.csv) described in section 6. Supply 1 to 500 records for one provider and one day per file. Keep account files outside Magento's public directory. A day with no events cannot demonstrate a live transaction match.

```sh
php bin/magento kramkit:profit:check-api --store=1 --provider=stripe --file=/private/stripe.csv
```

Repeat with the corresponding file for each connection. The command derives the day from the file, verifies the configured delay and account binding, and fetches the provider under the normal synchronization lock. It checks each provider ID, currency and amount at six decimal places before rounding. It does not call the document resolver, write a synchronization checkpoint, import costs or record an approval. It makes real reporting requests and can consume provider quota.

Exit code 0 means a nonempty exact match. Code 3 identifies discrepancies by CSV row number, counting the header as row 1, and reports how many additional API events lack a statement row. Code 2 means invalid input. Code 1 means the read failed. Output includes the file SHA-256 and counts, without financial amounts, event IDs or credentials. Protect the report as financial evidence. Independently confirm that the file and API credentials belong to the intended merchant. A match covers only supported events. Continue with the preview below to verify Magento document allocation, then use the separate journal verification for closing.

## 3. Preview, apply and review

Use a closed day and the provider key shown in the configuration. Run these commands separately and inspect each result.

```sh
php bin/magento kramkit:profit:sync --store=1 --provider=stripe --day=2026-12-27
php bin/magento kramkit:profit:sync --store=1 --provider=stripe --day=2026-12-27 --apply
php bin/magento kramkit:profit:sync --store=1 --provider=stripe --day=2026-12-27 --status
php bin/magento kramkit:profit:sync --store=1 --provider=stripe --status
```

The first command fetches data and shows the proposed result without saving anything. Apply fetches the source again and commits matched events plus evidence for held items. Compare the saved totals after applying. Status reads local evidence even if the connection has since been disabled. Without a day it shows the latest 30 recorded days. JSON exit codes are 0 for a completed run or status query, 3 for a preview or apply with held items, 1 for failure and 2 for invalid command usage.

In **Reports → Sales → Cost Synchronization**, select a store, provider and day. A trusted role needs **View costs and profit for permitted store views** and **View cost synchronization evidence**. The page is read-only. The report's **Review API costs** link opens the latest unresolved day when available. Warnings cover the whole store because an expense may affect a different document date.

Read each currency independently. **Observed** includes the provider amount to six places. **Posted** is the amount currently assigned to documents, rounded per event to four places with half ties away from zero. **Variance** is observed minus posted and can include rounding. For example, a €3 matched fee and an unmatched €1.80 fee show €4.80 observed, €3 posted, €1.80 variance and one held event. Check the held count even when the variance is zero. An unresolved refresh retains previous postings. A missing event retains its last observed amount and is flagged for review.

## 4. Resolve matches and advertising rules

- Shipping uses an exact tracking number on the Magento shipment or a structured reference such as `order:00000123`, `shipment:00000456`, `invoice:INV-123` or `creditmemo:CM-456`. A structured reference takes precedence. Use a credit memo for return freight. Payment identifiers match the financial document's transaction ID exactly. Multiple matches, unmatched IDs and historical base currency conflicts are held. No exchange rates are inferred.
- To resolve a known exception, add `'matches' => ['txn_example' => 'INV-123']` to the relevant connection. Use the provider event ID shown in the journal and the displayed Magento document number as a string. This overrides the normal lookup for the entire event. The eligible type, store, payment state and currency still have to match.
- Advertising defaults to `'ad_rule' => 'hold'`. For selected campaigns add `'campaigns' => ['1234' => 'coupon:SPRING', '5678' => 'store']`. The first uses only orders with that exact coupon code. The second uses all eligible store invoices. Set `ad_rule` to `store` for a store-wide default, with individual exceptions set to `hold`. An explicit event match always takes priority.
- A rule apportions actual daily spend by positive net merchandise sales on paid invoices created that local day. This is a merchant allocation, with no claim that an ad caused a particular order. No eligible sales or a currency conflict leaves the campaign on hold. For example, €12 across €100 and €60 sales gives €7.50 and €4.50. A replay that narrows the rule to just the second invoice reverses the first share and assigns €12 to the second.
- Within a document, `allocation` selects `sales` (default), `qty` or `weight`. The [report guide](README.md) explains residual allocation. Return freight supplies no evidence of recovered stock. Enter recovered units separately.
- Manual and API entries cannot both cover the same document and category. Check older CSV sources before migration. Void a superseded manual charge using its original reference and a higher revision, then replay the provider day. Reserve `api.` for synchronization. You can still void older manual entries with this prefix. A synchronized entry can only be revised by its connection. Avoid connecting two sources for the same economic charge. Different provider IDs are independent.
- Re-run preview and apply for the original **provider day** after changing a match or rule. An unchanged replay adds no expense. A correction creates a new revision and voids obsolete shares together. Review contribution on the **sales document date**. Disabling a connection preserves its posted history.

## 5. Schedule and monitor

After checking independent statements, set `automatic` to boolean `true` and choose a valid inclusive `start_date` from 2000-01-01 onward. Ensure Magento cron processes the default group. Job `kramkit_profit_sync` runs at minute 17 of each hour. Set `lag_days` to 1–30 (default 1 for yesterday) and `lookback` to 1–31 (default 7). Use integers. Allow enough time for payment availability, return scans and corrections. Replay older days manually when needed.

Each invocation selects at most three days per connection. Newest missing days come first, then recent days due for a daily refresh, then failures ordered by last attempt. A failed request stops that connection for this run. Other connections can continue. Monitor Magento cron logs as well as the journal. Configuration or lock failures can occur before a daily record is written.

A failed fetch or invalid snapshot cannot commit a partial day. A failed refresh preserves earlier totals. Check account permissions, token expiry, API versions and limits, then retry the same day. The module restricts requests to built-in HTTPS endpoints, disables redirects and limits each response to 4 MiB. It stores normalized evidence and document assignments. Raw provider responses and credentials are excluded from the ledger and journal. Restrict access to those tables, deployment configuration, logs and CLI output.

A provider day is limited to 20 pages and 500 eligible events. Shippo also has a 100-request limit including rate and shipment lookups, so the effective label count can be lower. One event allows 500 document postings, including retired shares, and the day allows 5,000. For a larger source, leave automation disabled and use a reconciled [manual import](README.md) for documents without overlapping API costs.

## 6. Reconcile an independent statement

Prepare a narrow export from the provider for the same account. Use the supported costs in section 1 and the original currency. Use UTC for shipping and payment events and the reporting account calendar for advertising. A bank payout can include sales proceeds, reserves, disputes and fees from several days. Use the fee or cost component for the comparable events. Keep unsupported fees and subsequent carrier adjustments in a separate control.

1. Open **Reports → Sales → Cost Synchronization** with both profit report and synchronization evidence permissions. Choose the store and provider and click **Show results**.
2. Expand **Compare a provider statement**. Paste the header and rows from a [daily statement](examples/statement.csv) or a [transaction statement](examples/transactions.csv). Submit **Compare statement**. The form checks every pasted date, independently of the single day selected for event inspection. Comparison reads the saved journal and returns the result without saving a close.
3. Review each difference. Select a date to inspect the journal. A matching statement cannot clear a failed refresh or held item. Correct the underlying match or source, replay the day through the normal process and compare again. Keep an independent copy of the original statement.

For automation, run the same check with a private local file. The provider values are `easypost`, `shippo`, `stripe`, `paypal`, `google_ads` and `meta_ads`.

```sh
php bin/magento kramkit:profit:statement --store=1 --provider=stripe --file=/private/statement.csv
php bin/magento kramkit:profit:statement --store=1 --provider=stripe --file=/private/transactions.csv
```

- Daily mode uses `day,currency,amount` and one signed total per date and currency. For each supplied date it compares the union of statement and journal currencies. Missing amounts stay unknown, including beside an explicit zero. Limits are 31 dates, 500 rows and 64 KiB.
- Transaction mode adds `external_id` to that header and uses one row per provider event. Copy IDs verbatim, including case and any leading zeros. Valid IDs contain 1 to 180 letters, digits, hyphens, underscores, periods or colons. For Ads, use the journal's campaign-day ID in `campaign_id:YYYY-MM-DD` form. Duplicate IDs anywhere in the CSV are invalid. A saved event on a submitted date that is absent from the CSV needs review. An ID found on a different saved date shows both dates. Two differences that offset in the daily total still show up on their individual events.
- Use YYYY-MM-DD dates and uppercase three-letter currency codes. Enter signed decimals with up to 15 integer and 6 fractional digits. Enter positive expenses and negative credits without currency symbols or thousands separators. Only submitted dates are compared. Check the date coverage independently.
- Both modes return statement minus observed, observed minus posted and statement minus posted at six decimals where comparable amounts are available. The journal stores posted costs at four decimals. A one-millionth difference is visible. Transaction results show at most ten document targets per event, along with the total target count. Open a day to inspect its full journal. A missing, incomplete or failed checkpoint, a held event or an unresolved document match always needs review in transaction mode. A failed check can retain earlier evidence.
- Admin transaction comparison accepts 31 dates, 500 rows, 64 KiB and up to 1,000 relevant saved events. CLI transaction comparison accepts 31 dates, 5,000 rows, 2 MiB and up to 10,000 relevant saved events. Both reject saved target JSON over 64 KiB for one event or 2 MiB in total. Split large comparisons by date.
- Transaction checks also reconcile the observed and posted amounts against checkpoint totals and the underlying document shares. To record a successful comparison for closing, use the separate [financial period verification command](FINANCIAL-PERIODS.md).
- Transaction JSON includes `mode: "transactions"` and the fingerprint of the saved evidence for each submitted day. The fingerprint covers the store, provider, historical account binding, checkpoint state, currency totals, and all event IDs, amounts, rules, reasons and targets. The result omits the account binding. Rechecking unchanged evidence returns the same fingerprint.
- Exit 0 means every supplied date matched a completed journal day with no held events. Exit 3 means review, 2 means invalid input and 1 means an operational failure. Comparison verifies saved API evidence. Reconcile bank deposits and off-ledger changes separately.
