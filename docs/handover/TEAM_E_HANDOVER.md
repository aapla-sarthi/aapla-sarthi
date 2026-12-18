# Team E Handover — Distributor Module (`modules/distributors/`)

## Problems Discovered & Resolved
1. **Renewal Revenue Exclusion (`ISS-005`):** `distributor_lib.php` previously excluded all payments whose `registration_id` appeared in `card_renewals`, which hid original first-time registration revenue after a member later renewed. Removed the `card_renewals.registration_id` blanket exclusion so original registrations keep historical revenue while renewal payments remain excluded.
2. **Client Rules Implemented:** First-time direct referral commission only (`10%`), Vendor-registered members excluded from Distributor commission, Aadhaar-only KYC (no PAN) + Bank/UPI payout collection (`storage/private_docs/distributors/`), Direct Vendor Registration (`vendor_register.php`), non-refundable T&Cs, and multilingual EN/HI/MR tutorial widgets (`tutorials.php`, `tutorial_widget.php`).
3. **Central Schema & Header Integration:** Integrated with `database/schema.sql`, `config/auth.php`, `password_resets`, `email_logs`, and Team A's `includes/header.php` (`My Dashboard` + subnav).

## Verification
* `php -l` across `modules/distributors/`: **0 failures**.
* `php modules/distributors/tests/run_tests.php`: **46 passed, 0 failed**.
* `php modules/distributors/tests/main_schema_compat_test.php`: **28 passed, 0 failed** (verified earlier against `MySQL80`).

## Remaining Coordination
* Replace placeholder `'video_url' => ''` entries in `modules/distributors/includes/tutorial_widget.php` once final EN/HI/MR MP4 videos are provided by the client.
