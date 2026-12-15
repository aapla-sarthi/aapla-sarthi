<?php
/**
 * Admin ASP Application Action Handler (POST + CSRF + PRG)
 * Owners: Shreya Sagurle, Chirag Bangal
 */
declare(strict_types=1);

define('ASP_ADMIN_AREA', true);
require dirname(__DIR__) . '/includes/bootstrap.php';
require dirname(__DIR__) . '/includes/asp_lib.php';

$admin = require_asp_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('applications.php');
}
csrf_check();

$id     = (int) post_str('id', '0');
$action = post_str('action');
$note   = post_str('note');
$back   = post_str('return', 'applications.php');

// Prevent open redirects
if (!preg_match('#^(applications|application_view)\.php(\?[\w=&%.+-]*)?$#', $back)) {
    $back = 'applications.php';
}

try {
    if ($action === 'save_public_metadata') {
       if ($id <= 0) {
    throw new RuntimeException('Invalid application ID.');
}
$exists = $pdo->prepare('SELECT 1 FROM service_providers WHERE id = ?');
$exists->execute([$id]);
if (!$exists->fetchColumn()) {
    throw new RuntimeException('ASP application not found.');
}

        $locality = post_str('locality');
        $latText = post_str('latitude');
        $lngText = post_str('longitude');
        $publicPhone = preg_replace('/\D/', '', post_str('public_contact'));
        $phoneApproved = post_str('public_contact_approved') === '1' ? 1 : 0;
        $daysInput = strtolower(post_str('open_days'));
        $dayMap = ['mon','tue','wed','thu','fri','sat','sun'];
        $rawDays = array_values(array_filter(array_map('trim', explode(',', $daysInput)), static fn($d) => $d !== ''));
        if ( array_diff($rawDays, $dayMap)) {
        throw new RuntimeException('Operating days must use: mon,tue,wed,thu,fri,sat,sun.');
     }
       $days = array_values(array_unique($rawDays));
        $openTime = post_str('open_time');
        $closeTime = post_str('close_time');
        $hoursVerified = post_str('hours_verified') === '1' ? 1 : 0;
        if (mb_strlen($locality) > 100) throw new RuntimeException('Locality must be 100 characters or fewer.');
        $lat = $latText === '' ? null : filter_var($latText, FILTER_VALIDATE_FLOAT);
        $lng = $lngText === '' ? null : filter_var($lngText, FILTER_VALIDATE_FLOAT);
        if (($latText !== '' && ($lat === false || $lat < -90 || $lat > 90)) || ($lngText !== '' && ($lng === false || $lng < -180 || $lng > 180)) || (($lat === null) !== ($lng === null))) throw new RuntimeException('Enter both valid coordinates, or leave both blank.');
        if ($phoneApproved && !preg_match('/^[6-9]\d{9,14}$/', $publicPhone)) throw new RuntimeException('Public display requires a valid explicit public phone number.');
        if ($hoursVerified && (!$days || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $openTime) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $closeTime))) throw new RuntimeException('Verified hours require weekdays and valid opening and closing times.');
        $pdo->prepare('UPDATE service_providers SET locality=?, latitude=?, longitude=?, public_contact=?, public_contact_approved=?, open_days=?, open_time=?, close_time=?, hours_verified=? WHERE id=?')
            ->execute([$locality ?: null, $lat, $lng, $phoneApproved ? $publicPhone : null, $phoneApproved, $days ? implode(',', $days) : null, $openTime ?: null, $closeTime ?: null, $hoursVerified, $id]);
        asp_audit($pdo, 'asp_save_public_metadata', 'service_providers', $id, 'Updated locality, search coordinates, public phone consent, and verified hours.');
        flash('success', 'Public search details saved.');
        redirect($back);
    }
    $result = asp_apply_review_action($pdo, (int) ($admin['id'] ?? 0), $id, $action, $note);
    $msg = sprintf('%s is now %s.', $result['business_name'], $result['status']);
    if ($action === 'approve' && !empty($result['asp_code'])) {
        $msg .= ' Generated ASP Code: ' . $result['asp_code'] . '.';
    }
    flash('success', $msg);
} catch (RuntimeException $e) {
    flash('error', $e->getMessage());
}

redirect($back);
