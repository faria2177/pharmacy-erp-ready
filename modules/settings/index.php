<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (($_SESSION['user_role'] ?? '') !== 'Owner') {
    die('Access Denied — only the Owner account can change settings.');
}

$error = '';
$success = '';

$settingsTable = $db->read('settings');
$settings = $settingsTable['records'][0] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $updated = [
        'pharmacy_name'            => sanitize_input($_POST['pharmacy_name'] ?? ''),
        'address'                  => sanitize_input($_POST['address'] ?? ''),
        'phone'                    => sanitize_input($_POST['phone'] ?? ''),
        'email'                    => sanitize_input($_POST['email'] ?? ''),
        'invoice_footer'           => sanitize_input($_POST['invoice_footer'] ?? ''),
        'currency'                 => sanitize_input($_POST['currency'] ?? '৳'),
        'default_tax_percent'      => floatval($_POST['default_tax_percent'] ?? 0),
        'default_discount'         => floatval($_POST['default_discount'] ?? 0),
        'expiry_alert_days'        => intval($_POST['expiry_alert_days'] ?? 30),
        'low_stock_threshold'      => intval($_POST['low_stock_threshold'] ?? 10),
        'backup_retention_daily'   => intval($_POST['backup_retention_daily'] ?? 7),
        'backup_retention_weekly'  => intval($_POST['backup_retention_weekly'] ?? 4),
        'backup_retention_monthly' => intval($_POST['backup_retention_monthly'] ?? 12),
    ];

    if ($settings) {
        $db->update('settings', $settings['id'], $updated);
    } else {
        $db->insert('settings', $updated);
    }

    $success = 'Settings saved.';
    $settingsTable = $db->pullFromDrive('settings');
    $settings = $settingsTable['records'][0] ?? $updated;
}

$settings = $settings ?: [];
?>
<!DOCTYPE html>
<html>
<head><title>Settings</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Settings</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">

        <fieldset>
            <legend>Pharmacy Info</legend>
            <label>Pharmacy Name<br><input type="text" name="pharmacy_name" value="<?= sanitize_output($settings['pharmacy_name'] ?? '') ?>"></label><br><br>
            <label>Address<br><input type="text" name="address" value="<?= sanitize_output($settings['address'] ?? '') ?>"></label><br><br>
            <label>Phone<br><input type="text" name="phone" value="<?= sanitize_output($settings['phone'] ?? '') ?>"></label><br><br>
            <label>Email<br><input type="email" name="email" value="<?= sanitize_output($settings['email'] ?? '') ?>"></label><br><br>
            <label>Invoice Footer<br><textarea name="invoice_footer"><?= sanitize_output($settings['invoice_footer'] ?? '') ?></textarea></label>
        </fieldset>

        <fieldset>
            <legend>Sales Defaults</legend>
            <label>Currency Symbol<br><input type="text" name="currency" value="<?= sanitize_output($settings['currency'] ?? $config['currency']) ?>"></label><br><br>
            <label>Default Tax %<br><input type="number" step="0.01" name="default_tax_percent" value="<?= sanitize_output($settings['default_tax_percent'] ?? 0) ?>"></label><br><br>
            <label>Default Discount<br><input type="number" step="0.01" name="default_discount" value="<?= sanitize_output($settings['default_discount'] ?? 0) ?>"></label>
        </fieldset>

        <fieldset>
            <legend>Alerts</legend>
            <label>Expiry Alert Days<br><input type="number" name="expiry_alert_days" value="<?= sanitize_output($settings['expiry_alert_days'] ?? $config['expiry_alert_days']) ?>"></label><br><br>
            <label>Low Stock Threshold<br><input type="number" name="low_stock_threshold" value="<?= sanitize_output($settings['low_stock_threshold'] ?? $config['low_stock_threshold']) ?>"></label>
        </fieldset>

        <fieldset>
            <legend>Backup Retention</legend>
            <label>Keep Daily Backups<br><input type="number" name="backup_retention_daily" value="<?= sanitize_output($settings['backup_retention_daily'] ?? 7) ?>"></label><br><br>
            <label>Keep Weekly Backups<br><input type="number" name="backup_retention_weekly" value="<?= sanitize_output($settings['backup_retention_weekly'] ?? 4) ?>"></label><br><br>
            <label>Keep Monthly Backups<br><input type="number" name="backup_retention_monthly" value="<?= sanitize_output($settings['backup_retention_monthly'] ?? 12) ?>"></label>
        </fieldset>

        <br><button type="submit" name="save">Save Settings</button>
    </form>
</body>
</html>
