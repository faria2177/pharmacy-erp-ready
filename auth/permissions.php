<?php
 $roles = [
    'Owner' => ['*'],
    'Manager' => ['pos', 'medicines', 'purchases', 'customers', 'suppliers', 'reports', 'expenses', 'stock'],
    'Sales' => ['pos', 'customers', 'medicines_view']
];

function has_permission($module) {
    global $roles;
    if (!isset($_SESSION['user_role'])) return false;
    $permissions = $roles[$_SESSION['user_role']] ?? [];
    return in_array('*', $permissions) || in_array($module, $permissions);
}

function check_auth() {
    if (!isset($_SESSION['user_id'])) {
        header('Location: /auth/login.php');
        exit();
    }
}