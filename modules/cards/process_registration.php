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

if ($rawPlanKey !== '') {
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
$email           = $cleanText($_POST['email'] ?? '');
$vendorCode      = strtoupper($cleanText($_POST['vendor_code'] ?? ''));
$address         = $cleanText($_POST['address'] ?? '');
$landmark        = $cleanText($_POST['landmark'] ?? '');
$district        = $cleanText($_POST['district'] ?? '');
$districtCode    = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cleanText($_POST['district_code'] ?? '')) ?? '');
$pincode         = preg_replace('/\D+/', '', $cleanText($_POST['pincode'] ?? '')) ?? '';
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
    'email'            => $email,
    'vendor_code'      => $vendorCode,
    'address'          => $address,
    'landmark'         => $landmark,
    'district'         => $district,
    'district_code'    => $districtCode,
    'pincode'          => $pincode,
    'terms_accepted'   => $termsAccepted ? '1' : '',
];

$errors = [];

if (!array_key_exists($planKey, $defaultPlans)) {
    $errors[] = 'Please select a valid Aapla Suvidha membership plan.';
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

if ($district === '') {
    $errors[] = 'Please select your District.';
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

$pdo = get_db_connection();

require_once dirname(__DIR__, 2) . '/includes/referral/ReferralTracker.php';

// Verify optional vendor/distributor referral code or session referral attribution.
$vendorId      = null;
$distributorId = null;

if ($vendorCode !== '') {
    $resolved = \AaplaSarthi\Referral\ReferralTracker::resolveCode($pdo, $vendorCode);
    if ($resolved === null) {
        cards_set_old_input($oldInput);
        cards_set_flash('error', 'The entered Referral / Vendor Code is invalid or not currently active.');
        cards_redirect('register.php?plan=' . urlencode($planKey));
    }
    if ($resolved['type'] === 'vendor') {
        $vendorId = $resolved['id'];
    } else {
        $distributorId = $resolved['id'];
    }
} else {
    $sessionRef = \AaplaSarthi\Referral\ReferralTracker::current();
    if ($sessionRef !== null) {
        $verified = \AaplaSarthi\Referral\ReferralTracker::resolveCode($pdo, $sessionRef['code']);
        if ($verified !== null) {
            if ($verified['type'] === 'vendor') {
                $vendorId = $verified['id'];
            } else {
                $distributorId = $verified['id'];
            }
        }
    }
}

// Save uploaded photograph securely to assets/uploads/members/
$uploadSubdir = 'assets/uploads/members';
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

$activePlans    = cards_get_plans($pdo);
$selectedPlan   = $activePlans[$planKey];
$cardType       = (string) $selectedPlan['card_type'];
$amount         = (float) $selectedPlan['price'];
$regType        = $vendorId !== null ? 'vendor' : 'self';
$cardPrefix     = $cardType === 'gold' ? 'G' : 'H';
$registrationId = 0;
$cardId         = 0;

$passwordHash      = $isLoggedInMember ? '' : password_hash($password, PASSWORD_DEFAULT);
$hasDistrictCodeCol = cards_table_has_column($pdo, 'members', 'district_code');
$hasRegPlanKeyCol   = cards_table_has_column($pdo, 'member_registrations', 'plan_key');
$hasCardPlanKeyCol  = cards_table_has_column($pdo, 'member_cards', 'plan_key');

$roleStmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'member' LIMIT 1");
$roleStmt->execute();
$memberRoleId = $roleStmt->fetchColumn();
if ($memberRoleId === false) {
    throw new RuntimeException("Required 'member' role is missing from roles table.");
}

$maxTxAttempts = 4;
for ($txAttempt = 1; $txAttempt <= $maxTxAttempts; $txAttempt++) {
    try {
        $pdo->beginTransaction();

    // 1. Resolve or create user account + 'member' role.
    if ($isLoggedInMember) {
        $userId = (int) current_user_id();
    } else {
        $existingByEmail = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $existingByEmail->execute([':email' => $email]);
        $existingUserId = $existingByEmail->fetchColumn();
        if ($existingUserId === false) {
            $existingByMobile = $pdo->prepare('SELECT id FROM users WHERE mobile = :mobile LIMIT 1');
            $existingByMobile->execute([':mobile' => $mobile]);
            $existingUserId = $existingByMobile->fetchColumn();
        }

        if ($existingUserId !== false) {
            $pdo->rollBack();
            @unlink($photoAbsPath);
            cards_set_old_input($oldInput);
            cards_set_flash('error', 'An account with this email or mobile already exists. Please log in first to apply.');
            cards_redirect('register.php?plan=' . urlencode($planKey));
        }

        $userInsert = $pdo->prepare(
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

    $urStmt = $pdo->prepare('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)');
    $urStmt->execute([
        ':user_id' => $userId,
        ':role_id' => (int) $memberRoleId,
    ]);

    // 2. Find or create members record (skip FOR UPDATE gap lock for newly created users).
    $existingMemberId = false;
    if ($isLoggedInMember) {
        $memberStmt = $pdo->prepare('SELECT id FROM members WHERE user_id = :user_id LIMIT 1 FOR UPDATE');
        $memberStmt->execute([':user_id' => $userId]);
        $existingMemberId = $memberStmt->fetchColumn();
    }

    if ($existingMemberId !== false) {
        $memberId = (int) $existingMemberId;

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

        if ($hasDistrictCodeCol) {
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

    // 3. Insert into member_registrations (initial unpaid/pending status).
    $regCols = [
        'member_id', 'vendor_id', 'distributor_id', 'registration_type',
        'card_type', 'status', 'amount', 'registration_date', 'terms_accepted',
    ];
    $regParams = [
        ':member_id'         => $memberId,
        ':vendor_id'         => $vendorId,
        ':distributor_id'    => $distributorId,
        ':registration_type' => $regType,
        ':card_type'         => $cardType,
        ':amount'            => $amount,
    ];
    if ($hasRegPlanKeyCol) {
        $regCols[] = 'plan_key';
        $regParams[':plan_key'] = $planKey;
    }

    $regPlaceholders = array_map(
        static function (string $col): string {
            return match ($col) {
                'status'            => "'pending'",
                'registration_date' => 'NOW()',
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
        $candidate = $cardPrefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $cardCheck->execute([':num' => $candidate]);
        if ($cardCheck->fetchColumn() === false) {
            $cardNumber = $candidate;
            break;
        }
    }
    if ($cardNumber === '') {
        $cardNumber = $cardPrefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(6)));
    }

    $verificationToken = bin2hex(random_bytes(32));

    $cardCols = [
        'registration_id', 'member_id', 'card_type', 'card_number',
        'verification_token', 'generation_status', 'status', 'registration_date',
    ];
    $cardParams = [
        ':registration_id'    => $registrationId,
        ':member_id'          => $memberId,
        ':card_type'          => $cardType,
        ':card_number'        => $cardNumber,
        ':verification_token' => $verificationToken,
    ];
    if ($hasCardPlanKeyCol) {
        $cardCols[] = 'plan_key';
        $cardParams[':plan_key'] = $planKey;
    }

    $cardPlaceholders = array_map(
        static function (string $col): string {
            return match ($col) {
                'generation_status' => "'pending'",
                'status'            => "'pending'",
                'registration_date' => 'NOW()',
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

        $pdo->commit();
        break;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sqlState = ($e instanceof PDOException) ? (string) $e->getCode() : '';
        $isDeadlock = ($sqlState === '40001' || str_contains($e->getMessage(), '1213'));
        if ($isDeadlock && $txAttempt < $maxTxAttempts) {
            usleep(random_int(15000, 60000));
            continue;
        }
        @unlink($photoAbsPath);
        error_log('[Aapla Sarthi Paid Card Reg] Error: ' . $e->getMessage());
        cards_set_old_input($oldInput);
        if ($sqlState === '23000' && (str_contains($e->getMessage(), 'uk_users_email') || str_contains($e->getMessage(), 'uk_users_mobile'))) {
            cards_set_flash('error', 'An account with this email or mobile already exists. Please log in first to apply.');
        } elseif ($sqlState === '23000' && str_contains($e->getMessage(), 'uk_member_card_type')) {
            cards_set_flash('error', 'You already have a ' . ucfirst($cardType) . ' Card registration on your account.');
        } else {
            cards_set_flash('error', 'Unable to complete your registration right now. Please try again.');
        }
        cards_redirect('register.php?plan=' . urlencode($planKey));
    }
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

$_SESSION['cards_selected_plan'] = $planKey;
$_SESSION['cards_checkout_plan'] = [
    'registration_id' => $registrationId,
    'card_id'         => $cardId,
    'plan_key'        => $planKey,
    'card_type'       => $cardType,
    'amount'          => $amount,
];

// New accounts cannot sign in until approved. Authorize only this checkout.
if (!$isLoggedInMember) {
    $_SESSION["cards_checkout"] = [$cardId, $registrationId, $userId, time() + 1800];
}
cards_redirect(getPaymentRedirectUrl($registrationId, $cardId));
