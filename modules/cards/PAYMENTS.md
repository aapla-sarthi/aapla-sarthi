# Member 3 · Payments, activation and renewal

Use the team-b branch with the shared database schema and Member 2's registration and dashboard files. Existing hooks already point to payment.php and renew.php.

## Set up on XAMPP or cPanel

1. Enable PHP 8.2+ with cURL, PDO MySQL and the project's existing extensions. Configure the shared database as usual. Align MySQL session time with the application time zone (normally Asia/Kolkata).
2. In the local untracked root .env or server environment, set the following values. Use a dedicated Razorpay test account or test mode first. Keep live and test databases separate. Never commit keys.

   ```dotenv
   RAZORPAY_KEY_ID=your_test_key_id
   RAZORPAY_KEY_SECRET=your_test_key_secret
   RAZORPAY_WEBHOOK_SECRET=your_separate_webhook_secret
   ```

   Local browser checkout needs only RAZORPAY_KEY_ID and RAZORPAY_KEY_SECRET. Leave RAZORPAY_WEBHOOK_SECRET empty until a real webhook is configured. Without it, webhook requests fail closed and browser abandonment after a debit requires manual reconciliation.

3. Enable automatic capture. In Razorpay configure the payment.captured webhook to send to the public HTTPS URL of modules/cards/verify_payment.php. Use the same webhook secret as above. The browser also sends a signed checkout result to this route. Both paths fetch the payment from Razorpay. A localhost-only server cannot receive remote webhooks. Check gateway delivery failures and reconcile pending orders before requesting any repeat payment.
4. Use cPanel cron or Windows Task Scheduler every minute for the CLI command below. Set the full paths for your server. Dashboard visits also refresh that member's cards.

   ```text
   C:\xampp\php\php.exe C:\xampp\htdocs\aapla-sarthi\modules\cards\update_card_status.php
   ```

## Acceptance checks

- Register a Health or Gold card. If checkout is interrupted, sign in with the original credentials and choose Check Payment Status. An eligible pending applicant gets a restricted 30-minute session. Continue only after the server checks the existing order. If verification is pending, wait and check again. Account approval remains separate. Approved members can resume through Complete Payment.
- Complete a test payment and confirm a verified payment, successful registration and inactive card. Confirm activation 30 days after verification and expiry one calendar year minus one day after activation. The vendor and distributor receive pending ledger credits of ₹24 and ₹12 for Health or ₹40 and ₹20 for Gold when linked. These are ledger entries awaiting payout.
- Close checkout without paying. No activation or commission should be recorded. Resume to reuse the pending order. A failed attempt leaves the order available for retry.
- Test a card within 30 days of expiry and an expired card. Renewals use the original tier fee and start the next inclusive year on the later of today and the day after expiry. Only initial registrations earn commission. Renewal clears the cached PDF reference so the next download can reflect the new expiry.
- Confirm that the dashboard and webhook together record only one payment and one set of credits. Before launch run an actual test-mode checkout and check webhook delivery in the Razorpay dashboard.

## Automated local checks

Keep `cards_test` as the local commission baseline. With its schema already installed and backed up, run `php modules/cards/tests/seed_commissions.php --apply=cards_test` from the repository root. This CLI targets 127.0.0.1 port 3306 only. It checks both membership rules before inserting missing rows. A conflicting rate, disabled baseline or overlapping active period requires review. Repeating a clean seed writes nothing.

For settlement tests use a separate empty numbered database on 127.0.0.1 as shown below. Import the schema first. The shared seed is optional for the commission suite. Both paths initialize the two membership rules before the first order. The suite adds test members, changes synthetic rates and creates simulated payments. It does not clear the tables. Use a fresh disposable database for each run. Set TEST_PORT, TEST_USER and TEST_PASSWORD for the local test account.

## File map and transaction boundaries

