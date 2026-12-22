<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** Baseline from database/seed.sql. Never replace an Admin rule or rewrite history. */
function cards_seed_test_commissions(PDO $db, string $expected): array
{
    if (!preg_match('/^cards_test(?:_[0-9]+)?$/D', $expected)
        || $db->query('SELECT DATABASE()')->fetchColumn() !== $expected
        || !str_starts_with($db->getAttribute(PDO::ATTR_CONNECTION_STATUS), '127.0.0.1 ')
        || $db->inTransaction()) {
        throw new RuntimeException('Expected a local, isolated cards test connection.');
    }

    $baseline = ['vendor'=>'20.00', 'distributor'=>'10.00'];
    $start = '2025-01-01';
    $db->beginTransaction();
    try {
        $rows = $db->query("SELECT recipient_type,commission_percent,is_active,effective_from,effective_to
            FROM commission_rules WHERE transaction_type='member_registration' FOR UPDATE");
        $missing = $baseline;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['effective_from'] !== $start && (!$row['is_active']
                || ($row['effective_to'] !== null && $row['effective_to'] < $start))) {
                continue;
            }
            $role = $row['recipient_type'];
            if (!isset($missing[$role]) || (int)$row['is_active'] !== 1 || $row['effective_from'] !== $start
                || $row['effective_to'] !== null || $row['commission_percent'] !== $baseline[$role]) {
                throw new DomainException('Conflicting membership rate. Review existing rules before seeding.');
            }
            unset($missing[$role]);
        }
        $stmt = $db->prepare("INSERT INTO commission_rules
            (recipient_type,transaction_type,commission_percent,is_active,effective_from,effective_to)
            VALUES (?,'member_registration',?,1,?,NULL)");
        foreach ($missing as $role=>$rate) {
            $stmt->execute([$role,$rate,$start]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Unexpected commission insert count.');
            }
        }
        $db->commit();
        return ['inserted'=>count($missing),'updated'=>0,'unchanged'=>count($baseline)-count($missing)];
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argv !== [$argv[0], '--apply=cards_test']) {
        exit("Expected --apply=cards_test\n");
    }
    require_once dirname(__DIR__, 3).'/config/db.php';
    $cfg = db_config();
    $db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=cards_test;charset=utf8mb4',
        $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    echo json_encode(cards_seed_test_commissions($db, 'cards_test'), JSON_THROW_ON_ERROR), PHP_EOL;
}
