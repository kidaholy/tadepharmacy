<?php
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');

function passwordRevealRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    passwordRevealRespond(405, ['ok' => false, 'error' => 'POST required.']);
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $originParts = parse_url($origin);
    $originHost = strtolower((string) ($originParts['host'] ?? ''));
    $originPort = $originParts['port'] ?? (($originParts['scheme'] ?? '') === 'https' ? 443 : 80);
    $hostHeader = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $hostParts = parse_url('http://' . $hostHeader);
    $hostName = strtolower((string) ($hostParts['host'] ?? ''));
    $hostPort = $hostParts['port'] ?? (($_SERVER['HTTPS'] ?? '') === 'on' ? 443 : 80);
    if ($originHost === '' || $originHost !== $hostName || (int) $originPort !== (int) $hostPort) {
        passwordRevealRespond(403, ['ok' => false, 'error' => 'Cross-origin request blocked.']);
    }
}

requireAuth();

if (!viewerIsSuperAdmin()) {
    passwordRevealRespond(403, ['ok' => false, 'error' => 'Only the super admin can view passwords.']);
}

$pdo = getDB();
$userId = (int) ($_POST['user_id'] ?? 0);
if ($userId <= 0) {
    passwordRevealRespond(400, ['ok' => false, 'error' => 'Missing user.']);
}

$stmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ? LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch();
if (!$user) {
    passwordRevealRespond(404, ['ok' => false, 'error' => 'User not found.']);
}

$password = passwordVaultReveal($pdo, $userId);

passwordRevealRespond(200, [
    'ok' => true,
    'user_id' => (int) $user['id'],
    'username' => (string) $user['username'],
    'password' => $password,
    'note' => $password === null
        ? 'Not recorded yet — it becomes viewable after this account next signs in.'
        : '',
]);
