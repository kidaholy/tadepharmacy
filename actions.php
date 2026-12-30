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

    // Remove batches and stock history only. Product names, categories,
    // suppliers, locations and settings stay.
    $tables = [
        'stock_movements',
        'external_stock_loans',
        'stock_exchange_products',
        'stock_exchanges',
        'stock_transfer_items',
        'stock_transfers',
        'stock_adjustments',
        'batches',
    ];

    $pdo->beginTransaction();
    try {
        $batchCount = (int) $pdo->query('SELECT COUNT(*) FROM batches')->fetchColumn();
        $oldUnits = (int) $pdo->query('SELECT COALESCE(SUM(quantity), 0) FROM batches')->fetchColumn();
        foreach ($tables as $table) {
            $exists = $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn();
            if ($exists) {
                $pdo->exec("DELETE FROM $table");
            }
        }
        auditLog($pdo, 'clear_inventory', 'inventory', null, "Removed all batches and quantities ($batchCount batches, $oldUnits units)");
        $pdo->commit();
        // Stop deploy from refilling the lists from Tade after an erase.
        @file_put_contents(APP_DATA_DIR . '/.inventory-cleared', date('c'));
        flashSet('success', "All batches and quantities were removed ($batchCount batches, $oldUnits units). Product names, categories, suppliers and settings were kept.");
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
