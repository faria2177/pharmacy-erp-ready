<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('pos') && !has_permission('invoice')) {
    die('Access Denied');
}

$saleId = sanitize_input($_GET['sale_id'] ?? '');
$sale = $db->findById('sales', $saleId);
if (!$sale) {
    die('Invoice not found.');
}

$customer = null;
if (!empty($sale['customer_id'])) {
    $customer = $db->findById('customers', $sale['customer_id']);
}

$settings = $db->read('settings')['records'][0] ?? [];
$pharmacyName = $settings['pharmacy_name'] ?? ($config['app_name'] ?? 'Pharmacy');
?>
<!DOCTYPE html>
<html>
<head>
    <title>Invoice <?= sanitize_output($sale['invoice_number']) ?></title>
    <style>
        body { font-family: sans-serif; max-width: 700px; margin: 20px auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ccc; padding: 6px; text-align: left; }
        .totals td { border: none; text-align: right; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
    <h2><?= sanitize_output($pharmacyName) ?></h2>
    <p>
        Invoice: <b><?= sanitize_output($sale['invoice_number']) ?></b><br>
        Date: <?= sanitize_output($sale['created_at']) ?><br>
        Customer: <?= sanitize_output($customer['name'] ?? 'Walk-in Customer') ?><br>
        Payment Method: <?= sanitize_output($sale['payment_method']) ?>
    </p>

    <table>
        <tr><th>Medicine</th><th>Qty</th><th>Price</th><th>Total</th></tr>
        <?php foreach ($sale['items'] as $item): ?>
        <tr>
            <td><?= sanitize_output($item['name']) ?></td>
            <td><?= (int) $item['qty'] ?> <?= sanitize_output($item['unit'] ?? '') ?></td>
            <td><?= number_format($item['price'], 2) ?></td>
            <td><?= number_format($item['line_total'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>

    <table class="totals">
        <tr><td>Subtotal:</td><td><?= number_format($sale['subtotal'], 2) ?></td></tr>
        <tr><td>Discount:</td><td><?= number_format($sale['discount'], 2) ?></td></tr>
        <tr><td>Tax:</td><td><?= number_format($sale['tax'], 2) ?></td></tr>
        <tr><td><b>Total:</b></td><td><b><?= number_format($sale['total'], 2) ?></b></td></tr>
        <tr><td>Paid:</td><td><?= number_format($sale['paid'], 2) ?></td></tr>
        <tr><td>Due:</td><td><?= number_format($sale['due'], 2) ?></td></tr>
    </table>

    <p class="no-print">
        <button onclick="window.print()">Print Invoice</button>
        <a href="/modules/pos/index.php">New Sale</a>
        <a href="/modules/pos/return.php?invoice=<?= urlencode($sale['invoice_number']) ?>">Process Return</a>
    </p>
</body>
</html>
