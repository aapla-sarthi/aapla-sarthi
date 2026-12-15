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

- Register a Health or Gold card. The same browser has 30 minutes to open checkout for that registration. Account approval remains separate. Approved members can resume through Complete Payment.
- Complete a test payment and confirm a verified payment, successful registration and inactive card. Confirm activation 30 days after verification and expiry one calendar year minus one day after activation. The vendor and distributor receive pending ledger credits of ₹24 and ₹12 for Health or ₹40 and ₹20 for Gold when linked. These are ledger entries awaiting payout.
- Close checkout without paying. No activation or commission should be recorded. Resume to reuse the pending order. A failed attempt leaves the order available for retry.
- Test a card within 30 days of expiry and an expired card. Renewals use the original tier fee and start the next inclusive year on the later of today and the day after expiry. Only initial registrations earn commission. Renewal clears the cached PDF reference so the next download can reflect the new expiry.
- Confirm that the dashboard and webhook together record only one payment and one set of credits. Before launch run an actual test-mode checkout and check webhook delivery in the Razorpay dashboard.

## Automated local checks

Use an empty disposable database named cards_test on 127.0.0.1. In a temporary copy of the shared schema replace the database name aapla_sarthi with cards_test before importing. Never run the fixtures on production. Set TEST_PORT, TEST_USER and TEST_PASSWORD as needed (defaults 3306, root and empty). From project root run `php modules/cards/tests/payments.php`. Recreate the empty test database before each run. The suite uses simulated gateway data and real MariaDB/MySQL transactions. It never charges a card.

## File map and transaction boundaries

- Updated `process_registration.php` grants a 30-minute session handoff for one new registration and card. Updated `dashboard.php` refreshes card state, hides unpaid trigger dates and limits payment, renewal and download actions.
- New `payment.php` and `renew.php` share `includes/checkout.php`. The first GET displays the quote. CSRF-protected POST locks the card, checks owner, tier, registration and amount, and creates or reuses a pending order. Checkout opens automatically. If the browser blocks it, select Pay Now. Closing Checkout leaves that order available. Check the PHP terminal for [Cards Checkout], [Cards Verification] and [Razorpay] messages. HTTP 401 indicates authentication failure, 403 indicates permission issues, 429 indicates throttling, and HTTP 0 indicates transport failure. Check cURL 6 for DNS, 28 for timeout and 60 for certificate verification.
- New `includes/razorpay.php` handles HTTPS, HMAC and capture event parsing. New `verify_payment.php` verifies the session order and signed browser result or the raw signed webhook. Both re-fetch the payment. A capture must match the stored order, transaction, INR fee, method and zero-refund requirements.
- New `includes/card_payments.php` locks the payment and card. One transaction updates payments, member_cards and member_registrations and writes either commission_ledger or card_renewals. Duplicate verified callbacks return without another update. The unique transaction ID and trigger-generated commission key provide additional checks. Commission recipients come from members.vendor_id and members.distributor_id. Missing recipients earn nothing. With both linked, Health retains INR 84 and Gold INR 140 before gateway costs.
- New `update_card_status.php` handles CLI refresh. The registration trigger supplies a provisional date even for unpaid cards. Verification replaces it using payment time. Expiry is inclusive through the end of the stored date in Asia/Kolkata. Renewal opens 30 days before expiry, takes effect immediately and preserves the verification token.
- New `tests/payments.php` covers simulated capture, signed events, timeouts, rollback, expiry and referrals. This guide is `PAYMENTS.md`.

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
2. Register a new Gold member with that vendor code. Confirm both IDs on the member and registration before paying. Use Razorpay Test Mode only. Confirm the order is 20000 paise and the database amount is 200.00 INR.
3. After capture, check for two pending credits linked by source_payment_id, INR 40 for the vendor and INR 20 for the distributor. For Health expect INR 24 and INR 12. Replaying the signed event must leave these amounts and row counts unchanged.
4. In disposable fixtures only, move activation into the past, run the CLI job and confirm activation. Test renewal exactly 30 days before expiry and one day after expiry. Verify one successful history record per order, synchronized expiry dates, and no renewal credits.
5. The CLI suite simulates both checkout-first and webhook-first delivery. To test real delivery, configure the public test endpoint and matching secret, verify HTTP 204 in the Razorpay dashboard and check that the local payment is successful and verified. HTTP 204 alone can also mean an unrelated event was ignored.

## Troubleshooting and release checks

- A 403 on submission requires a fresh form and valid session. A 409 can mean a closed renewal window, blocked card, expired handoff or unconfirmed capture. Check the order before retrying.
- On 503 check the PHP log, both API variables (and the separate secret for webhook requests), database access, cURL and CA certificates. Keep TLS verification enabled. For a debit without confirmation, compare the order and payment IDs with Razorpay and arrange redelivery of the captured event. Never manually mark a payment verified.
- Check the Razorpay test dashboard for webhook delivery and repeat a captured event. Close the browser before the callback in another test. Verify exactly one ledger entry per linked role and no duplicate renewal. Test failed payment, cancellation, pending approval, logout and mobile rendering.
- Member 2 owns registration and login. Member 4 owns PDF, QR and awareness email. Active members can print the HTML card or download the generated PDF. Team G must provide deployment configuration, enabled schema triggers, scheduled execution and log monitoring. The paid date migration below changes data only. Teams E and F handle payouts.
- Before launch verify real test-mode orders and webhook retries on public HTTPS, isolate production keys and data, and agree on refund and reconciliation procedures. Later refunds are outside capture handling.

See [Standard Checkout](https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/integration-steps/) and [webhook validation](https://razorpay.com/docs/webhooks/validate-test/).

## Automatic paid membership dates

Successful registration is the first verified registration payment timestamp. The application stores that timestamp in both registration fields. Original insertion times remain in created_at. Activation begins at 00:00 local time 30 calendar days later. Expiry includes the entire day before the anniversary. A 29 February anniversary clamps to 28 February in a non-leap year before subtraction. E.g. 15-12-2026 gives 14-01-2027 through 13-01-2028. Upcoming Activation maps to inactive. Suspensions and cancellations take precedence.

Use the CLI migration once per database after deployment. Back up first and pause registration, renewal and scheduler writes during the migration. Preview lists original and proposed dates. Apply recalculates inside a transaction. A second preview should show zero changes. Resolve REVIEW rows separately using payment records. Exit code 2 indicates rows needing review, including after an apply that committed other rows. Do not rerun captured payments.

The migration keeps payment, commission and renewal history intact. It replays successful renewals in order. A new term starts on the later of the day after expiry and renewal day. Original activation stays visible, while a lapse restarts the displayed validity period. Prior manual date overrides are replaced. Changed cards lose their cached PDF reference. Reissue old prints and PDFs. The generated member view supports browser Save as PDF and physical printing. The download handler and paid PDF template use the same date helpers. Review conflicting renewal histories before applying. No free registration or QR handler was replaced.
