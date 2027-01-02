<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;
use Throwable;

require_once __DIR__ . '/eligibility_resolver.php';
require_once __DIR__ . '/../storage/pdo_evidence.php';

/** Only the deployment process may nominate an approved JSON file outside the served project. */
function discount_activation_settings(): ?array
{
    static $resolved = false, $settings = null;
    if ($resolved) {
        return $settings;
    }
    $resolved = true;
    $path = getenv('AAPLA_DISCOUNT_CONFIG');
    if (!is_string($path) || preg_match('~\A(?:[A-Za-z]:[/\\\\]|/)~', $path) !== 1) {
        return null;
    }
    $real = realpath($path);
    $root = realpath(dirname(__DIR__, 3));
    $docroot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
    if ($real === false || $root === false || !is_file($real) || !is_readable($real)) {
        return null;
    }
    $portable = strtolower(str_replace('\\', '/', $real));
    foreach (array_filter([$root, $docroot]) as $servedPath) {
        $served = rtrim(strtolower(str_replace('\\', '/', $servedPath)), '/');
        if ($portable === $served || str_starts_with($portable, $served . '/')) {
            return null;
        }
    }
    try {
        $json = file_get_contents($real, length: 65537);
        $candidate = is_string($json) && strlen($json) <= 65536 ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
        $settings = is_array($candidate) ? $candidate : null;
    } catch (Throwable) {
        return null;
    }
    return $settings;
}

/** Narrow approvals override the full-cutover flag, including an explicit false. */
function discount_feature_approved(array $settings, string $feature): bool
{
    $key = match ($feature) {
        'submissions' => 'participant_cutover_approved',
        'verify' => 'admin_verification_approved',
        'reject' => 'admin_rejection_approved',
        'correction' => 'admin_correction_approved',
        'reporting' => 'financial_reporting_approved',
        'reminders' => 'reminder_cutover_approved',
        'notices' => 'submission_notice_cutover_approved',
    };
    $fallback = $settings['cutover_approved'] ?? null;
    if (in_array($feature, ['verify', 'reject', 'correction'], true) && array_key_exists('review_cutover_approved', $settings)) {
        $fallback = $settings['review_cutover_approved'];
    }
    if ((array_key_exists($key, $settings) ? $settings[$key] : $fallback) !== true) {
        return false;
    }
    return $feature !== 'submissions' || (
        ($settings['amount_policy'] ?? null) === 'exact_mapped_percentage'
        && (($settings['service_scope'] ?? null) === 'asp_wide'
            || (is_array($settings['offer_services'] ?? null) && $settings['offer_services'] !== []))
    );
}

/** Each gate probes only the shared objects it needs. No database work without deployment approval. */
function discount_activation_ready(string $feature): bool
{
    static $ready = [];
    $settings = discount_activation_settings();
    if ($settings === null || !discount_feature_approved($settings, $feature)) {
        return false;
    }
    if (array_key_exists($feature, $ready)) {
        return $ready[$feature];
    }
    try {
        require_once dirname(__DIR__, 3) . '/config/db.php';
        $pdo = \get_db_connection();
        $sql = match ($feature) {
            'submissions' => 'SELECT c.plan_id, p.card_id, p.member_submission_received, p.asp_submission_received,
                                    r.processing_result, e.original_payload, h.reconciliation_details, n.reservation_key,
                                    o.discount_percent, op.plan_id, oa.asp_id, l.login_instance_id, s.next_reminder_at
                FROM member_cards c, discount_purchases p, discount_request_events r, discount_submission_evidence e,
                     discount_reconciliation_history h, discount_notification_reservations n, discount_offers o,
                     discount_offer_card_plans op, discount_offer_asp_services oa, login_instances l,
                     discount_submission_reminders s',
            'verify', 'reject' => 'SELECT h.reconciliation_details, a.new_values FROM discount_reconciliation_history h, audit_logs a',
            'correction' => 'SELECT h.reconciliation_details, a.new_values, e.original_payload, r.processing_result, ch.audit_log_id
                FROM discount_reconciliation_history h, audit_logs a, discount_submission_evidence e,
                     discount_request_events r, discount_correction_history ch',
            'reporting' => 'SELECT reconciliation_details, purchase_id FROM discount_reconciliation_history',
            'reminders' => 'SELECT p.reconciliation_status, h.reconciliation_details, n.reservation_key, s.next_reminder_at,
                                    a.attempt_status, m.status
                FROM discount_purchases p, discount_reconciliation_history h, discount_notification_reservations n,
                     discount_submission_reminders s, discount_submission_reminder_attempts a, email_logs m',
            'notices' => 'SELECT p.member_submission_received, p.asp_submission_received, h.reconciliation_details, n.reservation_key, m.status
                FROM discount_purchases p, discount_reconciliation_history h, discount_notification_reservations n, email_logs m',
        };
        $pdo->query($sql . ' WHERE 1 = 0');
        // Trigger privileges are not required by the application account. The evidence writer
        // checks the original and reconciliation projection before every accepted submission.
        return $ready[$feature] = true;
    } catch (Throwable) {
        return $ready[$feature] = false;
    }
}

function approved_discount_reporting_evidence(): ?PdoDiscountEvidence
{
    return discount_activation_ready('reporting') ? new PdoDiscountEvidence() : null;
}

