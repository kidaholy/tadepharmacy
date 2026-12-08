<?php

/**
 * Security helpers: CSRF protection for POST requests and login throttling.
 *
 * The CSRF token lives in the session. Requests may present it either as the
 * `_csrf` form field (injected automatically by assets in layout.php) or as the
 * `X-CSRF-Token` header (added automatically to fetch/XHR POSTs).
 */

function csrfToken(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES) . '">';
}

function csrfTokenValid(?string $token = null): bool {
    $known = (string) ($_SESSION['csrf_token'] ?? '');
    if ($known === '') {
        return false;
    }
    if ($token === null) {
        $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    return is_string($token) && $token !== '' && hash_equals($known, $token);
}

/**
 * Reject a POST that carries no valid token. Called from auth.php, so it runs
 * before any page handles its form data.
 */
function enforceCsrf(): void {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        return;
    }
    if (csrfTokenValid()) {
        return;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $back = htmlspecialchars((string) ($_SERVER['HTTP_REFERER'] ?? 'index.php'), ENT_QUOTES);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Session expired</title>'
        . '<style>body{font-family:Inter,system-ui,sans-serif;background:#0d1117;color:#e6edf3;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}'
        . 'div{max-width:460px;padding:28px;border:1px solid #30363d;border-radius:12px;background:#161b22}'
        . 'h1{font-size:18px;margin:0 0 10px}p{font-size:14px;line-height:1.6;color:#8b949e;margin:0 0 18px}'
        . 'a{display:inline-block;padding:10px 16px;border-radius:8px;background:#1f6feb;color:#fff;text-decoration:none;font-size:14px}</style></head><body><div>'
        . '<h1>Session expired or form not verified</h1>'
        . '<p>For your safety this form was not submitted. Reload the page and try again — '
        . 'if it keeps happening, log out and sign in again.</p>'
        . '<a href="' . $back . '">Go back</a></div></body></html>';
    exit;
}

/* ---------------------------------------------------------------------------
 * Login throttling
 * ------------------------------------------------------------------------- */

function loginThrottleMaxPerUser(): int {
    return 5;
}

function loginThrottleMaxPerIp(): int {
    return 25;
}

function loginThrottleWindowMinutes(): int {
    return 15;
}

function loginClientIp(): string {
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * @return array{blocked:bool,retry_after:int,failures:int}
 */
function loginThrottleState(PDO $pdo, string $username, string $ip): array {
    $window = loginThrottleWindowMinutes();
    // login_attempts rows are written with SQLite datetime('now'), which is UTC.
    $since = gmdate('Y-m-d H:i:s', time() - $window * 60);
    $key = strtolower(trim($username));

    try {
        $byUser = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE lower(username) = ? AND ip = ? AND attempted_at >= ?');
        $byUser->execute([$key, $ip, $since]);
        $userFails = (int) $byUser->fetchColumn();

        $byIpStmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at >= ?');
        $byIpStmt->execute([$ip, $since]);
        $ipFails = (int) $byIpStmt->fetchColumn();

        $blocked = $userFails >= loginThrottleMaxPerUser() || $ipFails >= loginThrottleMaxPerIp();
        $retry = 0;
        if ($blocked) {
            $oldest = $pdo->prepare('SELECT MIN(attempted_at) FROM login_attempts WHERE ip = ? AND attempted_at >= ?');
            $oldest->execute([$ip, $since]);
            $first = (string) $oldest->fetchColumn();
            $until = $first !== '' ? (int) strtotime($first . ' UTC') + $window * 60 : time() + $window * 60;
            $retry = max(1, $until - time());
        }
        return ['blocked' => $blocked, 'retry_after' => $retry, 'failures' => max($userFails, $ipFails)];
    } catch (Throwable $e) {
        // A throttle that cannot read its table must not stop people signing in.
        return ['blocked' => false, 'retry_after' => 0, 'failures' => 0];
    }
}

function loginThrottleFail(PDO $pdo, string $username, string $ip): void {
    try {
        $pdo->prepare('INSERT INTO login_attempts (username, ip, attempted_at) VALUES (?, ?, datetime(\'now\'))')
            ->execute([trim($username), $ip]);
        $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')
            ->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
    } catch (Throwable $e) {
        /* non-fatal */
    }
}

function loginThrottleClear(PDO $pdo, string $username, string $ip): void {
    try {
        $pdo->prepare('DELETE FROM login_attempts WHERE ip = ? AND (lower(username) = ? OR username = \'\')')
            ->execute([$ip, strtolower(trim($username))]);
    } catch (Throwable $e) {
        /* non-fatal */
    }
}

function loginThrottleMessage(int $retryAfter): string {
    $mins = max(1, (int) ceil($retryAfter / 60));
    return 'Too many failed sign-in attempts. Try again in about ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . '.';
}

/** Small helper so new modules can record audit entries without loading purchases_lib. */
function securityAudit(PDO $pdo, string $action, string $entity, ?int $entityId, string $details = ''): void {
    try {
        $uid = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?,?,?,?,?)')
            ->execute([$uid, $action, $entity, $entityId, $details]);
    } catch (Throwable $e) {
        /* audit must never break the action */
    }
}
