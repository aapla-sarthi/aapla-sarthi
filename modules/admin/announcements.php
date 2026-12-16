<?php
/* Announcements: title, message, link, language, dates, order, activate / deactivate, edit, delete. */
$page = [
    'table' => 'announcements', 'file' => 'announcements.php', 'active' => 'announcements', 'title' => 'Announcements', 'one' => 'announcement', 'audit' => 'announcement',
    'intro' => 'Notices for the website. An announcement shows only when it is active and inside its dates.',
    'main' => 'title', 'detail' => 'message', 'dates' => true,
    'fields' => [
        'title'         => ['Title', 'text', true, 200, ''],
        'message'       => ['Message', 'textarea', true, 2000, ''],
        'link_url'      => ['Link', 'link', false, 500, 'Optional. https://... or a site path such as /modules/cards/'],
        'language_code' => ['Language', 'language', false, 10, ''],
    ],
];
require __DIR__ . '/includes/content_page.php';