- Updated `process_registration.php` grants a 30-minute session handoff for one new registration and card. Updated `dashboard.php` refreshes card state, hides unpaid trigger dates and limits payment, renewal and download actions.
- New `payment.php` and `renew.php` share `includes/checkout.php`. The first GET displays the quote. CSRF-protected POST locks the card, checks owner, tier, registration and amount, and creates or reuses a pending order. Checkout opens automatically. If the browser blocks it, select Pay Now. Closing Checkout leaves that order available. Check the PHP terminal for [Cards Checkout], [Cards Verification] and [Razorpay] messages. HTTP 401 indicates authentication failure, 403 indicates permission issues, 429 indicates throttling, and HTTP 0 indicates transport failure. Check cURL 6 for DNS, 28 for timeout and 60 for certificate verification.
- New `includes/razorpay.php` handles HTTPS, HMAC and capture event parsing. New `verify_payment.php` verifies the session order and signed browser result or the raw signed webhook. Both re-fetch the payment. A capture must match the stored order, transaction, INR fee, method and zero-refund requirements.
- New `includes/card_payments.php` locks the payment and card. One transaction updates payments, member_cards and member_registrations and writes either commission_ledger or card_renewals. Duplicate verified callbacks return without another update. The unique transaction ID and trigger-generated commission key provide additional checks. Commission recipients come from the paid registration (`member_registrations.vendor_id` and `member_registrations.distributor_id`). A NULL referral stays NULL even if the member profile has an older referral. Missing recipients earn nothing. This protects replays through this handler. Do not invoke a second registration-based commission writer for the same payment. Use the active member registration percentage for each role on the payment date. The central resolver falls back to the configured defaults when no active rule is available. Convert percent to basis points and round half up to a paisa once. For example, 20% of INR 299 is 5980 paise (INR 59.80). Store the effective rate and rule ID with the payment-sourced credit.
- Signed refund events update the payment total from completed refund rows only. Duplicate IDs cannot change the payment or amount. Conflicting IDs, inconsistent history and excess totals require reconciliation. No automatic ledger reversal or payout recovery is performed. Hold affected payouts for finance review.
- New `update_card_status.php` handles CLI refresh. The registration trigger supplies a provisional date even for unpaid cards. Verification replaces it using payment time. Expiry is inclusive through the end of the stored date in Asia/Kolkata. Renewal opens 30 days before expiry, takes effect immediately and preserves the verification token.
- New `tests/payments.php` covers simulated capture, signed events, timeouts, rollback, expiry and referrals. Run `tests/recovery.php` instead of `tests/payments.php` on a fresh disposable database to include the payment suite plus recovery cases.

## Windows and hosting

Start Apache and MySQL in XAMPP. Serve the repository under htdocs or map a virtual host to the checkout. Enable curl, pdo_mysql, mbstring, fileinfo and openssl in the PHP configuration used by Apache and CLI. Set DB_HOST, DB_PORT, DB_NAME, DB_USERNAME, DB_PASSWORD and APP_TIMEZONE in the environment used by Team G. Use Asia/Kolkata. Import the central schema and seed only into a fresh isolated installation. Restart Apache after environment changes.

In Windows Task Scheduler create a daily trigger repeating every minute indefinitely. Set the program to C:\xampp\php\php.exe and the argument to the quoted absolute path of update_card_status.php. Select the option to skip a launch if already running. Run once manually and check the last result and logs. For a local interactive task use php-win.exe to avoid a console window. Select the signed-in user and limited privileges. The task runs while that user is signed in. Keep MySQL running. A persistent hosting schedule is needed when the workstation is off.

In cPanel Cron Jobs select once per minute. Substitute the hosting account and PHP 8.2+ CLI paths in this example. Retain cron errors for review.

```text
* * * * * /usr/local/bin/php /home/ACCOUNT/public_html/modules/cards/update_card_status.php
```

For repeated tests use a new empty database such as cards_test_2 and set TEST_DB to that same name. Replace both CREATE DATABASE and USE targets in the schema import stream and the USE target in the seed stream. Verify the destination before importing. Use a test-only account. Run from PowerShell at repository root.

```powershell
$env:TEST_DB = 'cards_test_2'
& 'C:\xampp\php\php.exe' modules/cards/tests/payments.php
```

## Reproducing the referral and renewal checks

1. Use a separate test database with the seed roles. Create an approved, active distributor and an approved, active vendor whose distributor_id points to that distributor.
2. Use the registration's referral IDs. With the current Gold baseline expect 29900 paise and INR 299.00. Use simulated captures for regression tests.
3. At the baseline rates Team B records INR 59.80 and INR 29.90 against the initial payment. Verify unchanged counts after signed replays. INR 200 Gold and INR 120 Health are legacy fixtures. Confirm linked distributor eligibility and a single commission writer with Finance before releasing payouts.
4. A pre-existing registration award now stops settlement for reconciliation. Check gateway capture and the ledger before retrying. Do not ask the member to pay again. A separate writer running after Team B can still duplicate a credit.
5. In disposable fixtures only, move activation into the past, run the CLI job and confirm activation. Test renewal exactly 30 days before expiry and one day after expiry. Verify one successful history record per order, synchronized expiry dates, and no renewal credits.
6. The CLI suite simulates both checkout-first and webhook-first delivery. For an authorized external test, check the webhook response and verify successful settlement in the database. An ignored event alone does not confirm settlement.

## Troubleshooting and release checks

- A 403 on submission requires a fresh form and valid session. A 409 can mean a closed renewal window, blocked card, expired handoff or unconfirmed capture. Check the order before retrying.
- On 503 check the PHP log, both API variables (and the separate secret for webhook requests), database access, cURL and CA certificates. Keep TLS verification enabled. For a debit without confirmation, compare the order and payment IDs with Razorpay and arrange redelivery of the captured event. Never manually mark a payment verified.
- Check the Razorpay test dashboard for webhook delivery and repeat a captured event. Close the browser before the callback in another test. Verify exactly one ledger entry per linked role and no duplicate renewal. Test failed payment, cancellation, pending approval, logout and mobile rendering.
- Member 2 owns registration and login. Member 4 owns PDF, QR and awareness email. Active members can print the HTML card or download the generated PDF. Team G must provide deployment configuration, enabled schema triggers, scheduled execution and log monitoring. The paid date migration below changes data only. Teams E and F handle payouts.
- Before launch verify real test-mode orders and webhook retries on public HTTPS, isolate production keys and data, and agree on refund and reconciliation procedures. Later refunds are outside capture handling.

