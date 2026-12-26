<?php
declare(strict_types=1);
if (!isset($self,$css,$f,$periods,$role) || !function_exists('AaplaSarthi\\Discounts\\History\\h')) {http_response_code(403);exit;}
use function AaplaSarthi\Discounts\History\{h,displayMoney};
use const AaplaSarthi\Discounts\History\{STATUSES,REVIEWS};
function m4option(array $options,string $selected): void {foreach($options as $key=>$label) echo '<option value="'.h($key).'"'.($selected===$key?' selected':'').'>'.h($label).'</option>';}
function m4page(string $url,array $f,int $page): string {$f['page']=$page;return $url.'?'.http_build_query($f,'','&',PHP_QUERY_RFC3986);}
?>
<?php if (!empty($useSharedLayout)): ?>
<?php $sharedContext=(static function(string $layoutRoot): array { $basePath=app_url(''); $pageTitle='Discount history'; $activeNav=''; require $layoutRoot.'/header.php'; return ['basePath'=>$basePath,'asLinks'=>$asLinks??[]]; })($layoutRoot); ?>
<link rel="stylesheet" href="<?=h($css)?>"><div class="m4-body" lang="en">
<?php else: ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Discount history | Aapla Suvidha</title><link rel="stylesheet" href="<?=h($css)?>"></head>
<body class="m4-body"><header class="m4-header"><div class="m4-brand"><span class="m4-logo" aria-hidden="true">AS</span><div><strong>AAPLA SARTHI</strong><small>Aapla Suvidha · One membership, unlimited discount opportunities</small></div></div><span class="m4-role"><?= $role==='asp'?'Service provider':'Member' ?> portal</span></header>
<?php endif; ?>
<div class="m4-main" role="region" aria-label="Discount history"><div class="m4-kicker">YOUR ACCOUNT / DISCOUNTS</div><div class="m4-intro"><div><h1>Discount history</h1><p>Track your purchases, submissions and verification progress in one place.</p></div><span class="m4-readonly">Read-only report</span></div>
<?php if($error!==null): ?><section class="m4-alert" role="alert"><strong>Unable to load history</strong><p><?=h($error)?></p><a href="<?=h($self)?>">Reset filters and retry</a></section><?php else: ?>
<?php if (!empty($summary['financial_reporting_available'])): ?>
<div class="m4-note" role="status">
  <?php if (($f['financial_scope'] ?? 'all') === 'cleared'): ?>
    This view includes only cleared, verified purchases.
  <?php endif; ?>
  Verified purchases <?=h($summary['verified_count'])?> · Bill <?=h(displayMoney($summary['bill_total']))?>
  · Discount <?=h(displayMoney($summary['discount_total']))?> · Payable <?=h(displayMoney($summary['payable_total']))?>
</div>
<?php else: ?>
<div class="m4-note" role="status">Financial totals are unavailable until reconciliation holds can be checked. You can still view your own submitted amounts.</div>
<?php endif; ?>
<section class="m4-panel"><div class="m4-panelhead"><div><h2>Purchase records</h2><p>Filter by purchase creation date, reference or status.</p></div><span class="m4-count"><?=h($summary['purchases'])?> records</span></div>
<form method="get" action="<?=h($self)?>" class="m4-filters"><label class="m4-search">Search<input name="q" maxlength="100" value="<?=h($f['q'])?>" placeholder="Reference or partner/member code"></label><label>Period<select name="period"><?php m4option($periods,$f['period']);?></select></label><label>From (custom)<input type="date" name="from" value="<?=h($f['from'])?>"></label><label>To (custom)<input type="date" name="to" value="<?=h($f['to'])?>"></label><label>Submission progress<select name="progress"><?php m4option(STATUSES,$f['progress']);?></select></label><label>Review status<select name="review"><?php m4option(REVIEWS,$f['review']);?></select></label>
<?php if (!empty($withClearance)): ?>
<label>Financial scope<select name="financial_scope"><?php m4option(['all'=>'All purchase records','cleared'=>'Cleared, verified purchases only'],$f['financial_scope']);?></select></label>
<?php endif; ?>
<div class="m4-actions"><button type="submit">Apply filters</button><a href="<?=h($self)?>">Reset</a></div></form>
<?php if(!$result['rows']): ?><div class="m4-empty"><span aria-hidden="true">◎</span><h3>No purchases found</h3><p>No records match the current filters. Try another date or status.</p></div><?php else: ?><div class="m4-scroll" tabindex="0" role="region" aria-label="Purchase history table"><table><thead><tr><th scope="col">Purchase / date</th><th scope="col"><?= $role==='asp'?'Member code':'Service provider' ?></th><th scope="col">Your submission</th><th scope="col">Your bill</th><th scope="col">Your discount</th><th scope="col">Your payable</th><th scope="col">Submission progress</th><th scope="col">Review</th></tr></thead><tbody>
<?php foreach($result['rows'] as $r): ?><tr><td><strong><?=h($r['purchase_reference'])?></strong><small><?=h($r['purchase_date'])?></small></td><td><?=h($r['counterparty_name']??$r['counterparty_code']??'Not available')?><small><?= $r['counterparty_name']!==null?h($r['counterparty_code']):'' ?></small></td><td><?=h($r['submission_reference']??'Not submitted')?><small><?=h($r['submission_date']??'')?></small><?php if($r['invoice_number']!==null):?><small>Invoice: <?=h($r['invoice_number'])?></small><?php endif;?></td><td><?=h(displayMoney($r['bill_amount']))?></td><td class="m4-discount"><?=h(displayMoney($r['discount_amount']))?><small><?= $r['discount_percent']===null?'':h($r['discount_percent']).'%' ?></small></td><td><?=h(displayMoney($r['payable_amount']))?></td><td><span class="m4-pill"><?=h(STATUSES[$r['progress']]??'Unknown')?></span></td><td><span class="m4-pill m4-<?=h($r['review'])?>"><?=h(REVIEWS[$r['review']]??'Unknown')?></span><small>Your Admin status · <?=h($r['own_verification']??'Not submitted')?></small><?php if (!empty($r['missing_party'])): ?><small>Waiting for <?=h($r['missing_party'])?></small><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php $p=$result['pagination'];?><nav class="m4-pagination" aria-label="Pagination"><span>Page <?=h($p['page'])?> of <?=h($p['pages'])?></span><div><?php if($p['page']>1):?><a href="<?=h(m4page($self,$f,$p['page']-1))?>">Previous</a><?php endif;?><?php if($p['page']<$p['pages']):?><a href="<?=h(m4page($self,$f,$p['page']+1))?>">Next</a><?php endif;?></div></nav></section><?php endif; ?>
<footer class="m4-footer">Aapla Suvidha · History is restricted to your authorised account. Authorised administrators may review both submissions. Membership is not insurance.</footer></div>
<?php if (!empty($useSharedLayout)): ?></div><?php (static function(string $layoutRoot,array $context): void { $basePath=$context['basePath']; $asLinks=$context['asLinks']; require $layoutRoot.'/footer.php'; })($layoutRoot,$sharedContext); ?><?php else: ?></body></html><?php endif; ?>
