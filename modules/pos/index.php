<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../stock/functions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('pos')) {
    die('Access Denied');
}

if (!isset($_SESSION['pos_cart'])) $_SESSION['pos_cart'] = [];
$error = '';

// -----------------------------------------------------------------
// Add item to cart
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_item'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $medicineId = sanitize_input($_POST['medicine_id'] ?? '');
    $qty = max(1, intval($_POST['qty'] ?? 1));

    $medicine = $db->findById('medicines', $medicineId);
    if (!$medicine) {
        $error = 'Medicine not found.';
    } else {
        $available = get_medicine_stock($db, $medicineId);
        $currentInCart = $_SESSION['pos_cart'][$medicineId]['qty'] ?? 0;

        if ($currentInCart + $qty > $available) {
            $error = 'Only ' . $available . ' in stock for ' . $medicine['name'] . '.';
        } else {
            $batches = get_batches_for_medicine($db, $medicineId, false);
            $price = $batches[0]['sale_price'] ?? 0;

            if (isset($_SESSION['pos_cart'][$medicineId])) {
                $_SESSION['pos_cart'][$medicineId]['qty'] += $qty;
            } else {
                $_SESSION['pos_cart'][$medicineId] = [
                    'medicine_id' => $medicineId,
                    'name' => $medicine['name'],
                    'unit' => $medicine['unit'] ?? '',
                    'price' => $price,
                    'qty' => $qty,
                ];
            }
        }
    }
}

// -----------------------------------------------------------------
// Update quantity / remove item
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_qty'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $medicineId = sanitize_input($_POST['medicine_id'] ?? '');
    $qty = intval($_POST['qty'] ?? 0);

    if (isset($_SESSION['pos_cart'][$medicineId])) {
        if ($qty <= 0) {
            unset($_SESSION['pos_cart'][$medicineId]);
        } else {
            $available = get_medicine_stock($db, $medicineId);
            $_SESSION['pos_cart'][$medicineId]['qty'] = min($qty, $available);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_item'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    unset($_SESSION['pos_cart'][sanitize_input($_POST['medicine_id'] ?? '')]);
}

// -----------------------------------------------------------------
// Complete sale
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_sale'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $cart = $_SESSION['pos_cart'];
    if (empty($cart)) {
        $error = 'Cart is empty.';
    } else {
        $customerId    = sanitize_input($_POST['customer_id'] ?? '');
        $discount      = max(0, floatval($_POST['discount'] ?? 0));
        $taxPercent    = max(0, floatval($_POST['tax_percent'] ?? 0));
        $paymentMethod = sanitize_input($_POST['payment_method'] ?? 'cash');
        $paidInput     = $_POST['paid_amount'] ?? null;

        $subtotal = 0;
        foreach ($cart as $item) $subtotal += $item['qty'] * $item['price'];
        $taxable = max(0, $subtotal - $discount);
        $tax = round($taxable * $taxPercent / 100, 2);
        $total = round($taxable + $tax, 2);

        if ($paymentMethod === 'due') {
            $paid = 0;
        } elseif ($paidInput !== null && $paidInput !== '') {
            $paid = max(0, floatval($paidInput));
        } else {
            $paid = $total; // cash/card/mobile banking default to fully paid
        }
        $due = max(0, round($total - $paid, 2));

        if ($due > 0 && $customerId === '') {
            $error = 'A customer must be selected for due/partial payment sales.';
        } else {
            // Re-check stock is still available right now (it may have changed
            // since items were added to the cart) BEFORE deducting anything.
            $shortages = [];
            foreach ($cart as $item) {
                $available = get_medicine_stock($db, $item['medicine_id']);
                if ($item['qty'] > $available) {
                    $shortages[] = $item['name'] . ' (need ' . $item['qty'] . ', have ' . $available . ')';
                }
            }

            if (!empty($shortages)) {
                $error = 'Stock changed, not enough for: ' . implode(', ', $shortages);
            } else {
                // Deduct FEFO stock for every line item. If any single item
                // fails partway through, roll back everything deducted so far
                // so the sale never leaves stock in a half-deducted state.
                $deductedSoFar = []; // medicine_id => [batch_id => qty]
                $saleItems = [];
                $stockError = null;

                foreach ($cart as $item) {
                    try {
                        $taken = deduct_stock_fefo($db, $item['medicine_id'], $item['qty']);
                        $deductedSoFar[$item['medicine_id']] = $taken;
                        $saleItems[] = [
                            'medicine_id' => $item['medicine_id'],
                            'name' => $item['name'],
                            'unit' => $item['unit'],
                            'qty' => $item['qty'],
                            'price' => $item['price'],
                            'line_total' => round($item['qty'] * $item['price'], 2),
                            'batches_taken' => $taken,
                        ];
                    } catch (Exception $e) {
                        $stockError = $item['name'] . ': ' . $e->getMessage();
                        break;
                    }
                }

                if ($stockError) {
                    foreach ($deductedSoFar as $taken) {
                        restock_batches($db, $taken);
                    }
                    $error = 'Sale cancelled — ' . $stockError;
                } else {
                    $invoiceNumber = 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));

                    $saleId = $db->insert('sales', [
                        'invoice_number' => $invoiceNumber,
                        'customer_id' => $customerId ?: null,
                        'items' => $saleItems,
                        'subtotal' => $subtotal,
                        'discount' => $discount,
                        'tax' => $tax,
                        'total' => $total,
                        'paid' => $paid,
                        'due' => $due,
                        'payment_method' => $paymentMethod,
                        'status' => 'completed',
                    ]);

                    if ($due > 0 && $customerId !== '') {
                        $customer = $db->findById('customers', $customerId);
                        $newDue = ($customer['total_due'] ?? 0) + $due;
                        $db->update('customers', $customerId, ['total_due' => $newDue]);
                    }

                    unset($_SESSION['pos_cart']);
                    log_audit($db, 'sale_created', "Sale {$invoiceNumber} recorded, total {$total}");
                    header('Location: invoice.php?sale_id=' . urlencode($saleId));
                    exit();
                }
            }
        }
    }
}

