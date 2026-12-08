<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/shift_lib.php';

$pdo = getDB();
$userId = (int) currentUser()['id'];
$currency = getSetting('currency', 'ETB');
$msg = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!can('pos.shift')) {
        $error = 'You do not have permission to manage shifts.';
    } else {
        $act = $_POST['act'] ?? '';
        try {
            if ($act === 'open') {
                shiftOpen($pdo, $userId, (float) ($_POST['opening_float'] ?? 0), trim((string) ($_POST['notes'] ?? '')));
                flashSet('success', 'Shift opened with a ' . currency((float) ($_POST['opening_float'] ?? 0)) . ' float.');
            } elseif ($act === 'close') {
                $closed = shiftClose($pdo, $userId, (float) ($_POST['counted_cash'] ?? 0), trim((string) ($_POST['notes'] ?? '')));
                $variance = (float) ($closed['variance'] ?? 0);
                flashSet(
                    abs($variance) < 0.009 ? 'success' : 'error',
                    'Shift closed. Expected ' . currency((float) ($closed['expected_cash'] ?? 0))
                    . ', counted ' . currency((float) ($closed['counted_cash'] ?? 0))
                    . ', variance ' . currency($variance) . '.'
                );
            } else {
                $error = 'Unknown action.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
        if ($error === '') {
            header('Location: shift.php');
            exit;
        }
    }
}

$shift = shiftCurrent($pdo, $userId);
$summary = $shift ? shiftSummary($pdo, $shift) : null;
$showAll = can('reports.view');
$recent = shiftRecent($pdo, $showAll ? null : $userId, 25);
$flash = flashGet();
if ($flash) {
    if ($flash['type'] === 'success') { $msg = $flash['message']; } else { $error = $flash['message']; }
}

renderHead('Cashier Shift');
renderSidebar();
?>
<div class="main-content">
<?php renderTopbar('Cashier Shift', 'Open the till, then close it against the counted cash'); ?>
<div class="page-body">

<?php if ($msg): ?><div class="alert alert-success auto-hide"><i data-lucide="check-circle"></i><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><i data-lucide="alert-circle"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if (!$shift): ?>
  <div class="card" style="max-width:620px;">
    <div class="card-header"><span class="card-title">No open shift</span></div>
    <p style="font-size:13px;color:var(--text-300);padding:0 16px 12px;margin:0;">
      Count the money in the drawer, enter it as the opening float, and start the shift.
      Every cash sale, credit instalment, refund and cash expense recorded while the shift is open is then counted against it.
    </p>
    <form method="POST" style="padding:0 16px 16px;display:grid;gap:12px;">
      <input type="hidden" name="act" value="open">
      <div class="form-group" style="margin:0;">
        <label>Opening float (<?= htmlspecialchars($currency) ?>)</label>
        <input type="number" name="opening_float" min="0" step="0.01" value="0" required>
      </div>
      <div class="form-group" style="margin:0;">
        <label>Note <span style="color:var(--text-300);font-weight:400;font-size:11px;">(optional)</span></label>
        <input type="text" name="notes" placeholder="e.g. morning shift, counter 1">
      </div>
      <div class="form-actions" style="margin:0;padding:0;">
        <button class="btn btn-primary"><i data-lucide="play"></i> Open Shift</button>
      </div>
    </form>
  </div>
<?php else: ?>
  <div class="card mb-20">
    <div class="card-header">
      <span class="card-title">Shift in progress</span>
      <span class="badge badge-green">Open since <?= htmlspecialchars(shiftLocal($shift['opened_at'])) ?></span>
    </div>
    <div class="report-summary-grid">
      <div><span class="report-k">Opening float</span><span class="report-v"><?= currency($summary['opening_float']) ?></span></div>
      <div><span class="report-k">Cash sales</span><span class="report-v"><?= currency($summary['cash_sales']) ?></span></div>
      <div><span class="report-k">Credit collected (cash)</span><span class="report-v"><?= currency($summary['credit_collected']) ?></span></div>
      <div><span class="report-k">Refunds paid out</span><span class="report-v"><?= currency($summary['refunds']) ?></span></div>
      <div><span class="report-k">Cash expenses</span><span class="report-v"><?= currency($summary['expenses']) ?></span></div>
      <div><span class="report-k">Expected in drawer</span><span class="report-v"><?= currency($summary['expected']) ?></span></div>
    </div>
    <p style="font-size:12px;color:var(--text-300);padding:0 16px;margin:0 0 8px;">
      Live figure — it grows with every sale, instalment, refund and cash expense recorded on your account during this shift.
    </p>
  </div>

  <div class="card" style="max-width:620px;">
    <div class="card-header"><span class="card-title">Close shift</span></div>
    <form method="POST" style="padding:0 16px 16px;display:grid;gap:12px;">
      <input type="hidden" name="act" value="close">
      <div class="form-group" style="margin:0;">
        <label>Counted cash in drawer (<?= htmlspecialchars($currency) ?>)</label>
        <input type="number" name="counted_cash" min="0" step="0.01" value="<?= htmlspecialchars(number_format($summary['expected'], 2, '.', '')) ?>" required>
        <span style="font-size:11px;color:var(--text-300);">The variance (counted − expected) is saved with the shift and written to the audit trail.</span>
      </div>
      <div class="form-group" style="margin:0;">
        <label>Note <span style="color:var(--text-300);font-weight:400;font-size:11px;">(optional)</span></label>
        <input type="text" name="notes" placeholder="Anything the manager should know">
      </div>
      <div class="form-actions" style="margin:0;padding:0;">
        <button class="btn btn-danger" onclick="return confirm('Close this shift? It cannot be reopened.')"><i data-lucide="square"></i> Close Shift</button>
      </div>
    </form>
  </div>
<?php endif; ?>

<div class="card" style="margin-top:20px;">
  <div class="card-header">
    <span class="card-title"><?= $showAll ? 'Shift History (all cashiers)' : 'My Shift History' ?></span>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Cashier</th><th>Opened</th><th>Closed</th><th>Float</th><th>Cash in</th>
          <th>Cash out</th><th>Expected</th><th>Counted</th><th>Variance</th><th>Status</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$recent): ?>
        <tr><td colspan="10" style="text-align:center;padding:28px;color:var(--text-300);">No shifts recorded yet</td></tr>
      <?php endif; ?>
      <?php foreach ($recent as $s): ?>
        <?php
          $variance = $s['variance'] !== null ? (float) $s['variance'] : null;
          $varClass = $variance === null ? 'badge-gray' : (abs($variance) < 0.009 ? 'badge-green' : ($variance < 0 ? 'badge-red' : 'badge-orange'));
        ?>
        <tr>
          <td><?= htmlspecialchars($s['user_name'] ?? '—') ?></td>
          <td style="font-size:12px;"><?= htmlspecialchars(shiftLocal($s['opened_at'])) ?></td>
          <td style="font-size:12px;"><?= htmlspecialchars(shiftLocal($s['closed_at'])) ?></td>
          <td><?= currency((float) $s['opening_float']) ?></td>
          <td><?= currency((float) $s['cash_in']) ?></td>
          <td><?= currency((float) $s['cash_out']) ?></td>
          <td><?= $s['expected_cash'] !== null ? currency((float) $s['expected_cash']) : '—' ?></td>
          <td><?= $s['counted_cash'] !== null ? currency((float) $s['counted_cash']) : '—' ?></td>
          <td><span class="badge <?= $varClass ?>"><?= $variance === null ? '—' : currency($variance) ?></span></td>
          <td><span class="badge <?= $s['status'] === 'open' ? 'badge-green' : 'badge-gray' ?>"><?= htmlspecialchars(ucfirst($s['status'])) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

</div></div>
<?php renderFooter(); ?>
