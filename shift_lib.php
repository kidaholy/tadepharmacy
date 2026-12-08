<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security_lib.php';

/**
 * Cashier shift / till reconciliation.
 *
 * A shift is a time window per user. Cash taken during the window is read from
 * payment_history (the POS records every payment there, including refunds as
 * negative rows), so the expected drawer equals:
 *
 *   opening float + cash taken - cash paid out (expenses)
 */

function shiftCurrent(PDO $pdo, int $userId): ?array {
    $st = $pdo->prepare("SELECT * FROM cashier_shifts WHERE user_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $st->execute([$userId]);
    $row = $st->fetch();
    return $row ?: null;
}

function shiftOpen(PDO $pdo, int $userId, float $openingFloat, string $note): int {
    if (shiftCurrent($pdo, $userId)) {
        throw new RuntimeException('You already have an open shift. Close it before starting a new one.');
    }
    $pdo->prepare("INSERT INTO cashier_shifts (user_id, opened_at, opening_float, notes, status) VALUES (?, datetime('now'), ?, ?, 'open')")
        ->execute([$userId, round($openingFloat, 2), $note !== '' ? $note : null]);
    $id = (int) $pdo->lastInsertId();
    securityAudit($pdo, 'shift_open', 'shift', $id, 'Float ' . number_format($openingFloat, 2));
    return $id;
}

/**
 * Cash movement inside a shift window.
 *
 * @return array{cash_sales:float,credit_collected:float,refunds:float,expenses:float,cash_in:float,cash_out:float,expected:float,opening_float:float}
 */
function shiftSummary(PDO $pdo, array $shift): array {
    $userId = (int) $shift['user_id'];
    $from = (string) $shift['opened_at'];
    $to = $shift['closed_at'] !== null && $shift['closed_at'] !== '' ? (string) $shift['closed_at'] : null;

    // Cash received through payment_history (initial POS payments, credit
    // instalments, and refunds stored as negative amounts).
    $paySql = "SELECT
            COALESCE(SUM(CASE WHEN ph.amount >= 0 THEN ph.amount ELSE 0 END), 0) AS money_in,
            COALESCE(SUM(CASE WHEN ph.amount < 0 THEN -ph.amount ELSE 0 END), 0) AS refunds,
            COALESCE(SUM(CASE WHEN ph.amount >= 0 AND s.payment_method = 'cash' THEN ph.amount ELSE 0 END), 0) AS cash_sales,
            COALESCE(SUM(CASE WHEN ph.amount >= 0 AND COALESCE(s.payment_method, '') <> 'cash' THEN ph.amount ELSE 0 END), 0) AS credit_collected
        FROM payment_history ph
        LEFT JOIN sales s ON s.id = ph.sale_id
        WHERE lower(ph.payment_method) = 'cash'
          AND ph.received_by = ?
          AND ph.payment_date >= ?";
    $params = [$userId, $from];
    if ($to !== null) {
        $paySql .= ' AND ph.payment_date <= ?';
        $params[] = $to;
    }
    $pay = $pdo->prepare($paySql);
    $pay->execute($params);
    $row = $pay->fetch() ?: [];

    // Cash paid out of the drawer for expenses in the same window.
    $expSql = "SELECT COALESCE(SUM(amount), 0) FROM operating_expenses
        WHERE lower(COALESCE(payment_method, '')) = 'cash'
          AND COALESCE(status, 'paid') = 'paid'
          AND created_by = ?
          AND created_at >= ?";
    $expParams = [$userId, $from];
    if ($to !== null) {
        $expSql .= ' AND created_at <= ?';
        $expParams[] = $to;
    }
    $exp = $pdo->prepare($expSql);
    $exp->execute($expParams);
    $expenses = (float) $exp->fetchColumn();

    $moneyIn = (float) ($row['money_in'] ?? 0);
    $refunds = (float) ($row['refunds'] ?? 0);
    $opening = (float) $shift['opening_float'];
    $expected = round($opening + $moneyIn - $refunds - $expenses, 2);

    return [
        'opening_float'    => $opening,
        'cash_sales'       => (float) ($row['cash_sales'] ?? 0),
        'credit_collected' => (float) ($row['credit_collected'] ?? 0),
        'refunds'          => $refunds,
        'expenses'         => $expenses,
        'cash_in'          => round($moneyIn, 2),
        'cash_out'         => round($refunds + $expenses, 2),
        'expected'         => $expected,
    ];
}

/** Close the caller's open shift. Returns the saved row. */
function shiftClose(PDO $pdo, int $userId, float $countedCash, string $notes): array {
    $shift = shiftCurrent($pdo, $userId);
    if (!$shift) {
        throw new RuntimeException('There is no open shift to close.');
    }
    if ($countedCash < 0) {
        throw new RuntimeException('Counted cash cannot be negative.');
    }
    $summary = shiftSummary($pdo, $shift);
    $expected = $summary['expected'];
    $variance = round($countedCash - $expected, 2);

    $pdo->prepare("UPDATE cashier_shifts
            SET closed_at = datetime('now'), cash_in = ?, cash_out = ?, expected_cash = ?,
                counted_cash = ?, variance = ?, cash_sales = ?, credit_collected = ?,
                refunds = ?, expenses = ?, notes = COALESCE(NULLIF(?, ''), notes), status = 'closed'
            WHERE id = ?")
        ->execute([
            $summary['cash_in'], $summary['cash_out'], $expected,
            round($countedCash, 2), $variance, $summary['cash_sales'], $summary['credit_collected'],
            $summary['refunds'], $summary['expenses'], $notes, (int) $shift['id'],
        ]);
    securityAudit($pdo, 'shift_close', 'shift', (int) $shift['id'],
        'Expected ' . number_format($expected, 2) . ' counted ' . number_format($countedCash, 2) . ' variance ' . number_format($variance, 2));

    $out = $pdo->prepare('SELECT * FROM cashier_shifts WHERE id = ?');
    $out->execute([(int) $shift['id']]);
    return $out->fetch() ?: $shift;
}

/** Recent shifts; $userId null lists every cashier. */
function shiftRecent(PDO $pdo, ?int $userId = null, int $limit = 25): array {
    $limit = max(1, min(200, $limit));
    $sql = "SELECT cs.*, u.full_name AS user_name FROM cashier_shifts cs LEFT JOIN users u ON u.id = cs.user_id";
    $params = [];
    if ($userId !== null) {
        $sql .= ' WHERE cs.user_id = ?';
        $params[] = $userId;
    }
    $sql .= " ORDER BY cs.opened_at DESC, cs.id DESC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/** Database time (UTC) rendered in the pharmacy's local time (UTC+3). */
function shiftLocal(?string $utc, string $format = 'd M Y, H:i'): string {
    if ($utc === null || $utc === '') {
        return '—';
    }
    $ts = strtotime($utc . ' UTC');
    return $ts ? date($format, $ts + 3 * 3600) : '—';
}
