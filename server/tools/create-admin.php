<?php
declare(strict_types=1);

// CLI ONLY. Creates an admin user with a password you type — there is
// deliberately NO default password anywhere in this project.
//
// Usage (SSH / Strato shell, from the backend folder):
//   php tools/create-admin.php              # creates an owner
//   php tools/create-admin.php scholar_reviewer
//   php tools/create-admin.php editor
//
// If SSH is unavailable, run it locally against the same database, or ask
// your host how to run a one-off PHP CLI script. Never expose this file
// over the web (tools/.htaccess denies it, and the check below blocks it).

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/src/security.php'; // db + hash_password (argon2id if available)
require_once dirname(__DIR__) . '/src/audit.php';

$role = $argv[1] ?? 'owner';
if (!in_array($role, ['owner', 'scholar_reviewer', 'editor'], true)) {
    fwrite(STDERR, "Role must be owner, scholar_reviewer or editor.\n");
    exit(1);
}

function prompt(string $label): string
{
    echo $label;
    $line = fgets(STDIN);
    return trim((string)$line);
}

function prompt_hidden(string $label): string
{
    echo $label;
    $hidden = false;
    if (DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec')) {
        shell_exec('stty -echo 2>/dev/null');
        $hidden = true;
    }
    $line = fgets(STDIN);
    if ($hidden) {
        shell_exec('stty echo 2>/dev/null');
        echo "\n";
    }
    return trim((string)$line);
}

echo "Create a Nur al-Sadaqa admin (role: $role)\n";
$username = prompt('Username: ');
$email = prompt('Email: ');
if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username)) {
    fwrite(STDERR, "Username must be 3-64 chars: letters, numbers, _ . -\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email.\n");
    exit(1);
}
$password = prompt_hidden('Password (min 12 chars, hidden): ');
$confirm = prompt_hidden('Confirm password: ');
if (strlen($password) < 12 || password_policy_errors($password, $email) !== []) {
    fwrite(STDERR, "Password must be 12+ chars and pass policy: "
        . implode(' ', password_policy_errors($password, $email)) . "\n");
    exit(1);
}
if (!hash_equals($password, $confirm)) {
    fwrite(STDERR, "Passwords do not match.\n");
    exit(1);
}

try {
    $stmt = db()->prepare(
        'INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$username, $email, hash_password($password), $role]);
    $id = (int)db()->lastInsertId();
    audit_log($id, 'admin_created', 'user', $id, 'role: ' . $role . ' via CLI');
    echo "Created $role '$username' (id $id). Log in at /admin/login.php\n";
} catch (PDOException $ex) {
    fwrite(STDERR, 'Failed (username/email may already exist): ' . $ex->getMessage() . "\n");
    exit(1);
}
