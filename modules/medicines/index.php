<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../stock/functions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('medicines')) {
    die('Access Denied');
}

$error = '';

// Handle Add Medicine (+ optional opening stock as the first batch)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_medicine'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $name = sanitize_input($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Medicine name is required.';
    } else {
        $medicine = [
            'name'          => $name,
            'generic'       => sanitize_input($_POST['generic'] ?? ''),
            'brand_name'    => sanitize_input($_POST['brand_name'] ?? ''),
            'manufacturer'  => sanitize_input($_POST['manufacturer'] ?? ''),
            'category'      => sanitize_input($_POST['category'] ?? ''),
            'dosage_form'   => sanitize_input($_POST['dosage_form'] ?? ''),
            'strength'      => sanitize_input($_POST['strength'] ?? ''),
            'unit'          => sanitize_input($_POST['unit'] ?? ''),
            'pack_size'     => sanitize_input($_POST['pack_size'] ?? ''),
            'barcode'       => sanitize_input($_POST['barcode'] ?? ''),
            'wholesale_price' => floatval($_POST['wholesale_price'] ?? 0),
            'minimum_stock' => intval($_POST['minimum_stock'] ?? 0),
            'supplier'      => sanitize_input($_POST['supplier'] ?? ''),
            'rack'          => sanitize_input($_POST['rack'] ?? ''),
            'description'   => sanitize_input($_POST['description'] ?? ''),
            'status'        => 'active',
        ];

        $medicineId = $db->insert('medicines', $medicine);

        // Opening stock is optional but if a quantity was given, treat it as
        // the medicine's first batch — stock always lives in 'batches', never
        // directly on the medicine record (see spec section 11: FEFO).
        $openingQty = intval($_POST['opening_quantity'] ?? 0);
        if ($openingQty > 0) {
            add_batch($db, $medicineId, [
                'batch_number'    => sanitize_input($_POST['batch_number'] ?? 'INITIAL'),
                'purchase_date'   => date('Y-m-d'),
                'expiry_date'     => sanitize_input($_POST['expiry_date'] ?? ''),
                'purchase_price'  => floatval($_POST['purchase_price'] ?? 0),
                'sale_price'      => floatval($_POST['sale_price'] ?? 0),
                'quantity'        => $openingQty,
            ]);
        }

        $_SESSION['success'] = 'Medicine added successfully!';
        log_audit($db, 'medicine_added', "Added medicine '{$name}'" . ($openingQty > 0 ? " with opening stock {$openingQty}" : ''));
        header('Location: index.php');
        exit();
    }
}

$medicines = $db->read('medicines')['records'];
$medicines = array_filter($medicines, fn($m) => ($m['status'] ?? 'active') !== 'deleted');
$nearExpiryDays = $config['expiry_alert_days'] ?? 30;
?>
<!DOCTYPE html>
<html>
<head>
    <title>Medicine Management</title>
    <meta name="csrf-token" content="<?= generate_csrf_token() ?>">
</head>
<body>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if (!empty($_SESSION['success'])): ?>
        <p style="color:green"><?= sanitize_output($_SESSION['success']) ?></p>
        <?php unset($_SESSION['success']); ?>
    <?php endif; ?>

    <h2>Add New Medicine</h2>
    <p><a href="import.php">Bulk Import (CSV)</a></p>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">

        <fieldset>
            <legend>Medicine Info</legend>
            <input type="text" name="name" placeholder="Medicine Name" required>
            <input type="text" name="generic" placeholder="Generic Name">
            <input type="text" name="brand_name" placeholder="Brand Name">
            <input type="text" name="manufacturer" placeholder="Manufacturer">
            <input type="text" name="category" placeholder="Category">
            <input type="text" name="dosage_form" placeholder="Dosage Form (Tablet/Syrup...)">
            <input type="text" name="strength" placeholder="Strength (e.g. 500mg)">
            <input type="text" name="unit" placeholder="Unit (pcs/bottle...)">
            <input type="text" name="pack_size" placeholder="Pack Size">
            <input type="text" name="barcode" placeholder="Barcode">
            <input type="number" step="0.01" name="wholesale_price" placeholder="Wholesale Price">
            <input type="number" name="minimum_stock" placeholder="Minimum Stock" value="10">
            <input type="text" name="supplier" placeholder="Supplier">
            <input type="text" name="rack" placeholder="Rack/Shelf">
            <textarea name="description" placeholder="Description"></textarea>
        </fieldset>

        <fieldset>
            <legend>Opening Stock (optional — creates the first batch)</legend>
            <input type="text" name="batch_number" placeholder="Batch Number">
            <input type="date" name="expiry_date" placeholder="Expiry Date">
            <input type="number" step="0.01" name="purchase_price" placeholder="Purchase Price">
            <input type="number" step="0.01" name="sale_price" placeholder="Sale Price">
            <input type="number" name="opening_quantity" placeholder="Quantity">
        </fieldset>

        <button type="submit" name="add_medicine">Add Medicine</button>
    </form>

    <h2>Medicine List</h2>
    <table border="1" cellpadding="6">
        <tr>
            <th>Name</th><th>Generic</th><th>Manufacturer</th>
            <th>Stock</th><th>Nearest Expiry</th><th>Status</th><th>Action</th>
        </tr>
        <?php foreach ($medicines as $med): ?>
            <?php
                $stock = get_medicine_stock($db, $med['id']);
                $nearestExpiry = get_nearest_expiry($db, $med['id']);
                $expStatus = expiry_status($nearestExpiry, $nearExpiryDays);
                $isLowStock = $stock <= ($med['minimum_stock'] ?? 0);
                $rowStyle = $isLowStock ? 'background:#fff3cd;' : '';
                $expLabel = $nearestExpiry ? sanitize_output($nearestExpiry) : '—';
                if ($expStatus === 'expired') $expLabel = '<b style="color:red">' . $expLabel . ' (Expired)</b>';
                elseif ($expStatus === 'near_expiry') $expLabel = '<b style="color:#b8860b">' . $expLabel . ' (Near Expiry)</b>';
            ?>
            <tr style="<?= $rowStyle ?>">
                <td><?= sanitize_output($med['name']) ?></td>
                <td><?= sanitize_output($med['generic'] ?? '') ?></td>
                <td><?= sanitize_output($med['manufacturer'] ?? '') ?></td>
                <td><?= (int) $stock ?><?= $isLowStock ? ' ⚠ Low' : '' ?></td>
                <td><?= $expLabel ?></td>
                <td><?= sanitize_output($med['status']) ?></td>
                <td>
                    <a href="batches.php?medicine_id=<?= urlencode($med['id']) ?>">Manage Batches</a>
                    | <a href="edit.php?id=<?= urlencode($med['id']) ?>">Edit</a>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