$cart = $_SESSION['pos_cart'];
$cartSubtotal = 0;
foreach ($cart as $item) $cartSubtotal += $item['qty'] * $item['price'];

$customers = array_filter($db->read('customers')['records'] ?? [], fn($c) => ($c['status'] ?? 'active') !== 'deleted');
?>
<!DOCTYPE html>
<html>
<head>
    <title>POS</title>
    <meta name="csrf-token" content="<?= generate_csrf_token() ?>">
</head>
<body>
    <h2>Point of Sale</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>

    <h3>Search Medicine</h3>
    <input type="text" id="medicine-search" placeholder="Search by name or scan barcode" autofocus>
    <button type="button" id="camera-scan-btn">📷 Scan with Camera</button>
    <div id="camera-scan-container" style="display:none">
        <video id="camera-scan-video" style="width:100%;max-width:400px" playsinline></video>
        <button type="button" id="camera-scan-stop">Stop Camera</button>
        <p id="camera-scan-status"></p>
    </div>
    <ul id="search-results"></ul>

    <h3>Cart</h3>
    <table border="1" cellpadding="6">
        <tr><th>Medicine</th><th>Price</th><th>Qty</th><th>Line Total</th><th></th></tr>
        <?php foreach ($cart as $item): ?>
        <tr>
            <td><?= sanitize_output($item['name']) ?></td>
            <td><?= number_format($item['price'], 2) ?></td>
            <td>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="medicine_id" value="<?= sanitize_output($item['medicine_id']) ?>">
                    <input type="hidden" name="update_qty" value="1">
                    <input type="number" name="qty" value="<?= (int) $item['qty'] ?>" min="0" style="width:60px"
                           onchange="this.form.submit()">
                </form>
            </td>
            <td><?= number_format($item['qty'] * $item['price'], 2) ?></td>
            <td>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="medicine_id" value="<?= sanitize_output($item['medicine_id']) ?>">
                    <button type="submit" name="remove_item">Remove</button>
                </form>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($cart)): ?><tr><td colspan="5">Cart is empty.</td></tr><?php endif; ?>
    </table>

    <p>Subtotal: <?= number_format($cartSubtotal, 2) ?> <?= sanitize_output($config['currency']) ?></p>

    <h3>Checkout</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">

        <label>Customer:
            <select name="customer_id">
                <option value="">Walk-in Customer</option>
                <?php foreach ($customers as $c): ?>
                    <option value="<?= sanitize_output($c['id']) ?>"><?= sanitize_output($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label><br><br>

        <label>Discount: <input type="number" step="0.01" name="discount" value="0"></label>
        <label>Tax %: <input type="number" step="0.01" name="tax_percent" value="0"></label><br><br>

        <label>Payment Method:
            <select name="payment_method">
                <option value="cash">Cash</option>
                <option value="card">Card</option>
                <option value="mobile_banking">Mobile Banking</option>
                <option value="due">Due (Credit)</option>
                <option value="mixed">Mixed (partial payment)</option>
            </select>
        </label><br><br>

        <label>Paid Amount (leave blank to auto-fill full total for cash/card):
            <input type="number" step="0.01" name="paid_amount">
        </label><br><br>

        <button type="submit" name="complete_sale">Complete Sale</button>
    </form>

    <script src="/assets/js/pos.js"></script>
</body>
</html>
