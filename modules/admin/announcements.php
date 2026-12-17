<?php
/* Announcements: title, message, dates, activate / deactivate, edit, delete. */
$page = [
    'table' => 'announcements', 'file' => 'announcements.php', 'active' => 'announcements', 'title' => 'Announcements', 'one' => 'announcement', 'audit' => 'announcement',
    'intro' => 'Notices for the website. An announcement shows only when it is active and inside its dates.',
    'main' => 'title', 'unique' => 'title', 'detail' => 'content', 'dates' => ['publish_at', 'expires_at'], 'status' => true,
    'fields' => [
        'title'   => ['Title', 'text', true, 200, ''],
        'content' => ['Message', 'textarea', true, 2000, ''],
    ],
];
require __DIR__ . '/includes/content_page.php';
