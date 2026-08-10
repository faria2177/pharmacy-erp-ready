<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('suppliers')) {
    die('Access Denied');
}

$id = sanitize_input($_GET['id'] ?? '');
$supplier = $db->findById('suppliers', $id);
if (!$supplier) {
    die('Supplier not found.');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['make_payment'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $method = sanitize_input($_POST['method'] ?? 'cash');
    $note = sanitize_input($_POST['note'] ?? '');
    $currentDue = $supplier['total_due'] ?? 0;

    if ($amount <= 0) {
        $error = 'Enter an amount greater than 0.';
    } elseif ($amount > $currentDue) {
        $error = 'Payment cannot exceed current due (' . number_format($currentDue, 2) . ').';
    } else {
        $db->insert('payments', [
            'type' => 'supplier_payment',
            'party_id' => $id,
            'amount' => $amount,
            'method' => $method,
            'note' => $note,
        ]);
        $db->update('suppliers', $id, ['total_due' => round($currentDue - $amount, 2)]);
        log_audit($db, 'payment_made', "Paid {$amount} to supplier '{$supplier['name']}'");
        $success = 'Payment of ' . number_format($amount, 2) . ' recorded.';
        $supplier = $db->findById('suppliers', $id); // refresh
    }
}

$purchases = array_values(array_filter($db->read('purchases')['records'] ?? [], fn($p) => ($p['supplier_id'] ?? '') === $id));
usort($purchases, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

$payments = array_values(array_filter($db->read('payments')['records'] ?? [],
    fn($p) => ($p['type'] ?? '') === 'supplier_payment' && ($p['party_id'] ?? '') === $id));
usort($payments, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

$totalPurchase = array_sum(array_column($purchases, 'total'));
$totalPaidAtPurchase = array_sum(array_column($purchases, 'paid'));
$totalDuePayments = array_sum(array_column($payments, 'amount'));
?>
<!DOCTYPE html>
<html>
<head><title>Supplier — <?= sanitize_output($supplier['name']) ?></title></head>
<body>
    <a href="index.php">&larr; Suppliers</a>
    <h2><?= sanitize_output($supplier['name']) ?></h2>
    <p>
        Company: <?= sanitize_output($supplier['company'] ?? '') ?> |
        Mobile: <?= sanitize_output($supplier['mobile'] ?? '') ?> |
        Email: <?= sanitize_output($supplier['email'] ?? '') ?>
        | <a href="edit.php?id=<?= urlencode($id) ?>">Edit</a>
    </p>

    <p>
        Total Purchase: <b><?= number_format($totalPurchase, 2) ?></b> |
        Total Paid: <b><?= number_format($totalPaidAtPurchase + $totalDuePayments, 2) ?></b> |
        Current Due: <b style="color:<?= ($supplier['total_due'] ?? 0) > 0 ? '#c0392b' : 'inherit' ?>"><?= number_format($supplier['total_due'] ?? 0, 2) ?></b>
    </p>

    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <?php if (($supplier['total_due'] ?? 0) > 0): ?>
    <h3>Make Payment</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="number" step="0.01" name="amount" placeholder="Amount" max="<?= (float) $supplier['total_due'] ?>" required>
        <select name="method">
            <option value="cash">Cash</option>
            <option value="card">Card</option>
            <option value="mobile_banking">Mobile Banking</option>
        </select>
        <input type="text" name="note" placeholder="Note (optional)">
        <button type="submit" name="make_payment">Record Payment</button>
    </form>
    <?php endif; ?>

    <h3>Purchase History</h3>
    <table border="1" cellpadding="6">
        <tr><th>Invoice</th><th>Date</th><th>Total</th><th>Paid</th><th>Due</th></tr>
        <?php foreach ($purchases as $p): ?>
        <tr>
            <td><a href="/modules/purchases/view.php?purchase_id=<?= urlencode($p['id']) ?>"><?= sanitize_output($p['invoice_number']) ?></a></td>
            <td><?= sanitize_output($p['purchase_date']) ?></td>
            <td><?= number_format($p['total'], 2) ?></td>
            <td><?= number_format($p['paid'], 2) ?></td>
            <td><?= number_format($p['due'], 2) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($purchases)): ?><tr><td colspan="5">No purchases yet.</td></tr><?php endif; ?>
    </table>

    <h3>Due Payment History</h3>
    <table border="1" cellpadding="6">
        <tr><th>Date</th><th>Amount</th><th>Method</th><th>Note</th></tr>
        <?php foreach ($payments as $p): ?>
        <tr>
            <td><?= sanitize_output($p['created_at']) ?></td>
            <td><?= number_format($p['amount'], 2) ?></td>
            <td><?= sanitize_output($p['method']) ?></td>
            <td><?= sanitize_output($p['note'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($payments)): ?><tr><td colspan="4">No due payments recorded.</td></tr><?php endif; ?>
    </table>
</body>
</html>
