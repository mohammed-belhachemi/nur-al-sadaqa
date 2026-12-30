<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/layout.php';

// Mosque moderation: public submissions are 'pending' and invisible until
// verified here. Verify = owner/editor checked the details (call/visit/
// trusted source) and recorded how in source_note.
$user = require_role(['owner', 'editor', 'scholar_reviewer']);
$pdo = db();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    if (!in_array($user['role'], ['owner', 'editor'], true)) {
        flash('Only owner/editor can verify mosques.', 'err');
        header('Location: mosques.php');
        exit;
    }

    // ---- CSV import (owner/editor). Imported mosques ALWAYS land as
    // 'pending' — a spreadsheet can never publish a mosque; verification
    // still happens one by one above with a source note. ----
    if ((string)($_POST['action'] ?? '') === 'import-csv') {
        $csvText = '';
        if (!empty($_FILES['csv_file']['tmp_name'])
            && ($_FILES['csv_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if ((int)$_FILES['csv_file']['size'] > 1048576
                || !is_uploaded_file((string)$_FILES['csv_file']['tmp_name'])) {
                flash('CSV file must be 1 MB or smaller.', 'err');
                header('Location: mosques.php');
                exit;
            }
            $csvText = (string)file_get_contents((string)$_FILES['csv_file']['tmp_name']);
        } else {
            $csvText = (string)($_POST['csv_text'] ?? '');
        }
        if (strlen($csvText) > 1048576 || trim($csvText) === '') {
            flash('Paste CSV text or choose a CSV file (1 MB max).', 'err');
            header('Location: mosques.php');
            exit;
        }
        $csvText = preg_replace('/^\xEF\xBB\xBF/', '', $csvText) ?? $csvText;
        $lines = preg_split('/\r\n|\r|\n/', trim($csvText)) ?: [];
        $header = array_map(
            static fn(string $h): string => strtolower(trim($h)),
            str_getcsv((string)array_shift($lines))
        );
        $aliases = [
            'name_ar' => ['name_ar', 'name', 'mosque', 'mosque_name'],
            'name_fr' => ['name_fr', 'name_latin'],
            'wilaya' => ['wilaya', 'province'],
            'commune' => ['commune', 'city', 'town'],
            'address' => ['address'],
            'lat' => ['lat', 'latitude'],
            'lng' => ['lng', 'lon', 'longitude'],
            'imam_name' => ['imam_name', 'imam'],
            'muezzin_name' => ['muezzin_name', 'muezzin'],
            'jumuah_time' => ['jumuah_time', 'jumuah', 'friday'],
            'contact' => ['contact', 'phone'],
            'source_note' => ['source_note', 'source', 'note'],
            'iqamah_fajr' => ['iqamah_fajr'], 'iqamah_dhuhr' => ['iqamah_dhuhr'],
            'iqamah_asr' => ['iqamah_asr'], 'iqamah_maghrib' => ['iqamah_maghrib'],
            'iqamah_isha' => ['iqamah_isha'],
        ];
        $col = [];
        foreach ($aliases as $field => $names) {
            foreach ($names as $name) {
                $idx = array_search($name, $header, true);
                if ($idx !== false) {
                    $col[$field] = $idx;
                    break;
                }
            }
        }
        if (!isset($col['name_ar'], $col['wilaya'])) {
            flash('CSV header must include name_ar and wilaya columns.', 'err');
            header('Location: mosques.php');
            exit;
        }
        $inserted = 0;
        $skipped = 0;
        $errors = [];
        $get = static function (array $row, array $col, string $field, int $max): string {
            return isset($col[$field])
                ? mb_substr(trim((string)($row[$col[$field]] ?? '')), 0, $max) : '';
        };
        $dupe = $pdo->prepare(
            'SELECT COUNT(*) FROM mosques WHERE name_ar = ? AND wilaya = ? AND commune = ?'
        );
        $insert = $pdo->prepare(
            "INSERT INTO mosques (name_ar, name_fr, wilaya, commune, address, lat, lng,
                imam_name, muezzin_name, iqamah_offsets, jumuah_time, contact,
                status, source_note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        foreach ($lines as $i => $line) {
            $lineNo = $i + 2; // header is line 1
            if ($inserted + $skipped >= 1000) {
                $errors[] = 'stopped at 1000 rows';
                break;
            }
            if (trim($line) === '') {
                continue;
            }
            $row = str_getcsv($line);
            $nameAr = $get($row, $col, 'name_ar', 190);
            $wilaya = $get($row, $col, 'wilaya', 100);
            $commune = $get($row, $col, 'commune', 100);
            if ($nameAr === '' || $wilaya === '') {
                $skipped++;
                $errors[] = "line $lineNo: name_ar/wilaya required";
                continue;
            }
            $latRaw = $get($row, $col, 'lat', 20);
            $lngRaw = $get($row, $col, 'lng', 20);
            $lat = $latRaw === '' ? null : filter_var($latRaw, FILTER_VALIDATE_FLOAT);
            $lng = $lngRaw === '' ? null : filter_var($lngRaw, FILTER_VALIDATE_FLOAT);
            if (($latRaw !== '' && ($lat === false || $lat < -90 || $lat > 90))
                || ($lngRaw !== '' && ($lng === false || $lng < -180 || $lng > 180))) {
                $skipped++;
                $errors[] = "line $lineNo: invalid lat/lng";
                continue;
            }
            $jumuah = $get($row, $col, 'jumuah_time', 5);
            if ($jumuah !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jumuah)) {
                $skipped++;
                $errors[] = "line $lineNo: jumuah_time must be HH:MM";
                continue;
            }
            $iqamah = [];
            foreach (['fajr', 'dhuhr', 'asr', 'maghrib', 'isha'] as $prayer) {
                $v = $get($row, $col, 'iqamah_' . $prayer, 3);
                if ($v !== '') {
                    if (!preg_match('/^\d{1,3}$/', $v) || (int)$v > 120) {
                        $iqamah = null;
                        break;
                    }
                    $iqamah[$prayer] = (int)$v;
                }
            }
            if ($iqamah === null) {
                $skipped++;
                $errors[] = "line $lineNo: iqamah offsets must be 0-120 minutes";
                continue;
            }
            $dupe->execute([$nameAr, $wilaya, $commune]);
            if ((int)$dupe->fetchColumn() > 0) {
                $skipped++;
                continue; // already known — not an error
            }
            $insert->execute([
                $nameAr,
                $get($row, $col, 'name_fr', 190) ?: null,
                $wilaya,
                $commune,
                $get($row, $col, 'address', 300) ?: null,
                $lat,
                $lng,
                $get($row, $col, 'imam_name', 120) ?: null,
                $get($row, $col, 'muezzin_name', 120) ?: null,
                $iqamah !== [] ? json_encode($iqamah) : null,
                $jumuah !== '' ? $jumuah . ':00' : null,
                $get($row, $col, 'contact', 190) ?: null,
                $get($row, $col, 'source_note', 500) ?: 'CSV import — unverified',
            ]);
            $inserted++;
        }
        audit_log((int)$user['id'], 'mosques_csv_import', 'mosque', null,
            "inserted=$inserted skipped=$skipped");
        flash("CSV import: $inserted mosque(s) added as pending, $skipped skipped."
            . ($errors !== [] ? ' ' . implode('; ', array_slice($errors, 0, 5)) : ''),
            $errors !== [] ? 'err' : 'ok');
        header('Location: mosques.php');
        exit;
    }

    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    $note = trim((string)($_POST['source_note'] ?? ''));
    if ($id > 0 && in_array($action, ['verify', 'reject', 'pending'], true)) {
        $status = ['verify' => 'verified', 'reject' => 'rejected', 'pending' => 'pending'][$action];
        if ($action === 'verify' && $note === '') {
            flash('Record how you verified it (source note) before verifying.', 'err');
            header('Location: mosques.php');
            exit;
        }
        $stmt = $pdo->prepare(
            'UPDATE mosques SET status = ?, verified_by = ?, verified_at = ?, '
            . 'source_note = CASE WHEN ? <> \'\' THEN ? ELSE source_note END WHERE id = ?'
        );
        $stmt->execute([
            $status,
            $action === 'verify' ? (int)$user['id'] : null,
            $action === 'verify' ? date('Y-m-d H:i:s') : null,
            $note,
            $note,
            $id,
        ]);
        audit_log((int)$user['id'], 'mosque_' . $status, 'mosque', $id, $note !== '' ? $note : null);
        flash('Mosque #' . $id . ' is now ' . $status . '.');
    }
    header('Location: mosques.php');
    exit;
}

