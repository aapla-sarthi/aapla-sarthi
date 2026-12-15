<?php
/**
 * Email templates the Admin can edit (brief section 14).
 *
 * Stored in website_settings, one row per email: setting_key "email_template.<event>",
 * JSON {"enabled", "subject", "body"}. Until the Admin saves one, the text below is used.
 *
 * Any module can use this file on its own (it needs only a PDO connection):
 *
 *     require_once __DIR__ . '/../admin/includes/email_templates_lib.php';
 *     $mail = email_template($pdo, 'application_approved', ['name' => $name, 'role' => 'Authorised Vendor', ...]);
 *     if ($mail) { send $mail['subject'] and $mail['body'] (plain text); }   // null = switched off by the Admin
 */

// event => [label, who receives it, placeholders, subject, body]
const EMAIL_TEMPLATES = [
    'member_registered' => ['Member registration', 'Member', ['name', 'member_id', 'card_type'],
        'Your {site_name} registration is received',
        "Dear {name},\n\nThank you for registering with {site_name}.\n\nMember ID: {member_id}\nCard: {card_type}\n\nRegards,\n{site_name}"],
    'payment_success' => ['Successful payment', 'Member', ['name', 'amount', 'transaction_id', 'card_type'],
        'Payment received – {site_name}',
        "Dear {name},\n\nWe have received your payment.\n\nCard: {card_type}\nAmount: {amount}\nTransaction ID: {transaction_id}\n\nRegards,\n{site_name}"],
    'card_ready' => ['Digital card ready', 'Member', ['name', 'card_type', 'card_number', 'activation_date', 'card_link'],
        'Your {card_type} is ready',
        "Dear {name},\n\nYour digital card is ready.\n\nCard: {card_type}\nCard number: {card_number}\nActive from: {activation_date}\n\nDownload your card: {card_link}\n\nRegards,\n{site_name}"],
    'vendor_application' => ['New vendor application', 'Admin', ['business_name', 'contact_person', 'contact_number', 'pincode'],
        'New Authorised Vendor application: {business_name}',
        "A new Authorised Vendor application is waiting for review.\n\nBusiness: {business_name}\nContact person: {contact_person}\nContact number: {contact_number}\nPincode: {pincode}\n\nPlease review it in the Admin Dashboard."],
    'distributor_application' => ['New distributor application', 'Admin', ['name', 'contact_number', 'pincode'],
        'New Distributor application: {name}',
        "A new Distributor application is waiting for review.\n\nName: {name}\nContact number: {contact_number}\nPincode: {pincode}\n\nPlease review it in the Admin Dashboard."],
    'asp_application' => ['New service provider application', 'Support', ['business_name', 'category', 'contact_person', 'contact_number', 'pincode'],
        'New Authorised Service Provider application: {business_name}',
        "A new Authorised Service Provider application is waiting for review.\n\nBusiness: {business_name}\nCategory: {category}\nContact person: {contact_person}\nContact number: {contact_number}\nPincode: {pincode}\n\nPlease review it in the Admin Dashboard."],
    'application_approved' => ['Application approved', 'Applicant', ['name', 'role', 'code', 'login_link'],
        'Your {role} application is approved',
        "Dear {name},\n\nYour {role} application has been approved.\n\nYour ID: {code}\nLog in here: {login_link}\n\nRegards,\n{site_name}"],
    'application_rejected' => ['Application rejected', 'Applicant', ['name', 'role', 'reason'],
        'Update on your {role} application',
        "Dear {name},\n\nWe are unable to approve your {role} application.\n\nReason: {reason}\n\nRegards,\n{site_name}"],
    'discount_entry' => ['Discount entry', 'Member and service provider', ['name', 'reference', 'business_name', 'bill_amount', 'discount_amount', 'payable_amount'],
        'Discount entry recorded: {reference}',
        "Dear {name},\n\nA discount entry has been recorded.\n\nReference: {reference}\nService provider: {business_name}\nBill amount: {bill_amount}\nDiscount: {discount_amount}\nPayable: {payable_amount}\n\nRegards,\n{site_name}"],
    'admin_alert' => ['Important admin alert', 'Admin', ['title', 'message', 'date'],
        '{site_name} alert: {title}',
        "{message}\n\nDate: {date}"],
    'password_reset' => ['Password reset', 'User', ['name', 'reset_link', 'expires_in'],
        'Reset your {site_name} password',
        "Dear {name},\n\nUse this link to set a new password:\n{reset_link}\n\nThe link works for {expires_in}. If you did not ask for this, you can ignore this email.\n\nRegards,\n{site_name}"],
    'card_renewal_reminder' => ['Card renewal reminder', 'Member', ['name', 'card_type', 'card_number', 'expiry_date', 'renewal_amount', 'renewal_link'],
        'Your {card_type} expires on {expiry_date}',
        "Dear {name},\n\nYour {card_type} ({card_number}) expires on {expiry_date}.\n\nRenewal amount: {renewal_amount}\nRenew here: {renewal_link}\n\nRegards,\n{site_name}"],
    'card_expired' => ['Card expired', 'Member', ['name', 'card_type', 'card_number', 'expiry_date', 'renewal_link'],
        'Your {card_type} has expired',
        "Dear {name},\n\nYour {card_type} ({card_number}) expired on {expiry_date}.\n\nRenew here: {renewal_link}\n\nRegards,\n{site_name}"],
];
// Without this email users are locked out, so it stays on and must keep its link.
const EMAIL_ALWAYS_ON = ['password_reset' => 'reset_link'];

