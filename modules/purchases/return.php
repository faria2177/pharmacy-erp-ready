<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('purchases')) {
    die('Access Denied');
}

$error = '';
$success = '';
$purchase = null;

$invoiceQuery = sanitize_input($_GET['invoice'] ?? $_POST['invoice'] ?? '');
if ($invoiceQuery !== '') {
    $allPurchases = $db->read('purchases')['records'] ?? [];
    foreach ($allPurchases as $p) {
        if (strcasecmp($p['invoice_number'] ?? '', $invoiceQuery) === 0) {
            $purchase = $p;
            break;
        }
    }
    if (!$purchase) $error = 'Purchase invoice not found: ' . $invoiceQuery;
}

function get_already_purchase_returned($db, $purchaseId) {
    $returns = $db->read('purchase_returns')['records'] ?? [];
    $result = []; // "medicineId|batchNumber" => qty
    foreach ($returns as $r) {
        if (($r['original_purchase_id'] ?? '') !== $purchaseId) continue;
        $key = $r['medicine_id'] . '|' . $r['batch_number'];
        $result[$key] = ($result[$key] ?? 0) + $r['qty_returned'];
    }
    return $result;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['process_return'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $purchaseId = sanitize_input($_POST['purchase_id'] ?? '');
    $medicineId = sanitize_input($_POST['medicine_id'] ?? '');
    $batchNumber = sanitize_input($_POST['batch_number'] ?? '');
    $returnQty = intval($_POST['return_qty'] ?? 0);
    $reason = sanitize_input($_POST['reason'] ?? '');
    $refundMethod = sanitize_input($_POST['refund_method'] ?? 'reduce_due'); // reduce_due | cash_back

    $originalPurchase = $db->findById('purchases', $purchaseId);
    $item = null;
    foreach ($originalPurchase['items'] ?? [] as $it) {
        if ($it['medicine_id'] === $medicineId && $it['batch_number'] === $batchNumber) { $item = $it; break; }
    }

    if (!$originalPurchase || !$item) {
        $error = 'Purchase item not found.';
    } elseif ($returnQty <= 0) {
        $error = 'Return quantity must be greater than 0.';
    } else {
        $alreadyReturned = get_already_purchase_returned($db, $purchaseId)[$medicineId . '|' . $batchNumber] ?? 0;
        $maxReturnable = ($item['quantity'] + $item['free_quantity']) - $alreadyReturned;

        if ($returnQty > $maxReturnable) {
            $error = "Cannot return more than {$maxReturnable} (already returned {$alreadyReturned}).";
        } else {
            try {
                // Reduce the exact batch this purchase created — not FEFO, this
                // specific batch is what's physically going back to the supplier.
                $reduced = false;
                $db->transaction('batches', function ($data) use ($medicineId, $batchNumber, $returnQty, &$reduced) {
                    foreach ($data['records'] as $i => $b) {
                        if (($b['medicine_id'] ?? null) === $medicineId
                            && ($b['batch_number'] ?? null) === $batchNumber
                            && ($b['status'] ?? 'active') !== 'deleted') {
                            if ($b['remaining_quantity'] < $returnQty) {
                                throw new Exception('Not enough remaining stock in this batch to return (some may already be sold). Remaining: ' . $b['remaining_quantity']);
                            }
                            $data['records'][$i]['remaining_quantity'] -= $returnQty;
                            $data['records'][$i]['updated_at'] = date('Y-m-d H:i:s');
                            $reduced = true;
                            break;
                        }
                    }
                    return $data;
                });

                if (!$reduced) {
                    throw new Exception('Matching batch not found in stock.');
                }

                $refundAmount = round($returnQty * $item['purchase_price'], 2);

                if ($refundMethod === 'reduce_due') {
                    $supplier = $db->findById('suppliers', $originalPurchase['supplier_id']);
                    if ($supplier) {
                        $newDue = max(0, ($supplier['total_due'] ?? 0) - $refundAmount);
                        $db->update('suppliers', $supplier['id'], ['total_due' => $newDue]);
                    }
                }

                $db->insert('purchase_returns', [
                    'original_purchase_id' => $purchaseId,
                    'invoice_number' => $originalPurchase['invoice_number'],
                    'medicine_id' => $medicineId,
                    'medicine_name' => $item['name'],
                    'batch_number' => $batchNumber,
                    'qty_returned' => $returnQty,
                    'reason' => $reason,
                    'refund_amount' => $refundAmount,
                    'refund_method' => $refundMethod,
                    'status' => 'completed',
                ]);

                log_audit($db, 'purchase_return', "Returned {$returnQty} x {$item['name']} (batch {$batchNumber}) from purchase {$originalPurchase['invoice_number']}, value {$refundAmount} ({$refundMethod})");

                $success = 'Purchase return processed. Value: ' . number_format($refundAmount, 2);
                $purchase = $db->findById('purchases', $purchaseId);
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head><title>Purchase Return</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Purchase Return (to Supplier)</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <form method="GET">
        <input type="text" name="invoice" placeholder="Purchase Invoice Number" value="<?= sanitize_output($invoiceQuery) ?>" required>
        <button type="submit">Find Purchase</button>
    </form>

    <?php if ($purchase): ?>
        <?php $alreadyReturnedAll = get_already_purchase_returned($db, $purchase['id']); ?>
        <h3>Purchase: <?= sanitize_output($purchase['invoice_number']) ?> — <?= sanitize_output($purchase['purchase_date']) ?></h3>
        <table border="1" cellpadding="6">
            <tr><th>Medicine</th><th>Batch</th><th>Purchased Qty (incl. free)</th><th>Already Returned</th><th>Price</th><th>Return</th></tr>
            <?php foreach ($purchase['items'] as $item): ?>
                <?php
                    $key = $item['medicine_id'] . '|' . $item['batch_number'];
                    $returnedSoFar = $alreadyReturnedAll[$key] ?? 0;
                    $totalQty = $item['quantity'] + $item['free_quantity'];
                    $stillReturnable = $totalQty - $returnedSoFar;
                ?>
                <tr>
                    <td><?= sanitize_output($item['name']) ?></td>
                    <td><?= sanitize_output($item['batch_number']) ?></td>
                    <td><?= (int) $totalQty ?></td>
                    <td><?= (int) $returnedSoFar ?></td>
                    <td><?= number_format($item['purchase_price'], 2) ?></td>
                    <td>
                        <?php if ($stillReturnable > 0): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                            <input type="hidden" name="purchase_id" value="<?= sanitize_output($purchase['id']) ?>">
                            <input type="hidden" name="invoice" value="<?= sanitize_output($invoiceQuery) ?>">
                            <input type="hidden" name="medicine_id" value="<?= sanitize_output($item['medicine_id']) ?>">
                            <input type="hidden" name="batch_number" value="<?= sanitize_output($item['batch_number']) ?>">
                            <input type="number" name="return_qty" min="1" max="<?= (int) $stillReturnable ?>" value="1" style="width:60px" required>
                            <input type="text" name="reason" placeholder="Reason" required>
                            <select name="refund_method">
                                <option value="reduce_due">Reduce Supplier Due</option>
                                <option value="cash_back">Cash Back</option>
                            </select>
                            <button type="submit" name="process_return">Return</button>
                        </form>
                        <?php else: ?>
                            Fully returned
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</body>
</html>
