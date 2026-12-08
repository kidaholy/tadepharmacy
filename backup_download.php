<?php
/**
 * Download a snapshot. Session-only checks so the application database is never
 * opened by this script.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/backup_lib.php';

$perms = $_SESSION['permissions'] ?? [];
$isSuper = ($_SESSION['role_slug'] ?? '') === 'superadmin';
if (!isLoggedIn() || (!$isSuper && !in_array('system.backup', $perms, true))) {
    http_response_code(403);
    echo 'You do not have permission to download backups.';
    exit;
}

$name = (string) ($_GET['file'] ?? '');
if (!backupIsValidName($name)) {
    http_response_code(400);
    echo 'Invalid backup name.';
    exit;
}
$path = backupPath($name);
if (!is_file($path)) {
    http_response_code(404);
    echo 'Backup not found.';
    exit;
}

header('Content-Type: application/vnd.sqlite3');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: no-store');
readfile($path);
exit;