function email_template_key(string $event): string
{
    return 'email_template.' . $event;
}

/** The saved template, or the standard text: ['enabled' => bool, 'subject' => ..., 'body' => ..., 'edited' => bool]. */
function email_template_load(PDO $pdo, string $event): array
{
    [, , , $subject, $body] = EMAIL_TEMPLATES[$event];
    $s = $pdo->prepare('SELECT setting_value FROM website_settings WHERE setting_key = ?');
    $s->execute([email_template_key($event)]);
    $saved = json_decode((string) $s->fetchColumn(), true);
    if (!is_array($saved)) {
        return ['enabled' => true, 'subject' => $subject, 'body' => $body, 'edited' => false];
    }
    return [
        'enabled' => isset(EMAIL_ALWAYS_ON[$event]) || !empty($saved['enabled']),
        'subject' => (string) ($saved['subject'] ?? $subject),
        'body'    => (string) ($saved['body'] ?? $body),
        'edited'  => true,
    ];
}

/** Subject and plain-text body with the details filled in, or null when the Admin has switched this email off. */
function email_template(PDO $pdo, string $event, array $values = []): ?array
{
    if (!isset(EMAIL_TEMPLATES[$event])) {
        throw new InvalidArgumentException("Unknown email template: {$event}");
    }
    $t = email_template_load($pdo, $event);
    if (!$t['enabled']) {
        return null;
    }
    $site = $pdo->query("SELECT setting_value FROM website_settings WHERE setting_key = 'site_name'")->fetchColumn();
    $values += ['site_name' => $site ?: 'Aapla Sarthi'];
    $fill = [];
    foreach ([...EMAIL_TEMPLATES[$event][2], 'site_name'] as $name) {
        $fill['{' . $name . '}'] = (string) ($values[$name] ?? '');
    }
    return [
        // One line only, so a value can never add extra email headers.
        'subject' => trim(preg_replace('/[\r\n]+/', ' ', strtr($t['subject'], $fill))),
        'body'    => strtr($t['body'], $fill),
    ];
}

/** Placeholders written in the text that this email cannot fill in. */
function email_template_unknown(string $event, string $text): array
{
    preg_match_all('/\{([^{}\s]*)\}/', $text, $m);
    return array_values(array_unique(array_diff($m[1], EMAIL_TEMPLATES[$event][2], ['site_name'])));
}
