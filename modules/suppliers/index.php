<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('suppliers')) {
    die('Access Denied');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_supplier'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $name = sanitize_input($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Supplier name is required.';
    } else {
        $db->insert('suppliers', [
            'name'    => $name,
            'company' => sanitize_input($_POST['company'] ?? ''),
            'mobile'  => sanitize_input($_POST['mobile'] ?? ''),
            'address' => sanitize_input($_POST['address'] ?? ''),
            'email'   => sanitize_input($_POST['email'] ?? ''),
            'total_due' => 0,
            'status'  => 'active',
        ]);
        header('Location: index.php');
        exit();
    }
}

$suppliers = array_values(array_filter($db->read('suppliers')['records'] ?? [], fn($s) => ($s['status'] ?? 'active') !== 'deleted'));
usort($suppliers, fn($a, $b) => strcmp($a['name'] ?? '', $b['name'] ?? ''));
?>
<!DOCTYPE html>
<html>
<head><title>Suppliers</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Suppliers</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>

    <h3>Add Supplier</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="text" name="name" placeholder="Name" required>
        <input type="text" name="company" placeholder="Company">
        <input type="text" name="mobile" placeholder="Mobile">
        <input type="email" name="email" placeholder="Email">
        <input type="text" name="address" placeholder="Address">
        <button type="submit" name="add_supplier">Add Supplier</button>
    </form>

    <h3>Supplier List</h3>
    <table border="1" cellpadding="6">
        <tr><th>Name</th><th>Company</th><th>Mobile</th><th>Total Due</th><th>Action</th></tr>
        <?php foreach ($suppliers as $s): ?>
        <tr style="<?= ($s['total_due'] ?? 0) > 0 ? 'background:#fff3cd' : '' ?>">
            <td><?= sanitize_output($s['name']) ?></td>
            <td><?= sanitize_output($s['company'] ?? '') ?></td>
            <td><?= sanitize_output($s['mobile'] ?? '') ?></td>
            <td><?= number_format($s['total_due'] ?? 0, 2) ?></td>
            <td>
                <a href="view.php?id=<?= urlencode($s['id']) ?>">View</a> |
                <a href="edit.php?id=<?= urlencode($s['id']) ?>">Edit</a>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($suppliers)): ?><tr><td colspan="5">No suppliers yet.</td></tr><?php endif; ?>
    </table>
</body>
</html>
