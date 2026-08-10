<?php
require_once __DIR__ . '/config/config.php';

if (file_exists(STORAGE_PATH . 'install.lock')) {
    die("System already installed. Delete 'storage/install.lock' to reinstall.");
}

if (isset($_GET['code'])) {
    $gDrive->authenticate($_GET['code']);
    header('Location: install.php');
    exit();
}

if (!$gDrive->isAuthenticated()) {
    echo "<h2>Step 1: Connect Google Drive</h2>";
    echo "<a href='" . $gDrive->getAuthUrl() . "'>Authenticate with Google</a>";
    exit();
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['setup'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $ownerName = sanitize_input($_POST['owner_name'] ?? '');
    $username  = sanitize_input($_POST['username'] ?? '');
    $password  = (string) ($_POST['password'] ?? '');
    $confirm   = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($username) < 3) {
        $error = 'Username must be at least 3 characters.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        // Setting up the admin account here is what the user chooses — no
        // more hardcoded default admin/admin123, which was printed in plain
        // text on screen and would be a serious risk left in production.
        $gDrive->setupDrive();

        $admin = [
            'name' => $ownerName !== '' ? $ownerName : 'Owner',
            'username' => $username,
            'password' => hash_password($password),
            'role' => 'Owner',
            'status' => 'active',
        ];
        $db->insert('users', $admin);

        file_put_contents(STORAGE_PATH . 'install.lock', 'Installed: ' . date('Y-m-d H:i:s'));
        echo "<h2>Setup Complete!</h2><p>Log in with the username and password you just created.</p><a href='/auth/login.php'>Go to Login</a>";
        exit();
    }
}
?>
<h2>Step 2: Create Owner Account</h2>
<?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
    <input type="text" name="owner_name" placeholder="Your Name" required>
    <br><br>
    <input type="text" name="username" placeholder="Choose a username" required>
    <br><br>
    <input type="password" name="password" placeholder="Choose a password (min 8 characters)" required>
    <br><br>
    <input type="password" name="confirm_password" placeholder="Confirm password" required>
    <br><br>
    <button type="submit" name="setup">Create Drive Folders &amp; Admin User</button>
</form>
