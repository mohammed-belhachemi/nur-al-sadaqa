<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/src/auth.php';

session_start_secure();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    logout();
}
header('Location: login.php');
exit;
