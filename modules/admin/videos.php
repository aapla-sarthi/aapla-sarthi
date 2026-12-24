<?php
/* Videos for Help & Tutorials: title, description, video link, category, order, activate / deactivate, edit, delete. */
$page = [
    'table' => 'videos', 'file' => 'videos.php', 'active' => 'videos', 'title' => 'Videos', 'one' => 'video', 'audit' => 'video',
    'intro' => 'Videos for Help & Tutorials. Upload the video to YouTube first, then paste its link here.',
    'main' => 'title', 'unique' => 'video_url', 'detail' => 'description',
    'categories' => ['Member Tutorials', 'Authorised Service Provider Tutorials', 'Vendor Tutorials', 'Distributor Tutorials',
                     'Discount & Service Entry Tutorials', 'Other Website Tutorials', 'Admin Tutorials'],
    'fields' => [
        'title'       => ['Title', 'text', true, 200, ''],
        'description' => ['Description', 'textarea', false, 1000, ''],
        'video_url'   => ['Video link', 'video', true, 500, 'For example https://www.youtube.com/watch?v=...'],
        'category'    => ['Category', 'category', false, 100, 'Choose one or type a new one.'],
    ],
];
require __DIR__ . '/includes/content_page.php';