$filter = (string)($_GET['status'] ?? 'pending');
if (!in_array($filter, ['pending', 'verified', 'rejected', 'all'], true)) {
    $filter = 'pending';
}
try {
    if ($filter === 'all') {
        $stmt = $pdo->prepare('SELECT * FROM mosques ORDER BY created_at DESC LIMIT 200');
        $stmt->execute();
    } else {
        $stmt = $pdo->prepare('SELECT * FROM mosques WHERE status = ? ORDER BY created_at DESC LIMIT 200');
        $stmt->execute([$filter]);
    }
    $rows = $stmt->fetchAll();
} catch (Throwable $ex) {
    $rows = [];
    flash('Mosques table missing — run backend/sql/migration-v2.sql.', 'err');
}

admin_header('Mosques — Verification Queue', $user);
echo '<p>Filter: ';
foreach (['pending', 'verified', 'rejected', 'all'] as $f) {
    echo '<a href="mosques.php?status=' . e($f) . '">' . e($f) . '</a> ';
}
echo '</p><p>Pending mosques are <strong>not public</strong>. Verify details '
    . '(imam/muezzin names, iqamah offsets, Jumuah time, contact) with the mosque '
    . 'or a trusted source, then record how in the source note.</p>';


echo '<div class="card"><h2>Import mosques from CSV</h2>'
    . '<p>Imported mosques always land as <strong>pending</strong> and are '
    . 'never published by import — verify each one above with a source note. '
    . 'Duplicates (same Arabic name + wilaya + commune) are skipped. '
    . 'Max 1 MB / 1000 rows. Header row required, e.g.:<br>'
    . '<code>name_ar,name_fr,wilaya,commune,address,lat,lng,imam_name,'
    . 'muezzin_name,iqamah_fajr,iqamah_dhuhr,iqamah_asr,iqamah_maghrib,'
    . 'iqamah_isha,jumuah_time,contact,source_note</code></p>'
    . '<form method="post" enctype="multipart/form-data">' . csrf_field()
    . '<input type="hidden" name="action" value="import-csv">'
    . '<label>CSV file<input type="file" name="csv_file" accept=".csv,text/csv"></label>'
    . '<label>…or paste CSV here<textarea name="csv_text" rows="6" '
    . 'placeholder="name_ar,wilaya,commune&#10;مسجد النور,Alger,Alger Centre"></textarea></label>'
    . '<p><button type="submit">Import as pending</button></p></form></div>';

