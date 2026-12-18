<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
if (file_exists(__DIR__ . '/includes/paid_dates.php')) {
    require_once __DIR__ . '/includes/paid_dates.php';
}

function verify_h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function verify_mask_mobile(?string $mobile): string
{
    $digits = preg_replace('/\D+/', '', (string) $mobile);
    if ($digits === '' || strlen($digits) < 4) {
        return 'N/A';
    }
    return str_repeat('*', max(0, strlen($digits) - 4)) . substr($digits, -4);
}

function verify_fmt_date(?string $dateStr): string
{
    if ($dateStr === null || trim($dateStr) === '' || $dateStr === '0000-00-00') {
        return 'N/A';
    }
    try {
        return (new DateTimeImmutable($dateStr))->format('d M Y');
    } catch (Throwable $e) {
        return $dateStr;
    }
}

function verify_get_db(): PDO
{
    if (function_exists('get_db_connection')) {
        return get_db_connection();
    }
    if (function_exists('cards_payment_db')) {
        return cards_payment_db();
    }
    if (function_exists('cards_db')) {
        return cards_db();
    }
    if (function_exists('getDB')) {
        return getDB();
    }
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        return $GLOBALS['pdo'];
    }
    throw new RuntimeException('Database connection is unavailable.');
}

$token = trim((string) ($_GET['token'] ?? ''));
$card = null;
$errorState = null;

