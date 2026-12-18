<?php
/**
 * Shared Membership Card Provisioner (used by Team F Vendor Registration & Team B).
 *
 * Ensures every verified paid registration has a corresponding member_cards row
 * with the authoritative paid card dates:
 *   - Registration Date = successful registration/payment timestamp
 *   - Activation Date   = Registration Date + 30 Days
 *   - Expiry Date       = Activation Date + 1 Year - 1 Day
 */
declare(strict_types=1);

namespace AaplaSarthi\Cards;

use DateTimeImmutable;
use PDO;

final class CardProvisioner
{
    public static function ensureCardForRegistration(PDO $pdo, int $registrationId): ?int
    {
        $exists = $pdo->prepare('SELECT id FROM member_cards WHERE registration_id = ? LIMIT 1');
        $exists->execute([$registrationId]);
        $cardId = $exists->fetchColumn();
        if ($cardId) {
            return (int) $cardId;
        }

        $regStmt = $pdo->prepare(
            "SELECT mr.id, mr.member_id, mr.card_type, mr.registration_date, mr.status,
                    m.member_code
               FROM member_registrations mr
               INNER JOIN members m ON m.id = mr.member_id
              WHERE mr.id = ?
              LIMIT 1"
        );
        $regStmt->execute([$registrationId]);
        $reg = $regStmt->fetch(PDO::FETCH_ASSOC);
        if (!$reg || !in_array((string) $reg['card_type'], ['health', 'gold'], true)) {
            return null;
        }

        $regDt = new DateTimeImmutable((string) ($reg['registration_date'] ?? 'now'));
        $actDt = $regDt->modify('+30 days');
        $expDt = $actDt->modify('+1 year -1 day');
        $today = new DateTimeImmutable('today');
        $cardStatus = $actDt->format('Y-m-d') <= $today->format('Y-m-d') ? 'active' : 'inactive';

        $prefix = $reg['card_type'] === 'gold' ? 'G' : 'H';
        $cardNumber = !empty($reg['member_code'])
            ? (string) $reg['member_code']
            : ($prefix . date('Y') . str_pad((string) $registrationId, 6, '0', STR_PAD_LEFT));

        $pdo->prepare(
            "UPDATE member_registrations
                SET activation_date = COALESCE(activation_date, ?),
                    expiry_date = COALESCE(expiry_date, ?)
              WHERE id = ?"
        )->execute([
            $actDt->format('Y-m-d H:i:s'),
            $expDt->format('Y-m-d'),
            $registrationId,
        ]);

        $verificationToken = bin2hex(random_bytes(32));

        $pdo->prepare(
            "INSERT INTO member_cards
                (registration_id, member_id, card_number, card_type, verification_token,
                 registration_date, payment_date, activation_date, expiry_date, status, generation_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')"
        )->execute([
            $registrationId,
            (int) $reg['member_id'],
            $cardNumber,
            (string) $reg['card_type'],
            $verificationToken,
            $regDt->format('Y-m-d H:i:s'),
            $regDt->format('Y-m-d H:i:s'),
            $actDt->format('Y-m-d H:i:s'),
            $expDt->format('Y-m-d'),
            $cardStatus,
        ]);

        $newId = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE members SET status = 'active' WHERE id = ? AND status = 'pending'")
            ->execute([(int) $reg['member_id']]);

        return $newId;
    }
}
