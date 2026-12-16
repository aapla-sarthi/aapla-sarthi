<?php
/* Videos for Help & Tutorials: title, description, video link, section, language, order, activate / deactivate, edit, delete. */
$page = [
    'table' => 'videos', 'file' => 'videos.php', 'active' => 'videos', 'title' => 'Videos', 'one' => 'video', 'audit' => 'video',
    'intro' => 'Videos for Help & Tutorials. Upload the video to YouTube first, then paste its link here.',
    'main' => 'title', 'detail' => 'description',
    'fields' => [
        'title'         => ['Title', 'text', true, 200, ''],
        'description'   => ['Description', 'textarea', false, 1000, ''],
        'video_url'     => ['Video link', 'video', true, 500, 'For example https://www.youtube.com/watch?v=...'],
        'section'       => ['Section', 'section', true, 30, ''],
        'language_code' => ['Language', 'language', false, 10, ''],
    ],
];
require __DIR__ . '/includes/content_page.php';
