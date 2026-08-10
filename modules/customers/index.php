<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('customers')) {
    die('Access Denied');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_customer'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $name = sanitize_input($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Customer name is required.';
    } else {
        $db->insert('customers', [
            'name'    => $name,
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

$customers = array_values(array_filter($db->read('customers')['records'] ?? [], fn($c) => ($c['status'] ?? 'active') !== 'deleted'));
usort($customers, fn($a, $b) => strcmp($a['name'] ?? '', $b['name'] ?? ''));
?>
<!DOCTYPE html>
<html>
<head><title>Customers</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Customers</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>

    <h3>Add Customer</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="text" name="name" placeholder="Name" required>
        <input type="text" name="mobile" placeholder="Mobile">
        <input type="email" name="email" placeholder="Email">
        <input type="text" name="address" placeholder="Address">
        <button type="submit" name="add_customer">Add Customer</button>
    </form>

    <h3>Customer List</h3>
    <table border="1" cellpadding="6">
        <tr><th>Name</th><th>Mobile</th><th>Total Due</th><th>Action</th></tr>
        <?php foreach ($customers as $c): ?>
        <tr style="<?= ($c['total_due'] ?? 0) > 0 ? 'background:#fff3cd' : '' ?>">
            <td><?= sanitize_output($c['name']) ?></td>
            <td><?= sanitize_output($c['mobile'] ?? '') ?></td>
            <td><?= number_format($c['total_due'] ?? 0, 2) ?></td>
            <td>
                <a href="view.php?id=<?= urlencode($c['id']) ?>">View</a> |
                <a href="edit.php?id=<?= urlencode($c['id']) ?>">Edit</a>
            </td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($customers)): ?><tr><td colspan="4">No customers yet.</td></tr><?php endif; ?>
    </table>
</body>
</html>
