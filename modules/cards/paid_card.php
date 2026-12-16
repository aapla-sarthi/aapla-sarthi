<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/card_payments.php';
require_role(['member'], 'login.php');
header('Cache-Control: private, no-store');
$db = cards_payment_db();
$user = (int)current_user_id();
cards_refresh_status($db, $user);
$cards = cards_query($db, "SELECT c.id,c.card_type,c.card_number,c.registration_date,
    c.payment_date,c.activation_date,c.expiry_date,m.member_code,m.full_name,m.photograph_path
    FROM member_cards c JOIN members m ON m.id=c.member_id
    JOIN member_registrations r ON r.id=c.registration_id AND r.member_id=m.id AND r.card_type=c.card_type
    WHERE c.id=? AND m.user_id=? AND c.status='active' AND c.payment_date IS NOT NULL
    AND r.amount>0 AND r.status='successful' AND r.registration_type<>'health_awareness'
    AND m.status IN ('approved','active') AND DATE(c.activation_date)<=CURDATE() AND c.expiry_date>=CURDATE()",
    [(int)filter_input(INPUT_GET,'card_id',FILTER_VALIDATE_INT),$user])->fetchAll(PDO::FETCH_ASSOC);
if (!$cards) {
    http_response_code(404);
    exit('Active membership card unavailable.');
}
paid_add_starts($db,$cards);
$c = $cards[0];
$photo = (string)$c['photograph_path'];
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" href="../../assets/images/favicon.png">
<title><?= e($c['card_number']) ?> · Aapla Sarthi</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#edf2f9;color:#102858;font:16px Arial,sans-serif}
main{max-width:560px;margin:9vh auto;padding:16px}
article{container-type:inline-size;background:white;border:1px solid #aebed7;border-radius:3.5%/5.5%;overflow:hidden;aspect-ratio:85.6/54}
header,section,footer{display:flex;align-items:center;justify-content:space-between}
header{background:#173a8a;color:white;padding:3cqw 5cqw;font:bold 4.1cqw Arial;border-bottom:1.2cqw solid #ffdf00}
header span{font-size:3cqw;color:#ffdf00}section{height:33cqw;padding:2cqw 5cqw;gap:3cqw}
section div{min-width:0}img{flex-shrink:0;width:20cqw;height:25cqw;object-fit:cover;border-radius:2cqw}
b{display:block;font-size:3.6cqw;overflow-wrap:anywhere}small{display:block;color:#43618b;font-size:2.6cqw;margin:1cqw 0}
footer{margin:0 5cqw;border-top:1px solid #aebed7;padding-top:2cqw}footer b{font-size:3.25cqw}
nav{display:flex;justify-content:space-between;align-items:center;margin:24px 0}button{padding:12px 16px;background:#173a8a;color:white;border:0;border-radius:8px;cursor:pointer}
@media print{body{background:white;print-color-adjust:exact}main{margin:0;padding:0;width:85.6mm}nav,p{display:none}article{height:54mm;break-inside:avoid}}
</style></head><body><main>
<article>
<header>Aapla Sarthi <span>Aapla Suvidha <?= e(ucfirst($c['card_type'])) ?> Card</span></header>
<section><div><b style="font-size:<?= mb_strlen($c['full_name']) > 80 ? '2.3' : '3.6' ?>cqw"><?= e($c['full_name']) ?></b><small>Member <?= e($c['member_code']) ?></small>
<b><?= e($c['card_number']) ?></b></div>
<?php if (preg_match('~^assets/uploads/members/[a-zA-Z0-9_.-]+\.(?:jpe?g|webp|png)$~iD',$photo)): ?>
<img src="../../<?= e($photo) ?>" alt="Member photograph">
<?php endif; ?></section>
<footer><div><small>Registration Date</small><b><?= e(paid_date($c['registration_date'])) ?></b></div>
<div><small>Validity Period</small><b><?= e(paid_period($c)) ?></b></div></footer>
</article>
<nav><a href="dashboard.php">Back to dashboard</a><button onclick="window.print()">Print or save PDF</button></nav>
<p>For a physical card, print at 100% scale with headers and footers off. Trim to the card border.</p>
</main></body></html>
