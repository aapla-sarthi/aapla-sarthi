<?php
/**
 * Help & Tutorials — Permanent Video Tutorial Section (Team E).
 *
 * Permanently available, mobile-friendly video guidance with English, Hindi,
 * and Marathi language selection before watching.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$loggedInDist = null;
$actorId = dist_current_actor_user_id();
if ($actorId !== null) {
    $loggedInDist = dist_find_active_distributor_by_user_id($pdo, $actorId, $distSchema);
} elseif (!empty($_SESSION['dist_user']['id'])) {
    $loggedInDist = dist_find_active_distributor_by_user_id($pdo, (int) $_SESSION['dist_user']['id'], $distSchema);
}

$selectedCategory = trim((string) ($_GET['category'] ?? 'all'));
$selectedLang = trim((string) ($_GET['lang'] ?? 'en'));
$langLabels = ['en' => 'English', 'hi' => 'हिन्दी (Hindi)', 'mr' => 'मराठी (Marathi)'];
if (!array_key_exists($selectedLang, $langLabels)) {
    $selectedLang = 'en';
}

$categories = [
    'all' => 'All Tutorials',
    'distributor' => 'Distributor Tutorials',
    'vendor' => 'Vendor Tutorials',
    'member' => 'Member Tutorials',
    'asp' => 'Authorised Service Provider Tutorials',
    'discounts' => 'Discount & Service Entry Tutorials',
    'other' => 'Other Important Website Tutorials',
];

if (!array_key_exists($selectedCategory, $categories)) {
    $selectedCategory = 'all';
}
