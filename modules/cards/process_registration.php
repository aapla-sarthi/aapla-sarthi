<?php
/**
 * Aapla Sarthi - Paid Discount Card Registration Processor (Team B)
 *
 * Validates CSRF, form inputs, optional vendor_code, and photo upload, then
 * creates/links user, assigns 'member' role, creates member, registration,
 * and pending H/G card inside a single PDO transaction before redirecting to
 * Team B Member 3's payment handoff URL.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/plans.php';
require_once __DIR__ . '/includes/card_hooks.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    cards_redirect('register.php');
}

require_valid_csrf();

$cleanText = static function (mixed $val): string {
    if (!is_string($val) && !is_numeric($val)) {
        return '';
    }
    $str = str_replace("\0", '', trim((string) $val));
    return preg_replace('/\s+/u', ' ', $str) ?? $str;
};

$rawPlanKey      = strtolower($cleanText($_POST['plan_key'] ?? ''));
$rawCardType     = strtolower($cleanText($_POST['card_type'] ?? ''));
$defaultPlans    = cards_default_plans();
$isDiagnostic    = ($rawPlanKey === 'diagnostic' || $rawCardType === 'diagnostic');

if ($isDiagnostic) {
    $planKey  = 'diagnostic';
    $cardType = 'diagnostic';
} elseif ($rawPlanKey !== '') {
    $planKey  = $rawPlanKey;
    $cardType = isset($defaultPlans[$planKey]) ? (string) $defaultPlans[$planKey]['card_type'] : ($rawCardType !== '' ? $rawCardType : 'health');
} elseif ($rawCardType === 'gold') {
    $planKey  = 'gold';
    $cardType = 'gold';
} elseif ($rawCardType === 'health') {
    $planKey  = 'basic_health';
    $cardType = 'health';
} else {
    $planKey  = '';
    $cardType = $rawCardType;
}
$fullName        = $cleanText($_POST['full_name'] ?? '');
$dob             = $cleanText($_POST['date_of_birth'] ?? '');
$gender          = strtolower($cleanText($_POST['gender'] ?? ''));
$mobile          = preg_replace('/\D+/', '', $cleanText($_POST['mobile'] ?? '')) ?? '';
$alternateMobile = preg_replace('/\D+/', '', $cleanText($_POST['alternate_mobile'] ?? '')) ?? '';
$email            = $cleanText($_POST['email'] ?? '');
$registrationMode = strtolower($cleanText($_POST['registration_mode'] ?? ''));
$vendorCode       = strtoupper($cleanText($_POST['vendor_code'] ?? ''));
if ($registrationMode === 'self') {
    $vendorCode = '';
}
$paymentOption = strtolower($cleanText($_POST['payment_option'] ?? ''));
$address         = $cleanText($_POST['address'] ?? '');
$landmark        = $cleanText($_POST['landmark'] ?? '');
$district        = $cleanText($_POST['district'] ?? '');
$districtCode    = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cleanText($_POST['district_code'] ?? '')) ?? '');
$pincode         = preg_replace('/\D+/', '', $cleanText($_POST['pincode'] ?? '')) ?? '';
// Accept the earlier vendor form as well as the explicit method selector.
$legacyMethod = match ($paymentOption) {
    'cash' => 'cash_vendor', 'online' => 'online', default => '',
};
$paymentMethod = strtolower($cleanText($_POST['payment_method'] ?? $legacyMethod));
$termsAccepted   = !empty($_POST['terms_accepted']);

$isLoggedInMember = is_logged_in() && current_user_role() === 'member';
$password         = (string) ($_POST['password'] ?? '');
$passwordConfirm  = (string) ($_POST['password_confirm'] ?? '');

$oldInput = [
    'plan_key'         => $planKey,
    'card_type'        => $cardType,
    'full_name'        => $fullName,
    'date_of_birth'    => $dob,
    'gender'           => $gender,
    'mobile'           => $mobile,
    'alternate_mobile' => $alternateMobile,
    'email'             => $email,
    'registration_mode' => $registrationMode,
    'vendor_code'       => $vendorCode,
    'payment_option'    => $paymentOption,
    'address'          => $address,
    'landmark'         => $landmark,
    'district'         => $district,
    'district_code'    => $districtCode,
    'pincode'          => $pincode,
    'payment_method'   => $paymentMethod,
    'terms_accepted'   => $termsAccepted ? '1' : '',
];

$errors = [];

if (!$isDiagnostic && !array_key_exists($planKey, $defaultPlans)) {
    $errors[] = 'Please select a valid Aapla Suvidha membership plan.';
}

if (!$isDiagnostic && $paymentOption !== '' && $paymentMethod !== $legacyMethod) {
    $errors[] = 'Please confirm one payment method.';
}
if (!$isDiagnostic && $paymentMethod === 'cash_vendor' && ($registrationMode !== 'vendor' || $vendorCode === '')) {
    $errors[] = 'Cash payment requires an authorised vendor code.';
}
if (!$isDiagnostic && !in_array($paymentMethod, ['online', 'cash_vendor'], true)) {
    $errors[] = 'Please select a payment method: Online Payment or Cash Payment To Vendor.';
}

if ($fullName === '' || mb_strlen($fullName) > 200) {
    $errors[] = 'Full Name is required (max 200 characters).';
}

if ($dob === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
    $errors[] = 'A valid Date of Birth is required.';
} else {
    $dobObj = DateTimeImmutable::createFromFormat('Y-m-d', $dob);
    $today  = new DateTimeImmutable('today');
    if ($dobObj === false || $dobObj->format('Y-m-d') !== $dob || $dobObj > $today) {
        $errors[] = 'Date of Birth cannot be in the future.';
    }
}

$allowedGenders = ['male', 'female', 'other', 'prefer_not_to_say'];
if (!in_array($gender, $allowedGenders, true)) {
    $errors[] = 'Please select a valid Gender option.';
}

if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
    $errors[] = 'Mobile Number must be a valid 10-digit Indian mobile number.';
}

if ($alternateMobile !== '' && !preg_match('/^[6-9]\d{9}$/', $alternateMobile)) {
    $errors[] = 'Alternate Mobile Number must be a valid 10-digit Indian mobile number.';
}

if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $errors[] = 'A valid Email Address is required.';
}

if ($address === '' || mb_strlen($address) > 1000) {
    $errors[] = 'Full Address is required (max 1000 characters).';
}

$resolvedDistrict = cards_resolve_maharashtra_district($district);
if ($district === '' || $resolvedDistrict === null) {
    $errors[] = 'Please select your District.';
} else {
    $district = $resolvedDistrict;
    $oldInput['district'] = $district;
}

if (!preg_match('/^[1-9]\d{5}$/', $pincode)) {
    $errors[] = 'Pincode must be a valid 6-digit number.';
}

if (!$isLoggedInMember) {
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters long.';
    } elseif ($password !== $passwordConfirm) {
        $errors[] = 'Password and Confirm Password do not match.';
    }
}

if ($registrationMode === 'vendor' && $vendorCode === '') {
    $errors[] = 'Please enter a valid Authorised Vendor Code or select Self Registration.';
}

if (!$termsAccepted) {
    $errors[] = 'You must accept the Terms & Conditions to continue.';
}

// Validate photograph upload (MIME type via finfo_file, <= 2 MB).
$photoFile     = $_FILES['photograph'] ?? null;
$allowedMimes  = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];
$photoExt      = null;
$photoTmpPath  = '';

if (!is_array($photoFile) || (int) ($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    $errors[] = 'Please upload your ID-size photograph (JPEG, PNG, or WebP, max 2 MB).';
} elseif ((int) $photoFile['error'] !== UPLOAD_ERR_OK) {
    $errors[] = 'Photograph upload failed. Please try again with a valid image under 2 MB.';
} elseif ((int) ($photoFile['size'] ?? 0) > 2 * 1024 * 1024 || (int) ($photoFile['size'] ?? 0) <= 0) {
    $errors[] = 'Photograph size must be between 1 byte and 2 MB.';
} else {
    $photoTmpPath = (string) ($photoFile['tmp_name'] ?? '');
    if ($photoTmpPath === '' || !is_uploaded_file($photoTmpPath)) {
        $errors[] = 'Invalid photograph upload.';
    } else {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($photoTmpPath);
        if (!isset($allowedMimes[$mime])) {
            $errors[] = 'Photograph must be a JPEG, PNG, or WebP image.';
        } else {
            $photoExt = $allowedMimes[$mime];
        }
    }
}

if ($errors !== []) {
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Please fix the highlighted errors and try again.', $errors);
    cards_redirect('register.php?plan=' . urlencode($planKey !== '' ? $planKey : 'basic_health'));
}

if ($districtCode === '') {
    $districtCode = cards_normalize_district_code($district);
}

try {
    $pdo = get_db_connection();
} catch (Throwable $e) {
    error_log('[Aapla Sarthi Cards] DB connection unavailable in process_registration: ' . $e->getMessage());
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Database connection is unavailable right now. Please ensure .env and MySQL are configured, then try again.');
    cards_redirect('register.php?plan=' . urlencode($planKey !== '' ? $planKey : 'basic_health'));
}

// Verify optional vendor_code exists and is approved + active.
$vendorId      = null;
$distributorId = null;

if ($vendorCode !== '') {
    $vStmt = $pdo->prepare(
        'SELECT id, distributor_id, approval_status, activation_status
         FROM vendors
         WHERE UPPER(vendor_code) = :vendor_code
         LIMIT 1'
    );
    $vStmt->execute([':vendor_code' => $vendorCode]);
    $vendorRow = $vStmt->fetch();

    if (
        !$vendorRow
        || $vendorRow['approval_status'] !== 'approved'
        || $vendorRow['activation_status'] !== 'active'
    ) {
        cards_set_old_input($oldInput);
        cards_set_flash('error', 'The entered Vendor Code is invalid or not currently active.');
        cards_redirect('register.php?plan=' . urlencode($planKey));
    }

    $vendorId      = (int) $vendorRow['id'];
    $distributorId = $vendorRow['distributor_id'] !== null ? (int) $vendorRow['distributor_id'] : null;
}

// Save uploaded photograph outside public assets in storage/private_docs/members/
$uploadSubdir = 'storage/private_docs/members';
$uploadDirAbs = PROJECT_ROOT . '/' . $uploadSubdir;
if (!is_dir($uploadDirAbs) && !mkdir($uploadDirAbs, 0755, true) && !is_dir($uploadDirAbs)) {
    error_log('[Aapla Sarthi Cards] Unable to create upload directory: ' . $uploadDirAbs);
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Unable to save your photograph right now. Please try again.');
    cards_redirect('register.php?plan=' . urlencode($planKey));
}

$photoFilename = bin2hex(random_bytes(16)) . '.' . $photoExt;
$photoAbsPath  = $uploadDirAbs . '/' . $photoFilename;
$photoRelPath  = $uploadSubdir . '/' . $photoFilename;

if (!move_uploaded_file($photoTmpPath, $photoAbsPath)) {
    error_log('[Aapla Sarthi Cards] move_uploaded_file failed for ' . $photoAbsPath);
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Failed to store uploaded photograph. Please try again.');
    cards_redirect('register.php?plan=' . urlencode($planKey));
}

if ($isDiagnostic) {
    $cardType   = 'diagnostic';
    $amount     = 0.00;
    $regType    = $vendorId !== null ? 'vendor' : 'self';
    $cardPrefix = 'D';
} else {
    $activePlans    = cards_get_plans($pdo);
    $selectedPlan   = $activePlans[$planKey];
    $cardType       = (string) $selectedPlan['card_type'];
    $amount         = (float) $selectedPlan['price'];
    $regType        = $vendorId !== null ? 'vendor' : 'self';
    $cardPrefix     = $cardType === 'gold' ? 'G' : 'H';
}
$registrationId  = 0;
$cardId          = 0;
$registrationRef = '';
$hasRegRefCol    = cards_ensure_registration_reference_column($pdo);

try {
    $pdo->beginTransaction();

    // 1. Resolve or create user account + 'member' role.
    unset($_SESSION['referral_vendor_code']);

    if ($isLoggedInMember) {
        $userId = (int) current_user_id();
    } else {
        $existingUserStmt = $pdo->prepare(
            'SELECT id FROM users WHERE LOWER(email) = LOWER(:email) OR mobile = :mobile LIMIT 1 FOR UPDATE'
        );
        $existingUserStmt->execute([
            ':email'  => $email,
            ':mobile' => $mobile,
        ]);
        $existingUserId = $existingUserStmt->fetchColumn();

        if ($existingUserId !== false) {
            $pdo->rollBack();
            @unlink($photoAbsPath);
            cards_redirect('register.php?continue=1');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $userInsert   = $pdo->prepare(
            "INSERT INTO users (email, mobile, password_hash, status)
             VALUES (:email, :mobile, :password_hash, 'active')"
        );
        $userInsert->execute([
            ':email'         => $email,
            ':mobile'        => $mobile,
            ':password_hash' => $passwordHash,
        ]);
        $userId = (int) $pdo->lastInsertId();
    }

    $roleStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'member' LIMIT 1");
    $roleStmt->execute();
    $memberRoleId = $roleStmt->fetchColumn();
    if ($memberRoleId === false) {
        throw new RuntimeException("Required 'member' role is missing from roles table.");
    }

    $urStmt = $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)');
    $urStmt->execute([
        ':user_id' => $userId,
        ':role_id' => (int) $memberRoleId,
    ]);

    // 2. Find or create members record.
    $memberStmt = $pdo->prepare('SELECT id FROM members WHERE user_id = :user_id LIMIT 1 FOR UPDATE');
    $memberStmt->execute([':user_id' => $userId]);
    $existingMemberId = $memberStmt->fetchColumn();

    if ($existingMemberId !== false) {
        $memberId = (int) $existingMemberId;
        if ($vendorId !== null) {
            $pdo->prepare('UPDATE members SET vendor_id = :vid WHERE id = :mid AND vendor_id IS NULL')
                ->execute([':vid' => $vendorId, ':mid' => $memberId]);
        }

        $dupCardStmt = $pdo->prepare(
            'SELECT id FROM member_cards WHERE member_id = :member_id AND card_type = :card_type LIMIT 1'
        );
        $dupCardStmt->execute([
            ':member_id' => $memberId,
            ':card_type' => $cardType,
        ]);
        if ($dupCardStmt->fetchColumn() !== false) {
            $pdo->rollBack();
            @unlink($photoAbsPath);
            cards_set_old_input($oldInput);
            if (!$isDiagnostic) {
                cards_redirect('dashboard.php');
            }
            cards_set_flash('error', 'You already have a ' . ucfirst($cardType) . ' Card registration on your account.');
            cards_redirect('register.php?plan=' . urlencode($planKey));
        }
    } else {
        $memberCode = cards_generate_member_code($pdo, $districtCode);

        $mCols = [
            'user_id', 'member_code', 'vendor_id', 'distributor_id', 'full_name',
            'date_of_birth', 'gender', 'mobile', 'alternate_mobile', 'email',
            'address', 'landmark', 'district', 'pincode', 'photograph_path',
            'registration_type', 'status', 'terms_accepted', 'terms_accepted_at',
        ];
        $mParams = [
            ':user_id'           => $userId,
            ':member_code'       => $memberCode,
            ':vendor_id'         => $vendorId,
            ':distributor_id'    => $distributorId,
            ':full_name'         => $fullName,
            ':date_of_birth'     => $dob,
            ':gender'            => $gender,
            ':mobile'            => $mobile,
            ':alternate_mobile'  => $alternateMobile !== '' ? $alternateMobile : null,
            ':email'             => $email,
            ':address'           => $address,
            ':landmark'          => $landmark !== '' ? $landmark : null,
            ':district'          => $district,
            ':pincode'           => $pincode,
            ':photograph_path'   => $photoRelPath,
            ':registration_type' => $regType,
            ':status'            => 'pending',
            ':terms_accepted'    => 1,
        ];

        if (cards_table_has_column($pdo, 'members', 'district_code')) {
            $mCols[] = 'district_code';
            $mParams[':district_code'] = $districtCode;
        }

        $mPlaceholders = array_map(
            static fn (string $c): string => $c === 'terms_accepted_at' ? 'NOW()' : ':' . $c,
            $mCols
        );

        $mSql = sprintf(
            'INSERT INTO members (%s) VALUES (%s)',
            implode(', ', $mCols),
            implode(', ', $mPlaceholders)
        );
        $pdo->prepare($mSql)->execute($mParams);
        $memberId = (int) $pdo->lastInsertId();
    }

    // 3. Insert into member_registrations (paid: pending payment; diagnostic: ₹0 successful, 30-day wait + 6-month validity).
    $registrationRef = cards_generate_registration_reference($pdo);
    $regCols = [
        'member_id', 'vendor_id', 'distributor_id', 'registration_type',
        'card_type', 'status', 'amount', 'registration_date', 'terms_accepted',
    ];
    if ($isDiagnostic) {
        $regCols[] = 'activation_date';
        $regCols[] = 'expiry_date';
    }
    $regParams = [
        ':member_id'         => $memberId,
        ':vendor_id'         => $vendorId,
        ':distributor_id'    => $distributorId,
        ':registration_type' => $regType,
        ':card_type'         => $cardType,
        ':amount'            => $amount,
    ];
    if ($hasRegRefCol) {
        $regCols[] = 'registration_reference';
        $regParams[':registration_reference'] = $registrationRef;
    }
    if (cards_table_has_column($pdo, 'member_registrations', 'plan_key')) {
        $regCols[] = 'plan_key';
        $regParams[':plan_key'] = $planKey;
    }

    $regStatusLiteral = $isDiagnostic ? "'successful'" : "'pending'";
    $regPlaceholders = array_map(
        static function (string $col) use ($regStatusLiteral): string {
            return match ($col) {
                'status'            => $regStatusLiteral,
                'registration_date' => 'NOW()',
                'activation_date'   => 'DATE_ADD(NOW(), INTERVAL 30 DAY)',
                'expiry_date'       => 'DATE(DATE_ADD(DATE_ADD(NOW(), INTERVAL 30 DAY), INTERVAL 6 MONTH))',
                'terms_accepted'    => '1',
                default             => ':' . $col,
            };
        },
        $regCols
    );

    $regInsert = $pdo->prepare(sprintf(
        'INSERT INTO member_registrations (%s) VALUES (%s)',
        implode(', ', $regCols),
        implode(', ', $regPlaceholders)
    ));
    $regInsert->execute($regParams);
    $registrationId = (int) $pdo->lastInsertId();

    // 4. Generate unique H/G-prefixed card_number + verification_token, insert into member_cards.
    $cardNumber = '';
    $cardCheck  = $pdo->prepare('SELECT 1 FROM member_cards WHERE card_number = :num LIMIT 1');
    for ($i = 0; $i < 15; $i++) {
        if ($planKey === 'resort_gold') {
            $candidate = 'G-RSRT-' . date('Y') . '-' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } elseif ($planKey === 'beauty_gold') {
            $candidate = 'G-BTYG-' . date('Y') . '-' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        } else {
            $candidate = $cardPrefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
        }
        $cardCheck->execute([':num' => $candidate]);
        if ($cardCheck->fetchColumn() === false) {
            $cardNumber = $candidate;
            break;
        }
    }
    if ($cardNumber === '') {
        if ($planKey === 'resort_gold') {
            $cardNumber = 'G-RSRT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        } elseif ($planKey === 'beauty_gold') {
            $cardNumber = 'G-BTYG-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        } else {
            $cardNumber = $cardPrefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(6)));
        }
    }

    $verificationToken = bin2hex(random_bytes(32));

    $cardCols = [
        'registration_id', 'member_id', 'card_type', 'card_number',
        'verification_token', 'generation_status', 'status', 'registration_date',
    ];
    if ($isDiagnostic) {
        $cardCols[] = 'activation_date';
        $cardCols[] = 'expiry_date';
    }
    $cardParams = [
        ':registration_id'    => $registrationId,
        ':member_id'          => $memberId,
        ':card_type'          => $cardType,
        ':card_number'        => $cardNumber,
        ':verification_token' => $verificationToken,
    ];
    if (cards_table_has_column($pdo, 'member_cards', 'plan_key')) {
        $cardCols[] = 'plan_key';
        $cardParams[':plan_key'] = $planKey;
    }

    $cardPlaceholders = array_map(
        static function (string $col): string {
            return match ($col) {
                'generation_status' => "'pending'",
                'status'            => "'pending'",
                'registration_date' => 'NOW()',
                'activation_date'   => 'DATE_ADD(NOW(), INTERVAL 30 DAY)',
                'expiry_date'       => 'DATE(DATE_ADD(DATE_ADD(NOW(), INTERVAL 30 DAY), INTERVAL 6 MONTH))',
                default             => ':' . $col,
            };
        },
        $cardCols
    );

    $cardInsert = $pdo->prepare(sprintf(
        'INSERT INTO member_cards (%s) VALUES (%s)',
        implode(', ', $cardCols),
        implode(', ', $cardPlaceholders)
    ));
    $cardInsert->execute($cardParams);
    $cardId = (int) $pdo->lastInsertId();

    $cashOrderRef = null;
    // 5. If Cash Payment To Vendor was selected, record a pending unverified payment entry.
    //    Card & registration remain 'pending' until Vendor/Admin verifies cash receipt.
    if (!$isDiagnostic && $paymentMethod === 'cash_vendor') {
        $cashOrderRef = 'CASH-' . ($registrationRef !== '' ? $registrationRef : (date('Ymd') . '-' . $registrationId));
        $cashInsert = $pdo->prepare(
            "INSERT INTO payments (
               registration_id, member_id, gateway, gateway_order_id,
               amount, payment_method, status, verification_status
             ) VALUES (
               :registration_id, :member_id, 'Cash-Vendor', :gateway_order_id,
               :amount, 'cash', 'pending', 'unverified'
             )"
        );
        $cashInsert->execute([
            ':registration_id'  => $registrationId,
            ':member_id'        => $memberId,
            ':gateway_order_id' => $cashOrderRef,
            ':amount'           => $amount,
        ]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    @unlink($photoAbsPath);
    if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062) {
        cards_redirect($isLoggedInMember ? 'dashboard.php' : 'register.php?continue=1');
    }
    error_log('[Cards] Registration failed');
    cards_set_old_input($oldInput);
    cards_set_flash('error', 'Unable to complete your registration right now. Please try again.');
    cards_redirect('register.php?plan=' . urlencode($planKey));
}

if (function_exists('log_audit')) {
    log_audit(
        $pdo,
        'member_card_registered',
        'member_registrations',
        $registrationId,
        'Plan: ' . $planKey . ', Card tier: ' . $cardType . ', card_id: ' . $cardId
    );
}

if ($isDiagnostic) {
    $diagRow = [];
    try {
        $diagSummaryStmt = $pdo->prepare(
            'SELECT mc.activation_date, mc.expiry_date, m.member_code
             FROM member_cards mc
             INNER JOIN members m ON m.id = mc.member_id
             WHERE mc.id = :cid
             LIMIT 1'
        );
        $diagSummaryStmt->execute([':cid' => $cardId]);
        $diagRow = $diagSummaryStmt->fetch() ?: [];
    } catch (Throwable $e) {
        error_log('[Aapla Sarthi Cards] Diagnostic summary lookup skipped: ' . $e->getMessage());
    }
    $actDisplay = !empty($diagRow['activation_date'])
        ? date('d M Y', strtotime((string) $diagRow['activation_date']))
        : date('d M Y', strtotime('+30 days'));
    $expDisplay = !empty($diagRow['expiry_date'])
        ? date('d M Y', strtotime((string) $diagRow['expiry_date']))
        : date('d M Y', strtotime('+30 days +6 months'));
    $memberCodeDisplay = (string) ($diagRow['member_code'] ?? '');

    unset($_SESSION['referral_vendor_code']);

    if ($isLoggedInMember) {
        cards_set_flash(
            'success',
            '20% Discount Card In Home Diagnosis (' . $cardNumber . ' | Ref: ' . $registrationRef . ') registered! Card Fee: ₹0. Pending 30-day activation (activates ' . $actDisplay . ', valid 6 months until ' . $expDisplay . ').'
        );
        cards_redirect('dashboard.php');
    }

    $_SESSION['cards_diagnostic_success'] = [
        'card_number'            => $cardNumber,
        'member_code'            => $memberCodeDisplay,
        'registration_reference' => $registrationRef,
        'full_name'              => $fullName,
        'activation_date'        => $actDisplay,
        'expiry_date'            => $expDisplay,
    ];
    cards_set_flash('success', '20% Discount Card In Home Diagnosis registered successfully! No card fee payment is required.');
    cards_redirect('register.php?card=diagnostic&registered=1');
}

$_SESSION['cards_last_registration_ref'] = $registrationRef;

// New accounts cannot sign in until approved. Authorize only this checkout.
if (!$isLoggedInMember) {
    require_once __DIR__.'/includes/recovery.php';
    cards_recovery_start((int)$userId,$passwordHash);
}
if ($cashOrderRef !== null) {
    unset($_SESSION['referral_vendor_code']);
    if ($isLoggedInMember) {
        cards_set_flash(
            'success',
            'Registration saved for Cash to Vendor (' . $vendorCode . '). Pay ₹' . number_format($amount, 0) . ' cash in person to the vendor (Ref: ' . $cashOrderRef . ') to confirm activation.'
        );
        cards_redirect('dashboard.php');
    }
    $memberCodeVal = '';
    try {
        $mcStmt = $pdo->prepare('SELECT member_code FROM members WHERE id = :mid LIMIT 1');
        $mcStmt->execute([':mid' => $memberId]);
        $memberCodeVal = (string) ($mcStmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
        $memberCodeVal = '';
    }
    $_SESSION['cards_cash_pending'] = [
        'card_number' => $cardNumber,
        'member_code' => $memberCodeVal,
        'full_name'   => $fullName,
        'amount'      => number_format($amount, 0),
        'vendor_code' => $vendorCode,
        'order_ref'   => $cashOrderRef,
        'registration_reference' => $registrationRef,
    ];
    cards_set_flash(
        'success',
        'Registration saved! Pay ₹' . number_format($amount, 0) . ' cash in person to Authorised Vendor ' . $vendorCode . ' (Ref: ' . $cashOrderRef . ').'
    );
    cards_redirect('register.php?plan=' . urlencode($planKey) . '&cash_pending=1');
}
cards_redirect(getPaymentRedirectUrl($registrationId, $cardId));
