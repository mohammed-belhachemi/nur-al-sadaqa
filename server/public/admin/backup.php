<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';
require_once dirname(__DIR__, 2) . '/src/version.php';

// Backup / export — OWNER ONLY, POST + CSRF only (a GET link must never
// trigger a download). Exports the public/operational datasets: donations
// ledger, content, learning items, mosques, daily images — as JSON (one
// dataset or all) or CSV (one dataset). Deliberately NOT exported: admin
// or app-user password hashes, account emails, tokens, config/secrets.
// This complements, never replaces, a full database backup in Strato /
// phpMyAdmin before migrations.
$user = require_role(['owner']);
$pdo = db();

// dataset => [label, SELECT with explicit columns — never SELECT *]
$datasets = [
    'ledger' => ['Donations ledger',
        'SELECT id, entry_date, amount, currency, method_category, purpose,
                public_note, created_at, updated_at
         FROM donations_ledger ORDER BY entry_date, id'],
    'content' => ['Content items',
        'SELECT id, external_id, type, title, arabic, translation,
                transliteration, language, source, grading, edition, status,
                reviewed_at, review_note, created_at, updated_at
         FROM content_items ORDER BY id'],
    'learning' => ['Learning items',
        'SELECT id, external_id, type, title_ar, title_en, title_fr, body_ar,
                body_en, body_fr, source, grading, narrator, status, path,
                sort_order, reviewed_at, review_note, created_at, updated_at
         FROM learning_items ORDER BY path, sort_order, id'],
    'mosques' => ['Mosques',
        'SELECT id, name_ar, name_fr, wilaya, commune, address, lat, lng,
                imam_name, muezzin_name, iqamah_offsets, jumuah_time, contact,
                status, verified_at, source_note, created_at, updated_at
         FROM mosques ORDER BY wilaya, commune, id'],
    'daily-images' => ['Daily images',
        'SELECT id, title_ar, title_en, title_fr, image_url, caption_ar,
                caption_en, caption_fr, source, status, sort_order,
                reviewed_at, created_at, updated_at
         FROM daily_images ORDER BY sort_order, id'],
];
const BACKUP_ROW_LIMIT = 100000;

function backup_rows(PDO $pdo, string $sql): array
{
    $stmt = $pdo->prepare($sql . ' LIMIT ' . BACKUP_ROW_LIMIT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/** Neutralise spreadsheet formula injection in CSV cells. */
function csv_cell($value): string
{
    $s = (string)($value ?? '');
    if ($s !== '' && str_contains("=+-@\t\r", $s[0])) {
        $s = "'" . $s;
    }
    return $s;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $dataset = (string)($_POST['dataset'] ?? '');
    $format = (string)($_POST['format'] ?? 'json');
    if (!in_array($format, ['json', 'csv'], true)
        || ($dataset !== 'all' && !isset($datasets[$dataset]))
        || ($dataset === 'all' && $format !== 'json')) {
        flash('Choose a dataset; “all” is JSON only, CSV is one dataset at a time.', 'err');
        header('Location: backup.php');
        exit;
    }
    try {
        $stamp = date('Ymd-His');
        if ($format === 'csv') {
            $rows = backup_rows($pdo, $datasets[$dataset][1]);
            audit_log((int)$user['id'], 'backup_export', 'backup', null,
                $dataset . ' csv, ' . count($rows) . ' rows');
            security_headers(false);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="nuralsadaqa-'
                . $dataset . '-' . $stamp . '.csv"');
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads Arabic
            if ($rows !== []) {
                fputcsv($out, array_keys($rows[0]));
                foreach ($rows as $row) {
                    fputcsv($out, array_map('csv_cell', array_values($row)));
                }
            }
            fclose($out);
            exit;
        }
        $payload = [
            'app' => 'Nur al-Sadaqa نور الصدقة',
            'app_version' => APP_VERSION,
            'exported_at' => date('c'),
            'note' => 'Operational export. Contains no passwords, account emails, tokens or secrets. '
                . 'Row limit per dataset: ' . BACKUP_ROW_LIMIT . '.',
            'datasets' => [],
        ];
        $names = $dataset === 'all' ? array_keys($datasets) : [$dataset];
        foreach ($names as $name) {
            $payload['datasets'][$name] = backup_rows($pdo, $datasets[$name][1]);
        }
        $counts = [];
        foreach ($payload['datasets'] as $name => $rows) {
            $counts[] = $name . '=' . count($rows);
        }
        audit_log((int)$user['id'], 'backup_export', 'backup', null,
            'json ' . implode(', ', $counts));
        security_headers(false);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="nuralsadaqa-backup-'
            . $stamp . '.json"');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    } catch (Throwable $ex) {
        error_log('backup export failed: ' . $ex->getMessage());
        flash('Export failed — a table may be missing (run migrations v2/v3).', 'err');
        header('Location: backup.php');
        exit;
    }
}

admin_header('Backup / Export', $user);
?>
<div class="card">
<p>Owner-only export of the ledger, content, learning items, mosques and
daily images. <strong>Never exported:</strong> passwords or hashes, account
emails, tokens, or config secrets. Keep exports somewhere private — mosque
contact details and review notes are included. For a full restore point
(users, settings, everything), also take a database backup in Strato /
phpMyAdmin, especially before running a migration.</p>
<form method="post">
<?= csrf_field() ?>
<label>Dataset</label>
<select name="dataset">
<option value="all">All datasets (JSON only)</option>
<?php foreach ($datasets as $key => [$label]): ?>
<option value="<?= e($key) ?>"><?= e($label) ?></option>
<?php endforeach; ?>
</select>
<label>Format</label>
<select name="format">
<option value="json">JSON</option>
<option value="csv">CSV (single dataset, spreadsheet-safe)</option>
</select>
<p><button type="submit">Download export</button></p>
</form>
</div>
<?php admin_footer(); ?>