See [Standard Checkout](https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/integration-steps/) and [webhook validation](https://razorpay.com/docs/webhooks/validate-test/).

## Automatic paid membership dates

Successful registration uses the verified initial payment timestamp. Migration requires one unambiguous initial payment matching the registration amount. The application stores that timestamp in both registration fields. Original insertion times remain in created_at. Activation begins at 00:00 local time 30 calendar days later. Expiry includes the entire day before the anniversary. A 29 February anniversary clamps to 28 February in a non-leap year before subtraction. E.g. 15-12-2026 gives 14-01-2027 through 13-01-2028. Upcoming Activation maps to inactive. Suspensions and cancellations take precedence.

Use the CLI migration once per database after deployment. Back up first and pause registration, renewal and scheduler writes during the migration. Preview lists original and proposed dates. Apply recalculates inside a transaction. A second preview should show zero changes. Resolve REVIEW rows separately using payment records. Exit code 2 indicates rows needing review, including after an apply that committed other rows. Do not rerun captured payments.

The migration keeps payment, commission and renewal history intact. It replays successful renewals in order. A new term starts on the later of the day after expiry and renewal day. Original activation stays visible, while a lapse restarts the displayed validity period. Prior manual date overrides are replaced. Changed cards lose their cached PDF reference. Reissue old prints and PDFs. The generated member view supports browser Save as PDF and physical printing. The download handler and paid PDF template use the same date helpers. Review conflicting renewal histories before applying. No free registration or QR handler was replaced.

## Webhook deployment and handoff

1. Use separate Razorpay Test and Live configurations, endpoints and databases. Set APP_URL to the application HTTPS base URL, APP_TIMEZONE to Asia/Kolkata and SESSION_SECURE_COOKIE to true on HTTPS. Supply credentials using private server settings. Keep environment files, logs, backups and test output outside the public site and Git. Enable GD for PNG photographs and QR embedding. Check that the CLI and web PHP installations have the required extensions and trusted CA certificates.
2. In the [Razorpay Dashboard](https://razorpay.com/docs/webhooks/setup-edit-payments/), select the intended mode, open Accounts & Settings → Website and app settings → Webhooks → Add New Webhook. Enter `https://<your-host>/modules/cards/verify_payment.php`, configure a separate random secret matching RAZORPAY_WEBHOOK_SECRET, and enable only `payment.captured`. Configure a failure alert address and automatic capture.
3. Preserve the original POST body and X-Razorpay-Signature header through the proxy. The application also accepts session-bound checkout results on this path. An optional local test tunnel must point only to a separately prepared webhook-only listener. The listener is not shipped with the application. Never publish the development site or database. Disable the temporary dashboard webhook before closing its tunnel.
4. Confirm a Test Mode capture in both the Razorpay delivery history and server logs. Expect HTTP 204, one verified payment matching the order ID, transaction ID, amount and currency, and at most one pending credit per linked recipient. Unrelated signed events also return 204. Compare the gateway and ledger even when the HTTP status looks correct. Never log request bodies, keys, signatures, or member details.
5. Check both delivery orders. With checkout first, the later webhook should leave the existing settlement unchanged. With the browser closed before callback, the webhook should settle the pending order. Test redelivery against a disposable order. A renewal must add one renewal entry and no referral credits.
6. Monitor delivery timeouts. Razorpay expects a 2xx response within five seconds. This endpoint performs a synchronous lookup whose cURL timeout is 12 seconds, so slow requests can trigger retries. Investigate non-2xx responses or missing captures, check the gateway payment before retrying, and use redelivery after resolving the failure. Confirm that the webhook is still enabled. See [delivery settings](https://razorpay.com/docs/webhooks/setup-edit-payments/) and [signature verification](https://razorpay.com/docs/webhooks/validate-test/).

## Activation and migration checks

- Schedule only `modules/cards/update_card_status.php` every minute. Use one scheduler per database. Confirm the CLI reads the intended database settings and time zone. Check the last run, next run and exit code (0 for success). On a disposable database, confirm activation at local midnight, validity through the expiry date, and expiry the following day. Blocked, cancelled, unpaid and free cards must remain unchanged.
- For an unmigrated database, run `php modules/cards/migrate_paid_dates.php --preview` on an isolated restore first. Resolve all REVIEW rows, including missing, duplicate, refunded or mismatched initial payments and conflicting renewal history. Verify a full backup by restoring it. Pause application, webhook and scheduler writes for the approved maintenance window, then repeat the preview on the intended target.
- Only after approval and a matching preview, use `php modules/cards/migrate_paid_dates.php --apply=<confirmed_database_name>`. Check that a second preview reports zero changes and zero review rows. Compare payments, commissions, renewals and membership dates against the backup before resuming service. Reconcile pending gateway deliveries. Never schedule this migration or repeat it on an already migrated database.
