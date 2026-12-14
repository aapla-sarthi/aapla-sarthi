# Member 2 — validation draft

Based on repository snapshot cfaecd355df33a9accdbe0a3a9c79f74ceccdd17. PHP 8.2+, 64-bit runtime. Only new files, no schema or other team edits.

## Contract for review by Member 6

Load shared `config/auth.php` in the controller, enforce POST and shared CSRF verification, get PDO via `get_db_connection()`, then include `validation/validation.php` and call `\AaplaSarthi\Discounts\Validation\validateSubmission($pdo, $input, $goldOnly)`. The last argument must come from server-side business context, never POST. Inputs: `member_code`, `asp_code`, `bill_amount`, `discount_amount`, optional `invoice_number`. Monetary inputs are decimal strings (or whole integers), not floats. Outputs: `ok`, `errors` (field => message), `data` (null or normalized fields, both database IDs, actor ID, schema entry_mode, calculated decimal strings). Never display raw PDO exceptions; controller should handle database failure safely. Controller owns CSRF, transaction boundaries and duplicate prevention. Recheck eligibility inside the final write workflow as needed to prevent races. Escape error text at render time.

Pure functions `calculateDiscount` and `validateInput` can be used independently. Run tests from repo root: `php modules/discounts/tests/member2_validation_test.php` (on XAMPP Mac use `/Applications/XAMPP/xamppfiles/bin/php` instead of `php`). No database required for these tests.

## Pending decisions / integration

- Current `discount_transactions` CHECK prohibits both party IDs in one row; no invoice column, pairing field or independent submission table. Do not insert the validated data directly until Team G/Member 6 resolves this.
- `config/auth.php` login and account eligibility are placeholders. Session-based integration needs real login. No fake login supplied.
- Member eligibility draft requires active member, active paid card with activation reached and expiry not passed, successful linked registration. Confirm whether `approved` member status should qualify and who activates cards. Confirm whether form uses member_code, card_number, or both; draft accepts either and fails on multiple eligible member matches. Confirm Gold-only context and category eligibility. Invoice limit 100 bytes is provisional.
- ASP eligibility draft requires approved and active provider. Signed-in actor additionally needs active user and assigned active role. Both sides' ownership rules are enforced for the actor, not based on posted role or user ID.
- PDO queries not executed in this environment (no MySQL driver/server). Real DB fixtures and end-to-end tests still needed. Unit tests cover pure calculations, malformed inputs and ownership predicate only. No production deployment or commit performed.
- Confirm these interfaces with Members 1, 3 and 6 before merging; Member 3 may want to own the read-only SQL adapters. Do not alter shared files or import SQL until authorised.
