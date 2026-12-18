<?php
/**
 * Aapla Sarthi - Application Entry Point
 * Redirects visitors cleanly to Team A's home page using a relative path.
 */
declare(strict_types=1);

header('Location: modules/home/index.php', true, 302);
exit;
