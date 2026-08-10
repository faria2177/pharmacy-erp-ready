<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('suppliers')) {
    die('Access Denied');
}

$id = sanitize_input($_GET['id'] ?? $_POST['id'] ?? '');
$supplier = $db->findById('suppliers', $id);
if (!$supplier) {
    die('Supplier not found.');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $name = sanitize_input($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Name is required.';
    } else {
        $db->update('suppliers', $id, [
            'name'    => $name,
            'company' => sanitize_input($_POST['company'] ?? ''),
            'mobile'  => sanitize_input($_POST['mobile'] ?? ''),
            'address' => sanitize_input($_POST['address'] ?? ''),
            'email'   => sanitize_input($_POST['email'] ?? ''),
        ]);
        header('Location: view.php?id=' . urlencode($id));
        exit();
    }
}
?>
<!DOCTYPE html>
<html>
<head><title>Edit Supplier</title></head>
<body>
    <a href="index.php">&larr; Suppliers</a>
    <h2>Edit Supplier</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="hidden" name="id" value="<?= sanitize_output($id) ?>">
        <input type="text" name="name" value="<?= sanitize_output($supplier['name']) ?>" required><br><br>
        <input type="text" name="company" value="<?= sanitize_output($supplier['company'] ?? '') ?>" placeholder="Company"><br><br>
        <input type="text" name="mobile" value="<?= sanitize_output($supplier['mobile'] ?? '') ?>" placeholder="Mobile"><br><br>
        <input type="email" name="email" value="<?= sanitize_output($supplier['email'] ?? '') ?>" placeholder="Email"><br><br>
        <input type="text" name="address" value="<?= sanitize_output($supplier['address'] ?? '') ?>" placeholder="Address"><br><br>
        <button type="submit" name="save">Save</button>
    </form>
</body>
</html>
