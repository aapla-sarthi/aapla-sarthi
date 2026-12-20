# Member 2 — integration-ready draft handoff

Status: independent validation library tested; not production-ready. This handoff supersedes earlier README advice about use of the legacy `validateSubmission()` entry point. Do not enable a production submission route using that function alone. The latest reviewed snapshots are team-d `cfaecd3`, main `15569bd`, team-g `114cb69`. The team lead's new core workflow was not included in those snapshots. No changes outside `modules/discounts/` are included.

## What is ready for review

* `validation.php`: `calculateDiscount`, `validateInput`, `verifyMember`, `verifyASP`, `ownsSubmission`, `validateSubmission`. The last three database-dependent functions are legacy/provisional and are not verified against a live database.
* `eligibility.php`: `checkMembershipValidity`, `checkCategoryEligibility`, `checkPercentageOffer`, `validateEligibility`. Requires trusted, server-supplied facts; missing facts fail closed. Percentage bounds, inclusive expiry and half-up rounding remain proposed policies.
* `submission_eligibility.php`: `applySubmissionEligibility`, `validateEligibleSubmission`. Proposed online integration entry point (namespace `AaplaSarthi\Discounts\Validation`). Call only from a protected POST controller after shared role and CSRF checks. Member 6 must provide a server-owned resolver callable (signature and output in `MEMBER2_INTEGRATION_README.md` and `MEMBER2_ELIGIBILITY_README.md`). Never pass request-supplied facts or a request-supplied callable. Recheck authoritative state within the final write transaction.

Example proposed signature: `validateEligibleSubmission(PDO $pdo, array $input, callable $resolveFacts): array`. Raw input keys: `member_code`, `asp_code`, `bill_amount`, `discount_amount`, optional `invoice_number`. Return keys: `ok`, `errors`, `data` (null on failure). Database IDs in `data` are service-level values, not a direct insert payload. Member 3/6 own persistence, duplicate prevention and matching. `offer_id` is policy metadata only in the currently reviewed schema.

## Tests

From repository root, using 64-bit PHP 8.2+ CLI (on macOS XAMPP use `/Applications/XAMPP/xamppfiles/bin/php` in place of `php`):

```
for f in validation eligibility submission_eligibility wrapper; do
  php "modules/discounts/tests/member2_${f}_test.php" || break
done
```

Expected: 27, 65, 33 and 17 passes, respectively (142 total). Tests are CLI-only, use synthetic fixtures/test doubles and do not create records, open a database connection or establish real login sessions. Wrapper tests verify orchestration, simulated actor/ownership rejection, bound parameters, and exception handling. Two deliberately triggered errors are logged by the wrapper (RuntimeException and PDOException); they are expected if the tests pass. Verified with PHP 8.4.24 in the review environment; rerun all tests on local XAMPP before commit. PHP syntax compatibility target is 8.2+, not a claim of runtime testing on PHP 8.2.

## Pending before production integration

* Member 6: confirm function contracts, field/error naming, protected controller, eligibility resolver, how policy violations are recorded or rejected, and independent confirmation/matching rules. Review the actual core backend code when shared.
* Team G/B/C and Member 3: approved package-category and offer data retrieval, verified payment/activation/expiry/renewal policy, provider category/offer applicability, actual membership ID/mobile lookup and photograph identity workflow. Current schema lacks complete package/offer records; do not fabricate these facts. Legacy queries need live verification; NULL expiry in the legacy check is not sufficient for the new policy. Confirm exact role and authentication contract. Offline/historical eligibility is explicitly unsupported until requirements and ownership are agreed.
* Test the approved local database and actual login/CSRF workflow, including permissions, valid/invalid memberships, partner status, offer conditions and end-to-end saving/confirmation. No shared schema/config changes in this handoff.

This is suitable for a team-d review commit once local tests pass and the branch and file scope are verified. Do not merge to main or deploy this as a finished discount system. Preserve other team members' files.
