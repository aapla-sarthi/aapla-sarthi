<?php
/* Photo gallery: photo, title, order, activate / deactivate, edit, delete. */
$page = [
    'table' => 'gallery_photos', 'file' => 'gallery.php', 'active' => 'gallery', 'title' => 'Gallery', 'one' => 'photo', 'audit' => 'gallery_photo',
    'intro' => 'Photos for the gallery on the website. Only active photos are shown.',
    'main' => 'title', 'upload_dir' => 'gallery',
    'fields' => [
        'image_path' => ['Photo', 'image', true, 500, 'JPG, PNG or WEBP, up to 3 MB.'],
        'title'      => ['Title', 'text', true, 200, 'Shown with the photo, for example "Health camp, Nashik".'],
    ],
];
require __DIR__ . '/includes/content_page.php';
