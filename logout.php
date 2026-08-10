<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/modules/audit/functions.php';

if (isset($_SESSION['user_name'])) {
    log_audit($db, 'logout', "User '{$_SESSION['user_name']}' logged out");
}

$_SESSION = [];
session_destroy();
header('Location: /auth/login.php');
exit();
