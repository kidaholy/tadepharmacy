<?php

/**
 * Reversible password archive for the hidden super admin.
 *
 * Login still uses the bcrypt hash in users.password_hash. This module keeps a
 * second copy of each password, encrypted with AES-256-GCM and a key that lives
 * outside the database (data/password_vault.key), so the super admin can read
 * an account's current password from the Administrator page.
 *
 * Only passwords set after this module was added can be revealed: earlier
 * passwords exist solely as a one-way hash and cannot be recovered by anyone.
 */

function passwordVaultKeyPath(): string
{
    return defined('VAULT_KEY_PATH') ? VAULT_KEY_PATH : __DIR__ . '/data/password_vault.key';
}

function passwordVaultKey(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }

    $path = passwordVaultKeyPath();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    if (!is_file($path)) {
        $fresh = random_bytes(32);
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, base64_encode($fresh)) === false) {
            throw new RuntimeException('Unable to create the password vault key file.');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            if (!is_file($path)) {
                throw new RuntimeException('Unable to create the password vault key file.');
            }
        }
        $key = $fresh;
        return $key;
    }

    $decoded = base64_decode(trim((string) file_get_contents($path)), true);
    if ($decoded === false || strlen($decoded) !== 32) {
        throw new RuntimeException('The password vault key file is invalid.');
    }

    $key = $decoded;
    return $key;
}

function passwordVaultAvailable(): bool
{
    return function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
}

function initPasswordVaultSchema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_passwords (
            user_id INTEGER PRIMARY KEY,
            secret TEXT NOT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
    ");
}

/** Remember a password the moment it is set. Never throws: a vault problem must not block a save. */
function passwordVaultStore(PDO $pdo, int $userId, string $password): void
{
    if ($userId <= 0 || $password === '' || !passwordVaultAvailable()) {
        return;
    }

    try {
        $key = passwordVaultKey();
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($password, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            return;
        }
        $pdo->prepare('INSERT OR REPLACE INTO user_passwords (user_id, secret, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)')
            ->execute([$userId, base64_encode($iv . $tag . $cipher)]);
    } catch (Throwable $e) {
        /* The account still works through the bcrypt hash. */
    }
}

/** Decrypted password for an account, or null when it was set before this was added. */
function passwordVaultReveal(PDO $pdo, int $userId): ?string
{
    if ($userId <= 0 || !passwordVaultAvailable()) {
        return null;
    }

    try {
        $stmt = $pdo->prepare('SELECT secret FROM user_passwords WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $secret = $stmt->fetchColumn();
    } catch (PDOException $e) {
        return null;
    }

    if (!is_string($secret) || $secret === '') {
        return null;
    }
    $raw = base64_decode($secret, true);
    if ($raw === false || strlen($raw) <= 28) {
        return null;
    }

    try {
        $plain = openssl_decrypt(
            substr($raw, 28),
            'aes-256-gcm',
            passwordVaultKey(),
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16)
        );
    } catch (Throwable $e) {
        return null;
    }

    return $plain === false ? null : $plain;
}

function passwordVaultForget(PDO $pdo, int $userId): void
{
    if ($userId <= 0) {
        return;
    }
    try {
        $pdo->prepare('DELETE FROM user_passwords WHERE user_id = ?')->execute([$userId]);
    } catch (PDOException $e) {
        /* nothing to forget */
    }
}
