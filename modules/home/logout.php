<?php
/**
 * Shared public-site logout fallback for authenticated roles that do not yet
 * have a dedicated module logout endpoint. Uses the central Team G session.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

require_valid_csrf();

if (is_logged_in()) {
    logout_user();
}

header('Location: index.php?logged_out=1');
exit;
