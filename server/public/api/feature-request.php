<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/security.php';
require_once dirname(__DIR__, 2) . '/src/mailer.php';
api_bootstrap();
// v17.6: unused by the shipped app/landing — OFF by default (410).
// Re-enable only deliberately via settings.api_feature_request_enabled=1 (docs/V176-ENDPOINTS.md).
api_require_enabled('api_feature_request_enabled', 'feature-request');

// POST JSON or form: {name?, email?, category?, message, website? (honeypot)}
// Basic rate limit: 5 submissions per IP hash per hour.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_response(['error' => 'Method not allowed.'], 405);
}

try {
    $input = json_body(8192); // size-capped JSON or form body

    // Honeypot: bots fill the hidden "website" field. Pretend success.
    if (!empty($input['website'])) {
        json_response(['ok' => true], 201);
    }

    $name = input_str($input, 'name', 100);
    $email = input_str($input, 'email', 190);
    $category = input_str($input, 'category', 50) ?: 'general';
    $message = input_str($input, 'message', 2000);

    $errors = [];
    if (mb_strlen($message) < 10 || mb_strlen($message) > 2000) {
        $errors[] = 'Message must be between 10 and 2000 characters.';
    }
    if ($name !== '' && mb_strlen($name) > 100) {
        $errors[] = 'Name is too long.';
    }
    if ($email !== '' && (mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        $errors[] = 'Email is invalid.';
    }
    if (!in_array($category, ['general', 'content', 'prayer_times', 'quran', 'accessibility', 'bug', 'other'], true)) {
        $errors[] = 'Invalid category.';
    }
    if ($errors !== []) {
        json_response(['error' => implode(' ', $errors)], 422);
    }

    $ipHash = client_ip_hash();
    rate_limit_or_429('feature_request', 5, 3600);

    $stmt = db()->prepare(
        'INSERT INTO feature_requests (name, email, category, message, ip_hash) VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $name !== '' ? $name : null,
        $email !== '' ? $email : null,
        $category,
        $message,
        $ipHash,
    ]);
    $newId = (int)db()->lastInsertId();
    // Best-effort admin alert: category only, no user email/message in mail.
    try {
        send_admin_alert_mail('New feature request (' . $category . ') #' . $newId);
    } catch (Throwable $ex) {
        error_log('admin alert mail failed: ' . $ex->getMessage());
    }
    json_response(['ok' => true, 'id' => $newId], 201);
} catch (Throwable $ex) {
    error_log('feature-request failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
