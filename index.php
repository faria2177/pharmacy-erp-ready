<?php
require_once __DIR__ . '/config/config.php';

// Check if Google Credentials exist
if (!file_exists(STORAGE_PATH . 'credentials.json')) {
    die("Error: Google API credentials.json not found in /storage/ folder. Please download it from Google Cloud Console.");
}

// Check if system is installed
if (!file_exists(STORAGE_PATH . 'install.lock')) {
    header('Location: install.php');
    exit();
}

// If installed and logged in, go to dashboard
if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
} else {
    header('Location: auth/login.php');
}
exit();
?>