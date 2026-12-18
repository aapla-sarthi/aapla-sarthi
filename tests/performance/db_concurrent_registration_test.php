<?php
/**
 * Multi-process DB-backed Concurrent Registration + Card + Commission Stress Test.
 *
 * Supports:
 *   - 50, 100, 200, 300 parallel workers executing full registration + payment +
 *     CardProvisioner + CommissionService transactions simultaneously against MySQL80.
 *   - Synchronized duplicate financial event race (--dup-race) where N workers
 *     simultaneously invoke CommissionService::recordForMemberPayment on the same payment.
 *   - Captures launch duration separately from transaction execution duration and
 *     reconciles users, members, member_registrations, member_cards, payments, and commission_ledger.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

foreach ([
    'DB_HOST'     => '127.0.0.1',
    'DB_PORT'     => '3306',
    'DB_NAME'     => 'aapla_sarthi_integration_test',
    'DB_USERNAME' => 'root',
    'DB_PASSWORD' => 'root',
] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k] = $_SERVER[$k] = $v;
}

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/cards/CardProvisioner.php';
require_once dirname(__DIR__, 2) . '/includes/commission/CommissionService.php';

use AaplaSarthi\Cards\CardProvisioner;
use AaplaSarthi\Commission\CommissionService;

if (($argv[1] ?? '') === '--worker') {
    $idx = (int) ($argv[2] ?? 0);
    $runTag = (string) ($argv[3] ?? 'R0');
    $barrierFile = (string) ($argv[4] ?? '');
    if ($barrierFile !== '') {
        while (!is_file($barrierFile)) {
            usleep(2000);
        }
    }
    $t0 = microtime(true);
    $pdo = get_db_connection();
    $pdo->beginTransaction();
    try {
        $email = "conc_{$runTag}_{$idx}@example.com";
        $mobile = '97' . str_pad((string) ($idx % 100000000), 8, '0', STR_PAD_LEFT);
        $code = 'G' . $runTag . str_pad((string) $idx, 4, '0', STR_PAD_LEFT);
        $orderId = "ORD_{$runTag}_{$idx}";
        $txnId = "TXN_{$runTag}_{$idx}";

        $vId = (int) $pdo->query("SELECT id FROM vendors WHERE approval_status='approved' AND activation_status='active' LIMIT 1")->fetchColumn();
        if ($vId <= 0) {
            throw new RuntimeException('No approved active vendor fixture.');
        }

        $pdo->prepare("INSERT INTO users (email, mobile, password_hash, status) VALUES (?, ?, 'h', 'active')")
            ->execute([$email, $mobile]);
        $uId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO members (user_id, member_code, full_name, mobile, address, pincode, vendor_id, status) VALUES (?, ?, ?, ?, 'Pune', '411001', ?, 'active')")
            ->execute([$uId, $code, "Conc Member {$idx}", $mobile, $vId]);
        $mId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO member_registrations (member_id, vendor_id, registration_type, card_type, status, amount, terms_accepted) VALUES (?, ?, 'vendor', 'gold', 'successful', 299.00, 1)")
            ->execute([$mId, $vId]);
        $regId = (int) $pdo->lastInsertId();

        $pdo->prepare("INSERT INTO payments (registration_id, member_id, amount, gateway, gateway_order_id, gateway_transaction_id, status, verification_status, verification_date) VALUES (?, ?, 299.00, 'Razorpay', ?, ?, 'successful', 'verified', NOW())")
            ->execute([$regId, $mId, $orderId, $txnId]);
        $payId = (int) $pdo->lastInsertId();

        $cardId = CardProvisioner::ensureCardForRegistration($pdo, $regId);
        $comm = CommissionService::recordForMemberPayment($pdo, $payId, $uId);
        $pdo->commit();

        $ms = round((microtime(true) - $t0) * 1000, 1);
        echo json_encode(['ok' => true, 'idx' => $idx, 'ms' => $ms, 'card_id' => $cardId, 'comm' => $comm['amount'] ?? null]) . "\n";
        exit(0);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode(['ok' => false, 'idx' => $idx, 'err' => $e->getMessage()]) . "\n";
        exit(1);
    }
}

if (($argv[1] ?? '') === '--dup-worker') {
    $payId = (int) ($argv[2] ?? 0);
    $barrierFile = (string) ($argv[3] ?? '');
    if ($barrierFile !== '') {
        while (!is_file($barrierFile)) {
            usleep(2000);
        }
    }
    $pdo = get_db_connection();
    try {
        $res = CommissionService::recordForMemberPayment($pdo, $payId, null);
        echo json_encode($res) . "\n";
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['created' => false, 'error' => $e->getMessage()]) . "\n";
        exit(0);
    }
}

$workers = (int) ($argv[1] ?? 50);
$runTag = date('His') . random_int(10, 99);
$pdo = get_db_connection();

$vId = (int) $pdo->query("SELECT id FROM vendors WHERE approval_status='approved' AND activation_status='active' LIMIT 1")->fetchColumn();
if ($vId <= 0) {
    $pdo->exec("INSERT IGNORE INTO users (email, mobile, password_hash, status) VALUES ('conc_vendor@example.com', '9799999999', 'h', 'active')");
    $vuId = (int) $pdo->query("SELECT id FROM users WHERE email='conc_vendor@example.com'")->fetchColumn();
    $pdo->exec("INSERT IGNORE INTO vendors (user_id, vendor_code, business_name, contact_person, contact_number, email, address, pincode, approval_status, activation_status) VALUES ({$vuId}, 'VNDCONC1', 'Conc Vendor', 'Conc', '9799999999', 'conc_vendor@example.com', 'Pune', '411001', 'approved', 'active')");
    $vId = (int) $pdo->query("SELECT id FROM vendors WHERE vendor_code='VNDCONC1'")->fetchColumn();
}

$barrierFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "aapla_barrier_{$runTag}.go";
@unlink($barrierFile);

$procs = [];
$pipes = [];
$tLaunchStart = microtime(true);

for ($i = 1; $i <= $workers; $i++) {
    $cmd = PHP_BINARY . ' ' . escapeshellarg(__FILE__) . ' --worker ' . $i . ' ' . escapeshellarg($runTag) . ' ' . escapeshellarg($barrierFile);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe);
    if (is_resource($p)) {
        $procs[$i] = $p;
        $pipes[$i] = $pipe;
    }
}
$launchSec = microtime(true) - $tLaunchStart;

// Release all workers simultaneously
$tExecStart = microtime(true);
file_put_contents($barrierFile, 'GO');

$ok = 0;
$fail = 0;
$latencies = [];
$errors = [];

foreach ($procs as $i => $p) {
    $out = stream_get_contents($pipes[$i][1]);
    $err = stream_get_contents($pipes[$i][2]);
    fclose($pipes[$i][1]);
    fclose($pipes[$i][2]);
    $code = proc_close($p);
    $data = json_decode(trim((string) $out), true);
    if ($code === 0 && !empty($data['ok'])) {
        $ok++;
        $latencies[] = (float) $data['ms'];
    } else {
        $fail++;
        $errors[] = $data['err'] ?? trim($out . ' ' . $err);
    }
}
$execSec = max(0.001, microtime(true) - $tExecStart);
@unlink($barrierFile);

// Reconcile exact DB counts for this runTag before cleanup
$recUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE 'conc_{$runTag}_%'")->fetchColumn();
$recMembers = (int) $pdo->query("SELECT COUNT(*) FROM members WHERE member_code LIKE 'G{$runTag}%'")->fetchColumn();
$recRegs = (int) $pdo->query("SELECT COUNT(*) FROM member_registrations WHERE member_id IN (SELECT id FROM members WHERE member_code LIKE 'G{$runTag}%')")->fetchColumn();
$recCards = (int) $pdo->query("SELECT COUNT(*) FROM member_cards WHERE card_number LIKE 'G{$runTag}%'")->fetchColumn();
$recPayments = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE gateway_order_id LIKE 'ORD_{$runTag}_%'")->fetchColumn();
$recComms = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id IN (SELECT id FROM payments WHERE gateway_order_id LIKE 'ORD_{$runTag}_%')")->fetchColumn();
$recSum = (string) $pdo->query("SELECT COALESCE(SUM(commission_amount),0) FROM commission_ledger WHERE source_payment_id IN (SELECT id FROM payments WHERE gateway_order_id LIKE 'ORD_{$runTag}_%')")->fetchColumn();
$expectedSum = number_format($ok * 59.80, 2, '.', '');

// Synchronized duplicate financial event race (20 workers on 1 payment)
$dupRaceOk = true;
$dupInserted = 0;
$dupLedgerCount = 0;
$samplePayId = (int) $pdo->query("SELECT id FROM payments WHERE gateway_order_id = 'ORD_{$runTag}_1' LIMIT 1")->fetchColumn();
if ($samplePayId > 0) {
    $pdo->exec("DELETE FROM commission_ledger WHERE source_payment_id = {$samplePayId}");
    $dupBarrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "aapla_dup_{$runTag}.go";
    @unlink($dupBarrier);
    $dProcs = [];
    $dPipes = [];
    for ($j = 1; $j <= 20; $j++) {
        $cmd = PHP_BINARY . ' ' . escapeshellarg(__FILE__) . ' --dup-worker ' . $samplePayId . ' ' . escapeshellarg($dupBarrier);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipe);
        if (is_resource($p)) {
            $dProcs[$j] = $p;
            $dPipes[$j] = $pipe;
        }
    }
    file_put_contents($dupBarrier, 'GO');
    foreach ($dProcs as $j => $p) {
        $out = stream_get_contents($dPipes[$j][1]);
        fclose($dPipes[$j][1]);
        fclose($dPipes[$j][2]);
        proc_close($p);
        $d = json_decode(trim((string) $out), true);
        if (!empty($d['created'])) {
            $dupInserted++;
        }
    }
    @unlink($dupBarrier);
    $dupLedgerCount = (int) $pdo->query("SELECT COUNT(*) FROM commission_ledger WHERE source_payment_id = {$samplePayId}")->fetchColumn();
    $dupRaceOk = ($dupInserted === 1 && $dupLedgerCount === 1);
}

// Clean up synthetic stress rows
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
$pdo->exec("DELETE FROM commission_ledger WHERE source_payment_id IN (SELECT id FROM payments WHERE gateway_order_id LIKE 'ORD_{$runTag}_%')");
$pdo->exec("DELETE FROM payments WHERE gateway_order_id LIKE 'ORD_{$runTag}_%'");
$pdo->exec("DELETE FROM member_cards WHERE card_number LIKE 'G{$runTag}%'");
$pdo->exec("DELETE FROM member_registrations WHERE member_id IN (SELECT id FROM members WHERE member_code LIKE 'G{$runTag}%')");
$pdo->exec("DELETE FROM members WHERE member_code LIKE 'G{$runTag}%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'conc_{$runTag}_%'");
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

sort($latencies);
$cnt = count($latencies);
$avg = $cnt ? array_sum($latencies) / $cnt : 0.0;
$p95 = $cnt ? $latencies[(int) floor(0.95 * ($cnt - 1))] : 0.0;
$p99 = $cnt ? $latencies[(int) floor(0.99 * ($cnt - 1))] : 0.0;

echo "Concurrent DB Registration Stress Test ({$workers} parallel overlapping workers)\n";
echo "Succeeded: {$ok}/{$workers}, Failed: {$fail}, Launch: " . round($launchSec, 2) . "s, Exec: " . round($execSec, 2) . "s, Avg Tx: " . round($avg, 1) . "ms, P95: " . round($p95, 1) . "ms, P99: " . round($p99, 1) . "ms\n";
echo "Reconciliation: users={$recUsers}, members={$recMembers}, regs={$recRegs}, cards={$recCards}, payments={$recPayments}, comms={$recComms}, sum=Rs {$recSum} (expected Rs {$expectedSum})\n";
echo "Duplicate Race (20 parallel callbacks on 1 payment): created={$dupInserted}, ledger_rows={$dupLedgerCount} (" . ($dupRaceOk ? 'PASS' : 'FAIL') . ")\n";
if ($errors) {
    echo "Sample error: " . $errors[0] . "\n";
}
$reconciled = ($recUsers === $ok && $recMembers === $ok && $recRegs === $ok && $recCards === $ok && $recPayments === $ok && $recComms === $ok && $recSum === $expectedSum);
exit(($fail > 0 || !$reconciled || !$dupRaceOk) ? 1 : 0);
