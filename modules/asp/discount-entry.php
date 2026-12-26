<?php
/** Shortcut for an existing ASP to record a member discount. */
declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

require_role(['asp'], 'login.php?next=discount');
redirect('../discounts/index.php');
