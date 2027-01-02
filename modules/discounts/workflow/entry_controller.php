<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use PDO;

require_once __DIR__ . '/request_boundary.php';
require_once __DIR__ . '/eligibility_resolver.php';
require_once __DIR__ . '/../storage/review.php';

/** Entry form view model for Member 1. A lookup failure must never be displayed as an empty list. */
function discount_entry_form(PDO $pdo, DiscountFormTokens $tokens, int $offset = 0): array
{
    $actor = resolve_discount_participant($pdo);
    if (!$actor) {
        throw new SubmissionRejected('FORBIDDEN');
    }
    $pending = list_pending_discount_purchases($pdo, $actor, 26, $offset);
    $ready = $tokens->hasUniqueLogin() && approved_discount_dependencies()->ready();
    $aspProfile = null;
    $offers = [];
    if (!defined('DISCOUNT_SPRINT_TESTS') && !defined('DISCOUNT_CLI_TESTS')
        && \PDO::getAvailableDrivers() !== [] && $actor->entryMode === 'ASP') {
        $spStmt = $pdo->prepare(
            "SELECT sp.asp_code, sp.business_name, bc.name AS category_name, bsc.name AS subcategory_name
             FROM service_providers sp
             LEFT JOIN business_categories bc ON bc.id = sp.category_id
             LEFT JOIN business_categories bsc ON bsc.id = sp.subcategory_id
             WHERE sp.id = CAST(:id AS UNSIGNED)
             LIMIT 1"
        );
        $spStmt->execute(['id' => $actor->profileId]);
        $aspProfile = $spStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $offerStmt = $pdo->prepare(
            "SELECT o.id, o.offer_code, o.name, o.discount_percent, o.valid_from, o.valid_until
             FROM discount_offers o
             WHERE o.status = 'active'
               AND o.is_active = 1
               AND (o.valid_from IS NULL OR DATE(o.valid_from) <= CURRENT_DATE)
               AND (o.valid_until IS NULL OR DATE(o.valid_until) >= CURRENT_DATE)
               AND (
                   o.asp_id = CAST(:asp_direct AS UNSIGNED)
                   OR EXISTS (
                       SELECT 1 FROM discount_offer_asp_services oas
                       WHERE oas.offer_id = o.id AND oas.asp_id = CAST(:asp_svc AS UNSIGNED)
                   )
               )
             ORDER BY o.id ASC"
        );
        $offerStmt->execute(['asp_direct' => $actor->profileId, 'asp_svc' => $actor->profileId]);
        $offers = $offerStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    return [
        'role' => $actor->entryMode, 'pending' => array_slice($pending, 0, 25),
        'has_more' => count($pending) > 25, 'offset' => $offset, 'ready' => $ready,
        'csrf_token' => \generate_csrf_token(),
        // A GET, refresh or pagination never allocates a form grant.
        'form_token' => null,
        'asp_profile' => $aspProfile,
        'offers' => $offers,
    ];
}

/** Called after the endpoint has verified POST, CSRF and the active participant. */
function discount_entry_grant(DiscountParticipant $actor, DiscountFormTokens $tokens, DiscountDependencies $dependencies): array
{
    if (!$tokens->hasUniqueLogin() || !$dependencies->ready()) {
        return discount_failure('UNAVAILABLE');
    }
    try {
        return ['success' => true, 'code' => 'FORM_READY', 'form_token' => $tokens->issue($actor, time())];
    } catch (DiscountFormTokenLimit) {
        return [
            'success' => false, 'code' => 'FORM_LIMIT',
            'message' => 'You have too many active forms. Use an existing form or try again after a form expires.',
        ];
    }
}

/** Only immutable public receipts and fixed workflow messages may enter the result view. */
function discount_public_result(array $result): array
{
    $code = $result['code'] ?? null;
    if (($result['success'] ?? null) === true && in_array($code, ['ACCEPTED', 'REPLAYED'], true)) {
        $refs = new DiscountReferences();
        if (is_string($result['purchase_reference'] ?? null) && is_string($result['reference_id'] ?? null)
            && $refs->acceptsPurchase($result['purchase_reference']) && $refs->acceptsSubmission($result['reference_id'])) {
            return [
                'success' => true, 'code' => $code,
                'message' => $code === 'ACCEPTED' ? 'Your entry was saved.' : 'Your original receipt was recovered.',
                'purchase_reference' => $result['purchase_reference'], 'reference_id' => $result['reference_id'],
            ];
        }
    }
    return discount_failure(is_string($code) ? $code : 'UNAVAILABLE');
}

/**
 * Return an opaque handle for a session-scoped redirect. A retry may only reuse the original
 * server-held submission. No changed fields or CSRF tokens are carried over from that submission.
 */
function process_discount_entry(
    array $post,
    DiscountRequestBoundary $boundary,
    DiscountFormTokens $tokens,
    ?DiscountValidator $validator,
    ?DiscountStore $store,
): string {
    if (!$boundary->isPost()) {
        throw new SubmissionRejected('INVALID_REQUEST');
    }
    $actor = $boundary->currentParticipant();
    if (!$actor) {
        throw new SubmissionRejected('FORBIDDEN');
    }
    $now = time();
    $csrf = $post['csrf_token'] ?? null;
    if (!is_string($csrf) || $csrf === '' || !$boundary->verifyCsrf($csrf)) {
        return $tokens->flash($actor, discount_failure('FORBIDDEN'), $now);
    }
    if (!discount_request_within_limits($post)) {
        return $tokens->flash($actor, discount_failure('INVALID_INPUT'), $now);
    }
    if (array_key_exists('resume', $post)) {
        if (!is_string($post['resume']) || array_diff(array_keys($post), ['resume', 'csrf_token'])) {
            return $tokens->flash($actor, discount_failure('INVALID_REQUEST'), $now);
        }
        $original = $tokens->recover($actor, $post['resume'], $now);
        if (!$original) {
            return $tokens->flash($actor, discount_failure('FORBIDDEN'), $now);
        }
        $post = $original + ['csrf_token' => $csrf];
    }
    $token = $post['form_token'] ?? null;
    $candidate = null;
    if (is_string($token) && $tokens->accepts($actor, $token, $now)
        && in_array($post['action'] ?? null, ['initiate', 'join'], true)) {
        $action = $post['action'];
        $ref = $post['purchase_reference'] ?? null;
        if (($action === 'initiate' && ($ref === null || $ref === ''))
            || ($action === 'join' && is_string($ref) && (new DiscountReferences())->acceptsPurchase($ref))) {
            try {
                $candidate = [
                    'action' => $action, 'form_token' => $token,
                    'purchase_reference' => $action === 'join' ? $ref : null,
                ] + discount_request_details($post);
                if (!discount_request_within_limits($candidate)) {
                    return $tokens->flash($actor, discount_failure('INVALID_INPUT'), $now);
                }
            } catch (\InvalidArgumentException) {
                return $tokens->flash($actor, discount_failure('INVALID_INPUT'), $now);
            }
        }
        $pending = $tokens->pendingRetry($actor, $token, $now);
        if ($pending !== null && $candidate !== $pending) {
            return $tokens->flash($actor, discount_failure('RETRY_CONFLICT'), $now);
        }
    }
    $attempt = new DiscountAttempt();
    $result = discount_public_result(submit_discount($post, $boundary, $validator, $store, attempt: $attempt));
    $confirmedAbsent = $attempt->receiptAbsent
        && in_array($attempt->status, [
            DiscountAttemptStatus::BeforeWrite, DiscountAttemptStatus::RolledBack, DiscountAttemptStatus::Rejected,
        ], true);
    if (is_string($token) && ($result['success'] || $confirmedAbsent)) {
        $tokens->clearRecovery($token);
    }

    // Keep prior evidence if this attempt never established receipt absence under the token lock.
    $retry = null;
    if ($candidate !== null && $result['code'] === 'UNAVAILABLE') {
        $retry = $attempt->status === DiscountAttemptStatus::Uncertain
            ? $candidate : $tokens->pendingRetry($actor, $token, $now);
    }
    return $tokens->flash($actor, $result, $now, $retry);
}
