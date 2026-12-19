<?php
declare(strict_types=1);

namespace AaplaSarthi\Discounts;

use RuntimeException;

require_once __DIR__ . '/submission.php';

/**
 * Session-only grants. Team G rotates the PHP session ID during a login. The session's
 * random key survives safe rotation and the login epoch invalidates previous grants.
 * Database receipts remain the only authority for successful writes.
 */
final class DiscountFormTokenLimit extends RuntimeException {}

final class DiscountFormTokens
{
    private array $state;
    private const MAX_GRANTS = 64;

    public function __construct(
        array &$session,
        private readonly int $lifetime,
        private readonly int $login,
        private readonly ?string $loginInstance = null,
    ) {
        if ($lifetime <= 0 || $login <= 0) {
            throw new RuntimeException('Invalid session context.');
        }
        if (($session['team_d']['login'] ?? null) !== $login
            || ($session['team_d']['login_instance'] ?? null) !== $loginInstance) {
            $session['team_d'] = [
                'login' => $login, 'login_instance' => $loginInstance,
                'key' => \random_bytes(32), 'grants' => [], 'messages' => [],
            ];
        }
        $this->state =& $session['team_d'];
    }

    public static function current(): self
    {
        $user = \current_user();
        $login = $user['logged_in_at'] ?? null;
        $instance = $user['login_instance_id'] ?? null;
        if (session_status() !== PHP_SESSION_ACTIVE || !is_int($login)) {
            throw new RuntimeException('Authenticated session required.');
        }
        $instance = is_string($instance) && preg_match('/\A[a-f0-9]{64}\z/', $instance) === 1 ? $instance : null;
        return new self($_SESSION, (int) ini_get('session.gc_maxlifetime'), $login, $instance);
    }

    public function hasUniqueLogin(): bool
    {
        return $this->loginInstance !== null;
    }

    private function owner(DiscountParticipant $actor): array
    {
        return [$actor->userId, $actor->entryMode, $actor->profileId, $this->login];
    }

    private function key(string $token): string
    {
        return hash_hmac('sha256', $token, $this->state['key']);
    }

    public function clean(int $now): void
    {
        foreach (['grants', 'messages'] as $bucket) {
            foreach ($this->state[$bucket] as $id => $record) {
                $expiredGrant = isset($record['retry']['form_token'])
                    && !isset($this->state['grants'][$this->key($record['retry']['form_token'])]);
                if ($expiredGrant || $record['issued'] > $now || $now - $record['issued'] >= $this->lifetime) {
                    unset($this->state[$bucket][$id]);
                }
            }
        }
    }

    public function issue(DiscountParticipant $actor, int $now): string
    {
        $this->clean($now);
        if (count($this->state['grants']) >= self::MAX_GRANTS) {
            // Never silently evict another tab's live recovery grant.
            throw new DiscountFormTokenLimit('Too many active forms.');
        }
        $token = (new DiscountReferences())->formToken();
        $key = $this->key($token);
        if (isset($this->state['grants'][$key])) {
            throw new RuntimeException('Form token unavailable.');
        }
        $this->state['grants'][$key] = ['issued' => $now, 'owner' => $this->owner($actor)];
        return $token;
    }

    public function accepts(DiscountParticipant $actor, string $token, int $now): bool
    {
        $this->clean($now);
        return (new DiscountReferences())->acceptsFormToken($token)
            && ($this->state['grants'][$this->key($token)]['owner'] ?? null) === $this->owner($actor);
    }

    /** A redirect handle is independent of the token. Store only the authorised recovery input on uncertainty. */
    public function flash(DiscountParticipant $actor, array $message, int $now, ?array $retry = null): string
    {
        $this->clean($now);
        // Uncertain writes have a separate bound of one message per live grant.
        // A flood of unrelated notices must never discard a different tab's recovery link.
        if ($retry !== null) {
            if (!discount_request_within_limits($retry) || !is_string($retry['form_token'] ?? null)
                || !$this->accepts($actor, $retry['form_token'], $now)) {
                throw new RuntimeException('Recovery grant unavailable.');
            }
            foreach ($this->state['messages'] as $id => $record) {
                if (($record['retry']['form_token'] ?? null) === $retry['form_token']) {
                    if ($record['owner'] !== $this->owner($actor) || $record['retry'] !== $retry) {
                        throw new RuntimeException('Recovery conflict.');
                    }
                    return $id;
                }
            }
        } else {
            $notices = array_filter($this->state['messages'], static fn(array $m) => $m['retry'] === null);
            if (count($notices) >= self::MAX_GRANTS) {
                unset($this->state['messages'][array_key_first($notices)]);
            }
        }
        $id = bin2hex(\random_bytes(16));
        $this->state['messages'][$id] = [
            'issued' => $now, 'owner' => $this->owner($actor), 'message' => $message, 'retry' => $retry,
        ];
        return $id;
    }

    public function result(DiscountParticipant $actor, string $id, int $now): ?array
    {
        $this->clean($now);
        $item = $this->state['messages'][$id] ?? null;
        if (!$item || $item['owner'] !== $this->owner($actor)) {
            return null;
        }
        if ($item['retry'] === null) {
            unset($this->state['messages'][$id]);
        }
        return $item['message'] + ['can_retry' => $this->recover($actor, $id, $now) !== null];
    }

    public function recover(DiscountParticipant $actor, string $id, int $now): ?array
    {
        $this->clean($now);
        $record = $this->state['messages'][$id] ?? null;
        $request = $record['retry'] ?? null;
        return $request !== null && $record['owner'] === $this->owner($actor)
            && $this->accepts($actor, $request['form_token'], $now) ? $request : null;
    }

    public function pendingRetry(DiscountParticipant $actor, string $token, int $now): ?array
    {
        if (!$this->accepts($actor, $token, $now)) {
            return null;
        }
        foreach ($this->state['messages'] as $record) {
            if ($record['owner'] === $this->owner($actor) && ($record['retry']['form_token'] ?? null) === $token) {
                return $record['retry'];
            }
        }
        return null;
    }

    public function clearRecovery(string $token): void
    {
        foreach ($this->state['messages'] as $id => $record) {
            if (($record['retry']['form_token'] ?? null) === $token) {
                unset($this->state['messages'][$id]);
            }
        }
    }
}
