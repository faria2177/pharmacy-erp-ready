<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/functions.php';

check_auth();
if (!has_permission('reports') && !has_permission('stock')) {
    die('Access Denied');
}

$nearExpiryDays = $config['expiry_alert_days'] ?? 30;
$medicines = array_filter($db->read('medicines')['records'] ?? [], fn($m) => ($m['status'] ?? 'active') !== 'deleted');
$lowStock = get_low_stock_medicines($db);
$expiry = get_expiry_alert_medicines($db, $nearExpiryDays);
$stockValue = get_total_stock_value($db);
?>
<!DOCTYPE html>
<html>
<head><title>Stock Report</title></head>
<body>
    <a href="index.php">&larr; Reports</a>
    <h2>Stock Report</h2>
    <p>Total Stock Value (at cost): <b><?= number_format($stockValue, 2) ?></b> <?= sanitize_output($config['currency']) ?></p>

    <h3>Current Stock</h3>
    <table border="1" cellpadding="6">
        <tr><th>Medicine</th><th>Stock</th><th>Min Stock</th></tr>
        <?php foreach ($medicines as $m): $stock = get_medicine_stock($db, $m['id']); ?>
        <tr style="<?= $stock <= ($m['minimum_stock'] ?? 0) ? 'background:#fff3cd' : '' ?>">
            <td><?= sanitize_output($m['name']) ?></td>
            <td><?= (int) $stock ?></td>
            <td><?= (int) ($m['minimum_stock'] ?? 0) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>

    <h3>Low Stock (<?= count($lowStock) ?>)</h3>
    <ul>
        <?php foreach ($lowStock as $row): ?>
            <li><?= sanitize_output($row['medicine']['name']) ?> — <?= (int) $row['stock'] ?> left (min <?= (int) ($row['medicine']['minimum_stock'] ?? 0) ?>)</li>
        <?php endforeach; ?>
        <?php if (empty($lowStock)): ?><li>None</li><?php endif; ?>
    </ul>

    <h3 style="color:#c0392b">Expired Batches (<?= count($expiry['expired']) ?>)</h3>
    <ul>
        <?php foreach ($expiry['expired'] as $row): ?>
            <li><?= sanitize_output($row['medicine']['name']) ?> — batch <?= sanitize_output($row['batch']['batch_number']) ?>, expired <?= sanitize_output($row['batch']['expiry_date']) ?>, <?= (int) $row['batch']['remaining_quantity'] ?> units unsold</li>
        <?php endforeach; ?>
        <?php if (empty($expiry['expired'])): ?><li>None</li><?php endif; ?>
    </ul>

    <h3 style="color:#b8860b">Near Expiry — within <?= (int) $nearExpiryDays ?> days (<?= count($expiry['near_expiry']) ?>)</h3>
    <ul>
        <?php foreach ($expiry['near_expiry'] as $row): ?>
            <li><?= sanitize_output($row['medicine']['name']) ?> — batch <?= sanitize_output($row['batch']['batch_number']) ?>, expires <?= sanitize_output($row['batch']['expiry_date']) ?>, <?= (int) $row['batch']['remaining_quantity'] ?> units left</li>
        <?php endforeach; ?>
        <?php if (empty($expiry['near_expiry'])): ?><li>None</li><?php endif; ?>
    </ul>
</body>
</html>
