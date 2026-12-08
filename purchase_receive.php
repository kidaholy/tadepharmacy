<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/purchases_lib.php';

$pdo = getDB();
$userId = (int) currentUser()['id'];
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$purchase = fetchPurchase($pdo, $id);
if (!$purchase) {
    flashSet('error', 'Purchase not found.');
    header('Location: purchases.php');
    exit;
}

$msg = '';
$error = '';
$canManage = can('purchases.manage');
$canApprove = can('purchases.approve');
$status = (string) ($purchase['status'] ?? 'received');
$receiveable = in_array($status, ['draft', 'pending_approval', 'partially_received'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        $error = 'You do not have permission to receive purchases.';
    } elseif (!$receiveable) {
        $error = 'This purchase is already fully received or cancelled.';
    } else {
        try {
            $result = receivePurchasePartial($pdo, $id, $userId, $_POST['qty_received'] ?? [], trim((string) ($_POST['receive_note'] ?? '')));
            flashSet('success', $result['message']);
            header('Location: purchases.php?action=view&id=' . $id);
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$items = $pdo->prepare("
    SELECT pi.*, m.name AS med_name, m.unit, m.product_type
    FROM purchase_items pi
    JOIN medicines m ON m.id = pi.medicine_id
    WHERE pi.purchase_id = ?
    ORDER BY pi.id
");
$items->execute([$id]);
$lines = $items->fetchAll();

$flash = flashGet();
if ($flash) {
    if ($flash['type'] === 'success') { $msg = $flash['message']; } else { $error = $flash['message']; }
}

renderHead('Receive Purchase');
renderSidebar();
?>
<div class="main-content">
<?php renderTopbar('Receive Purchase', $purchase['purchase_number'] . ' · ' . ($purchase['supplier_name'] ?? 'No supplier')); ?>
<div class="page-body">

<?php if ($msg): ?><div class="alert alert-success auto-hide"><i data-lucide="check-circle"></i><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><i data-lucide="alert-circle"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php
$disp = purchaseDisplayStatus($purchase);
?>
<div class="card mb-20">
  <div class="card-header">
    <span class="card-title">Order summary</span>
    <span class="badge <?= $disp[2] ?>"><?= htmlspecialchars($disp[1]) ?></span>
  </div>
  <div class="report-summary-grid">
    <div><span class="report-k">Supplier</span><span class="report-v"><?= htmlspecialchars($purchase['supplier_name'] ?? '—') ?></span></div>
    <div><span class="report-k">Order date</span><span class="report-v"><?= htmlspecialchars($purchase['purchase_date'] ?: date('Y-m-d', strtotime((string) $purchase['created_at']))) ?></span></div>
    <div><span class="report-k">Order total</span><span class="report-v"><?= currency((float) ($purchase['grand_total'] ?? $purchase['total_amount'] ?? 0)) ?></span></div>
    <div><span class="report-k">Expected delivery</span><span class="report-v"><?= htmlspecialchars((string) ($purchase['expected_date'] ?? '') ?: '—') ?></span></div>
  </div>
</div>

<?php if (!$canManage): ?>
  <div class="alert alert-danger"><i data-lucide="lock"></i> You need purchase management permission to receive stock.</div>
<?php elseif (!$receiveable): ?>
  <div class="alert alert-success"><i data-lucide="check-circle"></i> Nothing left to receive on this purchase.</div>
<?php else: ?>
  <?php if ($status === 'pending_approval' && !$canApprove): ?>
    <div class="alert alert-danger"><i data-lucide="lock"></i> This order is waiting for approval. Only an approver can receive it.</div>
  <?php else: ?>
  <form method="POST">
    <input type="hidden" name="act" value="receive_partial">
    <input type="hidden" name="id" value="<?= (int) $id ?>">
    <div class="card mb-20">
      <div class="card-header"><span class="card-title">Enter the quantity that actually arrived</span></div>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Product</th><th>Batch / Reference</th><th>Expiry</th>
              <th>Ordered</th><th>Received so far</th><th>Remaining</th><th>Receiving now</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($lines as $line): ?>
            <?php
              $ordered = (int) $line['quantity'];
              $done = (int) ($line['quantity_received'] ?? 0);
              $remaining = max(0, $ordered - $done);
            ?>
            <tr>
              <td>
                <div style="font-weight:600;"><?= htmlspecialchars($line['med_name']) ?></div>
                <div style="font-size:11px;color:var(--text-300);"><?= htmlspecialchars((string) $line['unit']) ?> · Cost <?= currency((float) $line['purchase_price']) ?></div>
              </td>
              <td style="font-size:12px;"><?= htmlspecialchars((string) $line['batch_number']) ?></td>
              <td style="font-size:12px;"><?= htmlspecialchars((string) ($line['expiry_date'] ?? '') ?: '—') ?></td>
              <td><?= number_format($ordered) ?></td>
              <td><?= number_format($done) ?></td>
              <td><?= number_format($remaining) ?></td>
              <td>
                <?php if ($remaining > 0): ?>
                <input type="number" name="qty_received[<?= (int) $line['id'] ?>]" min="0" max="<?= $remaining ?>" step="1" value="<?= $remaining ?>" style="width:110px;">
                <?php else: ?>
                <span class="badge badge-green">Complete</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div style="padding:14px 16px;display:grid;gap:12px;">
        <div class="form-group" style="margin:0;">
          <label>Receiving note <span style="color:var(--text-300);font-weight:400;font-size:11px;">(optional)</span></label>
          <input type="text" name="receive_note" placeholder="e.g. partial delivery, 2 boxes short">
        </div>
        <p style="font-size:12px;color:var(--text-300);margin:0;">
          Only the quantities you enter are added to stock as new batch quantities. The purchase moves to
          <strong>Partially received</strong> until every line is complete, then to <strong>Received</strong>.
        </p>
        <div class="form-actions" style="margin:0;padding:0;">
          <button class="btn btn-success"><i data-lucide="package-check"></i> Receive these quantities</button>
          <a href="purchases.php?action=view&id=<?= (int) $id ?>" class="btn btn-ghost">Cancel</a>
        </div>
      </div>
    </div>
  </form>
  <?php endif; ?>
<?php endif; ?>

</div></div>
<?php renderFooter(); ?>
