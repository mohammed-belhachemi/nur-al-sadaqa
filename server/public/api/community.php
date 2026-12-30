<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/app_auth.php';

// Community — DISABLED BY DEFAULT (settings.community_enabled = 0).
// While disabled every request returns 403 community_disabled, whatever
// the method. When the owner enables it (only with scholar moderators in
// place, see docs/COMMUNITY-DESIGN.md):
//   GET  ?limit=&offset=            -> APPROVED posts only
//   POST {action:create, body, media_url?, csrf_token}  (sign-in required)
//        -> stored 'pending'; nothing is public until scholar approval
//   POST {action:report, post_id, reason, csrf_token}   (sign-in required)
api_bootstrap();
session_start_secure();

try {
    if (!setting_bool('community_enabled', false)) {
        json_response([
            'error' => 'Community is not open yet.',
            'code'  => 'community_disabled',
        ], 403);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $limit = max(1, min(50, (int)($_GET['limit'] ?? 20)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $stmt = db()->prepare(
            "SELECT p.id, p.body, p.media_url, p.created_at,
                    COALESCE(NULLIF(u.display_name, ''), 'Member') AS author_name
             FROM community_posts p
             JOIN app_users u ON u.id = p.author_app_user_id AND u.is_active = 1
             WHERE p.status = 'approved'
             ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?"
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $posts = $stmt->fetchAll();
        json_response(['posts' => $posts, 'count' => count($posts)]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    $input = json_body();
    csrf_verify_api($input);
    $user = require_app_user_api();
    $action = input_str($input, 'action', 16);

    if ($action === 'create') {
        rate_limit_or_429('community_create', 5, 3600);
        if (honeypot_tripped($input)) {
            json_response(['ok' => true, 'status' => 'pending'], 201);
        }
        $body = input_str($input, 'body', 2000);
        $mediaUrl = input_str($input, 'media_url', 500);
        if (mb_strlen($body) < 3) {
            json_response(['error' => 'Write something first.'], 422);
        }
        if ($mediaUrl !== ''
            && (!filter_var($mediaUrl, FILTER_VALIDATE_URL)
                || !str_starts_with($mediaUrl, 'https://'))) {
            json_response(['error' => 'Media link must be a valid https:// URL.'], 422);
        }
        // No uploads in v2, no link spam: at most one link, the media_url.
        if (preg_match_all('#https?://#i', $body) > 0) {
            json_response(['error' => 'Links are not allowed in the post text.'], 422);
        }
        $stmt = db()->prepare(
            'INSERT INTO community_posts (author_app_user_id, body, media_url, status)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([(int)$user['id'], $body, $mediaUrl !== '' ? $mediaUrl : null, 'pending']);
        json_response([
            'ok'     => true,
            'status' => 'pending',
            'note'   => 'Sent for review. It appears only after a scholar moderator approves it.',
        ], 201);
    }

    if ($action === 'report') {
        rate_limit_or_429('community_report', 20, 3600);
        $postId = input_int($input, 'post_id');
        $reason = input_str($input, 'reason', 500);
        if ($postId <= 0) {
            json_response(['error' => 'Invalid post.'], 422);
        }
        $check = db()->prepare("SELECT id FROM community_posts WHERE id = ? AND status = 'approved'");
        $check->execute([$postId]);
        if (!$check->fetch()) {
            json_response(['error' => 'Post not found.'], 404);
        }
        $stmt = db()->prepare(
            'INSERT INTO community_reports (post_id, reporter_app_user_id, reason) VALUES (?, ?, ?)'
        );
        $stmt->execute([$postId, (int)$user['id'], $reason]);
        $flag = db()->prepare('UPDATE community_posts SET is_flagged = 1 WHERE id = ?');
        $flag->execute([$postId]);
        json_response(['ok' => true], 201);
    }

    json_response(['error' => 'Unknown action.'], 422);
} catch (Throwable $ex) {
    error_log('community api failed: ' . $ex->getMessage());
    json_response(['error' => 'Server error.'], 500);
}
