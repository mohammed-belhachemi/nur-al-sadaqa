<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';
require_once dirname(__DIR__, 2) . '/src/version.php';
api_bootstrap(); // same-origin CORS only, never '*'

// Donations ledger — FROZEN AT ZERO in v17.
// No lawful collection entity/counsel exists yet, so Nur al-Sadaqa
// collects nothing: no entries, no totals, no donation link, whatever
// stale rows/settings a previous version may have left in the database.
// This is a code-level gate (DONATIONS_COLLECTION_ENABLED), not a
// setting. Re-enabling requires a deliberate code change + legal review.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['error' => 'Method not allowed.'], 405);
}
json_response([
    'entries' => [],
    'totals_by_currency' => [],
    'total' => 0,
    'donation_url' => '',
    'collection_enabled' => DONATIONS_COLLECTION_ENABLED,
    'note_ar' => 'نور الصدقة مجاني بالكامل ولا يجمع أي تبرعات حالياً.',
    'note_en' => 'Nur al-Sadaqa is completely free and collects no donations at this time.',
]);
