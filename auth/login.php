<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/../modules/audit/functions.php';

if (isset($_SESSION['user_id'])) { header('Location: /dashboard.php'); exit(); }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $username = sanitize_input($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $lockedForSeconds = is_login_locked($username);
    if ($lockedForSeconds !== false) {
        $error = 'Too many failed attempts. Try again in ' . ceil($lockedForSeconds / 60) . ' minute(s).';
    } else {
        $users = $db->read('users')['records'];
        $matchedUser = null;
        foreach ($users as $user) {
            if (strcasecmp($user['username'] ?? '', $username) === 0 && ($user['status'] ?? '') === 'active') {
                $matchedUser = $user;
                break;
            }
        }

        if ($matchedUser && verify_password($password, $matchedUser['password'])) {
            clear_login_attempts($username);
            session_regenerate_id(true); // prevent session fixation on login
            $_SESSION['user_id']   = $matchedUser['id'];
            $_SESSION['user_name'] = $matchedUser['name'];
            $_SESSION['user_role'] = $matchedUser['role'];
            log_audit($db, 'login', "User '{$username}' logged in");
            header('Location: /dashboard.php');
            exit();
        } else {
            record_failed_login($username);
            log_audit($db, 'login_failed', "Failed login attempt for username '{$username}'");
            $error = 'Invalid username or password';
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head><title>Pharmacy Login</title></head>
<body>
    <h2>Pharmacy System Login</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="text" name="username" placeholder="Username" required>
        <br><br>
        <input type="password" name="password" placeholder="Password" required>
        <br><br>
        <button type="submit">Login</button>
    </form>
</body>
</html>
