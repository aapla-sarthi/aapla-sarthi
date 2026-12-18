<?php
/**
 * Central Server-Side Referral Tracker (Vendor & Distributor Links).
 *
 * Preserves validated referral attribution in $_SESSION['as_referral'] across
 * page refreshes, multi-step registration, login, payment redirects, and retries.
 */
declare(strict_types=1);

namespace AaplaSarthi\Referral;

use PDO;
use Throwable;

final class ReferralTracker
{
    public const SESSION_KEY = 'as_referral';
    public const TTL_SECONDS = 2592000; // 30 days

    /**
     * Capture and validate ?ref=<code> (or ?vendor= / ?distributor=) from request into session.
     *
     * @return array{type: string, id: int, code: string}|null
     */
    public static function captureFromRequest(?PDO $pdo, array $query): ?array
    {
        $rawCode = strtoupper(trim((string) ($query['ref'] ?? $query['referral'] ?? '')));
        if ($rawCode === '' || $pdo === null) {
            return self::current();
        }
        if (!preg_match('/^[A-Z]{2,6}[_-]?[A-Z0-9_-]{2,24}$/', $rawCode)) {
            return self::current();
        }

        $resolved = self::resolveCode($pdo, $rawCode);
        if ($resolved !== null) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION[self::SESSION_KEY] = [
                    'type'        => $resolved['type'],
                    'id'          => $resolved['id'],
                    'code'        => $resolved['code'],
                    'captured_at' => time(),
                    'expires_at'  => time() + self::TTL_SECONDS,
                ];
            }
            return $resolved;
        }
        return self::current();
    }

    /**
     * Validate a referral code against active & approved vendors or distributors.
     *
     * @return array{type: string, id: int, code: string}|null
     */
    public static function resolveCode(PDO $pdo, string $code): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '') {
            return null;
        }
        try {
            $vStmt = $pdo->prepare(
                "SELECT id, vendor_code FROM vendors
                  WHERE vendor_code = ? AND approval_status = 'approved' AND activation_status = 'active'
                  LIMIT 1"
            );
            $vStmt->execute([$code]);
            $v = $vStmt->fetch(PDO::FETCH_ASSOC);
            if ($v) {
                return ['type' => 'vendor', 'id' => (int) $v['id'], 'code' => (string) $v['vendor_code']];
            }

            $dStmt = $pdo->prepare(
                "SELECT id, distributor_code FROM distributors
                  WHERE distributor_code = ? AND approval_status = 'approved' AND activation_status = 'active'
                  LIMIT 1"
            );
            $dStmt->execute([$code]);
            $d = $dStmt->fetch(PDO::FETCH_ASSOC);
            if ($d) {
                return ['type' => 'distributor', 'id' => (int) $d['id'], 'code' => (string) $d['distributor_code']];
            }
        } catch (Throwable $e) {
            error_log('[ReferralTracker::resolveCode] ' . $e->getMessage());
        }
        return null;
    }

    /**
     * Return active session-persisted referral attribution if not expired.
     *
     * @return array{type: string, id: int, code: string}|null
     */
    public static function current(): ?array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $ref = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($ref) || empty($ref['id']) || empty($ref['type']) || empty($ref['code'])) {
            return null;
        }
        if ((int) ($ref['expires_at'] ?? 0) < time()) {
            unset($_SESSION[self::SESSION_KEY]);
            return null;
        }
        return [
            'type' => (string) $ref['type'],
            'id'   => (int) $ref['id'],
            'code' => (string) $ref['code'],
        ];
    }

    public static function clear(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION[self::SESSION_KEY]);
        }
    }
}
