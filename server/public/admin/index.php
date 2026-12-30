<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/version.php';

$user = require_role();

$counts = [];
$queries = [
    'Content awaiting review' => "SELECT COUNT(*) FROM content_items WHERE status = 'in_review'",
    'Approved content'        => "SELECT COUNT(*) FROM content_items WHERE status IN ('approved','published')",
    'Scheduled (next 7 days)' => "SELECT COUNT(*) FROM daily_pool WHERE status = 'scheduled' AND scheduled_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY",
    'New feature requests'    => "SELECT COUNT(*) FROM feature_requests WHERE status = 'new'",
];
foreach ($queries as $label => $sql) {
    $stmt = db()->prepare($sql);
    $stmt->execute();
    $counts[$label] = (int)$stmt->fetchColumn();
}

// v2 queues — tolerant if migration-v2.sql has not run yet.
$v2queries = [
    'Mosques pending verification' => "SELECT COUNT(*) FROM mosques WHERE status = 'pending'",
    'Community posts pending'      => "SELECT COUNT(*) FROM community_posts WHERE status = 'pending'",
    'Learning items in review'     => "SELECT COUNT(*) FROM learning_items WHERE status = 'in_review'",
    'App accounts'                 => 'SELECT COUNT(*) FROM app_users',
];
foreach ($v2queries as $label => $sql) {
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute();
        $counts[$label] = (int)$stmt->fetchColumn();
    } catch (Throwable $ex) {
        $counts[$label . ' (run migration-v2)'] = 0;
    }
}

$totals = []; // donations frozen at zero in v17 — never query/display sums

admin_header('لوحة القيادة', $user);
echo '<div class="row">';
foreach ($counts as $label => $value) {
    echo '<div class="card"><strong>' . e((string)$value) . '</strong><br>' . e($label) . '</div>';
}
echo '</div><div class="card"><h2>الإصدار الحالي: ' . e(app_version_current()) . '</h2>'
    . '<p>التبرعات موقوفة — المجموع العام 0. نور الصدقة مجاني بالكامل ولا يجمع أي تبرعات حالياً.</p></div>';
admin_footer();
