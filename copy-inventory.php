<?php
/**
 * Copy the inventory lists from Tade Pharmacy to Addis Hiwot Pharmacy.
 *
 * Command line only:
 *   php copy-inventory.php [source_db] [target_db]
 *
 * Defaults (for cPanel user tadehpjd style home folder):
 *   source: $HOME/public_html/data/pharmacy.db               (Tade, read-only)
 *   target: $HOME/public_html/addis-hiwot/data/pharmacy.db   (Addis Hiwot)
 *
 * Copies all inventory lists: categories, suppliers, locations, medicines,
 * and all batches (including batches with zero quantity).
 * Does not copy users, customers, sales, purchases, payments or settings.
 * Safe to run again: existing rows are matched and skipped, never doubled.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this script from the server terminal only.\n");
}

function copyInventoryFail(string $message): void {
    fwrite(STDERR, "ERROR: $message\n");
    exit(1);
}

$home = getenv('HOME') ?: '';
if ($home === '' && function_exists('posix_getpwuid')) {
    $info = posix_getpwuid(posix_geteuid());
    $home = is_array($info) ? (string)($info['dir'] ?? '') : '';
}

$sourcePath = $argv[1] ?? ($home . '/public_html/data/pharmacy.db');
$targetPath = $argv[2] ?? ($home . '/public_html/addis-hiwot/data/pharmacy.db');

if (!is_file($sourcePath)) {
    copyInventoryFail("Tade database not found: $sourcePath");
}
if (!is_file($targetPath)) {
    copyInventoryFail("Addis Hiwot database not found: $targetPath\nOpen https://addis-hiwot.tadepharma.com/ once in the browser first, then run this again.");
}

try {
    $src = new PDO('sqlite:' . $sourcePath);
    $src->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $src->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $dst = new PDO('sqlite:' . $targetPath);
    $dst->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dst->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $dst->exec('PRAGMA journal_mode=WAL');
    $dst->exec('PRAGMA busy_timeout=60000');
    $dst->exec('PRAGMA foreign_keys=ON');
} catch (PDOException $e) {
    copyInventoryFail('Cannot open database: ' . $e->getMessage());
}

foreach (['categories', 'suppliers', 'locations', 'medicines', 'batches'] as $table) {
    $exists = $dst->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $dst->quote($table))->fetchColumn();
    if (!$exists) {
        copyInventoryFail("Target database has no '$table' table. Open the Addis Hiwot site once first.");
    }
}

/** Return column name => value for one row, limited to columns that exist in both tables. */
function copyRowData(PDO $src, PDO $dst, string $table, array $row, array $skip = []): array {
    static $cols = [];
    if (!isset($cols[$table])) {
        $srcCols = array_column($src->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        $dstCols = array_column($dst->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        $cols[$table] = array_values(array_intersect($srcCols, $dstCols));
    }
    $out = [];
    foreach ($cols[$table] as $c) {
        if (in_array($c, $skip, true)) {
            continue;
        }
        $out[$c] = $row[$c] ?? null;
    }
    return $out;
}

function insertRow(PDO $dst, string $table, array $data): int {
    $cols = array_keys($data);
    $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")";
    $dst->prepare($sql)->execute(array_values($data));
    return (int)$dst->lastInsertId();
}

function norm(?string $v): string {
    return strtolower(trim(preg_replace('/\s+/', ' ', (string)$v)));
}

$added = ['categories' => 0, 'suppliers' => 0, 'locations' => 0, 'medicines' => 0, 'batches' => 0];
$kept = ['categories' => 0, 'suppliers' => 0, 'locations' => 0, 'medicines' => 0, 'batches' => 0];
$restored = ['batches' => 0];

try {
    $dst->exec('BEGIN IMMEDIATE');

    // 1. Categories: match by name + product_type.
    $catMap = [];
    $dstCats = [];
    foreach ($dst->query('SELECT id, name, COALESCE(product_type, \'medicine\') AS pt FROM categories') as $r) {
        $dstCats[norm($r['name']) . '|' . norm($r['pt'])] = (int)$r['id'];
    }
    foreach ($src->query('SELECT * FROM categories ORDER BY id') as $row) {
        $pt = $row['product_type'] ?? 'medicine';
        $key = norm($row['name']) . '|' . norm($pt);
        if (isset($dstCats[$key])) {
            $catMap[(int)$row['id']] = $dstCats[$key];
            $kept['categories']++;
            continue;
        }
        $data = copyRowData($src, $dst, 'categories', $row, ['id']);
        $newId = insertRow($dst, 'categories', $data);
        $catMap[(int)$row['id']] = $newId;
        $dstCats[$key] = $newId;
        $added['categories']++;
    }

    // 2. Suppliers: match by supplier code, or by name + phone.
    $supMap = [];
    $dstSups = [];
    foreach ($dst->query('SELECT id, name, phone, supplier_code FROM suppliers') as $r) {
        $code = norm($r['supplier_code']);
        if ($code !== '') {
            $dstSups['c:' . $code] = (int)$r['id'];
        }
        $dstSups['n:' . norm($r['name']) . '|' . norm($r['phone'])] = (int)$r['id'];
    }
    foreach ($src->query('SELECT * FROM suppliers ORDER BY id') as $row) {
        $code = norm($row['supplier_code'] ?? '');
        $nameKey = 'n:' . norm($row['name']) . '|' . norm($row['phone'] ?? '');
        $existingId = ($code !== '' && isset($dstSups['c:' . $code])) ? $dstSups['c:' . $code] : ($dstSups[$nameKey] ?? 0);
        if ($existingId) {
            $supMap[(int)$row['id']] = $existingId;
            $kept['suppliers']++;
            continue;
        }
        $data = copyRowData($src, $dst, 'suppliers', $row, ['id']);
        $newId = insertRow($dst, 'suppliers', $data);
        $supMap[(int)$row['id']] = $newId;
        if ($code !== '') {
            $dstSups['c:' . $code] = $newId;
        }
        $dstSups[$nameKey] = $newId;
        $added['suppliers']++;
    }

    // 3. Locations: match by code, or by name.
    $dstLocs = [];
    foreach ($dst->query('SELECT id, name, code FROM locations') as $r) {
        $code = norm($r['code']);
        if ($code !== '') {
            $dstLocs['c:' . $code] = (int)$r['id'];
        }
        $dstLocs['n:' . norm($r['name'])] = (int)$r['id'];
    }
    foreach ($src->query('SELECT * FROM locations ORDER BY id') as $row) {
        $code = norm($row['code'] ?? '');
        $nameKey = 'n:' . norm($row['name'] ?? '');
        if (($code !== '' && isset($dstLocs['c:' . $code])) || isset($dstLocs[$nameKey])) {
            $kept['locations']++;
            continue;
        }
        $data = copyRowData($src, $dst, 'locations', $row, ['id']);
        $newId = insertRow($dst, 'locations', $data);
        if ($code !== '') {
            $dstLocs['c:' . $code] = $newId;
        }
        $dstLocs[$nameKey] = $newId;
        $added['locations']++;
    }

    // 4. Medicines: match by name + strength + dosage form + product type.
    $medMap = [];
    $dstMeds = [];
    foreach ($dst->query("SELECT id, name, COALESCE(strength,'') AS strength, COALESCE(dosage_form,'') AS dosage_form, COALESCE(product_type,'medicine') AS pt FROM medicines") as $r) {
        $dstMeds[norm($r['name']) . '|' . norm($r['strength']) . '|' . norm($r['dosage_form']) . '|' . norm($r['pt'])] = (int)$r['id'];
    }
    foreach ($src->query('SELECT * FROM medicines ORDER BY id') as $row) {
        $key = norm($row['name']) . '|' . norm($row['strength'] ?? '') . '|' . norm($row['dosage_form'] ?? '') . '|' . norm($row['product_type'] ?? 'medicine');
        if (isset($dstMeds[$key])) {
            $medMap[(int)$row['id']] = $dstMeds[$key];
            $kept['medicines']++;
            continue;
        }
        $data = copyRowData($src, $dst, 'medicines', $row, ['id']);
        $catId = isset($row['category_id']) ? ($catMap[(int)$row['category_id']] ?? null) : null;
        $data['category_id'] = $catId;
        $newId = insertRow($dst, 'medicines', $data);
        $medMap[(int)$row['id']] = $newId;
        $dstMeds[$key] = $newId;
        $added['medicines']++;
    }

    // 5. All batches (including zero quantity): match by medicine + batch number + expiry date.
    // If Addis Hiwot already has the batch but its quantity is zero, restore the quantity.
    $dstBatches = [];
    $dstBatchQty = [];
    foreach ($dst->query('SELECT id, medicine_id, batch_number, expiry_date, quantity FROM batches') as $r) {
        $bid = (int)$r['id'];
        $dstBatches[(int)$r['medicine_id'] . '|' . norm($r['batch_number']) . '|' . (string)$r['expiry_date']] = $bid;
        $dstBatchQty[$bid] = (int)$r['quantity'];
    }
    $setQty = $dst->prepare('UPDATE batches SET quantity = ? WHERE id = ?');
    foreach ($src->query('SELECT * FROM batches ORDER BY id') as $row) {
        $medId = $medMap[(int)$row['medicine_id']] ?? 0;
        if (!$medId) {
            continue;
        }
        $bkey = $medId . '|' . norm($row['batch_number']) . '|' . (string)$row['expiry_date'];
        if (isset($dstBatches[$bkey])) {
            $existingId = $dstBatches[$bkey];
            $srcQty = (int)$row['quantity'];
            if ($srcQty > 0 && ($dstBatchQty[$existingId] ?? 0) === 0) {
                $setQty->execute([$srcQty, $existingId]);
                $dstBatchQty[$existingId] = $srcQty;
                $restored['batches']++;
            } else {
                $kept['batches']++;
            }
            continue;
        }
        $data = copyRowData($src, $dst, 'batches', $row, ['id', 'purchase_id']);
        $data['medicine_id'] = $medId;
        $data['purchase_id'] = null;
        $supId = isset($row['supplier_id']) ? ($supMap[(int)$row['supplier_id']] ?? null) : null;
        $data['supplier_id'] = $supId;
        $newId = insertRow($dst, 'batches', $data);
        $dstBatches[$bkey] = $newId;
        $added['batches']++;
    }

    $dst->exec('COMMIT');
    // A manual copy turns the automatic list refill back on.
    @unlink(dirname($targetPath) . '/.inventory-cleared');
} catch (PDOException $e) {
    if ($dst->inTransaction()) {
        $dst->exec('ROLLBACK');
    }
    copyInventoryFail('Copy failed, nothing was changed: ' . $e->getMessage());
}

echo "Source: $sourcePath\n";
echo "Target: $targetPath\n";
echo "Added:    {$added['categories']} categories, {$added['suppliers']} suppliers, {$added['locations']} locations, {$added['medicines']} medicines, {$added['batches']} batches\n";
echo "Already there (skipped): {$kept['categories']} categories, {$kept['suppliers']} suppliers, {$kept['locations']} locations, {$kept['medicines']} medicines, {$kept['batches']} batches\n";
echo "Zero-quantity batches restored: {$restored['batches']}\n";

$medCount = (int)$dst->query('SELECT COUNT(*) FROM medicines')->fetchColumn();
$batchCount = (int)$dst->query('SELECT COUNT(*) FROM batches')->fetchColumn();
$stockQty = (int)$dst->query('SELECT COALESCE(SUM(quantity), 0) FROM batches WHERE quantity > 0')->fetchColumn();
echo "Addis Hiwot now has: $medCount medicines, $batchCount batches, $stockQty units in stock.\n";
echo "Done. Tade Pharmacy database was not changed.\n";
