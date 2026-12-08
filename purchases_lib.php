<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sales_lib.php';

function supplierPaymentTerms(): array {
    return [
        'cash'      => 'Cash',
        'immediate' => 'Due immediately',
        '7'         => '7 days',
        '15'        => '15 days',
        '30'        => '30 days',
        '45'        => '45 days',
        '60'        => '60 days',
        'custom'    => 'Custom',
    ];
}

function supplierPaymentMethods(): array {
    return [
        'cash'     => 'Cash',
        'bank'     => 'Bank Transfer',
        'telebirr' => 'Telebirr',
        'chapa'    => 'Chapa',
        'other'    => 'Other',
    ];
}

function purchaseReturnReasons(): array {
    return [
        'damaged'       => 'Damaged',
        'expired'       => 'Expired',
        'wrong_product' => 'Wrong product',
        'wrong_qty'     => 'Wrong quantity',
        'supplier'      => 'Supplier issue',
        'recall'        => 'Recall',
        'other'         => 'Other',
    ];
}

function creditDaysFromTerms(string $terms): ?int {
    if ($terms === 'cash' || $terms === 'immediate') return 0;
    if ($terms === 'custom') return null;
    if (ctype_digit($terms)) return (int) $terms;
    return 30;
}

function dueDateFromTerms(string $purchaseDate, string $terms, ?string $customDue = null): ?string {
    if ($customDue) return $customDue;
    $days = creditDaysFromTerms($terms);
    if ($days === null) return $customDue;
    return date('Y-m-d', strtotime($purchaseDate . ' +' . $days . ' days'));
}

function purchaseLineAmounts(float $qty, float $price, float $discountPct, float $taxPct): array {
    $gross = round($qty * $price, 4);
    $discount = round($gross * max(0, $discountPct) / 100, 4);
    $net = $gross - $discount;
    $tax = round($net * max(0, $taxPct) / 100, 4);
    return [
        'gross'    => $gross,
        'discount' => $discount,
        'tax'      => $tax,
        'total'    => round($net + $tax, 2),
    ];
}

function purchaseOutstanding(array $p): float {
    return max(0, round(
        (float)($p['grand_total'] ?? $p['total_amount'] ?? 0)
        - (float)($p['total_paid'] ?? 0)
        - (float)($p['total_returned'] ?? 0),
        2
    ));
}

function recalcPurchasePaymentStatus(PDO $pdo, int $purchaseId): void {
    $p = $pdo->prepare("SELECT * FROM purchases WHERE id=?");
    $p->execute([$purchaseId]);
    $row = $p->fetch();
    if (!$row || ($row['status'] ?? '') === 'cancelled') return;

    $due = purchaseOutstanding($row);
    $paid = (float)$row['total_paid'];
    if ($due <= 0.009) {
        $status = 'paid';
        $due = 0;
    } elseif ($paid > 0.009) {
        $status = 'partial';
    } else {
        $status = 'unpaid';
    }
    $pdo->prepare("UPDATE purchases SET payment_status=?, total_due=?, updated_at=datetime('now') WHERE id=?")
        ->execute([$status, $due, $purchaseId]);
}

function purchaseDisplayStatus(array $p, bool $needsReview = false): array {
    $wf = $p['status'] ?? 'received';
    if ($wf === 'cancelled') return ['cancelled', 'Cancelled', 'badge-gray'];
    if ($wf === 'draft') {
        if ($needsReview) return ['draft_review', 'Draft · Pending Owner Review', 'badge-orange'];
        return ['draft', 'Draft', 'badge-gray'];
    }
    if ($wf === 'pending_approval') {
        if ($needsReview) return ['pending_review', 'Pending Approval · Selling Price Pending', 'badge-orange'];
        return ['pending', 'Pending Approval', 'badge-orange'];
    }
    if ($wf === 'partially_received') return ['partial_received', 'Partially Received', 'badge-orange'];

    $due = purchaseOutstanding($p);
    $pay = $p['payment_status'] ?? 'unpaid';
    $dueDate = $p['due_date'] ?? null;
    $today = businessToday();

    if ($due <= 0.009) return ['paid', 'Paid', 'badge-green'];
    if ($dueDate && $dueDate < $today) {
        $days = max(1, (int)((strtotime($today) - strtotime($dueDate)) / 86400));
        return ['overdue', 'Overdue by ' . $days . ' day' . ($days === 1 ? '' : 's'), 'badge-red'];
    }
    if ($dueDate && $dueDate === $today) return ['due_today', 'Due Today', 'badge-red'];
    if ($dueDate && $dueDate <= date('Y-m-d', strtotime('+7 days'))) return ['due_soon', 'Due Soon', 'badge-orange'];
    if ($pay === 'partial') return ['partial', 'Partially Paid', 'badge-orange'];
    return ['unpaid', 'Credit', 'badge-blue'];
}

function auditLog(PDO $pdo, string $action, string $entity, ?int $entityId, string $details = ''): void {
    $uid = (function_exists('currentUser') && currentUser()) ? (currentUser()['id'] ?? null) : null;
    $pdo->prepare("INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?,?,?,?,?)")
        ->execute([$uid, $action, $entity, $entityId, $details]);
}

