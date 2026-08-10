<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../stock/functions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('purchases')) {
    die('Access Denied');
}

if (!isset($_SESSION['purchase_cart'])) $_SESSION['purchase_cart'] = [];
$error = '';
$success = $_SESSION['purchase_success'] ?? '';
unset($_SESSION['purchase_success']);

// -----------------------------------------------------------------
// Quick-add a supplier inline (spec section 18)
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_supplier'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $name = sanitize_input($_POST['supplier_name'] ?? '');
    if ($name !== '') {
        $db->insert('suppliers', [
            'name' => $name,
            'company' => sanitize_input($_POST['supplier_company'] ?? ''),
            'mobile' => sanitize_input($_POST['supplier_mobile'] ?? ''),
            'address' => sanitize_input($_POST['supplier_address'] ?? ''),
            'email' => sanitize_input($_POST['supplier_email'] ?? ''),
            'total_due' => 0,
            'status' => 'active',
        ]);
    }
}

// -----------------------------------------------------------------
// Add a line item (one medicine + its incoming batch details) to the cart
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_item'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $medicineId = sanitize_input($_POST['medicine_id'] ?? '');
    $medicine = $db->findById('medicines', $medicineId);
    $qty = intval($_POST['quantity'] ?? 0);
    $freeQty = max(0, intval($_POST['free_quantity'] ?? 0));
    $purchasePrice = floatval($_POST['purchase_price'] ?? 0);
    $salePrice = floatval($_POST['sale_price'] ?? 0);
    $expiry = sanitize_input($_POST['expiry_date'] ?? '');
    $batchNumber = sanitize_input($_POST['batch_number'] ?? '');

    if (!$medicine) {
        $error = 'Medicine not found.';
    } elseif ($qty <= 0) {
        $error = 'Quantity must be greater than 0.';
    } elseif ($expiry === '') {
        $error = 'Expiry date is required.';
    } elseif ($batchNumber === '') {
        $error = 'Batch number is required.';
    } else {
        $_SESSION['purchase_cart'][] = [
            'line_id' => uniqid('pi_'),
            'medicine_id' => $medicineId,
            'name' => $medicine['name'],
            'batch_number' => $batchNumber,
            'expiry_date' => $expiry,
            'quantity' => $qty,
            'free_quantity' => $freeQty,
            'purchase_price' => $purchasePrice,
            'sale_price' => $salePrice,
        ];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_item'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $lineId = sanitize_input($_POST['line_id'] ?? '');
    $_SESSION['purchase_cart'] = array_values(array_filter(
        $_SESSION['purchase_cart'],
        fn($i) => $i['line_id'] !== $lineId
    ));
}

// -----------------------------------------------------------------
// Finalize purchase: creates the purchase record AND the stock batches
// (spec section 12: "Purchase save হলে stock automatically increase হবে")
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_purchase'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $cart = $_SESSION['purchase_cart'];
    $supplierId = sanitize_input($_POST['supplier_id'] ?? '');

    if (empty($cart)) {
        $error = 'Purchase cart is empty.';
    } elseif ($supplierId === '') {
        $error = 'Please select a supplier.';
    } else {
        $subtotal = 0;
        foreach ($cart as $item) $subtotal += $item['quantity'] * $item['purchase_price'];

        $discount = max(0, floatval($_POST['discount'] ?? 0));
        $taxPercent = max(0, floatval($_POST['tax_percent'] ?? 0));
        $taxable = max(0, $subtotal - $discount);
        $tax = round($taxable * $taxPercent / 100, 2);
        $total = round($taxable + $tax, 2);

        $paidInput = $_POST['paid_amount'] ?? null;
        $paid = ($paidInput !== null && $paidInput !== '') ? max(0, floatval($paidInput)) : $total;
        $due = max(0, round($total - $paid, 2));

        $purchaseItems = [];
        foreach ($cart as $item) {
            // Free quantity becomes sellable stock too, it just didn't cost anything.
            add_batch($db, $item['medicine_id'], [
                'batch_number'   => $item['batch_number'],
                'purchase_date'  => date('Y-m-d'),
                'expiry_date'    => $item['expiry_date'],
                'purchase_price' => $item['purchase_price'],
                'sale_price'     => $item['sale_price'],
                'quantity'       => $item['quantity'] + $item['free_quantity'],
            ]);

            $purchaseItems[] = [
                'medicine_id'    => $item['medicine_id'],
                'name'           => $item['name'],
                'batch_number'   => $item['batch_number'],
                'expiry_date'    => $item['expiry_date'],
                'quantity'       => $item['quantity'],
                'free_quantity'  => $item['free_quantity'],
                'purchase_price' => $item['purchase_price'],
                'sale_price'     => $item['sale_price'],
                'line_total'     => round($item['quantity'] * $item['purchase_price'], 2),
            ];
        }

        $invoiceNumber = 'PUR-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));

        $purchaseId = $db->insert('purchases', [
            'invoice_number' => $invoiceNumber,
            'supplier_id' => $supplierId,
            'purchase_date' => date('Y-m-d'),
            'items' => $purchaseItems,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'total' => $total,
            'paid' => $paid,
            'due' => $due,
            'status' => 'completed',
        ]);

        if ($due > 0) {
            $supplier = $db->findById('suppliers', $supplierId);
            $newDue = ($supplier['total_due'] ?? 0) + $due;
            $db->update('suppliers', $supplierId, ['total_due' => $newDue]);
        }

        unset($_SESSION['purchase_cart']);
        $_SESSION['purchase_success'] = 'Purchase saved. Stock has been added.';
        log_audit($db, 'purchase_created', "Purchase {$invoiceNumber} recorded, total {$total}");
        header('Location: view.php?purchase_id=' . urlencode($purchaseId));
        exit();
    }
}

