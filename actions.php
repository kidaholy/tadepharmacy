<?php
require_once __DIR__ . '/auth.php';
requireAuth();

$act = $_POST['act'] ?? '';

if ($act === 'clear_sales') {
    if (!can('sales.clear_all')) {
        flashSet('error', 'You do not have permission to clear sales data.');
        header('Location: settings.php');
        exit;
    }
    $pdo = getDB();
    // Restore stock from all sales
    $items = $pdo->query("SELECT * FROM sale_items")->fetchAll();
    foreach ($items as $si) {
        $pdo->prepare("UPDATE batches SET quantity = quantity + ? WHERE id=?")->execute([$si['quantity'],$si['batch_id']]);
    }
    $pdo->exec("DELETE FROM sale_items");
    $pdo->exec("DELETE FROM sales");
    header('Location: settings.php?msg=sales_cleared');
    exit;
}

if ($act === 'clear_inventory') {
    if (!can('inventory.clear_all')) {
        flashSet('error', 'You do not have permission to erase inventory quantities.');
        header('Location: settings.php');
        exit;
    }
    $pdo = getDB();
    require_once __DIR__ . '/inventory_lib.php';
    require_once __DIR__ . '/purchases_lib.php';

    // Set quantities to zero only. Product names, batch lists, categories,
    // suppliers, locations, history and settings stay.
    $pdo->beginTransaction();
    try {
        $batchCount = (int) $pdo->query('SELECT COUNT(*) FROM batches')->fetchColumn();
        $oldUnits = (int) $pdo->query('SELECT COALESCE(SUM(quantity), 0) FROM batches')->fetchColumn();
        $pdo->exec('UPDATE batches SET quantity = 0');
        auditLog($pdo, 'clear_inventory', 'inventory', null, "Set all inventory quantities to zero ($batchCount batches, $oldUnits units)");
        $pdo->commit();
        flashSet('success', "All inventory quantities were set to zero ($oldUnits units from $batchCount batches). Product names, categories, suppliers and settings were kept.");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flashSet('error', 'Could not erase inventory quantities: ' . $e->getMessage());
    }
    header('Location: settings.php');
    exit;
}

header('Location: index.php');
exit;
