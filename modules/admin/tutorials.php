<?php
require __DIR__ . '/includes/bootstrap.php';
$me = require_admin();

require_once PROJECT_ROOT . '/includes/tutorials.php';

$pageTitle = 'Admin Tutorials';
$active = 'tutorials';

$adminItems = as_get_tutorials('admin');
$basePath = '../../';

require __DIR__ . '/includes/layout_top.php';
?>

<div class="card" style="margin-bottom: 1.25rem; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:1rem;">
    <div>
        <h2 style="margin:0 0 0.25rem;">Admin &amp; Operations Tutorials</h2>
        <p style="margin:0; color:#4b5563;">
            Internal videos and written guides for Admin Panel, Vendor/Distributor operations, Slider, and Card Plan management.
            These are hidden from the public Help &amp; Tutorials page.
        </p>
    </div>
    <a class="btn btn-primary" href="videos.php">Manage Videos</a>
</div>

<?php if ($adminItems): ?>
    <div class="tut-grid">
        <?php foreach ($adminItems as $tItem): ?>
            <?php as_render_tutorial_card($tItem, $basePath, false); ?>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="card">
        <p style="margin:0;">
            No Admin tutorials added yet. Upload your internal tutorial videos to YouTube, then add them in
            <a href="videos.php">Admin &rarr; Videos</a> with Category set to <strong>Admin Tutorials</strong>.
        </p>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/layout_bottom.php'; ?>
