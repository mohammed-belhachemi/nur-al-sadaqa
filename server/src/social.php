<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * v8 social manager: single source of truth for official social links and
 * the "follow us" announcement.
 *
 * Storage (settings table, JSON text values):
 *   social_links        {"instagram":{"handle":"@…","url":"https://…","active":false}, …}
 *   follow_announcement {"active":false,"text":{"ar":"…","en":"…","fr":"…"},"updated_at":0}
 *
 * Owner-verified 21 Dec 2026: Instagram @nur.alsadaqa, X @nuralsadaqa and
 * Telegram @nuralsadaqa ship ACTIVE. Every other platform ships INACTIVE
 * (Facebook has no Page yet, so it stays an empty placeholder). Stored
 * Admin → Social settings still override these defaults, and inactive
 * links never leave the server.
 */

function social_platforms(): array
{
    // key => [label_ar, label_en, allowed hosts (exact or *.suffix), url template]
    return [
        'instagram' => ['إنستغرام', 'Instagram', ['instagram.com'], 'https://www.instagram.com/{h}/'],
        'tiktok'    => ['تيك توك', 'TikTok', ['tiktok.com'], 'https://www.tiktok.com/@{h}'],
        'youtube'   => ['يوتيوب', 'YouTube', ['youtube.com', 'youtu.be'], 'https://www.youtube.com/@{h}'],
        'telegram'  => ['تيليغرام', 'Telegram', ['t.me', 'telegram.me', 'telegram.org'], 'https://t.me/{h}'],
        'facebook'  => ['فيسبوك', 'Facebook', ['facebook.com', 'fb.com', 'fb.watch'], 'https://www.facebook.com/{h}'],
        'x'         => ['إكس', 'X', ['x.com', 'twitter.com'], 'https://x.com/{h}'],
        'whatsapp'  => ['واتساب', 'WhatsApp', ['wa.me', 'whatsapp.com', 'chat.whatsapp.com'], ''],
    ];
}

function social_defaults(): array
{
    $out = [];
    foreach (social_platforms() as $key => [$labelAr, $labelEn, $hosts, $template]) {
        if ($key === 'whatsapp') {
            // No default number/channel: never publish a guessed contact.
            $out[$key] = ['handle' => '', 'url' => '', 'active' => false];
            continue;
        }
        $verified = [
            'instagram' => 'nur.alsadaqa',
            'x'         => 'nuralsadaqa',
            'telegram'  => 'nuralsadaqa',
        ];
        if (!isset($verified[$key])) {
            // Unclaimed / no Page yet: empty inactive placeholder.
            $out[$key] = ['handle' => '', 'url' => '', 'active' => false];
            continue;
        }
        $handle = $verified[$key];
        $out[$key] = [
            'handle' => '@' . $handle,
            'url'    => str_replace('{h}', $handle, $template),
            'active' => true,
        ];
    }
    return $out;
}

function follow_announcement_defaults(): array
{
    return [
        'active' => false,
        'text' => [
            'ar' => 'تابعنا على منصاتنا الرسمية ليصلك جديد نور الصدقة 🌿',
            'en' => 'Follow our official accounts for Nur al-Sadaqa updates 🌿',
            'fr' => 'Suivez nos comptes officiels pour les nouveautés de Nur al-Sadaqa 🌿',
        ],
        'updated_at' => 0,
    ];
}

/** Normalise a handle: trim, strip leading @ (re-added for display except WhatsApp). */
function social_normalize_handle(string $platform, string $raw): string
{
    $h = trim($raw);
    $h = ltrim($h, '@');
    if ($platform === 'whatsapp') {
        // Phone (+digits / digits) or a channel name.
        if (preg_match('/^\+?[\d\s\-()]+$/', $h)) {
            $digits = preg_replace('/\D+/', '', $h) ?? '';
            return $digits === '' ? '' : '+' . $digits;
        }
        return $h;
    }
    return $h === '' ? '' : '@' . $h;
}

function social_handle_is_valid(string $platform, string $handle): bool
{
    if ($handle === '') {
        return true; // empty is allowed; "active" then requires a URL
    }
    if ($platform === 'whatsapp') {
        return (bool)preg_match('/^(\+\d{7,15}|[\p{L}\p{N}][\p{L}\p{N} ._-]{1,63})$/u', $handle);
    }
    $bare = ltrim($handle, '@');
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $bare);
}

/** https URL on an allow-listed host for the platform. '' is allowed. */
function social_url_is_valid(string $platform, string $url): bool
{
    if ($url === '') {
        return true;
    }
    if (mb_strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL)
        || !str_starts_with(strtolower($url), 'https://')) {
        return false;
    }
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $hosts = social_platforms()[$platform][2] ?? [];
    foreach ($hosts as $allowed) {
        if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
            // Reject credentials in URL (https://user:pass@host/ tricks).
            return parse_url($url, PHP_URL_USER) === null
                && parse_url($url, PHP_URL_PASS) === null;
        }
    }
    return false;
}

