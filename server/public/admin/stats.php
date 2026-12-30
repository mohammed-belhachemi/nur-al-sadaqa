<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/stats.php';

// Stats — aggregate counts ONLY. There is no analytics, no tracking, no
// per-user behaviour data anywhere in Nur al-Sadaqa; this page simply
// COUNTs rows the product already stores for its own operation (accounts,
// moderation queues, the public ledger). Nothing here identifies a person:
// no emails, no IPs (only hashes exist, and they are not shown), no
// location. Safe to screenshot for transparency posts.
$user = require_role(['owner', 'editor', 'scholar_reviewer']);
// Realtime polling: stats.php?format=json returns admin aggregates for the
// auto-refresh cards below (assets/stats-live.js, every 15 s). Admin-only:
// require_role above already redirected anyone without an admin session.
if (($_GET['format'] ?? '') === 'json') {
    json_response(admin_stats());
}
$pdo = db();

/** Run a count query; missing table (pre-migration) reads as '—'. */
function stat_count(PDO $pdo, string $sql): ?int
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    } catch (Throwable $ex) {
        return null;
    }
}

/** @return array<int,array{label:string,value:string}> */
function stat_groups(PDO $pdo, string $sql): array
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = ['label' => (string)($row['label'] ?? '—'),
                      'value' => (string)($row['value'] ?? '0')];
        }
        return $out;
    } catch (Throwable $ex) {
        return [['label' => '(table missing — run migrations)', 'value' => '—']];
    }
}

function stat_card(string $title, array $rows): void
{
    echo '<div class="card"><h2>' . e($title) . '</h2><table>'
        . '<tr><th scope="col">Group</th><th scope="col">Count</th></tr>';
    foreach ($rows as $row) {
        echo '<tr><td>' . e($row['label']) . '</td><td>'
            . e(is_numeric($row['value']) ? number_format((float)$row['value']) : $row['value'])
            . '</td></tr>';
    }
    echo '</table></div>';
}

$fmt = static fn(?int $n): string => $n === null ? '—' : (string)$n;

admin_header('Stats — aggregate counts only', $user);
echo '<p>No analytics, no tracking, no per-person data. These are plain '
    . 'row counts from the product database. The live cards refresh '
    . 'automatically every 15 seconds; the tables below refresh on reload.</p>';
// Live cards (downloads / accounts). Values are server-rendered
// first, then kept fresh by assets/stats-live.js polling
// stats.php?format=json. v17.6: heartbeat/active-device counting was
// removed entirely — there is no presence tracking to display.
$live = admin_stats()['stats'] ?? [];
$liveCards = [
    'downloads' => '⬇ تنزيلات التطبيق (المجموع)',
    'downloads_today' => 'تنزيلات اليوم',
    'accounts' => '👥 الحسابات النشطة',
    'accounts_today' => 'حسابات جديدة اليوم',
    'progress_synced_accounts' => '☁ حسابات مزامَنة التقدّم',
];
echo '<div class="row" id="live-stats" aria-live="polite">';
foreach ($liveCards as $key => $label) {
    echo '<div class="card stat"><span>' . e($label) . '</span><strong data-live="'
        . e($key) . '">' . e(number_format((float)($live[$key] ?? 0))) . '</strong></div>';
}
echo '</div><p class="muted">آخر تحديث: <span id="live-updated">الآن</span> · '
    . 'يتجدد تلقائياً كل ١٥ ثانية · أعداد مجمّعة فقط، بلا أي تتبّع حضور.</p>';
echo '<script src="assets/stats-live.js" defer></script>';

stat_card('App accounts', [
    ['label' => 'Total accounts (incl. anonymised deletions)',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM app_users'))],
    ['label' => 'Active accounts',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM app_users WHERE is_active = 1'))],
    ['label' => 'Email-verified accounts',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM app_users WHERE email_verified_at IS NOT NULL'))],
    ['label' => 'Deleted (anonymised) accounts',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM app_users WHERE deleted_at IS NOT NULL'))],
    ['label' => 'New accounts, last 7 days',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM app_users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)'))],
    ['label' => 'New accounts, last 30 days',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM app_users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'))],
    ['label' => 'Families created',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM families'))],
]);
stat_card('Accounts by language',
    stat_groups($pdo, 'SELECT lang AS label, COUNT(*) AS value FROM app_users WHERE is_active = 1 GROUP BY lang ORDER BY value DESC'));
stat_card('Accounts by mode (kids / standard / elder)',
    stat_groups($pdo, 'SELECT mode AS label, COUNT(*) AS value FROM app_users WHERE is_active = 1 GROUP BY mode ORDER BY value DESC'));
stat_card('Sign-ups per day (last 14 days, aggregate)',
    stat_groups($pdo, 'SELECT DATE(created_at) AS label, COUNT(*) AS value FROM app_users WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 14 DAY) GROUP BY DATE(created_at) ORDER BY label'));

stat_card('Content & review queues', [
    ['label' => 'Content items awaiting scholar review',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM content_items WHERE status = 'in_review'"))],
    ['label' => 'Content items approved/published',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM content_items WHERE status IN ('approved','published')"))],
    ['label' => 'Learning items in review',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM learning_items WHERE status = 'in_review'"))],
    ['label' => 'Learning items approved',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM learning_items WHERE status = 'approved'"))],
    ['label' => 'Daily images approved (in rotation)',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM daily_images WHERE status = 'approved'"))],
    ['label' => 'Daily posts scheduled, next 7 days',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM daily_pool WHERE status = 'scheduled' AND scheduled_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY"))],
]);
stat_card('Content items by type',
    stat_groups($pdo, 'SELECT type AS label, COUNT(*) AS value FROM content_items GROUP BY type ORDER BY value DESC'));
stat_card('Mosques by status',
    stat_groups($pdo, 'SELECT status AS label, COUNT(*) AS value FROM mosques GROUP BY status ORDER BY value DESC'));
stat_card('Verified mosques by wilaya (top 15)',
    stat_groups($pdo, "SELECT wilaya AS label, COUNT(*) AS value FROM mosques WHERE status = 'verified' GROUP BY wilaya ORDER BY value DESC, wilaya LIMIT 15"));

stat_card('Community & requests', [
    ['label' => 'Community posts pending moderation',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM community_posts WHERE status = 'pending'"))],
    ['label' => 'Community posts approved',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM community_posts WHERE status = 'approved'"))],
    ['label' => 'Open community reports',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM community_reports WHERE status = 'open'"))],
    ['label' => 'New feature requests',
     'value' => $fmt(stat_count($pdo, "SELECT COUNT(*) FROM feature_requests WHERE status = 'new'"))],
    ['label' => 'Feature requests, last 30 days',
     'value' => $fmt(stat_count($pdo, 'SELECT COUNT(*) FROM feature_requests WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'))],
]);

// Donations frozen at zero in v17: never query or display ledger sums.
stat_card('التبرعات (موقوفة)', [
    ['label' => 'المجموع العام للتبرعات', 'value' => '0'],
    ['label' => 'جمع التبرعات', 'value' => 'موقف — لا كيان قانوني بعد'],
]);

admin_footer();
