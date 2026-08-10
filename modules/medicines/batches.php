<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../stock/functions.php';

check_auth();
if (!has_permission('medicines')) {
    die('Access Denied');
}

$medicineId = sanitize_input($_GET['medicine_id'] ?? '');
$medicine = $db->findById('medicines', $medicineId);
if (!$medicine) {
    die('Medicine not found.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_batch'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $qty = intval($_POST['quantity'] ?? 0);
    $expiry = sanitize_input($_POST['expiry_date'] ?? '');

    if ($qty <= 0) {
        $error = 'Quantity must be greater than 0.';
    } elseif ($expiry === '') {
        $error = 'Expiry date is required.';
    } else {
        add_batch($db, $medicineId, [
            'batch_number'   => sanitize_input($_POST['batch_number'] ?? ''),
            'purchase_date'  => sanitize_input($_POST['purchase_date'] ?? date('Y-m-d')),
            'expiry_date'    => $expiry,
            'purchase_price' => floatval($_POST['purchase_price'] ?? 0),
            'sale_price'     => floatval($_POST['sale_price'] ?? 0),
            'quantity'       => $qty,
        ]);
        $_SESSION['success'] = 'Batch added.';
        header('Location: batches.php?medicine_id=' . urlencode($medicineId));
        exit();
    }
}

$batches = get_batches_for_medicine($db, $medicineId, true); // include empty ones too, for history
$nearExpiryDays = $config['expiry_alert_days'] ?? 30;
$totalStock = get_medicine_stock($db, $medicineId);
?>
<!DOCTYPE html>
<html>
<head><title>Batches — <?= sanitize_output($medicine['name']) ?></title></head>
<body>
    <a href="index.php">&larr; Back to Medicine List</a>
    <h2><?= sanitize_output($medicine['name']) ?> — Batches</h2>
    <p>Total sellable stock: <b><?= (int) $totalStock ?></b> <?= sanitize_output($medicine['unit'] ?? '') ?></p>

    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if (!empty($_SESSION['success'])): ?>
        <p style="color:green"><?= sanitize_output($_SESSION['success']) ?></p>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>

    <h3>Add Batch (e.g. from a new purchase)</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="text" name="batch_number" placeholder="Batch Number" required>
        <input type="date" name="purchase_date" value="<?= date('Y-m-d') ?>">
        <input type="date" name="expiry_date" required>
        <input type="number" step="0.01" name="purchase_price" placeholder="Purchase Price" required>
        <input type="number" step="0.01" name="sale_price" placeholder="Sale Price" required>
        <input type="number" name="quantity" placeholder="Quantity" required>
        <button type="submit" name="add_batch">Add Batch</button>
    </form>

    <h3>Batches (oldest expiry first — FEFO sell order)</h3>
    <table border="1" cellpadding="6">
        <tr>
            <th>Batch No</th><th>Purchase Date</th><th>Expiry</th>
            <th>Purchase Price</th><th>Sale Price</th><th>Original Qty</th>
            <th>Remaining</th><th>Status</th>
        </tr>
        <?php foreach ($batches as $b): ?>
            <?php
                $status = expiry_status($b['expiry_date'] ?? null, $nearExpiryDays);
                $statusLabel = ['expired' => 'Expired', 'near_expiry' => 'Near Expiry', 'ok' => 'OK', 'unknown' => '—'][$status];
                $rowStyle = $status === 'expired' ? 'background:#f8d7da;' : ($status === 'near_expiry' ? 'background:#fff3cd;' : '');
            ?>
            <tr style="<?= $rowStyle ?>">
                <td><?= sanitize_output($b['batch_number'] ?? '') ?></td>
                <td><?= sanitize_output($b['purchase_date'] ?? '') ?></td>
                <td><?= sanitize_output($b['expiry_date'] ?? '') ?></td>
                <td><?= number_format($b['purchase_price'] ?? 0, 2) ?></td>
                <td><?= number_format($b['sale_price'] ?? 0, 2) ?></td>
                <td><?= (int) ($b['quantity'] ?? 0) ?></td>
                <td><?= (int) ($b['remaining_quantity'] ?? 0) ?></td>
                <td><?= $statusLabel ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (empty($batches)): ?>
            <tr><td colspan="8">No batches yet.</td></tr>
        <?php endif; ?>
    </table>
</body>
</html>
