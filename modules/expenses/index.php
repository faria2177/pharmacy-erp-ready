<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('expenses')) {
    die('Access Denied');
}

const EXPENSE_CATEGORIES = ['Shop Rent', 'Electricity', 'Salary', 'Transport', 'Internet', 'Maintenance', 'Other'];

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_expense'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $category = sanitize_input($_POST['category'] ?? '');

    if ($amount <= 0) {
        $error = 'Amount must be greater than 0.';
    } elseif (!in_array($category, EXPENSE_CATEGORIES, true)) {
        $error = 'Please select a valid category.';
    } else {
        $db->insert('expenses', [
            'date' => sanitize_input($_POST['date'] ?? date('Y-m-d')),
            'category' => $category,
            'amount' => $amount,
            'description' => sanitize_input($_POST['description'] ?? ''),
        ]);
        log_audit($db, 'expense_added', "Expense added: {$category} — {$amount}");
        header('Location: index.php');
        exit();
    }
}

$startDate = sanitize_input($_GET['start_date'] ?? date('Y-m-01'));
$endDate = sanitize_input($_GET['end_date'] ?? date('Y-m-d'));

$allExpenses = $db->read('expenses')['records'] ?? [];
$expenses = array_values(array_filter($allExpenses, function ($e) use ($startDate, $endDate) {
    $d = $e['date'] ?? '';
    return $d !== '' && $d >= $startDate && $d <= $endDate;
}));
usort($expenses, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));
$total = array_sum(array_column($expenses, 'amount'));
?>
<!DOCTYPE html>
<html>
<head><title>Expenses</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Expenses</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>

    <h3>Add Expense</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="date" name="date" value="<?= date('Y-m-d') ?>">
        <select name="category" required>
            <option value="">Category</option>
            <?php foreach (EXPENSE_CATEGORIES as $cat): ?>
                <option value="<?= sanitize_output($cat) ?>"><?= sanitize_output($cat) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="number" step="0.01" name="amount" placeholder="Amount" required>
        <input type="text" name="description" placeholder="Description">
        <button type="submit" name="add_expense">Add Expense</button>
    </form>

    <h3>Expense List</h3>
    <form method="GET">
        <input type="date" name="start_date" value="<?= sanitize_output($startDate) ?>">
        <input type="date" name="end_date" value="<?= sanitize_output($endDate) ?>">
        <button type="submit">Filter</button>
    </form>
    <p>Total: <b><?= number_format($total, 2) ?></b></p>

    <table border="1" cellpadding="6">
        <tr><th>Date</th><th>Category</th><th>Amount</th><th>Description</th><th>Added By</th></tr>
        <?php foreach ($expenses as $e): ?>
        <tr>
            <td><?= sanitize_output($e['date']) ?></td>
            <td><?= sanitize_output($e['category']) ?></td>
            <td><?= number_format($e['amount'], 2) ?></td>
            <td><?= sanitize_output($e['description'] ?? '') ?></td>
            <td><?= sanitize_output($e['created_by'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($expenses)): ?><tr><td colspan="5">No expenses in this range.</td></tr><?php endif; ?>
    </table>
</body>
</html>