/** Derive the canonical URL from a handle when the owner left URL empty. */
function social_derive_url(string $platform, string $handle): string
{
    $bare = ltrim(trim($handle), '@');
    if ($bare === '') {
        return '';
    }
    if ($platform === 'whatsapp') {
        $digits = preg_replace('/\D+/', '', $bare) ?? '';
        return (str_starts_with(trim($handle), '+') && strlen($digits) >= 7)
            ? 'https://wa.me/' . $digits : '';
    }
    $template = social_platforms()[$platform][3] ?? '';
    return $template === '' ? '' : str_replace('{h}', rawurlencode($bare), $template);
}

/**
 * Validate + normalise one platform entry.
 * Returns [entry, error|null]. Active requires a valid https URL
 * (derived from the handle when possible).
 */
function social_sanitize_entry(string $platform, string $handleRaw, string $urlRaw, bool $active): array
{
    $handle = social_normalize_handle($platform, $handleRaw);
    $url = trim($urlRaw);
    $label = social_platforms()[$platform][1] ?? $platform;
    if (!social_handle_is_valid($platform, $handle)) {
        return [null, $label . ': handle looks invalid.'];
    }
    if ($url === '' && $handle !== '') {
        $url = social_derive_url($platform, $handle);
    }
    if (!social_url_is_valid($platform, $url)) {
        return [null, $label . ': URL must be https:// on the official '
            . $label . ' domain.'];
    }
    if ($active && $url === '') {
        return [null, $label . ': add a URL (or a handle we can build one from) before activating.'];
    }
    return [['handle' => $handle, 'url' => $url, 'active' => $active], null];
}

/** Stored social_links merged over defaults; unknown keys dropped, bad entries deactivated. */
function social_links_stored(): array
{
    $links = social_defaults();
    try {
        $raw = setting_get('social_links', '');
    } catch (Throwable) {
        return $links;
    }
    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return $links;
    }
    foreach ($links as $key => $default) {
        $row = $decoded[$key] ?? null;
        if (!is_array($row)) {
            continue;
        }
        [$entry, $error] = social_sanitize_entry(
            $key,
            is_string($row['handle'] ?? null) ? $row['handle'] : '',
            is_string($row['url'] ?? null) ? $row['url'] : '',
            !empty($row['active'])
        );
        // A hand-edited/corrupt row must never publish: fall back inactive.
        $links[$key] = $error === null && $entry !== null
            ? $entry
            : ['handle' => $default['handle'], 'url' => $default['url'], 'active' => false];
    }
    return $links;
}

/** Public view: ACTIVE links only, ordered, with labels. Inactive never leak. */
function social_links_public(): array
{
    $out = [];
    foreach (social_links_stored() as $key => $row) {
        if (empty($row['active']) || $row['url'] === '') {
            continue;
        }
        [$labelAr, $labelEn] = social_platforms()[$key];
        $out[] = [
            'platform' => $key,
            'label'    => ['ar' => $labelAr, 'en' => $labelEn],
            'handle'   => $row['handle'],
            'url'      => $row['url'],
            'active'   => true,
        ];
    }
    return $out;
}

function follow_announcement_stored(): array
{
    $ann = follow_announcement_defaults();
    try {
        $raw = setting_get('follow_announcement', '');
    } catch (Throwable) {
        return $ann;
    }
    $decoded = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        return $ann;
    }
    $ann['active'] = !empty($decoded['active']);
    foreach (['ar', 'en', 'fr'] as $lang) {
        $text = $decoded['text'][$lang] ?? null;
        if (is_string($text)) {
            $ann['text'][$lang] = mb_substr(trim($text), 0, 280);
        }
    }
    $ann['updated_at'] = is_numeric($decoded['updated_at'] ?? null)
        ? (int)$decoded['updated_at'] : 0;
    return $ann;
}

/**
 * Public follow announcement, or null when inactive/empty.
 * `id` changes whenever text/active changes so clients can show the
 * notification once per version (dismissal key), never on every launch.
 */
function follow_announcement_public(): ?array
{
    $ann = follow_announcement_stored();
    if (!$ann['active'] || trim($ann['text']['ar'] . $ann['text']['en'] . $ann['text']['fr']) === '') {
        return null;
    }
    return [
        'id'         => 'follow-' . substr(hash('sha256',
            json_encode($ann, JSON_UNESCAPED_UNICODE) ?: ''), 0, 16),
        'type'       => 'follow',
        'active'     => true,
        'text'       => $ann['text'],
        // body_* aliases: shape the app announcement banner already reads.
        'title_ar'   => '',
        'body_ar'    => $ann['text']['ar'],
        'body_en'    => $ann['text']['en'],
        'body_fr'    => $ann['text']['fr'],
        'link_url'   => null,
        'updated_at' => $ann['updated_at'],
    ];
}

function social_setting_save(PDO $pdo, string $key, string $value, int $uid): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
    );
    $stmt->execute([$key, $value, $uid]);
}
