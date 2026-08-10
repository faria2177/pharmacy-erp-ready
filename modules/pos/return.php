<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../stock/functions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('pos')) {
    die('Access Denied');
}

$error = '';
$success = '';
$sale = null;

$invoiceQuery = sanitize_input($_GET['invoice'] ?? $_POST['invoice'] ?? '');
if ($invoiceQuery !== '') {
    $allSales = $db->read('sales')['records'] ?? [];
    foreach ($allSales as $s) {
        if (strcasecmp($s['invoice_number'] ?? '', $invoiceQuery) === 0) {
            $sale = $s;
            break;
        }
    }
    if (!$sale) $error = 'Invoice not found: ' . $invoiceQuery;
}

// Sum of quantity already returned per (medicine_id => batch_id => qty) for this sale.
function get_already_returned($db, $saleId) {
    $returns = $db->read('sales_returns')['records'] ?? [];
    $result = []; // medicine_id => [batch_id => qty]
    foreach ($returns as $r) {
        if (($r['original_sale_id'] ?? '') !== $saleId) continue;
        foreach ($r['batch_returns'] ?? [] as $batchId => $qty) {
            $result[$r['medicine_id']][$batchId] = ($result[$r['medicine_id']][$batchId] ?? 0) + $qty;
        }
    }
    return $result;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['process_return'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $saleId = sanitize_input($_POST['sale_id'] ?? '');
    $medicineId = sanitize_input($_POST['medicine_id'] ?? '');
    $returnQty = intval($_POST['return_qty'] ?? 0);
    $reason = sanitize_input($_POST['reason'] ?? '');
    $refundMethod = sanitize_input($_POST['refund_method'] ?? 'cash'); // cash | reduce_due

    $originalSale = $db->findById('sales', $saleId);
    $item = null;
    foreach ($originalSale['items'] ?? [] as $it) {
        if ($it['medicine_id'] === $medicineId) { $item = $it; break; }
    }

    if (!$originalSale || !$item) {
        $error = 'Sale item not found.';
    } elseif ($returnQty <= 0) {
        $error = 'Return quantity must be greater than 0.';
    } else {
        try {
            $alreadyReturned = get_already_returned($db, $saleId)[$medicineId] ?? [];
            $allocation = allocate_return_to_batches($item['batches_taken'] ?? [], $alreadyReturned, $returnQty);

            restock_batches($db, $allocation);

            $refundAmount = round($returnQty * $item['price'], 2);

            if ($refundMethod === 'reduce_due' && !empty($originalSale['customer_id'])) {
                $customer = $db->findById('customers', $originalSale['customer_id']);
                if ($customer) {
                    $newDue = max(0, ($customer['total_due'] ?? 0) - $refundAmount);
                    $db->update('customers', $customer['id'], ['total_due' => $newDue]);
                }
            }

            $db->insert('sales_returns', [
                'original_sale_id' => $saleId,
                'invoice_number' => $originalSale['invoice_number'],
                'medicine_id' => $medicineId,
                'medicine_name' => $item['name'],
                'qty_returned' => $returnQty,
                'reason' => $reason,
                'refund_amount' => $refundAmount,
                'refund_method' => $refundMethod,
                'batch_returns' => $allocation,
                'status' => 'completed',
            ]);

            log_audit($db, 'sale_return', "Returned {$returnQty} x {$item['name']} from invoice {$originalSale['invoice_number']}, refund {$refundAmount} ({$refundMethod})");

            $success = 'Return processed. Refund amount: ' . number_format($refundAmount, 2);
            $sale = $db->findById('sales', $saleId);
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head><title>Sales Return</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Sales Return</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <form method="GET">
        <input type="text" name="invoice" placeholder="Invoice Number (e.g. INV-20260810-AB12C)" value="<?= sanitize_output($invoiceQuery) ?>" required>
        <button type="submit">Find Invoice</button>
    </form>

    <?php if ($sale): ?>
        <?php $alreadyReturnedAll = get_already_returned($db, $sale['id']); ?>
        <h3>Invoice: <?= sanitize_output($sale['invoice_number']) ?> — <?= sanitize_output($sale['created_at']) ?></h3>
        <table border="1" cellpadding="6">
            <tr><th>Medicine</th><th>Sold Qty</th><th>Already Returned</th><th>Price</th><th>Return</th></tr>
            <?php foreach ($sale['items'] as $item): ?>
                <?php
                    $returnedSoFar = array_sum($alreadyReturnedAll[$item['medicine_id']] ?? []);
                    $stillReturnable = $item['qty'] - $returnedSoFar;
                ?>
                <tr>
                    <td><?= sanitize_output($item['name']) ?></td>
                    <td><?= (int) $item['qty'] ?></td>
                    <td><?= (int) $returnedSoFar ?></td>
                    <td><?= number_format($item['price'], 2) ?></td>
                    <td>
                        <?php if ($stillReturnable > 0): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                            <input type="hidden" name="sale_id" value="<?= sanitize_output($sale['id']) ?>">
                            <input type="hidden" name="invoice" value="<?= sanitize_output($invoiceQuery) ?>">
                            <input type="hidden" name="medicine_id" value="<?= sanitize_output($item['medicine_id']) ?>">
                            <input type="number" name="return_qty" min="1" max="<?= (int) $stillReturnable ?>" value="1" style="width:60px" required>
                            <input type="text" name="reason" placeholder="Reason" required>
                            <select name="refund_method">
                                <option value="cash">Cash Refund</option>
                                <option value="reduce_due">Reduce Customer Due</option>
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