/** Validated scope and amounts come from the approved policy and the existing offer relationships. */
function discount_approved_offer_facts(PDO $pdo, array $verified, string $date, array $requested, array $settings): array|false|null
{
    $card = $requested['card_number'] ?? null;
    if ($card === null) {
        // A Member ID may identify several cards. Only an explicit card number can select one.
        return false;
    }
    $row = discount_purchased_offer($pdo, $verified, $card);
    if ($row === null || $row === false) {
        return $row;
    }
    $service = $requested['service_delivered'] ?? null;
    if (($settings['service_scope'] ?? null) !== 'asp_wide') {
        $approved = $settings['offer_services'][$row['offer_code']] ?? null;
        if (!is_array($approved)) {
            return null;
        }
        if (!in_array($service, $approved, true)) {
            return false;
        }
    }
    $context = ['card_number'=>$row['card_number'], 'service_delivered'=>$service];
    if (isset($requested['service_category'])) {
        if ($requested['service_category'] !== $row['category_name']) {
            return false;
        }
        $context['service_category'] = $row['category_name'];
    }
    if (isset($requested['service_date'])) {
        $serviceDate = $requested['service_date'];
        if (!Validation\isEligibilityDate($serviceDate) || $serviceDate > $date
            || $serviceDate < $row['activation_date'] || $serviceDate > $row['expiry_date']
            || ($row['offer_start_date'] !== null && $serviceDate < $row['offer_start_date'])
            || ($row['offer_end_date'] !== null && $serviceDate > $row['offer_end_date'])) {
            return false;
        }
        $context['service_date'] = $serviceDate;
    }
    $category = discount_id($row['category_id']);
    $asp = discount_id($verified['asp_id']);
    $context = ['card_number' => $row['card_number'], 'service_delivered' => $service];
    if (array_key_exists('service_category', $requested) && $requested['service_category'] !== null) {
        $catStmt = $pdo->prepare('SELECT name FROM business_categories WHERE id = ? AND is_active = 1 LIMIT 1');
        $catStmt->execute([$category]);
        $dbCatName = $catStmt->fetchColumn();
        if (!is_string($dbCatName) || trim($dbCatName) === '') {
            return null;
        }
        $context['service_category'] = trim($dbCatName);
    }
    if (array_key_exists('service_date', $requested) && $requested['service_date'] !== null) {
        $rawDate = trim((string) $requested['service_date']);
        if ($rawDate !== '') {
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rawDate, $dm) || !checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) {
                return false;
            }
            $context['service_date'] = $rawDate;
        }
    }
    if (array_key_exists('service_description', $requested) && $requested['service_description'] !== null) {
        $desc = trim((string) $requested['service_description']);
        if ($desc !== '') {
            if (mb_strlen($desc, 'UTF-8') > 500) {
                return false;
            }
            $context['service_description'] = $desc;
        }
    }
    return [
        'membership'=>[
            'member_id'=>discount_id($verified['member_id']), 'lookup_code'=>$verified['member_code'],
            'card_id'=>discount_id($row['card_id']), 'card_type'=>$row['card_type'], 'package_id'=>discount_id($row['plan_id']),
            'payment_verified'=>true, 'status'=>'active', 'activation_date'=>$row['activation_date'],
            'expiry_date'=>$row['expiry_date'], 'allowed_category_ids'=>[$category],
        ],
        'partner'=>['id'=>$asp,'category_id'=>$category,'active'=>true,'authorised'=>true],
        'offer'=>[
            'id'=>discount_id($row['offer_id']), 'partner_id'=>$asp, 'category_id'=>$category, 'type'=>'percentage',
            'approved'=>true, 'conditions_met'=>true,
            'min_percent'=>$row['discount_percent'], 'max_percent'=>$row['discount_percent'],
        ],
        'verified_context'=>$context,
    ];
}

function discount_notification_policy(array $settings): array
{
    $reminder = $settings['reminder'] ?? null;
    $notice = $settings['submission_notice'] ?? null;
    $mailbox = $settings['organisation_email'] ?? null;
    if (!is_string($mailbox) || filter_var($mailbox, FILTER_VALIDATE_EMAIL) === false) {
        $notice = null;
    }
    $reminderPolicy = null;
    if (is_array($reminder) && ($settings['participant_email_authority'] ?? null) === 'linked_account'
        && is_int($reminder['initial_delay'] ?? null) && is_int($reminder['max_reminders'] ?? null)
        && (!isset($reminder['repeat_delay']) || is_int($reminder['repeat_delay']))) {
        try {
            $reminderPolicy = new DiscountReminderPolicy($reminder['initial_delay'], $reminder['max_reminders'], $reminder['repeat_delay'] ?? null);
        } catch (\InvalidArgumentException) {
            // An invalid reminder policy must not arm reminders or disable the other workflows.
        }
    }
    return [
        $reminderPolicy,
        match ($notice) {
            'each_submission'=>new DiscountSubmissionNoticePolicy(DiscountSubmissionNoticeScope::Submission, static fn (): bool => true),
            'complete_purchase'=>new DiscountSubmissionNoticePolicy(DiscountSubmissionNoticeScope::Purchase,
                static fn (DiscountSubmissionEvent $event, array $purchase): bool =>
                    $purchase['member_entry'] !== null && $purchase['asp_entry'] !== null),
            default=>null,
        },
        $notice === null ? null : $mailbox,
    ];
}