function nextPurchaseNumber(PDO $pdo): string {
    $year = date('Y');
    $prefix = 'PUR-' . $year . '-';
    $stmt = $pdo->prepare("SELECT purchase_number FROM purchases WHERE purchase_number LIKE ? ORDER BY purchase_number DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = (string)$stmt->fetchColumn();
    $n = 1;
    if ($last && preg_match('/(\d+)$/', $last, $m)) {
        $n = (int)$m[1] + 1;
    }
    return $prefix . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
}

function nextSupplierCode(PDO $pdo): string {
    $last = (int)$pdo->query("SELECT MAX(id) FROM suppliers")->fetchColumn();
    return sprintf('SUP-%06d', $last + 1);
}

function nextReturnNumber(PDO $pdo): string {
    $year = date('Y');
    $prefix = 'PRN-' . $year . '-';
    $stmt = $pdo->prepare("SELECT return_number FROM purchase_returns WHERE return_number LIKE ? ORDER BY return_number DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = (string)$stmt->fetchColumn();
    $n = 1;
    if ($last && preg_match('/(\d+)$/', $last, $m)) {
        $n = (int)$m[1] + 1;
    }
    return $prefix . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
}

/**
 * Generate a unique internal batch/reference number when the supplier did not
 * provide one, e.g. "COS-260816-001" for cosmetics and "EQP-260816-001" for
 * equipment. Scans both live batches and saved purchase lines (drafts) so the
 * number is unique across inventory and purchase history, and is never reused.
 */
function nextInternalBatchNumber(PDO $pdo, string $prefix): string {
    $prefix = strtoupper(trim($prefix));
    $base = $prefix . '-' . date('ymd') . '-';
    $max = 0;
    foreach (['batches', 'purchase_items'] as $table) {
        $st = $pdo->prepare("SELECT batch_number FROM {$table} WHERE batch_number LIKE ?");
        $st->execute([$base . '%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $bn) {
            if (preg_match('/(\d+)$/', (string)$bn, $m)) {
                $max = max($max, (int)$m[1]);
            }
        }
    }
    return $base . str_pad((string)($max + 1), 3, '0', STR_PAD_LEFT);
}

/** True when any saved line of the purchase is still missing a selling price. */
function purchaseNeedsSellingReview(PDO $pdo, int $purchaseId): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM purchase_items WHERE purchase_id=? AND COALESCE(selling_price,0) <= 0.009");
    $st->execute([$purchaseId]);
    return (int)$st->fetchColumn() > 0;
}

function saveSupplier(PDO $pdo, array $data, int $id = 0): int {
    $name = trim($data['name'] ?? '');
    if ($name === '') {
        throw new RuntimeException('Supplier name is required.');
    }
    $terms = trim($data['payment_terms'] ?? '30');
    if (!isset(supplierPaymentTerms()[$terms])) $terms = '30';
    $days = creditDaysFromTerms($terms);
    if ($days === null) $days = (int)($data['default_credit_days'] ?? 30);
    $fields = [
        'name'                => $name,
        'company_name'        => trim($data['company_name'] ?? ''),
        'contact_person'      => trim($data['contact_person'] ?? ''),
        'phone'               => trim($data['phone'] ?? ''),
        'email'               => trim($data['email'] ?? ''),
        'address'             => trim($data['address'] ?? ''),
        'tax_number'          => trim($data['tax_number'] ?? ''),
        'payment_terms'       => $terms,
        'default_credit_days' => $days ?? 0,
        'opening_balance'     => max(0, (float)($data['opening_balance'] ?? 0)),
        'status'              => in_array($data['status'] ?? 'active', ['active', 'inactive'], true) ? $data['status'] : 'active',
        'notes'               => trim($data['notes'] ?? ''),
        'updated_at'          => date('Y-m-d H:i:s'),
    ];
    if ($id > 0) {
        $pdo->prepare("UPDATE suppliers SET name=?, company_name=?, contact_person=?, phone=?, email=?, address=?, tax_number=?, payment_terms=?, default_credit_days=?, opening_balance=?, status=?, notes=?, updated_at=? WHERE id=?")
            ->execute([...array_values($fields), $id]);
        auditLog($pdo, 'update', 'supplier', $id, $name);
        return $id;
    }
    $code = nextSupplierCode($pdo);
    $pdo->prepare("INSERT INTO suppliers (supplier_code, name, company_name, contact_person, phone, email, address, tax_number, payment_terms, default_credit_days, opening_balance, status, notes, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$code, ...array_values($fields)]);
    $newId = (int)$pdo->lastInsertId();
    auditLog($pdo, 'create', 'supplier', $newId, $name);
    return $newId;
}

/** Reasons why a supplier cannot be deleted (empty = safe to delete). */
function supplierDeleteBlockers(PDO $pdo, int $supplierId): array {
    $st = $pdo->prepare('SELECT id FROM suppliers WHERE id=?');
    $st->execute([$supplierId]);
    if (!$st->fetch()) {
        return ['Supplier not found.'];
    }

    $reasons = [];
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM purchases WHERE supplier_id=?');
    $cnt->execute([$supplierId]);
    $purchaseCount = (int) $cnt->fetchColumn();
    if ($purchaseCount > 0) {
        $reasons[] = "This supplier has {$purchaseCount} purchase invoice(s). Mark as inactive instead of deleting to keep your records.";
    }

    $totals = supplierTotals($pdo, $supplierId);
    if (abs($totals['outstanding']) > 0.009) {
        $reasons[] = 'Outstanding balance must be zero before deleting this supplier.';
    }

    return $reasons;
}

function deleteSupplier(PDO $pdo, int $supplierId): void {
    $reasons = supplierDeleteBlockers($pdo, $supplierId);
    if ($reasons) {
        throw new RuntimeException($reasons[0]);
    }

    $nameSt = $pdo->prepare('SELECT name FROM suppliers WHERE id=?');
    $nameSt->execute([$supplierId]);
    $name = (string) $nameSt->fetchColumn();

    $pdo->prepare('DELETE FROM suppliers WHERE id=?')->execute([$supplierId]);
    auditLog($pdo, 'delete', 'supplier', $supplierId, $name);
}

function parsePurchaseItemsFromPost(PDO $pdo, array $post): array {
    $meds = $post['medicine_id'] ?? [];
    $codes = $post['product_code'] ?? [];
    $batches = $post['batch_number'] ?? [];
    $mfgs = $post['manufacturing_date'] ?? [];
    $exps = $post['expiry_date'] ?? [];
    $qtys = $post['quantity'] ?? [];
    $pprices = $post['purchase_price'] ?? [];
    $sprices = $post['selling_price'] ?? [];
    $variants = $post['variant'] ?? [];
    $models = $post['model_number'] ?? [];
    $serials = $post['serial_number'] ?? [];
    $purchaseDate = trim($post['purchase_date'] ?? '') ?: businessToday();

    $ids = array_values(array_unique(array_filter(array_map('intval', $meds))));
    $typeMap = [];
    $nameMap = [];
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id, name, COALESCE(product_type,'medicine') FROM medicines WHERE id IN ($ph)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) {
            $typeMap[(int)$row[0]] = $row[2];
            $nameMap[(int)$row[0]] = $row[1];
        }
    }

    $items = [];
    $seenBatches = [];
    for ($i = 0; $i < count($meds); $i++) {
        $mid = (int)($meds[$i] ?? 0);
        $qty = (int)($qtys[$i] ?? 0);
        $batch = trim($batches[$i] ?? '');
        $variant = trim($variants[$i] ?? '');
        $model = trim($models[$i] ?? '');
        $serial = trim($serials[$i] ?? '');
        $lineNo = $i + 1;

        if ($mid <= 0 && $qty <= 0 && $batch === '') {
            continue;
        }
        if ($mid <= 0 || !isset($typeMap[$mid])) {
            throw new RuntimeException("Line {$lineNo}: select a product from the master list.");
        }
        $type = $typeMap[$mid];

        if ($type === 'equipment') {
            // Equipment has no batch fields in the form — always generate a unique
            // internal reference number (EQP-...) for inventory tracking.
            if ($batch === '') $batch = nextInternalBatchNumber($pdo, 'EQP');
        } elseif ($type === 'cosmetic' && $batch === '') {
            // Cosmetics: use the supplier batch when provided, otherwise generate a
            // unique internal batch number (COS-...) that is saved permanently.
            $batch = nextInternalBatchNumber($pdo, 'COS');
        }
        if ($qty <= 0) {
            throw new RuntimeException("Line {$lineNo}: quantity must be greater than 0.");
        }
        if ($batch === '') {
            throw new RuntimeException("Line {$lineNo}: batch number is required.");
        }

        $needExp = productRequiresExpiry($type);
        $expiryRaw = trim($exps[$i] ?? '');
        $expiry = normalizeExpiryDate($expiryRaw, $needExp);
        if ($needExp && !$expiry) {
            throw new RuntimeException("Line {$lineNo}: expiry date is required for medicines.");
        }
        if ($expiryRaw !== '' && !isNoExpiryDate($expiry) && $expiry < $purchaseDate) {
            throw new RuntimeException("Line {$lineNo}: expiry date cannot be before the purchase date.");
        }

        $price = (float)($pprices[$i] ?? 0);
        $sell = (float)($sprices[$i] ?? 0);
        if ($qty > 0 && $price < 0) {
            throw new RuntimeException("Line {$lineNo}: purchase price is invalid.");
        }
        if ($sell < 0) {
            throw new RuntimeException("Line {$lineNo}: selling price is invalid.");
        }

        // Batch identity includes the cosmetic variant / equipment model+serial so
        // different variants or serialized units stay separate stock items.
        $batchKey = $mid . '|' . strtolower($batch) . '|' . strtolower($variant) . '|' . strtolower($model) . '|' . strtolower($serial);
        if (isset($seenBatches[$batchKey])) {
            $medLabel = $nameMap[$mid] ?? 'product';
            throw new RuntimeException("Duplicate batch \"{$batch}\" for {$medLabel} on this invoice. Combine quantities or use a different batch number.");
        }
        $seenBatches[$batchKey] = true;

        // Discount & tax are kept at the invoice summary level only, so each line
        // is simply quantity × purchase price.
        $disc = 0.0;
        $tax = 0.0;
        $amt = purchaseLineAmounts($qty, $price, $disc, $tax);
        $items[] = [
            'medicine_id'         => $mid,
            'product_code'        => trim($codes[$i] ?? ''),
            'batch_number'        => $batch,
            'manufacturing_date'  => trim($mfgs[$i] ?? '') ?: null,
            'expiry_date'         => $expiry,
            'quantity'            => $qty,
            'free_quantity'       => 0,
            'purchase_price'      => $price,
            'selling_price'       => $sell,
            'discount'            => $disc,
            'tax'                 => $tax,
            'line_total'          => $amt['total'],
            'medicine_name'       => $nameMap[$mid] ?? '',
            'variant'             => $variant,
            'model_number'        => $model,
            'serial_number'       => $serial,
        ];
    }
    if (!$items) {
        throw new RuntimeException('Add at least one product with quantity.');
    }
    return $items;
}

function createPurchase(PDO $pdo, array $post, int $userId): int {
    $supplierId = (int)($post['supplier_id'] ?? 0);
    $supplierId = $supplierId > 0 ? $supplierId : null;
    $items = parsePurchaseItemsFromPost($pdo, $post);
    $purchaseDate = trim($post['purchase_date'] ?? '') ?: businessToday();
    $terms = trim($post['payment_terms'] ?? '30');
    if (!isset(supplierPaymentTerms()[$terms])) $terms = '30';
    $dueDate = dueDateFromTerms($purchaseDate, $terms, trim($post['due_date'] ?? '') ?: null);
    $headerDisc = max(0, (float)($post['header_discount'] ?? 0));
    $headerTax = max(0, (float)($post['header_tax'] ?? 0));
    $subtotal = array_sum(array_column($items, 'line_total'));
    $grand = round($subtotal - $headerDisc + $headerTax, 2);
    if ($grand < 0) $grand = 0;

    $payType = $post['payment_type'] ?? 'credit';
    $paidNow = max(0, (float)($post['amount_paid'] ?? 0));
    if ($payType === 'paid') {
        $paidNow = $grand;
    } elseif ($payType === 'credit') {
        $paidNow = 0;
    }
    if ($paidNow - $grand > 0.009) {
        throw new RuntimeException('Payment amount cannot exceed the purchase total.');
    }
    if (in_array($payType, ['credit', 'partial'], true) && $grand - $paidNow > 0.009 && !$dueDate) {
        throw new RuntimeException('A due date is required for credit and partial payments.');
    }

    $intent = $post['save_intent'] ?? 'receive';
    $requireApproval = getSetting('purchase_require_approval', '0') === '1';
    $canApprove = function_exists('can') && can('purchases.approve');
    if ($intent === 'draft') {
        $status = 'draft';
    } elseif ($requireApproval && !$canApprove) {
        $status = 'pending_approval';
    } else {
        $status = 'received';
    }

    // When receiving directly from the entry screen, every line needs a selling
    // price. Empty selling prices are only allowed for drafts pending owner review.
    if ($status === 'received') {
        foreach ($items as $it) {
            if (!((float)$it['selling_price'] > 0.009)) {
                throw new RuntimeException(
                    "Selling price is required for \"{$it['medicine_name']}\" before receiving. "
                    . 'Save as a draft instead and let the owner enter selling prices.'
                );
            }
        }
    }

    $number = nextPurchaseNumber($pdo);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO purchases (
                purchase_number, reference, supplier_id, purchase_date, due_date, payment_terms,
                subtotal, discount, tax, grand_total, total_amount, total_paid, total_due, total_returned,
                payment_status, status, warehouse, created_by, notes, received_at
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ")->execute([
            $number,
            trim($post['reference'] ?? '') ?: $number,
            $supplierId,
            $purchaseDate,
            $dueDate,
            $terms,
            $subtotal,
            $headerDisc,
            $headerTax,
            $grand,
            $grand,
            0,
            $grand,
            0,
            'unpaid',
            $status,
            trim($post['warehouse'] ?? '') ?: 'Main Store',
            $userId ?: null,
            trim($post['notes'] ?? ''),
            $status === 'received' ? date('Y-m-d H:i:s') : null,
        ]);
        $purchaseId = (int)$pdo->lastInsertId();

        $insItem = $pdo->prepare("
            INSERT INTO purchase_items (
                purchase_id, medicine_id, batch_id, batch_number, manufacturing_date, expiry_date,
                quantity, free_quantity, purchase_price, selling_price, discount, tax, line_total,
                variant, model_number, serial_number, warranty_period, warranty_expiry
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        foreach ($items as $it) {
            $batchId = null;
            if ($status === 'received') {
                $batchId = receivePurchaseLine($pdo, $purchaseId, $supplierId, $it);
            }
            $insItem->execute([
                $purchaseId, $it['medicine_id'], $batchId, $it['batch_number'], $it['manufacturing_date'],
                $it['expiry_date'], $it['quantity'], 0, $it['purchase_price'],
                $it['selling_price'], $it['discount'], $it['tax'], $it['line_total'],
                $it['variant'] ?? null, $it['model_number'] ?? null, $it['serial_number'] ?? null,
                $it['warranty_period'] ?? null, $it['warranty_expiry'] ?? null,
            ]);
        }

        if ($paidNow > 0.009 && $status === 'received') {
            recordPurchasePayment($pdo, $purchaseId, $paidNow, $post['payment_method'] ?? 'cash', $purchaseDate, trim($post['payment_reference'] ?? ''), $userId, 'Initial payment', false);
        } else {
            recalcPurchasePaymentStatus($pdo, $purchaseId);
        }

        auditLog($pdo, 'create', 'purchase', $purchaseId, $number . ' ' . $status . ' ' . currency($grand));
        $pdo->commit();
        return $purchaseId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function receivePurchaseLine(PDO $pdo, int $purchaseId, ?int $supplierId, array $it): int {
    $addQty = (int)$it['quantity'];
    $find = $pdo->prepare("
        SELECT id, quantity, purchase_price, selling_price, expiry_date, manufacture_date
        FROM batches
        WHERE medicine_id=? AND batch_number=?
          AND COALESCE(variant,'')=? AND COALESCE(model_number,'')=? AND COALESCE(serial_number,'')=?
        LIMIT 1
    ");
    $find->execute([
        $it['medicine_id'], $it['batch_number'],
        (string)($it['variant'] ?? ''), (string)($it['model_number'] ?? ''), (string)($it['serial_number'] ?? ''),
    ]);
    $existing = $find->fetch();
    if ($existing) {
        $priceDiff = abs((float)$existing['purchase_price'] - (float)$it['purchase_price']) > 0.009
            || abs((float)$existing['selling_price'] - (float)$it['selling_price']) > 0.009;
        $expNew = (string)($it['expiry_date'] ?? '');
        $expOld = (string)($existing['expiry_date'] ?? '');
        $expDiff = $expNew !== '' && $expOld !== '' && $expNew !== $expOld
            && !(isNoExpiryDate($expNew) && isNoExpiryDate($expOld));
        if ($priceDiff || $expDiff) {
            $label = $it['medicine_name'] ?? $it['med_name'] ?? ('product #' . $it['medicine_id']);
            throw new RuntimeException(
                "Batch \"{$it['batch_number']}\" for {$label} already exists with different price or expiry. "
                . 'Use a different batch number so purchase history and batch pricing stay accurate.'
            );
        }
        // Same lot: add stock only — never overwrite historical purchase/selling prices.
        $pdo->prepare("
            UPDATE batches
            SET quantity = quantity + ?,
                supplier_id = COALESCE(supplier_id, ?),
                purchase_id = COALESCE(purchase_id, ?),
                quantity_received = COALESCE(quantity_received, 0) + ?,
                status = 'active'
            WHERE id = ?
        ")->execute([
            $addQty, $supplierId, $purchaseId, $addQty, $existing['id'],
        ]);
        return (int)$existing['id'];
    }
    $pdo->prepare("
        INSERT INTO batches (
            medicine_id, batch_number, quantity, purchase_price, selling_price, expiry_date,
            manufacture_date, supplier_id, purchase_id, quantity_received, free_quantity, status,
            variant, model_number, serial_number, warranty_period, warranty_expiry
        ) VALUES (?,?,?,?,?,?,?,?,?,?,0,'active',?,?,?,?,?)
    ")->execute([
        $it['medicine_id'], $it['batch_number'], $addQty, $it['purchase_price'], $it['selling_price'],
        $it['expiry_date'], $it['manufacturing_date'], $supplierId, $purchaseId, $addQty,
        $it['variant'] ?? null, $it['model_number'] ?? null, $it['serial_number'] ?? null,
        $it['warranty_period'] ?? null, $it['warranty_expiry'] ?? null,
    ]);
    return (int)$pdo->lastInsertId();
}

function batchSoldQty(PDO $pdo, int $batchId): int {
    $st = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM sale_items WHERE batch_id=?');
    $st->execute([$batchId]);
    return (int) $st->fetchColumn();
}

function batchOnHandQty(PDO $pdo, ?int $batchId): int {
    if (!$batchId) {
        return 0;
    }
    $st = $pdo->prepare('SELECT quantity FROM batches WHERE id=?');
    $st->execute([$batchId]);
    return max(0, (int) $st->fetchColumn());
}

function receivePurchase(PDO $pdo, int $purchaseId, int $userId, array $post = []): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if (!in_array($p['status'], ['draft', 'pending_approval'], true)) {
        throw new RuntimeException('This purchase has already been received.');
    }
    if (($p['status'] ?? '') === 'pending_approval' && function_exists('can') && !can('purchases.approve')) {
        throw new RuntimeException('You do not have permission to approve and receive this purchase.');
    }
    $items = fetchPurchaseItems($pdo, $purchaseId);

    // Owner may enter selling prices on the draft review screen before receiving.
    if (!empty($post['selling_price']) && is_array($post['selling_price'])) {
        updateDraftSellingPrices($pdo, $purchaseId, $post['selling_price']);
        $items = fetchPurchaseItems($pdo, $purchaseId);
    }

    // Validate everything before finalizing: selling price, quantity, purchase
    // price, batch/reference and expiry (where applicable).
    foreach ($items as $it) {
        $label = $it['med_name'] ?? ('Line #' . $it['id']);
        $type = $it['product_type'] ?? 'medicine';
        if (!((float)$it['selling_price'] > 0.009)) {
            throw new RuntimeException("Selling price is required for \"{$label}\" before receiving. Enter it on the draft review screen and save.");
        }
        if ((int)$it['quantity'] <= 0) {
            throw new RuntimeException("Quantity for \"{$label}\" must be greater than 0.");
        }
        if (!((float)$it['purchase_price'] >= 0)) {
            throw new RuntimeException("Purchase price for \"{$label}\" is invalid.");
        }
        if (trim((string)$it['batch_number']) === '') {
            throw new RuntimeException("Batch/reference number is required for \"{$label}\" before receiving.");
        }
        if (productRequiresExpiry($type) && (trim((string)$it['expiry_date']) === '' || isNoExpiryDate($it['expiry_date']))) {
            throw new RuntimeException("Expiry date is required for medicine \"{$label}\" before receiving.");
        }
    }

    $pdo->beginTransaction();
    try {
        $updItem = $pdo->prepare("UPDATE purchase_items SET batch_id = COALESCE(batch_id, ?), quantity_received = ? WHERE id=?");
        foreach ($items as $it) {
            $ordered = (int)$it['quantity'];
            $already = (int)($it['quantity_received'] ?? 0);
            $remaining = max(0, $ordered - $already);
            if ($remaining <= 0) {
                continue; // already taken into stock by a partial receive
            }
            $line = $it;
            $line['quantity'] = $remaining;
            $batchId = receivePurchaseLine($pdo, $purchaseId, $p['supplier_id'] !== null ? (int)$p['supplier_id'] : null, $line);
            $updItem->execute([$batchId, $ordered, $it['id']]);
        }
        $pdo->prepare("UPDATE purchases SET status='received', received_at=datetime('now'), approved_by=?, approved_at=datetime('now'), updated_at=datetime('now') WHERE id=?")
            ->execute([$userId ?: null, $purchaseId]);
        auditLog($pdo, 'receive', 'purchase', $purchaseId, $p['purchase_number']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Receive part of an order (partial delivery). Only the quantities passed in are
 * added to stock; the order stays open until every line is received.
 *
 * @param array<int|string,int|string> $qtyByItemId received quantity per purchase_items.id
 * @return array{message:string,status:string,received:int}
 */
function receivePurchasePartial(PDO $pdo, int $purchaseId, int $userId, array $qtyByItemId, string $note = ''): array {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) {
        throw new RuntimeException('Purchase not found.');
    }
    $status = (string)($p['status'] ?? 'received');
    if (!in_array($status, ['draft', 'pending_approval', 'partially_received'], true)) {
        throw new RuntimeException('This purchase is already received or cancelled.');
    }
    if ($status === 'pending_approval' && function_exists('can') && !can('purchases.approve')) {
        throw new RuntimeException('You do not have permission to receive a purchase that is waiting for approval.');
    }

    $items = fetchPurchaseItems($pdo, $purchaseId);
    if (!$items) {
        throw new RuntimeException('This purchase has no products to receive.');
    }

    $planned = [];
    $totalNow = 0;
    foreach ($items as $it) {
        $itemId = (int)$it['id'];
        $ordered = (int)$it['quantity'];
        $done = (int)($it['quantity_received'] ?? 0);
        $remaining = max(0, $ordered - $done);
        $now = isset($qtyByItemId[$itemId]) ? (int)$qtyByItemId[$itemId] : (isset($qtyByItemId[(string)$itemId]) ? (int)$qtyByItemId[(string)$itemId] : 0);
        if ($now < 0) {
            throw new RuntimeException('Received quantity cannot be negative.');
        }
        if ($now > $remaining) {
            $label = $it['med_name'] ?? ('Line #' . $itemId);
            throw new RuntimeException("You cannot receive more than the remaining quantity for \"{$label}\" ({$remaining}).");
        }
        if ($now === 0) {
            continue;
        }

        $label = $it['med_name'] ?? ('Line #' . $itemId);
        $type = $it['product_type'] ?? 'medicine';
        if (!((float)$it['selling_price'] > 0.009)) {
            throw new RuntimeException("Selling price is required for \"{$label}\" before receiving.");
        }
        if (trim((string)$it['batch_number']) === '') {
            throw new RuntimeException("Batch/reference number is required for \"{$label}\" before receiving.");
        }
        if (productRequiresExpiry($type) && (trim((string)$it['expiry_date']) === '' || isNoExpiryDate($it['expiry_date']))) {
            throw new RuntimeException("Expiry date is required for medicine \"{$label}\" before receiving.");
        }

        $planned[] = ['item' => $it, 'qty' => $now, 'done' => $done];
        $totalNow += $now;
    }
    if (!$planned) {
        throw new RuntimeException('Enter the quantity that arrived for at least one product.');
    }

    $complete = false;
    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE purchase_items SET batch_id = COALESCE(batch_id, ?), quantity_received = ? WHERE id = ?');
        foreach ($planned as $plan) {
            $line = $plan['item'];
            $line['quantity'] = $plan['qty'];
            $batchId = receivePurchaseLine($pdo, $purchaseId, $p['supplier_id'] !== null ? (int)$p['supplier_id'] : null, $line);
            $upd->execute([$batchId, $plan['done'] + $plan['qty'], (int)$plan['item']['id']]);
        }

        $sum = $pdo->prepare('SELECT COALESCE(SUM(quantity),0) AS ordered, COALESCE(SUM(COALESCE(quantity_received,0)),0) AS received FROM purchase_items WHERE purchase_id = ?');
        $sum->execute([$purchaseId]);
        $totals = $sum->fetch() ?: ['ordered' => 0, 'received' => 0];
        $complete = (int)$totals['received'] >= (int)$totals['ordered'];

        if ($complete) {
            $pdo->prepare("UPDATE purchases SET status='received', received_at=datetime('now'), approved_by=?, approved_at=datetime('now'), updated_at=datetime('now') WHERE id=?")
                ->execute([$userId ?: null, $purchaseId]);
        } else {
            $pdo->prepare("UPDATE purchases SET status='partially_received', updated_at=datetime('now'), notes = COALESCE(NULLIF(?, ''), notes) WHERE id=?")
                ->execute([$note, $purchaseId]);
        }
        auditLog($pdo, $complete ? 'receive' : 'receive_partial', 'purchase', $purchaseId,
            $p['purchase_number'] . ' received ' . $totalNow . ' unit(s)' . ($note !== '' ? ' — ' . $note : ''));
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    return [
        'message' => $complete
            ? 'Purchase fully received — ' . $totalNow . ' unit(s) added to stock.'
            : 'Received ' . $totalNow . ' unit(s). The rest of the order stays open.',
        'status' => $complete ? 'received' : 'partially_received',
        'received' => $totalNow,
    ];
}

/**
 * Owner review: persist selling prices on a draft without receiving it.
 * Only prices may be edited here — the rest of the draft stays as the worker entered it.
 */
function updateDraftPurchase(PDO $pdo, int $purchaseId, array $post): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if (!in_array($p['status'], ['draft', 'pending_approval'], true)) {
        throw new RuntimeException('Only drafts can be edited this way.');
    }
    $sprices = $post['selling_price'] ?? [];
    if (!is_array($sprices) || !$sprices) {
        throw new RuntimeException('No selling prices to save.');
    }
    updateDraftSellingPrices($pdo, $purchaseId, $sprices);
    $pdo->prepare("UPDATE purchases SET updated_at=datetime('now') WHERE id=?")->execute([$purchaseId]);
    auditLog($pdo, 'update', 'purchase', $purchaseId, $p['purchase_number'] . ' selling prices updated');
}

/** Write selling_price per purchase item id (used by owner review + receiving). */
function updateDraftSellingPrices(PDO $pdo, int $purchaseId, array $sprices): void {
    $upd = $pdo->prepare("UPDATE purchase_items SET selling_price=? WHERE id=? AND purchase_id=?");
    foreach ($sprices as $itemId => $val) {
        $itemId = (int)$itemId;
        if ($itemId <= 0) continue;
        $price = (float)$val;
        if ($price < 0) {
            throw new RuntimeException('Selling price cannot be negative.');
        }
        $upd->execute([round($price, 2), $itemId, $purchaseId]);
    }
}

/** Fetch one purchase line (with product meta) or null. */
function fetchPurchaseItem(PDO $pdo, int $purchaseId, int $itemId): ?array {
    $stmt = $pdo->prepare("
        SELECT pi.*, m.name AS med_name, m.generic_name, m.unit, m.sku,
               COALESCE(m.product_type,'medicine') AS product_type,
               c.name AS category_name
        FROM purchase_items pi
        JOIN medicines m ON m.id = pi.medicine_id
        LEFT JOIN categories c ON c.id = m.category_id
        WHERE pi.purchase_id=? AND pi.id=?
    ");
    $stmt->execute([$purchaseId, $itemId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Recompute invoice totals from current line items.
 * If payments already exceed the new total, the balance due becomes 0 (overpaid).
 */
function recalcPurchaseTotals(PDO $pdo, int $purchaseId, bool $allowBelowPaid = true): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) {
        throw new RuntimeException('Purchase not found.');
    }
    $st = $pdo->prepare('SELECT COALESCE(SUM(line_total), 0) FROM purchase_items WHERE purchase_id=?');
    $st->execute([$purchaseId]);
    $subtotal = round((float)$st->fetchColumn(), 2);
    $disc = max(0, (float)($p['discount'] ?? 0));
    $tax = max(0, (float)($p['tax'] ?? 0));
    $grand = round(max(0, $subtotal - $disc + $tax), 2);
    $paid = (float)($p['total_paid'] ?? 0);
    if (!$allowBelowPaid && $paid - $grand > 0.009) {
        throw new RuntimeException(
            'Cannot save: new total (' . currency($grand) . ') would be less than already paid (' . currency($paid) . ').'
        );
    }
    $pdo->prepare("
        UPDATE purchases
        SET subtotal=?, grand_total=?, total_amount=?, updated_at=datetime('now')
        WHERE id=?
    ")->execute([$subtotal, $grand, $grand, $purchaseId]);
    recalcPurchasePaymentStatus($pdo, $purchaseId);
}

/** Update purchase header fields (supplier, dates, notes, discount/tax). */
function updatePurchaseHeader(PDO $pdo, int $purchaseId, array $post): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) {
        throw new RuntimeException('Purchase not found.');
    }
    if (($p['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Cancelled purchases cannot be edited.');
    }

    $supplierId = (int)($post['supplier_id'] ?? 0);
    $supplierId = $supplierId > 0 ? $supplierId : null;
    $purchaseDate = trim($post['purchase_date'] ?? '') ?: ($p['purchase_date'] ?: businessToday());
    $terms = trim($post['payment_terms'] ?? ($p['payment_terms'] ?? '30'));
    if (!isset(supplierPaymentTerms()[$terms])) {
        $terms = '30';
    }
    $dueDate = dueDateFromTerms($purchaseDate, $terms, trim($post['due_date'] ?? '') ?: null);
    $headerDisc = max(0, (float)($post['header_discount'] ?? $p['discount'] ?? 0));
    $headerTax = max(0, (float)($post['header_tax'] ?? $p['tax'] ?? 0));
    $reference = trim($post['reference'] ?? '');
    $warehouse = trim($post['warehouse'] ?? '') ?: 'Main Store';
    $notes = trim($post['notes'] ?? '');

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            UPDATE purchases SET
                supplier_id=?, purchase_date=?, due_date=?, payment_terms=?,
                discount=?, tax=?, reference=?, warehouse=?, notes=?,
                updated_at=datetime('now')
            WHERE id=?
        ")->execute([
            $supplierId, $purchaseDate, $dueDate, $terms,
            $headerDisc, $headerTax,
            $reference !== '' ? $reference : ($p['purchase_number'] ?? null),
            $warehouse, $notes, $purchaseId,
        ]);
        recalcPurchaseTotals($pdo, $purchaseId);
        auditLog($pdo, 'update', 'purchase', $purchaseId, ($p['purchase_number'] ?? '') . ' header updated');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Normalize / validate fields for a single purchase line edit or add.
 * Returns a sanitized field array ready to write.
 */
function normalizePurchaseItemInput(PDO $pdo, array $post, ?array $existing = null): array {
    $mid = (int)($post['medicine_id'] ?? ($existing['medicine_id'] ?? 0));
    if ($mid <= 0) {
        throw new RuntimeException('Select a product.');
    }
    $st = $pdo->prepare("SELECT id, name, COALESCE(product_type,'medicine') AS product_type FROM medicines WHERE id=?");
    $st->execute([$mid]);
    $med = $st->fetch();
    if (!$med) {
        throw new RuntimeException('Product not found.');
    }
    $type = $med['product_type'];
    $qty = (int)($post['quantity'] ?? ($existing['quantity'] ?? 0));
    if ($qty <= 0) {
        throw new RuntimeException('Quantity must be greater than 0.');
    }
    $batch = trim((string)($post['batch_number'] ?? ($existing['batch_number'] ?? '')));
    if ($type === 'equipment' && $batch === '') {
        $batch = nextInternalBatchNumber($pdo, 'EQP');
    } elseif ($type === 'cosmetic' && $batch === '') {
        $batch = nextInternalBatchNumber($pdo, 'COS');
    }
    if ($batch === '') {
        throw new RuntimeException('Batch / reference number is required.');
    }

    $needExp = productRequiresExpiry($type);
    $expiryRaw = array_key_exists('expiry_date', $post)
        ? trim((string)$post['expiry_date'])
        : trim((string)($existing['expiry_date'] ?? ''));
    // Empty expiry on edit keeps existing; blank string from form means clear/no-expiry for non-medicines.
    if ($expiryRaw === '' && $existing && !array_key_exists('expiry_date', $post)) {
        $expiry = $existing['expiry_date'] ?? null;
    } else {
        $expiry = normalizeExpiryDate($expiryRaw, $needExp);
    }
    if ($needExp && (!$expiry || isNoExpiryDate($expiry))) {
        throw new RuntimeException('Expiry date is required for medicines.');
    }

    $purchaseDate = trim((string)($post['purchase_date'] ?? '')) ?: businessToday();
    if ($expiryRaw !== '' && $expiry && !isNoExpiryDate($expiry) && $expiry < $purchaseDate) {
        throw new RuntimeException('Expiry date cannot be before the purchase date.');
    }

    $buy = (float)($post['purchase_price'] ?? ($existing['purchase_price'] ?? 0));
    $sell = (float)($post['selling_price'] ?? ($existing['selling_price'] ?? 0));
    if ($buy < 0 || $sell < 0) {
        throw new RuntimeException('Prices cannot be negative.');
    }
    $mfg = trim((string)($post['manufacturing_date'] ?? ($existing['manufacturing_date'] ?? ''))) ?: null;
    $variant = trim((string)($post['variant'] ?? ($existing['variant'] ?? '')));
    $model = trim((string)($post['model_number'] ?? ($existing['model_number'] ?? '')));
    $serial = trim((string)($post['serial_number'] ?? ($existing['serial_number'] ?? '')));
    $amt = purchaseLineAmounts($qty, $buy, 0, 0);

    return [
        'medicine_id'        => $mid,
        'medicine_name'      => $med['name'],
        'product_type'       => $type,
        'batch_number'       => $batch,
        'manufacturing_date' => $mfg,
        'expiry_date'        => $expiry,
        'quantity'           => $qty,
        'purchase_price'     => round($buy, 2),
        'selling_price'      => round($sell, 2),
        'line_total'         => $amt['total'],
        'variant'            => $variant,
        'model_number'       => $model,
        'serial_number'      => $serial,
    ];
}

/**
 * Edit one product line on a purchase (separately from other lines).
 * Draft/pending: full field edit. Received: full edit only if nothing sold from the batch;
 * otherwise selling price only. Syncs linked batch stock when safe.
 */
function updatePurchaseItem(PDO $pdo, int $purchaseId, int $itemId, array $post): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) {
        throw new RuntimeException('Purchase not found.');
    }
    if (($p['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Cancelled purchases cannot be edited.');
    }
    $item = fetchPurchaseItem($pdo, $purchaseId, $itemId);
    if (!$item) {
        throw new RuntimeException('Product line not found on this purchase.');
    }
    if ((int)($item['returned_quantity'] ?? 0) > 0) {
        throw new RuntimeException('Cannot edit a line that already has returns. Use a purchase return instead.');
    }

    $fields = normalizePurchaseItemInput($pdo, $post, $item);
    $status = $p['status'] ?? '';
    $batchId = !empty($item['batch_id']) ? (int)$item['batch_id'] : null;
    $sold = $batchId ? batchSoldQty($pdo, $batchId) : 0;

    $pdo->beginTransaction();
    try {
        if ($status === 'received' && $sold > 0) {
            // Units already sold — only selling price may change (item + batch).
            $sell = $fields['selling_price'];
            if ($sell <= 0.009) {
                throw new RuntimeException('Selling price is required.');
            }
            $pdo->prepare('UPDATE purchase_items SET selling_price=? WHERE id=? AND purchase_id=?')
                ->execute([$sell, $itemId, $purchaseId]);
            if ($batchId) {
                $pdo->prepare('UPDATE batches SET selling_price=? WHERE id=?')->execute([$sell, $batchId]);
            }
            auditLog($pdo, 'update', 'purchase', $purchaseId, ($p['purchase_number'] ?? '') . " line #{$itemId} selling price updated (stock already sold)");
            $pdo->commit();
            return;
        }

        if ($status === 'received' && $batchId) {
            $oldQty = (int)$item['quantity'];
            $newQty = (int)$fields['quantity'];
            $delta = $newQty - $oldQty;
            $onHand = batchOnHandQty($pdo, $batchId);
            if ($delta < 0 && -$delta > $onHand) {
                throw new RuntimeException("Cannot reduce quantity by " . (-$delta) . ": only {$onHand} units remain in stock for this batch.");
            }
            $pdo->prepare("
                UPDATE batches SET
                    quantity = MAX(0, quantity + ?),
                    quantity_received = MAX(0, COALESCE(quantity_received,0) + ?),
                    purchase_price = ?,
                    selling_price = ?,
                    expiry_date = ?,
                    manufacture_date = ?,
                    batch_number = ?,
                    variant = ?,
                    model_number = ?,
                    serial_number = ?,
                    status = 'active'
                WHERE id=?
            ")->execute([
                $delta, $delta,
                $fields['purchase_price'], $fields['selling_price'],
                $fields['expiry_date'], $fields['manufacturing_date'],
                $fields['batch_number'],
                $fields['variant'] ?: null, $fields['model_number'] ?: null, $fields['serial_number'] ?: null,
                $batchId,
            ]);
        }

        // Draft/pending (and received after stock sync): rewrite the line.
        // Product (medicine_id) stays the same on received lines to avoid orphaning batches.
        $medicineId = in_array($status, ['draft', 'pending_approval'], true)
            ? $fields['medicine_id']
            : (int)$item['medicine_id'];

        $pdo->prepare("
            UPDATE purchase_items SET
                medicine_id=?, batch_number=?, manufacturing_date=?, expiry_date=?,
                quantity=?, purchase_price=?, selling_price=?, line_total=?,
                variant=?, model_number=?, serial_number=?
            WHERE id=? AND purchase_id=?
        ")->execute([
            $medicineId,
            $fields['batch_number'], $fields['manufacturing_date'], $fields['expiry_date'],
            $fields['quantity'], $fields['purchase_price'], $fields['selling_price'], $fields['line_total'],
            $fields['variant'] ?: null, $fields['model_number'] ?: null, $fields['serial_number'] ?: null,
            $itemId, $purchaseId,
        ]);

        recalcPurchaseTotals($pdo, $purchaseId);
        auditLog($pdo, 'update', 'purchase', $purchaseId, ($p['purchase_number'] ?? '') . " product \"{$fields['medicine_name']}\" updated");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Delete one product line from a purchase (separately from other lines).
 * Works even if the purchase has payments — totals are recalculated afterward.
 * Draft/pending: remove row. Received: reverse unsold stock first.
 * Last product: deletes the whole purchase (including its payment records).
 */
function deletePurchaseItem(PDO $pdo, int $purchaseId, int $itemId): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) {
        throw new RuntimeException('Purchase not found.');
    }
    if (($p['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Cancelled purchases cannot be edited.');
    }
    $item = fetchPurchaseItem($pdo, $purchaseId, $itemId);
    if (!$item) {
        throw new RuntimeException('Product line not found on this purchase.');
    }
    if ((int)($item['returned_quantity'] ?? 0) > 0) {
        throw new RuntimeException('Cannot delete a line that already has returns. Clear the return first, or delete the whole purchase.');
    }

    $countSt = $pdo->prepare('SELECT COUNT(*) FROM purchase_items WHERE purchase_id=?');
    $countSt->execute([$purchaseId]);
    // Removing the last product deletes the whole purchase (payments removed with it).
    if ((int)$countSt->fetchColumn() <= 1) {
        deletePurchase($pdo, $purchaseId, true);
        return;
    }

    $status = $p['status'] ?? '';
    $batchId = !empty($item['batch_id']) ? (int)$item['batch_id'] : null;
    $label = $item['med_name'] ?? ('line #' . $itemId);

    $pdo->beginTransaction();
    try {
        if ($status === 'received') {
            if (!$batchId) {
                throw new RuntimeException('Cannot delete this received line: no linked stock batch.');
            }
            $sold = batchSoldQty($pdo, $batchId);
            if ($sold > 0) {
                throw new RuntimeException("Cannot delete \"{$label}\": {$sold} unit(s) already sold from this batch.");
            }
            $qty = (int)$item['quantity'];
            $onHand = batchOnHandQty($pdo, $batchId);
            $reverse = min($qty, $onHand);
            if ($reverse > 0) {
                $pdo->prepare('UPDATE batches SET quantity = MAX(0, quantity - ?), quantity_received = MAX(0, COALESCE(quantity_received,0) - ?) WHERE id=?')
                    ->execute([$reverse, $reverse, $batchId]);
            }
        }

        $pdo->prepare('DELETE FROM purchase_items WHERE id=? AND purchase_id=?')->execute([$itemId, $purchaseId]);
        recalcPurchaseTotals($pdo, $purchaseId, true);
        auditLog($pdo, 'update', 'purchase', $purchaseId, ($p['purchase_number'] ?? '') . " product \"{$label}\" removed");
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Add a product line to an existing draft/pending purchase.
 * Received purchases: adds the line and immediately receives it into stock.
 */
function addPurchaseItem(PDO $pdo, int $purchaseId, array $post): int {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) {
        throw new RuntimeException('Purchase not found.');
    }
    if (($p['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Cannot add products to a cancelled purchase.');
    }
    $status = $p['status'] ?? '';
    $fields = normalizePurchaseItemInput($pdo, array_merge($post, [
        'purchase_date' => $p['purchase_date'] ?? businessToday(),
    ]));

    if ($status === 'received' && $fields['selling_price'] <= 0.009) {
        throw new RuntimeException('Selling price is required when adding a product to a received purchase.');
    }

    $pdo->beginTransaction();
    try {
        $batchId = null;
        if ($status === 'received') {
            $batchId = receivePurchaseLine($pdo, $purchaseId, $p['supplier_id'] !== null ? (int)$p['supplier_id'] : null, $fields);
        }
        $pdo->prepare("
            INSERT INTO purchase_items (
                purchase_id, medicine_id, batch_id, batch_number, manufacturing_date, expiry_date,
                quantity, free_quantity, purchase_price, selling_price, discount, tax, line_total,
                variant, model_number, serial_number
            ) VALUES (?,?,?,?,?,?,?,0,?,?,0,0,?,?,?,?)
        ")->execute([
            $purchaseId, $fields['medicine_id'], $batchId, $fields['batch_number'], $fields['manufacturing_date'],
            $fields['expiry_date'], $fields['quantity'], $fields['purchase_price'], $fields['selling_price'],
            $fields['line_total'], $fields['variant'] ?: null, $fields['model_number'] ?: null, $fields['serial_number'] ?: null,
        ]);
        $newId = (int)$pdo->lastInsertId();
        recalcPurchaseTotals($pdo, $purchaseId);
        auditLog($pdo, 'update', 'purchase', $purchaseId, ($p['purchase_number'] ?? '') . " product \"{$fields['medicine_name']}\" added");
        $pdo->commit();
        return $newId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function recordPurchasePayment(PDO $pdo, int $purchaseId, float $amount, string $method, string $date, string $reference, int $userId, string $notes = '', bool $ownTransaction = true): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if (($p['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Cannot pay a cancelled purchase.');
    }
    if (($p['status'] ?? '') !== 'received') {
        throw new RuntimeException('Receive the purchase before recording a payment.');
    }
    $outstanding = purchaseOutstanding($p);
    if ($outstanding <= 0.009) {
        throw new RuntimeException('This invoice is already fully paid.');
    }
    if ($amount <= 0) {
        throw new RuntimeException('Payment amount must be greater than zero.');
    }
    if ($amount - $outstanding > 0.009) {
        throw new RuntimeException('Payment amount cannot exceed the outstanding balance.');
    }
    if (!isset(supplierPaymentMethods()[$method])) $method = 'cash';

    $run = function () use ($pdo, $p, $purchaseId, $amount, $method, $date, $reference, $userId, $notes) {
        $pdo->prepare("
            INSERT INTO purchase_payments (purchase_id, supplier_id, payment_date, amount, payment_method, reference_number, notes, created_by)
            VALUES (?,?,?,?,?,?,?,?)
        ")->execute([
            $purchaseId, $p['supplier_id'], $date ?: businessToday(), round($amount, 2), $method,
            $reference ?: null, $notes ?: null, $userId ?: null,
        ]);
        $pdo->prepare("UPDATE purchases SET total_paid = COALESCE(total_paid,0) + ? WHERE id=?")->execute([round($amount, 2), $purchaseId]);
        recalcPurchasePaymentStatus($pdo, $purchaseId);
        auditLog($pdo, 'payment', 'purchase', $purchaseId, currency($amount) . ' via ' . $method);
    };

    if ($ownTransaction) {
        $pdo->beginTransaction();
        try {
            $run();
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    } else {
        $run();
    }
}

function cancelPurchase(PDO $pdo, int $purchaseId, int $userId): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if (($p['status'] ?? '') === 'cancelled') {
        throw new RuntimeException('Purchase is already cancelled.');
    }
    if ((float)$p['total_paid'] > 0.009) {
        throw new RuntimeException('Cannot cancel a purchase with payments. Record a return or keep the invoice.');
    }
    $pdo->beginTransaction();
    try {
        if (($p['status'] ?? '') === 'received') {
            $items = fetchPurchaseItems($pdo, $purchaseId);
            foreach ($items as $it) {
                $qty = (int)$it['quantity'] - (int)($it['returned_quantity'] ?? 0);
                if ($qty > 0 && !empty($it['batch_id'])) {
                $batchId = (int) $it['batch_id'];
                if (batchSoldQty($pdo, $batchId) > 0) {
                    throw new RuntimeException('Cannot cancel this purchase: some units have already been sold.');
                }
                $onHand = batchOnHandQty($pdo, $batchId);
                if ($qty > $onHand) {
                    throw new RuntimeException('Cannot cancel this purchase: not enough stock on hand to reverse it.');
                }
                $pdo->prepare("UPDATE batches SET quantity = MAX(0, quantity - ?) WHERE id=?")->execute([$qty, $batchId]);
            }
            }
        }
        $pdo->prepare("UPDATE purchases SET status='cancelled', total_due=0, updated_at=datetime('now') WHERE id=?")->execute([$purchaseId]);
        auditLog($pdo, 'cancel', 'purchase', $purchaseId, $p['purchase_number']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Reasons why a purchase cannot be deleted (empty = safe to delete). */
function purchaseDeleteBlockers(PDO $pdo, array $p): array {
    $reasons = [];
    $status = $p['status'] ?? '';
    if ($status === 'cancelled') {
        $reasons[] = 'Cancelled purchases are kept for audit purposes and cannot be deleted.';
        return $reasons;
    }
    // Payments/returns are NOT blockers — delete removes those records too.
    // Only block when stock from this purchase has already been sold.
    if ($status === 'received') {
        $items = fetchPurchaseItems($pdo, (int)$p['id']);
        foreach ($items as $it) {
            $qty = (int)$it['quantity'] - (int)($it['returned_quantity'] ?? 0);
            if ($qty <= 0 || empty($it['batch_id'])) {
                continue;
            }
            $batchId = (int)$it['batch_id'];
            $sold = batchSoldQty($pdo, $batchId);
            if ($sold > 0) {
                $label = $it['med_name'] ?? 'a product';
                $reasons[] = "Cannot delete: units of \"{$label}\" have already been sold from this purchase.";
                break;
            }
            // Missing on-hand stock (without sales) is OK — we reverse whatever remains.
        }
    }
    return $reasons;
}

/** Confirm dialog text for deleting a purchase (mentions payments when present). */
function purchaseDeleteConfirmMessage(array $p): string {
    $bits = ['Delete this purchase permanently?'];
    if (($p['status'] ?? '') === 'received') {
        $bits[] = 'Stock will be reversed.';
    }
    if ((float)($p['total_paid'] ?? 0) > 0.009) {
        $bits[] = 'All payment records on this invoice will also be deleted.';
    }
    if ((float)($p['total_returned'] ?? 0) > 0.009) {
        $bits[] = 'Return records will also be deleted.';
    }
    $bits[] = 'This cannot be undone.';
    return implode(' ', $bits);
}

/**
 * Permanently delete a purchase.
 * Reverses unsold received stock, then removes items, payments, returns and the invoice.
 */
function deletePurchase(PDO $pdo, int $purchaseId, bool $force = false): void {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) throw new RuntimeException('Purchase not found.');
    $reasons = purchaseDeleteBlockers($pdo, $p);
    if ($reasons) {
        throw new RuntimeException($reasons[0]);
    }
    $pdo->beginTransaction();
    try {
        if (($p['status'] ?? '') === 'received') {
            $items = fetchPurchaseItems($pdo, $purchaseId);
            foreach ($items as $it) {
                $qty = (int)$it['quantity'] - (int)($it['returned_quantity'] ?? 0);
                if ($qty > 0 && !empty($it['batch_id'])) {
                    $batchId = (int)$it['batch_id'];
                    if (batchSoldQty($pdo, $batchId) > 0) {
                        throw new RuntimeException('Cannot delete this purchase: some units have already been sold.');
                    }
                    $onHand = batchOnHandQty($pdo, $batchId);
                    $reverse = min($qty, $onHand);
                    if ($reverse > 0) {
                        $pdo->prepare('UPDATE batches SET quantity = MAX(0, quantity - ?), quantity_received = MAX(0, COALESCE(quantity_received,0) - ?) WHERE id=?')
                            ->execute([$reverse, $reverse, $batchId]);
                    }
                }
            }
        }
        $pdo->prepare("
            DELETE FROM purchase_return_items
            WHERE return_id IN (SELECT id FROM purchase_returns WHERE purchase_id=?)
        ")->execute([$purchaseId]);
        $pdo->prepare('DELETE FROM purchase_returns WHERE purchase_id=?')->execute([$purchaseId]);
        $pdo->prepare('DELETE FROM purchase_payments WHERE purchase_id=?')->execute([$purchaseId]);
        $pdo->prepare('DELETE FROM purchase_items WHERE purchase_id=?')->execute([$purchaseId]);
        $pdo->prepare('DELETE FROM purchases WHERE id=?')->execute([$purchaseId]);
        $note = ($p['purchase_number'] ?: $p['reference']) . ' ' . currency((float)($p['grand_total'] ?? $p['total_amount'] ?? 0));
        if ($force) {
            $note .= ' (via last product delete)';
        }
        if ((float)($p['total_paid'] ?? 0) > 0.009) {
            $note .= ' · payments removed';
        }
        auditLog($pdo, 'delete', 'purchase', $purchaseId, $note);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function createPurchaseReturn(PDO $pdo, int $purchaseId, array $post, int $userId): int {
    $p = fetchPurchase($pdo, $purchaseId);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if (($p['status'] ?? '') !== 'received') {
        throw new RuntimeException('Only received purchases can be returned.');
    }
    $reason = trim($post['reason'] ?? 'other');
    if (!isset(purchaseReturnReasons()[$reason])) $reason = 'other';
    $qtys = $post['return_qty'] ?? [];
    $items = fetchPurchaseItems($pdo, $purchaseId);
    $lines = [];
    $total = 0;
    foreach ($items as $it) {
        $max = (int)$it['quantity'] - (int)($it['returned_quantity'] ?? 0);
        $qty = (int)($qtys[$it['id']] ?? 0);
        if ($qty <= 0) continue;
        if ($qty > $max) {
            throw new RuntimeException('Cannot return more than remaining quantity for a line.');
        }
        $batchId = $it['batch_id'] ? (int) $it['batch_id'] : null;
        if ($batchId) {
            $maxOnHand = batchOnHandQty($pdo, $batchId);
            if ($qty > $maxOnHand) {
                $label = $it['med_name'] ?? 'product';
                throw new RuntimeException("Cannot return {$qty} units of \"{$label}\": only {$maxOnHand} on hand in stock.");
            }
        }
        $unit = (float)$it['purchase_price'];
        $line = round($unit * $qty, 2);
        $lines[] = [
            'purchase_item_id' => (int)$it['id'],
            'medicine_id'      => (int)$it['medicine_id'],
            'batch_id'         => $it['batch_id'] ? (int)$it['batch_id'] : null,
            'quantity'         => $qty,
            'unit_price'       => $unit,
            'total'            => $line,
        ];
        $total += $line;
    }
    if (!$lines) {
        throw new RuntimeException('Select at least one quantity to return.');
    }

    $pdo->beginTransaction();
    try {
        $number = nextReturnNumber($pdo);
        $pdo->prepare("
            INSERT INTO purchase_returns (return_number, purchase_id, supplier_id, return_date, total_amount, reason, status, created_by, notes)
            VALUES (?,?,?,?,?,?, 'completed', ?, ?)
        ")->execute([
            $number, $purchaseId, $p['supplier_id'], trim($post['return_date'] ?? '') ?: businessToday(),
            $total, $reason, $userId ?: null, trim($post['notes'] ?? ''),
        ]);
        $returnId = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare("INSERT INTO purchase_return_items (return_id, purchase_item_id, medicine_id, batch_id, quantity, unit_price, total) VALUES (?,?,?,?,?,?,?)");
        $updItem = $pdo->prepare("UPDATE purchase_items SET returned_quantity = COALESCE(returned_quantity,0) + ? WHERE id=?");
        $updBatch = $pdo->prepare("UPDATE batches SET quantity = MAX(0, quantity - ?) WHERE id=?");
        foreach ($lines as $ln) {
            $ins->execute([$returnId, $ln['purchase_item_id'], $ln['medicine_id'], $ln['batch_id'], $ln['quantity'], $ln['unit_price'], $ln['total']]);
            $updItem->execute([$ln['quantity'], $ln['purchase_item_id']]);
            if ($ln['batch_id']) {
                $updBatch->execute([$ln['quantity'], $ln['batch_id']]);
            }
        }
        $pdo->prepare("UPDATE purchases SET total_returned = COALESCE(total_returned,0) + ?, updated_at=datetime('now') WHERE id=?")
            ->execute([$total, $purchaseId]);
        recalcPurchasePaymentStatus($pdo, $purchaseId);
        auditLog($pdo, 'return', 'purchase', $purchaseId, $number . ' ' . currency($total));
        $pdo->commit();
        return $returnId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fetchPurchase(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("
        SELECT p.*, s.name AS supplier_name, s.phone AS supplier_phone, s.email AS supplier_email,
               s.address AS supplier_address, s.company_name, s.tax_number AS supplier_tax,
               s.contact_person, " . publicUserDisplayExpr('u') . " AS created_by_name
        FROM purchases p
        LEFT JOIN suppliers s ON s.id = p.supplier_id
        LEFT JOIN users u ON u.id = p.created_by
        WHERE p.id=?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function fetchPurchaseItems(PDO $pdo, int $purchaseId): array {
    $stmt = $pdo->prepare("
        SELECT pi.*, m.name AS med_name, m.generic_name, m.unit, m.sku,
               COALESCE(m.product_type,'medicine') AS product_type,
               c.name AS category_name
        FROM purchase_items pi
        JOIN medicines m ON m.id = pi.medicine_id
        LEFT JOIN categories c ON c.id = m.category_id
        WHERE pi.purchase_id=?
        ORDER BY pi.id
    ");
    $stmt->execute([$purchaseId]);
    return $stmt->fetchAll();
}

function fetchPurchasePayments(PDO $pdo, int $purchaseId): array {
    $stmt = $pdo->prepare("
        SELECT pp.*, " . publicUserDisplayExpr('u') . " AS created_by_name
        FROM purchase_payments pp
        LEFT JOIN users u ON u.id = pp.created_by
        WHERE pp.purchase_id=?
        ORDER BY pp.payment_date ASC, pp.id ASC
    ");
    $stmt->execute([$purchaseId]);
    return $stmt->fetchAll();
}

function fetchPurchaseReturns(PDO $pdo, int $purchaseId): array {
    $stmt = $pdo->prepare("SELECT * FROM purchase_returns WHERE purchase_id=? ORDER BY return_date DESC, id DESC");
    $stmt->execute([$purchaseId]);
    return $stmt->fetchAll();
}

function supplierTotals(PDO $pdo, int $supplierId): array {
    $st = $pdo->prepare("SELECT COALESCE(opening_balance,0) FROM suppliers WHERE id=?");
    $st->execute([$supplierId]);
    $opening = (float)$st->fetchColumn();

    $purch = $pdo->prepare("SELECT COALESCE(SUM(COALESCE(grand_total, total_amount)),0) FROM purchases WHERE supplier_id=? AND status='received'");
    $purch->execute([$supplierId]);
    $totalPurchases = (float)$purch->fetchColumn();

    $paid = $pdo->prepare("SELECT COALESCE(SUM(pp.amount),0) FROM purchase_payments pp JOIN purchases p ON p.id=pp.purchase_id WHERE p.supplier_id=? AND p.status!='cancelled'");
    $paid->execute([$supplierId]);
    $totalPaid = (float)$paid->fetchColumn();

    $ret = $pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM purchase_returns WHERE supplier_id=? AND status='completed'");
    $ret->execute([$supplierId]);
    $totalReturned = (float)$ret->fetchColumn();

    $outstanding = $opening + $totalPurchases - $totalPaid - $totalReturned;
    $over = $pdo->prepare("
        SELECT COALESCE(SUM(COALESCE(grand_total,total_amount) - COALESCE(total_paid,0) - COALESCE(total_returned,0)),0)
        FROM purchases
        WHERE supplier_id=? AND status='received'
          AND (COALESCE(grand_total,total_amount) - COALESCE(total_paid,0) - COALESCE(total_returned,0)) > 0.009
          AND due_date IS NOT NULL AND due_date < date('now')
    ");
    $over->execute([$supplierId]);
    $overdue = (float)$over->fetchColumn();

    return [
        'opening'        => $opening,
        'total_purchases'=> $totalPurchases,
        'total_paid'     => $totalPaid,
        'total_returned' => $totalReturned,
        'outstanding'    => $outstanding,
        'overdue'        => $overdue,
    ];
}

function supplierLedger(PDO $pdo, int $supplierId): array {
    $st = $pdo->prepare("SELECT opening_balance, created_at FROM suppliers WHERE id=?");
    $st->execute([$supplierId]);
    $sup = $st->fetch();
    $rows = [];
    $balance = (float)($sup['opening_balance'] ?? 0);
    if (abs($balance) > 0.009) {
        $rows[] = [
            'date' => substr((string)($sup['created_at'] ?? businessToday()), 0, 10),
            'description' => 'Opening balance',
            'debit' => $balance > 0 ? $balance : 0,
            'credit' => $balance < 0 ? abs($balance) : 0,
            'balance' => $balance,
        ];
    }
    $purchases = $pdo->prepare("SELECT purchase_number, purchase_date, created_at, COALESCE(grand_total,total_amount) AS amt FROM purchases WHERE supplier_id=? AND status='received' ORDER BY COALESCE(purchase_date, date(created_at)), id");
    $purchases->execute([$supplierId]);
    $payments = $pdo->prepare("SELECT pp.payment_date, pp.amount, pp.payment_method, p.purchase_number FROM purchase_payments pp JOIN purchases p ON p.id=pp.purchase_id WHERE p.supplier_id=? AND p.status!='cancelled' ORDER BY pp.payment_date, pp.id");
    $payments->execute([$supplierId]);
    $returns = $pdo->prepare("SELECT return_date, total_amount, return_number, purchase_id FROM purchase_returns WHERE supplier_id=? AND status='completed' ORDER BY return_date, id");
    $returns->execute([$supplierId]);

    $events = [];
    foreach ($purchases->fetchAll() as $r) {
        $events[] = ['date' => $r['purchase_date'] ?: substr($r['created_at'], 0, 10), 'sort' => 1, 'description' => 'Purchase ' . $r['purchase_number'], 'debit' => (float)$r['amt'], 'credit' => 0];
    }
    foreach ($payments->fetchAll() as $r) {
        $events[] = ['date' => $r['payment_date'], 'sort' => 2, 'description' => 'Payment ' . $r['purchase_number'] . ' (' . ($r['payment_method'] ?? '') . ')', 'debit' => 0, 'credit' => (float)$r['amount']];
    }
    foreach ($returns->fetchAll() as $r) {
        $events[] = ['date' => $r['return_date'], 'sort' => 3, 'description' => 'Return ' . $r['return_number'], 'debit' => 0, 'credit' => (float)$r['total_amount']];
    }
    usort($events, fn($a, $b) => strcmp($a['date'] . $a['sort'], $b['date'] . $b['sort']));
    foreach ($events as $e) {
        $balance += $e['debit'] - $e['credit'];
        $e['balance'] = $balance;
        $rows[] = $e;
    }
    return $rows;
}

function payableDashboard(PDO $pdo): array {
    $openSql = "status='received' AND (COALESCE(grand_total,total_amount) - COALESCE(total_paid,0) - COALESCE(total_returned,0)) > 0.009";
    $dueExpr = "COALESCE(grand_total,total_amount) - COALESCE(total_paid,0) - COALESCE(total_returned,0)";
    $total = (float)$pdo->query("SELECT COALESCE(SUM($dueExpr),0) FROM purchases WHERE $openSql")->fetchColumn();
    $overdue = (float)$pdo->query("SELECT COALESCE(SUM($dueExpr),0) FROM purchases WHERE $openSql AND due_date < date('now')")->fetchColumn();
    $dueToday = (float)$pdo->query("SELECT COALESCE(SUM($dueExpr),0) FROM purchases WHERE $openSql AND due_date = date('now')")->fetchColumn();
    $dueWeek = (float)$pdo->query("SELECT COALESCE(SUM($dueExpr),0) FROM purchases WHERE $openSql AND due_date BETWEEN date('now') AND date('now','+7 days')")->fetchColumn();
    $dueMonth = (float)$pdo->query("SELECT COALESCE(SUM($dueExpr),0) FROM purchases WHERE $openSql AND due_date BETWEEN date('now','start of month') AND date('now','start of month','+1 month','-1 day')")->fetchColumn();
    $paidCnt = (int)$pdo->query("SELECT COUNT(*) FROM purchases WHERE status='received' AND payment_status='paid'")->fetchColumn();
    $creditCnt = (int)$pdo->query("SELECT COUNT(*) FROM purchases WHERE $openSql AND COALESCE(total_paid,0) <= 0.009")->fetchColumn();
    $partialCnt = (int)$pdo->query("SELECT COUNT(*) FROM purchases WHERE status='received' AND payment_status='partial'")->fetchColumn();
    $suppliers = (int)$pdo->query("SELECT COUNT(DISTINCT supplier_id) FROM purchases WHERE $openSql")->fetchColumn();
    return compact('total', 'overdue', 'dueToday', 'dueWeek', 'dueMonth', 'paidCnt', 'creditCnt', 'partialCnt', 'suppliers');
}

function listPurchases(PDO $pdo, array $filters, int $page, int $perPage): array {
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        $where[] = "(p.purchase_number LIKE ? OR p.reference LIKE ? OR s.name LIKE ? OR EXISTS (
            SELECT 1 FROM purchase_items pi LEFT JOIN medicines m ON m.id=pi.medicine_id
            WHERE pi.purchase_id=p.id AND (pi.batch_number LIKE ? OR m.name LIKE ?)
        ))";
        $q = '%' . $filters['q'] . '%';
        array_push($params, $q, $q, $q, $q, $q);
    }
    if (!empty($filters['supplier'])) { $where[] = "p.supplier_id=?"; $params[] = (int)$filters['supplier']; }
    if (!empty($filters['from'])) { $where[] = "COALESCE(p.purchase_date, date(p.created_at)) >= ?"; $params[] = $filters['from']; }
    if (!empty($filters['to'])) { $where[] = "COALESCE(p.purchase_date, date(p.created_at)) <= ?"; $params[] = $filters['to']; }
    if (!empty($filters['status'])) {
        if ($filters['status'] === 'overdue') {
            $where[] = "p.status='received' AND p.due_date < date('now') AND (COALESCE(p.grand_total,p.total_amount)-COALESCE(p.total_paid,0)-COALESCE(p.total_returned,0)) > 0.009";
        } elseif ($filters['status'] === 'due_today') {
            $where[] = "p.status='received' AND p.due_date = date('now') AND (COALESCE(p.grand_total,p.total_amount)-COALESCE(p.total_paid,0)-COALESCE(p.total_returned,0)) > 0.009";
        } else {
            $where[] = "p.payment_status=?"; $params[] = $filters['status'];
        }
    }
    $whereSql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
    $order = match ($filters['sort'] ?? 'newest') {
        'oldest' => 'COALESCE(p.purchase_date, p.created_at) ASC',
        'highest' => 'COALESCE(p.grand_total, p.total_amount) DESC',
        'lowest' => 'COALESCE(p.grand_total, p.total_amount) ASC',
        'due' => "CASE WHEN p.due_date IS NULL THEN 1 ELSE 0 END, p.due_date ASC",
        'overdue' => "CASE WHEN p.due_date < date('now') AND (COALESCE(p.grand_total,p.total_amount)-COALESCE(p.total_paid,0)-COALESCE(p.total_returned,0)) > 0.009 THEN 0 ELSE 1 END, p.due_date ASC",
        default => 'p.id DESC',
    };
    $count = $pdo->prepare("SELECT COUNT(*) FROM purchases p LEFT JOIN suppliers s ON s.id=p.supplier_id $whereSql");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;
    $sql = "
        SELECT p.*, s.name AS supplier_name,
          (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id=p.id) AS items,
          (SELECT COUNT(*) FROM purchase_items pi2 WHERE pi2.purchase_id=p.id AND COALESCE(pi2.selling_price,0) <= 0.009) AS missing_sell
        FROM purchases p
        LEFT JOIN suppliers s ON s.id = p.supplier_id
        $whereSql
        ORDER BY $order
        LIMIT $perPage OFFSET $offset
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/**
 * Quick-create a master product (medicine / cosmetic / equipment) from the purchase
 * screen. Refuses to create a duplicate of an existing product name.
 */
function quickCreateProduct(PDO $pdo, array $post): array {
    $name = trim($post['name'] ?? '');
    $type = trim($post['product_type'] ?? 'medicine');
    if (!isset(productTypes()[$type])) $type = 'medicine';
    if ($name === '') {
        throw new RuntimeException('Product name is required.');
    }
    $unit = trim($post['unit'] ?? '');
    if ($unit === '') {
        $unit = 'pcs';
    }
    $sku = trim($post['sku'] ?? '');
    $barcode = trim($post['barcode'] ?? '');
    $categoryId = (int)($post['category_id'] ?? 0) ?: null;
    if ($categoryId) {
        $chk = $pdo->prepare("SELECT product_type FROM categories WHERE id=?");
        $chk->execute([$categoryId]);
        $catType = $chk->fetchColumn();
        if ($catType !== false && $catType !== $type) {
            $categoryId = null; // never mix categories between product types
        }
    }

    $dup = $pdo->prepare("SELECT id, name, COALESCE(product_type,'medicine') FROM medicines WHERE LOWER(name)=LOWER(?) LIMIT 1");
    $dup->execute([$name]);
    if ($dup->fetch()) {
        throw new RuntimeException("A product named \"{$name}\" already exists. Select it from the search results instead of creating a duplicate.");
    }
    if ($sku !== '') {
        $dupSku = $pdo->prepare("SELECT id FROM medicines WHERE LOWER(sku)=LOWER(?) LIMIT 1");
        $dupSku->execute([$sku]);
        if ($dupSku->fetch()) {
            throw new RuntimeException("SKU \"{$sku}\" is already used by another product. Enter a different SKU or leave it blank.");
        }
    }
    if ($barcode !== '') {
        $dupBar = $pdo->prepare("SELECT id FROM medicines WHERE LOWER(barcode)=LOWER(?) LIMIT 1");
        $dupBar->execute([$barcode]);
        if ($dupBar->fetch()) {
            throw new RuntimeException("Barcode \"{$barcode}\" is already used by another product. Enter a different barcode or leave it blank.");
        }
    }

    $pdo->prepare("INSERT INTO medicines (name, category_id, unit, sku, barcode, reorder_level, product_type, description) VALUES (?,?,?,?,?,10,?,?)")
        ->execute([$name, $categoryId, $unit, $sku !== '' ? $sku : null, $barcode !== '' ? $barcode : null, $type, 'Created from purchase screen']);
    $newId = (int)$pdo->lastInsertId();
    auditLog($pdo, 'create', 'medicine', $newId, $name);

    $st = $pdo->prepare("
        SELECT m.id, m.name, m.generic_name, m.unit, m.sku, m.barcode,
               COALESCE(m.product_type,'medicine') AS product_type,
               c.name AS category_name
        FROM medicines m
        LEFT JOIN categories c ON c.id = m.category_id
        WHERE m.id=?
    ");
    $st->execute([$newId]);
    return $st->fetch();
}

/**
 * Quick-create a category that belongs to exactly one product type (medicine /
 * cosmetic / equipment). Used by the "＋ Add Category" option on the purchase screen.
 */
function quickCreateCategory(PDO $pdo, array $post): array {
    require_once __DIR__ . '/inventory_lib.php';
    $name = canonicalizeCategoryName(trim($post['name'] ?? ''));
    $type = trim($post['product_type'] ?? 'medicine');
    if (!isset(productTypes()[$type])) $type = 'medicine';
    if ($name === '') {
        throw new RuntimeException('Category name is required.');
    }
    $st = $pdo->prepare("SELECT id, name, product_type FROM categories WHERE LOWER(name)=LOWER(?)");
    $st->execute([$name]);
    $existing = $st->fetch();
    if ($existing) {
        if ((string)($existing['product_type'] ?? 'medicine') === $type) {
            return $existing;
        }
        throw new RuntimeException("Category \"{$name}\" already exists under " . strtolower(productTypes()[$existing['product_type'] ?? 'medicine']) . ". Choose a different name.");
    }
    $pdo->prepare("INSERT INTO categories (name, product_type) VALUES (?,?)")->execute([$name, $type]);
    $newId = (int)$pdo->lastInsertId();
    auditLog($pdo, 'create', 'category', $newId, $name . ' (' . productTypes()[$type] . ')');
    return ['id' => $newId, 'name' => $name, 'product_type' => $type];
}