if ($rows === []) {
    echo '<div class="card">Nothing here.</div>';
}
foreach ($rows as $row) {
    $iqamah = $row['iqamah_offsets'] ? json_decode((string)$row['iqamah_offsets'], true) : null;
    echo '<div class="card">';
    echo '<h2 class="ar">' . e($row['name_ar']) . '</h2>';
    echo '<p><strong>' . e($row['name_fr'] ?? '') . '</strong> — '
        . e($row['wilaya']) . ' / ' . e($row['commune']) . ' — ' . e($row['address'] ?? '') . '<br>';
    echo 'Status: <strong>' . e($row['status']) . '</strong> · submitted ' . e($row['created_at'])
        . ($row['submitted_by'] ? ' by app user #' . e((string)$row['submitted_by']) : ' anonymously') . '<br>';
    echo 'Imam: ' . e($row['imam_name'] ?? '—') . ' · Muezzin: ' . e($row['muezzin_name'] ?? '—')
        . ' · Jumuah: ' . e($row['jumuah_time'] ? substr((string)$row['jumuah_time'], 0, 5) : '—')
        . ' · Contact: ' . e($row['contact'] ?? '—') . '<br>';
    if ($row['lat'] !== null && $row['lng'] !== null) {
        echo 'Coordinates: ' . e((string)$row['lat']) . ', ' . e((string)$row['lng']) . '<br>';
    }
    if (is_array($iqamah)) {
        $parts = [];
        foreach ($iqamah as $prayer => $mins) {
            $parts[] = $prayer . ' +' . (int)$mins . 'm';
        }
        echo 'Iqamah offsets: ' . e(implode(', ', $parts)) . '<br>';
    }
    echo 'Source note: ' . e($row['source_note'] ?? '—') . '</p>';
    echo '<form method="post">' . csrf_field()
        . '<input type="hidden" name="id" value="' . e((string)$row['id']) . '">'
        . '<label>Verification source note (required to verify)'
        . '<input name="source_note" maxlength="500" placeholder="e.g. Called mosque office 2026-12-20, confirmed iqamah"></label>'
        . '<p><button type="submit" name="action" value="verify">Verify &amp; publish</button> '
        . '<button type="submit" name="action" value="reject">Reject</button> '
        . '<button type="submit" name="action" value="pending">Back to pending</button></p>'
        . '</form></div>';
}
admin_footer();
