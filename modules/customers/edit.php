<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('customers')) {
    die('Access Denied');
}

$id = sanitize_input($_GET['id'] ?? $_POST['id'] ?? '');
$customer = $db->findById('customers', $id);
if (!$customer) {
    die('Customer not found.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $name = sanitize_input($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Name is required.';
    } else {
        $db->update('customers', $id, [
            'name'    => $name,
            'mobile'  => sanitize_input($_POST['mobile'] ?? ''),
            'address' => sanitize_input($_POST['address'] ?? ''),
            'email'   => sanitize_input($_POST['email'] ?? ''),
        ]);
        header('Location: view.php?id=' . urlencode($id));
        exit();
    }
    $customer = array_merge($customer, ['name' => $name]);
}
?>
<!DOCTYPE html>
<html>
<head><title>Edit Customer</title></head>
<body>
    <a href="index.php">&larr; Customers</a>
    <h2>Edit Customer</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="hidden" name="id" value="<?= sanitize_output($id) ?>">
        <input type="text" name="name" value="<?= sanitize_output($customer['name']) ?>" required><br><br>
        <input type="text" name="mobile" value="<?= sanitize_output($customer['mobile'] ?? '') ?>" placeholder="Mobile"><br><br>
        <input type="email" name="email" value="<?= sanitize_output($customer['email'] ?? '') ?>" placeholder="Email"><br><br>
        <input type="text" name="address" value="<?= sanitize_output($customer['address'] ?? '') ?>" placeholder="Address"><br><br>
        <button type="submit" name="save">Save</button>
    </form>
</body>
</html>