$cart = $_SESSION['purchase_cart'];
$cartSubtotal = 0;
foreach ($cart as $item) $cartSubtotal += $item['quantity'] * $item['purchase_price'];

$medicines = array_filter($db->read('medicines')['records'] ?? [], fn($m) => ($m['status'] ?? 'active') !== 'deleted');
$suppliers = array_filter($db->read('suppliers')['records'] ?? [], fn($s) => ($s['status'] ?? 'active') !== 'deleted');
?>
<!DOCTYPE html>
<html>
<head><title>Purchase Entry</title></head>
<body>
    <h2>New Purchase</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <details>
        <summary>Quick-add a new supplier</summary>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
            <input type="text" name="supplier_name" placeholder="Supplier Name" required>
            <input type="text" name="supplier_company" placeholder="Company">
            <input type="text" name="supplier_mobile" placeholder="Mobile">
            <input type="email" name="supplier_email" placeholder="Email">
            <input type="text" name="supplier_address" placeholder="Address">
            <button type="submit" name="add_supplier">Add Supplier</button>
        </form>
    </details>

    <h3>Add Item</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <select name="medicine_id" required>
            <option value="">Select Medicine</option>
            <?php foreach ($medicines as $m): ?>
                <option value="<?= sanitize_output($m['id']) ?>"><?= sanitize_output($m['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="batch_number" placeholder="Batch Number" required>
        <input type="date" name="expiry_date" required>
        <input type="number" name="quantity" placeholder="Quantity" required>
        <input type="number" name="free_quantity" placeholder="Free Qty" value="0">
        <input type="number" step="0.01" name="purchase_price" placeholder="Purchase Price" required>
        <input type="number" step="0.01" name="sale_price" placeholder="Sale Price" required>
        <button type="submit" name="add_item">Add Item</button>
    </form>

    <h3>Purchase Cart</h3>
    <table border="1" cellpadding="6">
        <tr><th>Medicine</th><th>Batch</th><th>Expiry</th><th>Qty</th><th>Free</th><th>Purchase Price</th><th>Line Total</th><th></th></tr>
        <?php foreach ($cart as $item): ?>
        <tr>
            <td><?= sanitize_output($item['name']) ?></td>
            <td><?= sanitize_output($item['batch_number']) ?></td>
            <td><?= sanitize_output($item['expiry_date']) ?></td>
            <td><?= (int) $item['quantity'] ?></td>
            <td><?= (int) $item['free_quantity'] ?></td>
            <td><?= number_format($item['purchase_price'], 2) ?></td>
            <td><?= number_format($item['quantity'] * $item['purchase_price'], 2) ?></td>
            <td>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="line_id" value="<?= sanitize_output($item['line_id']) ?>">
                    <button type="submit" name="remove_item">Remove</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($cart)): ?><tr><td colspan="8">No items added yet.</td></tr><?php endif; ?>
    </table>
    <p>Subtotal: <?= number_format($cartSubtotal, 2) ?> <?= sanitize_output($config['currency']) ?></p>

    <h3>Finalize Purchase</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <label>Supplier:
            <select name="supplier_id" required>
                <option value="">Select Supplier</option>
                <?php foreach ($suppliers as $s): ?>
                    <option value="<?= sanitize_output($s['id']) ?>"><?= sanitize_output($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label><br><br>
        <label>Discount: <input type="number" step="0.01" name="discount" value="0"></label>
        <label>Tax %: <input type="number" step="0.01" name="tax_percent" value="0"></label><br><br>
        <label>Paid Amount (leave blank to mark fully paid):
            <input type="number" step="0.01" name="paid_amount">
        </label><br><br>
        <button type="submit" name="complete_purchase">Save Purchase</button>
    </form>
</body>
</html>
