<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/functions.php';

check_auth();
if (!has_permission('reports')) {
    die('Access Denied');
}

$customers = array_values(array_filter($db->read('customers')['records'] ?? [], fn($c) => ($c['total_due'] ?? 0) > 0));
$suppliers = array_values(array_filter($db->read('suppliers')['records'] ?? [], fn($s) => ($s['total_due'] ?? 0) > 0));
$totalCustomerDue = sum_field($customers, 'total_due');
$totalSupplierDue = sum_field($suppliers, 'total_due');
?>
<!DOCTYPE html>
<html>
<head><title>Due Report</title></head>
<body>
    <a href="index.php">&larr; Reports</a>
    <h2>Due Report</h2>

    <h3>Customer Due — Total: <?= number_format($totalCustomerDue, 2) ?></h3>
    <table border="1" cellpadding="6">
        <tr><th>Customer</th><th>Mobile</th><th>Due</th></tr>
        <?php foreach ($customers as $c): ?>
        <tr>
            <td><?= sanitize_output($c['name']) ?></td>
            <td><?= sanitize_output($c['mobile'] ?? '') ?></td>
            <td><?= number_format($c['total_due'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($customers)): ?><tr><td colspan="3">No customer dues.</td></tr><?php endif; ?>
    </table>

    <h3>Supplier Due — Total: <?= number_format($totalSupplierDue, 2) ?></h3>
    <table border="1" cellpadding="6">
        <tr><th>Supplier</th><th>Mobile</th><th>Due</th></tr>
        <?php foreach ($suppliers as $s): ?>
        <tr>
            <td><?= sanitize_output($s['name']) ?></td>
            <td><?= sanitize_output($s['mobile'] ?? '') ?></td>
            <td><?= number_format($s['total_due'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($suppliers)): ?><tr><td colspan="3">No supplier dues.</td></tr><?php endif; ?>
    </table>
</body>
</html>
