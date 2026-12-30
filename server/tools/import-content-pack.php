<?php
declare(strict_types=1);

// CLI ONLY. Imports a content pack (content-packs/*.seed.json) into
// content_items / learning_items as DRAFT (or in_review with --in-review).
// Import can NEVER approve or publish: a named scholar_reviewer/owner
// approves in Admin, where the source/grading/narrator gates live.
// Re-import is idempotent by pack item id -> external_id (migration-v3);
// updating an existing row sends it back to draft for re-review.
//
// Usage (from backend/):
//   php tools/import-content-pack.php ../content-packs/adhkar.seed.json
//   php tools/import-content-pack.php ../content-packs/learn.seed.json --apply
//   php tools/import-content-pack.php ../content-packs/daily-pool.seed.json --apply --in-review
// Without --apply this is a dry run: validates passports, writes nothing.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/src/security.php';
require_once dirname(__DIR__) . '/src/audit.php';

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$inReview = in_array('--in-review', $args, true);
$files = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
if (count($files) !== 1) {
    fwrite(STDERR, "Usage: php tools/import-content-pack.php <pack.json> [--apply] [--in-review]\n");
    exit(1);
}
$raw = @file_get_contents($files[0]);
$pack = $raw === false ? null : json_decode($raw, true);
if (!is_array($pack) || !isset($pack['pack'], $pack['items']) || !is_array($pack['items'])) {
    fwrite(STDERR, "Not a content pack (needs pack + items): {$files[0]}\n");
    exit(1);
}
$packName = (string)$pack['pack'];
$status = $inReview ? 'in_review' : 'draft';
echo ($apply ? 'APPLY' : 'DRY RUN') . " — pack '$packName', "
    . count($pack['items']) . " item(s), landing status: $status\n";

$pdo = $apply ? db() : null;
$imported = 0;
$skipped = 0;
$refused = 0;

foreach ($pack['items'] as $item) {
    $id = is_array($item) ? (string)($item['id'] ?? '') : '';
    $type = is_array($item) ? (string)($item['type'] ?? '') : '';
    // Passport gate: no source/reference/grading, no import. Ever.
    $missing = [];
    foreach (['id', 'type', 'source', 'reference', 'grading'] as $field) {
        if (!is_array($item) || trim((string)($item[$field] ?? '')) === '') {
            $missing[] = $field;
        }
    }
    if (!is_array($item) || !isset($item['source_passport']) || !is_array($item['source_passport'])) {
        $missing[] = 'source_passport';
    }
    if ($missing !== []) {
        echo "REFUSED  $id — missing passport field(s): " . implode(', ', $missing) . "\n";
        $refused++;
        continue;
    }
    if ($type === 'ayah-ref' || trim((string)($item['text_ar'] ?? '')) === '') {
        echo "SKIP     $id — reference-only / no text (licensing + review first)\n";
        $skipped++;
        continue;
    }
    $title = is_array($item['title'] ?? null) ? $item['title'] : [];
    $sourceLine = trim((string)$item['source'] . ' ' . (string)$item['reference']);
    $grading = trim((string)$item['grading']
        . (!empty($item['grader']) ? ' — grader: ' . $item['grader'] : ''));

    if ($packName === 'learn') {
        $learnType = in_array($type, ['lesson', 'hikma', 'hadith', 'habit', 'dua'], true)
            ? $type : 'lesson';
        $fields = [
            $learnType,
            (string)($title['ar'] ?? ''), (string)($title['en'] ?? ''), (string)($title['fr'] ?? ''),
            (string)$item['text_ar'], null, null,
            $sourceLine, $grading,
            isset($item['narrator']) && $item['narrator'] !== null ? (string)$item['narrator'] : null,
            (string)($item['path'] ?? 'general'),
            (int)($item['sort_order'] ?? 0),
            $status, $id,
        ];
        $sql = 'INSERT INTO learning_items (type, title_ar, title_en, title_fr, body_ar,
                    body_en, body_fr, source, grading, narrator, path, sort_order, status, external_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE type = VALUES(type), title_ar = VALUES(title_ar),
                    title_en = VALUES(title_en), title_fr = VALUES(title_fr),
                    body_ar = VALUES(body_ar), source = VALUES(source),
                    grading = VALUES(grading), narrator = VALUES(narrator),
                    path = VALUES(path), sort_order = VALUES(sort_order),
                    status = \'draft\', reviewer_id = NULL, reviewed_at = NULL';
    } else {
        $contentType = match ($type) {
            'adhkar', 'dhikr' => 'adhkar',
            'ayah' => 'ayah', 'hadith' => 'hadith', 'dua' => 'dua',
            'lesson' => 'lesson', 'hikma' => 'hikma', 'habit' => 'habit',
            default => 'post',
        };
        if (($item['edition'] ?? '') === 'warsh') {
            echo "REFUSED  $id — Warsh edition is excluded in v17\n";
            $refused++;
            continue;
        }
        $edition = ($item['edition'] ?? '') === 'hafs' ? 'hafs' : null;
        $fields = [
            $contentType,
            (string)($title['ar'] ?? ($title['en'] ?? '')) ?: null,
            (string)$item['text_ar'],
            $sourceLine, $grading, $edition, $status, $id,
        ];
        $sql = 'INSERT INTO content_items (type, title, arabic, source, grading, edition,
                    status, external_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE type = VALUES(type), title = VALUES(title),
                    arabic = VALUES(arabic), source = VALUES(source),
                    grading = VALUES(grading), edition = VALUES(edition),
                    status = \'draft\', reviewer_id = NULL, reviewed_at = NULL';
    }

    if ($apply) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($fields);
        echo "IMPORTED $id ($type -> $status)\n";
    } else {
        echo "WOULD IMPORT $id ($type -> $status) — source: $sourceLine\n";
    }
    $imported++;
}

if ($apply) {
    audit_log(null, 'content_pack_import', 'content_pack', null,
        "$packName imported=$imported skipped=$skipped refused=$refused status=$status");
}
echo "Done: $imported imported, $skipped skipped, $refused refused."
    . ($apply ? " Approve in Admin (scholar/owner) — nothing is public yet.\n"
              : " Re-run with --apply to write.\n");
exit($refused > 0 ? 2 : 0);
