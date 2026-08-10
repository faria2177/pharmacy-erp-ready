<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (($_SESSION['user_role'] ?? '') !== 'Owner') {
    die('Access Denied — only the Owner can manage users.');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_user'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $name = sanitize_input($_POST['name'] ?? '');
    $username = sanitize_input($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');
    $role = sanitize_input($_POST['role'] ?? '');

    $existing = $db->read('users')['records'] ?? [];
    $usernameTaken = false;
    foreach ($existing as $u) {
        if (strcasecmp($u['username'] ?? '', $username) === 0) { $usernameTaken = true; break; }
    }

    if (strlen($username) < 3) {
        $error = 'Username must be at least 3 characters.';
    } elseif ($usernameTaken) {
        $error = 'That username is already taken.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif (!in_array($role, ['Manager', 'Sales'], true)) {
        $error = 'Please select a valid role.';
    } else {
        $db->insert('users', [
            'name' => $name ?: $username,
            'username' => $username,
            'password' => hash_password($password),
            'role' => $role,
            'status' => 'active',
        ]);
        log_audit($db, 'user_created', "Created user '{$username}' with role {$role}");
        header('Location: index.php');
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $userId = sanitize_input($_POST['user_id'] ?? '');
    $target = $db->findById('users', $userId);
    if ($target && $target['role'] !== 'Owner') {
        $newStatus = ($target['status'] ?? 'active') === 'active' ? 'inactive' : 'active';
        $db->update('users', $userId, ['status' => $newStatus]);
        log_audit($db, 'user_status_changed', "User '{$target['username']}' set to {$newStatus}");
    }
}

$users = $db->read('users')['records'] ?? [];
usort($users, fn($a, $b) => strcmp($a['username'] ?? '', $b['username'] ?? ''));
?>
<!DOCTYPE html>
<html>
<head><title>User Management</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>User Management</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <h3>Add Employee</h3>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="text" name="name" placeholder="Full Name">
        <input type="text" name="username" placeholder="Username" required minlength="3">
        <input type="password" name="password" placeholder="Password (min 8 chars)" required minlength="8">
        <select name="role" required>
            <option value="">Role</option>
            <option value="Manager">Manager</option>
            <option value="Sales">Sales Employee</option>
        </select>
        <button type="submit" name="add_user">Add User</button>
    </form>

    <h3>Users</h3>
    <table border="1" cellpadding="6">
        <tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Action</th></tr>
        <?php foreach ($users as $u): ?>
        <tr>
            <td><?= sanitize_output($u['name']) ?></td>
            <td><?= sanitize_output($u['username']) ?></td>
            <td><?= sanitize_output($u['role']) ?></td>
            <td><?= sanitize_output($u['status'] ?? 'active') ?></td>
            <td>
                <?php if (($u['role'] ?? '') !== 'Owner'): ?>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                    <input type="hidden" name="user_id" value="<?= sanitize_output($u['id']) ?>">
                    <button type="submit" name="toggle_status">
                        <?= ($u['status'] ?? 'active') === 'active' ? 'Deactivate' : 'Activate' ?>
                    </button>
                </form>
                <?php else: ?>
                    —
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
</body>
</html>