if ($token === '' || strlen($token) < 6 || strlen($token) > 128) {
    http_response_code(400);
    $errorState = [
        'title'   => 'Invalid Verification Link',
        'message' => 'The QR code or verification token is missing or malformed. Please scan a valid Aapla Sarthi digital card.',
    ];
} else {
    try {
        $db = verify_get_db();
        $stmt = $db->prepare(
            'SELECT mc.*, m.member_code, m.full_name, m.mobile
             FROM member_cards mc
             INNER JOIN members m ON m.id = mc.member_id
             WHERE mc.verification_token = :token
             LIMIT 1'
        );
        $stmt->execute([':token' => $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            $errorState = [
                'title'   => 'Card Not Found',
                'message' => 'No membership record matches this verification token. The card may be invalid or tampered with.',
            ];
        } else {
            $cardsList = [$row];
            if (function_exists('paid_add_starts')) {
                try {
                    paid_add_starts($db, $cardsList);
                } catch (Throwable $e) {
                    error_log('verify.php paid_add_starts error: ' . $e->getMessage());
                }
            }
            $card = $cardsList[0];
        }
    } catch (Throwable $e) {
        error_log('verify.php DB error: ' . $e->getMessage());
        http_response_code(500);
        $errorState = [
            'title'   => 'Verification Unavailable',
            'message' => 'We could not verify this card right now. Please try again in a moment.',
        ];
    }
}

$statusKey = 'invalid';
$statusLabel = 'Invalid';
$statusDesc = '';
$cardTitle = 'Membership Card';
$cardAccent = '#0f766e';
$regDateDisplay = 'N/A';
$validityDisplay = 'N/A';

if ($card !== null) {
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $rawStatus = strtolower(trim((string) ($card['status'] ?? '')));

    $validFrom = trim((string) ($card['valid_from'] ?? $card['activation_date'] ?? ''));
    $expiryDate = trim((string) ($card['expiry_date'] ?? ''));
    $regDate = trim((string) ($card['registration_date'] ?? $card['created_at'] ?? ''));

    $regDateDisplay = verify_fmt_date($regDate);

    if (function_exists('paid_period')) {
        $computedPeriod = trim((string) paid_period($card));
        $validityDisplay = $computedPeriod !== '' ? $computedPeriod : (verify_fmt_date($validFrom) . ' - ' . verify_fmt_date($expiryDate));
    } else {
        $validityDisplay = verify_fmt_date($validFrom) . ' - ' . verify_fmt_date($expiryDate);
    }

    $cardType = strtolower(trim((string) ($card['card_type'] ?? 'health')));
    if ($cardType === 'gold') {
        $cardTitle = 'Gold Privilege Card';
        $cardAccent = '#b45309';
    } elseif ($cardType === 'health') {
        $cardTitle = 'Health Card';
        $cardAccent = '#0f766e';
    } else {
        $cardTitle = ucfirst($cardType) . ' Card';
        $cardAccent = '#1d4ed8';
    }

    if (in_array($rawStatus, ['blocked', 'suspended'], true)) {
        $statusKey = 'blocked';
        $statusLabel = 'Blocked';
        $statusDesc = 'This membership card is currently blocked and cannot be used.';
    } elseif (in_array($rawStatus, ['cancelled', 'canceled', 'revoked'], true)) {
        $statusKey = 'cancelled';
        $statusLabel = 'Cancelled';
        $statusDesc = 'This membership card has been cancelled.';
    } elseif ($rawStatus === 'expired' || ($expiryDate !== '' && $expiryDate !== '0000-00-00' && $expiryDate < $today)) {
        $statusKey = 'expired';
        $statusLabel = 'Expired';
        $statusDesc = 'This membership card has expired and requires renewal.';
    } elseif ($validFrom !== '' && $validFrom !== '0000-00-00' && $validFrom > $today) {
        $statusKey = 'upcoming';
        $statusLabel = 'Upcoming Activation';
        $statusDesc = 'This card is valid and scheduled to activate on ' . verify_fmt_date($validFrom) . '.';
    } elseif (in_array($rawStatus, ['active', 'paid', 'approved', ''], true)) {
        $statusKey = 'active';
        $statusLabel = 'Active';
        $statusDesc = 'This Aapla Sarthi membership card is valid and active.';
    } else {
        $statusKey = 'cancelled';
        $statusLabel = ucfirst($rawStatus);
        $statusDesc = 'This card is not currently active.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Card Verification | Aapla Sarthi</title>
    <style>
        :root {
            --bg: #f1f5f9;
            --surface: #ffffff;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --accent: <?= verify_h($cardAccent) ?>;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .wrap { width: 100%; max-width: 440px; }
        .card {
            background: var(--surface);
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08);
            border: 1px solid var(--border);
        }
        .header { background: var(--accent); color: #ffffff; padding: 20px 22px; }
        .brand { font-size: 12px; letter-spacing: 0.08em; text-transform: uppercase; opacity: 0.9; font-weight: 600; }
        .title { font-size: 20px; font-weight: 700; margin-top: 4px; }
        .body { padding: 22px; }
        .status-banner { display: flex; align-items: center; gap: 12px; padding: 14px 16px; border-radius: 12px; margin-bottom: 20px; }
        .status-dot { width: 12px; height: 12px; border-radius: 50%; flex-shrink: 0; }
        .status-label { font-size: 16px; font-weight: 700; }
        .status-desc { font-size: 13px; margin-top: 2px; line-height: 1.4; }
        .status-active { background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
        .status-active .status-dot { background: #10b981; }
        .status-upcoming { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }
        .status-upcoming .status-dot { background: #3b82f6; }
        .status-expired { background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }
        .status-expired .status-dot { background: #f59e0b; }
        .status-blocked, .status-cancelled, .status-invalid { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .status-blocked .status-dot, .status-cancelled .status-dot, .status-invalid .status-dot { background: #ef4444; }
        .details { list-style: none; border-top: 1px solid var(--border); }
        .details li { display: flex; justify-content: space-between; gap: 12px; padding: 12px 0; border-bottom: 1px solid var(--border); font-size: 14px; }
        .details .label { color: var(--muted); font-weight: 500; }
        .details .value { color: var(--text); font-weight: 600; text-align: right; word-break: break-word; }
        .footer { padding: 14px 22px; background: #f8fafc; border-top: 1px solid var(--border); font-size: 12px; color: var(--muted); text-align: center; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card">
            <div class="header" <?= $errorState !== null ? 'style="background:#334155;"' : '' ?>>
                <div class="brand">Aapla Sarthi • QR Verification</div>
                <div class="title"><?= $errorState !== null ? 'Verification Failed' : verify_h($cardTitle) ?></div>
            </div>

            <div class="body">
                <?php if ($errorState !== null): ?>
                    <div class="status-banner status-invalid">
                        <span class="status-dot"></span>
                        <div>
                            <div class="status-label"><?= verify_h($errorState['title']) ?></div>
                            <div class="status-desc"><?= verify_h($errorState['message']) ?></div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="status-banner status-<?= verify_h($statusKey) ?>">
                        <span class="status-dot"></span>
                        <div>
                            <div class="status-label"><?= verify_h($statusLabel) ?></div>
                            <div class="status-desc"><?= verify_h($statusDesc) ?></div>
                        </div>
                    </div>

                    <ul class="details">
                        <li><span class="label">Member Name</span><span class="value"><?= verify_h((string) ($card['full_name'] ?? 'N/A')) ?></span></li>
                        <li><span class="label">Member Code</span><span class="value"><?= verify_h((string) ($card['member_code'] ?? 'N/A')) ?></span></li>
                        <li><span class="label">Card Number</span><span class="value"><?= verify_h((string) ($card['card_number'] ?? 'N/A')) ?></span></li>
                        <li><span class="label">Card Type</span><span class="value"><?= verify_h($cardTitle) ?></span></li>
                        <li><span class="label">Mobile</span><span class="value"><?= verify_h(verify_mask_mobile((string) ($card['mobile'] ?? ''))) ?></span></li>
                        <li><span class="label">Registration Date</span><span class="value"><?= verify_h($regDateDisplay) ?></span></li>
                        <li><span class="label">Validity Period</span><span class="value"><?= verify_h($validityDisplay) ?></span></li>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="footer">
                Verified via Aapla Sarthi Official Portal • <?= date('d M Y, h:i A') ?>
            </div>
        </div>
    </div>
</body>
</html>