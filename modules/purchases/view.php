<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('purchases')) {
    die('Access Denied');
}

$purchaseId = sanitize_input($_GET['purchase_id'] ?? '');
$purchase = $db->findById('purchases', $purchaseId);
if (!$purchase) {
    die('Purchase not found.');
}

$supplier = $db->findById('suppliers', $purchase['supplier_id'] ?? '');
?>
<!DOCTYPE html>
<html>
<head>
    <title>Purchase <?= sanitize_output($purchase['invoice_number']) ?></title>
    <style>
        body { font-family: sans-serif; max-width: 700px; margin: 20px auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ccc; padding: 6px; text-align: left; }
        .totals td { border: none; text-align: right; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
    <h2>Purchase Invoice</h2>
    <p>
        Invoice: <b><?= sanitize_output($purchase['invoice_number']) ?></b><br>
        Purchase Date: <?= sanitize_output($purchase['purchase_date']) ?><br>
        Supplier: <?= sanitize_output($supplier['name'] ?? 'Unknown') ?><br>
        Recorded: <?= sanitize_output($purchase['created_at']) ?>
    </p>

    <table>
        <tr><th>Medicine</th><th>Batch</th><th>Expiry</th><th>Qty</th><th>Free</th><th>Price</th><th>Total</th></tr>
        <?php foreach ($purchase['items'] as $item): ?>
        <tr>
            <td><?= sanitize_output($item['name']) ?></td>
            <td><?= sanitize_output($item['batch_number']) ?></td>
            <td><?= sanitize_output($item['expiry_date']) ?></td>
            <td><?= (int) $item['quantity'] ?></td>
            <td><?= (int) $item['free_quantity'] ?></td>
            <td><?= number_format($item['purchase_price'], 2) ?></td>
            <td><?= number_format($item['line_total'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>

    <table class="totals">
        <tr><td>Subtotal:</td><td><?= number_format($purchase['subtotal'], 2) ?></td></tr>
        <tr><td>Discount:</td><td><?= number_format($purchase['discount'], 2) ?></td></tr>
        <tr><td>Tax:</td><td><?= number_format($purchase['tax'], 2) ?></td></tr>
        <tr><td><b>Total:</b></td><td><b><?= number_format($purchase['total'], 2) ?></b></td></tr>
        <tr><td>Paid:</td><td><?= number_format($purchase['paid'], 2) ?></td></tr>
        <tr><td>Due:</td><td><?= number_format($purchase['due'], 2) ?></td></tr>
    </table>

    <p class="no-print">
        <button onclick="window.print()">Print</button>
        <a href="index.php">New Purchase</a>
        <a href="return.php?invoice=<?= urlencode($purchase['invoice_number']) ?>">Process Return</a>
    </p>
</body>
</html>
