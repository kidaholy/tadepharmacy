<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security_lib.php';

/**
 * Backups are plain SQLite files in data/backups, taken with VACUUM INTO so a
 * copy is consistent even while the WAL journal is active. The password vault
 * key is copied alongside each snapshot (data/backups/<name>.key) so revealed
 * passwords still decrypt if the snapshot is ever restored or opened elsewhere.
 */

function backupDir(): string {
    $dir = __DIR__ . '/data/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

function backupVaultKeyPath(): string {
    return __DIR__ . '/data/password_vault.key';
}

function backupNamePattern(): string {
    return '/^pharmacy-\d{8}-\d{6}(-\d+)?\.db$/';
}

function backupIsValidName(string $name): bool {
    return (bool) preg_match(backupNamePattern(), $name);
}

function backupPath(string $name): string {
    return backupDir() . '/' . $name;
}

/** Create a snapshot now. Returns [ok, file|error]. */
function backupCreate(): array {
    $dir = backupDir();
    $base = 'pharmacy-' . date('Ymd-His');
    $name = $base . '.db';
    for ($i = 2; is_file($dir . '/' . $name) && $i < 100; $i++) {
        $name = $base . '-' . $i . '.db';
    }
    $path = $dir . '/' . $name;

    try {
        $pdo = getDB();
        // Fold the WAL into the main file first, so the snapshot starts complete.
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $pdo->exec('VACUUM INTO ' . $pdo->quote($path));
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Backup failed: ' . $e->getMessage()];
    }
    if (!is_file($path)) {
        return ['ok' => false, 'error' => 'Backup failed: no file was written.'];
    }

    if (is_file(backupVaultKeyPath())) {
        @copy(backupVaultKeyPath(), $path . '.key');
    }
    securityAudit($pdo, 'backup', 'system', null, $name . ' ' . number_format(filesize($path) / 1024, 1) . ' KB');

    return ['ok' => true, 'file' => $name, 'size' => filesize($path)];
}

/** Newest first. */
function backupList(int $limit = 50): array {
    $dir = backupDir();
    $out = [];
    foreach (glob($dir . '/pharmacy-*.db') ?: [] as $path) {
        $name = basename($path);
        if (!backupIsValidName($name)) {
            continue;
        }
        $out[] = [
            'name'   => $name,
            'size'   => (int) @filesize($path),
            'time'   => (int) @filemtime($path),
            'has_key' => is_file($path . '.key'),
        ];
    }
    usort($out, static fn($a, $b) => $b['time'] <=> $a['time']);
    return array_slice($out, 0, $limit);
}

function backupHumanSize(int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

/** A snapshot is restorable only if it is a SQLite database with the core tables. */
function backupValidateFile(string $path): array {
    if (!is_file($path)) {
        return ['ok' => false, 'error' => 'Backup file not found.'];
    }
    try {
        $probe = new PDO('sqlite:' . $path);
        $probe->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $check = $probe->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('users','medicines','sales','batches','settings')");
        $tables = (int) $check->fetchColumn();
        $integrity = $probe->query('PRAGMA quick_check')->fetchColumn();
        $probe = null;
        if ($tables < 5) {
            return ['ok' => false, 'error' => 'This file does not look like a pharmacy database.'];
        }
        if (strtolower((string) $integrity) !== 'ok') {
            return ['ok' => false, 'error' => 'Backup failed its integrity check (' . $integrity . ').'];
        }
        return ['ok' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Cannot read this backup: ' . $e->getMessage()];
    }
}
