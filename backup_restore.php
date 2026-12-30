<?php
/**
 * Restore a snapshot. This script deliberately never calls getDB(): the file is
 * swapped while no PDO handle is open in this process, then the request ends and
 * the next request opens the restored database cleanly.
 *
 * Super admin only, POST only, CSRF checked.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/backup_lib.php';

function restoreBack(string $type, string $message, string $target = 'settings.php'): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $target);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo 'POST required.';
    exit;
}
if (!isLoggedIn() || ($_SESSION['role_slug'] ?? '') !== 'superadmin') {
    http_response_code(403);
    echo 'Only the super admin can restore a backup.';
    exit;
}

$name = (string) ($_POST['backup'] ?? '');
if (!backupIsValidName($name)) {
    restoreBack('error', 'Invalid backup file name.');
}
$source = backupPath($name);
$valid = backupValidateFile($source);
if (empty($valid['ok'])) {
    restoreBack('error', (string) ($valid['error'] ?? 'Backup cannot be used.'));
}

// 1. Safety net: copy the current database aside before touching it.
$safety = backupDir() . '/pre-restore-' . date('Ymd-His') . '.db';
if (!@copy(DB_PATH, $safety)) {
    restoreBack('error', 'Could not copy the current database aside, so the restore was cancelled.');
}

// 2. Replace the database file (and drop stale WAL/SHM so the new file is read).
if (!@copy($source, DB_PATH)) {
    restoreBack('error', 'Could not write the database file. Check that data/ is writable.');
}
@unlink(DB_PATH . '-wal');
@unlink(DB_PATH . '-shm');

// 3. Restore the vault key that belongs to this snapshot, when it has one.
$keyNote = ' Existing password-vault key was kept.';
if (is_file($source . '.key')) {
    if (@copy($source . '.key', backupVaultKeyPath())) {
        $keyNote = ' Password-vault key restored with it.';
    } else {
        $keyNote = ' WARNING: the snapshot has a vault key but it could not be copied.';
    }
}

// The signed-in account may not exist in the restored database: sign out cleanly.
$_SESSION = [];
@session_destroy();
appSessionStart();
restoreBack('success', 'Database restored from ' . $name . '.' . $keyNote . ' Please sign in again.', 'login.php?restored=1');
