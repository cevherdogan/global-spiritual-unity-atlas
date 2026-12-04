<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/index.php';

$command = $argv[1] ?? '';
if ($command === 'init') {
    db();
    fwrite(STDOUT, "Membership database initialized in the private directory.\n");
    exit(0);
}

if (!in_array($command, ['assign-role', 'revoke-role'], true) || count($argv) !== 4) {
    fwrite(STDERR, "Usage:\n  php api/cli.php init\n  php api/cli.php assign-role EMAIL member|editor|admin\n  php api/cli.php revoke-role EMAIL member|editor|admin\n");
    exit(2);
}

$email = strtolower(trim((string)$argv[2]));
$role = (string)$argv[3];
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, ['member','editor','admin'], true)) {
    fwrite(STDERR, "Invalid email or role.\n");
    exit(2);
}
$pdo = db();
$find = $pdo->prepare('SELECT id FROM users WHERE email=?');
$find->execute([$email]);
$userId = $find->fetchColumn();
if (!$userId) {
    fwrite(STDERR, "No account exists for that email. Ask the person to create an account first.\n");
    exit(1);
}
if ($command === 'assign-role') {
    $pdo->prepare('INSERT OR IGNORE INTO user_roles(user_id,role,granted_at,granted_by) VALUES(?,?,?,NULL)')->execute([$userId,$role,nowUtc()]);
    $pdo->prepare('INSERT INTO audit_log(subject_id,action,detail,created_at) VALUES(?,?,?,?)')->execute([$userId,'role.assign',$role,nowUtc()]);
    fwrite(STDOUT, "Role assigned.\n");
    exit(0);
}
if ($role === 'member') {
    fwrite(STDERR, "The base member role is removed only when an account is deleted.\n");
    exit(2);
}
if ($role === 'admin') {
    $remaining = (int)$pdo->query("SELECT COUNT(*) FROM user_roles WHERE role='admin'")->fetchColumn();
    $has = $pdo->prepare("SELECT COUNT(*) FROM user_roles WHERE user_id=? AND role='admin'");
    $has->execute([$userId]);
    if ((int)$has->fetchColumn() > 0 && $remaining <= 1) {
        fwrite(STDERR, "Cannot remove the last administrator.\n");
        exit(1);
    }
}
$pdo->prepare('DELETE FROM user_roles WHERE user_id=? AND role=?')->execute([$userId,$role]);
$pdo->prepare('INSERT INTO audit_log(subject_id,action,detail,created_at) VALUES(?,?,?,?)')->execute([$userId,'role.revoke',$role,nowUtc()]);
fwrite(STDOUT, "Role revoked.\n");
