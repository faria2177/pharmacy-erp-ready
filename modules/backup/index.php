<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/functions.php';

check_auth();
// Only the Owner should be able to restore data — this is the single most
// destructive action in the whole system.
if (!has_permission('backup') && ($_SESSION['user_role'] ?? '') !== 'Owner') {
    die('Access Denied');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['backup_now'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    try {
        $result = create_backup($db, $gDrive, 'manual');
        $success = 'Backup created: ' . $result['name'];
    } catch (Exception $e) {
        $error = 'Backup failed: ' . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    if (($_SESSION['user_role'] ?? '') !== 'Owner') {
        $error = 'Only the Owner account can restore a backup.';
    } elseif (($_POST['confirm_text'] ?? '') !== 'RESTORE') {
        $error = 'Please type RESTORE exactly to confirm this action.';
    } else {
        try {
            $result = restore_backup($db, $gDrive, sanitize_input($_POST['file_id'] ?? ''), (string) ($_POST['password'] ?? ''));
            $success = 'Restore complete. Tables restored: ' . implode(', ', $result['restored_tables'])
                . '. A safety backup of your previous data was saved as ' . $result['safety_backup']['name'] . '.';
        } catch (Exception $e) {
            $error = 'Restore failed: ' . $e->getMessage();
        }
    }
}

$retention = get_retention_settings($db);
$dailyBackups = [];
$weeklyBackups = [];
$monthlyBackups = [];
$manualBackups = [];
try {
    $dailyBackups = list_backups($gDrive, 'DAILY');
    $weeklyBackups = list_backups($gDrive, 'WEEKLY');
    $monthlyBackups = list_backups($gDrive, 'MONTHLY');
    $manualBackups = list_backups($gDrive, 'MANUAL');
} catch (Exception $e) {
    $error = $error ?: ('Could not load backup list: ' . $e->getMessage());
}

function render_backup_table($title, $backups) {
    echo '<h3>' . htmlspecialchars($title) . ' (' . count($backups) . ')</h3>';
    echo '<table border="1" cellpadding="6"><tr><th>File</th><th>Created</th><th>Action</th></tr>';
    foreach ($backups as $b) {
        echo '<tr>';
        echo '<td>' . htmlspecialchars($b['name']) . '</td>';
        echo '<td>' . htmlspecialchars($b['createdTime']) . '</td>';
        echo '<td><button type="button" class="restore-btn" data-file-id="' . htmlspecialchars($b['id'])
            . '" data-file-name="' . htmlspecialchars($b['name']) . '">Restore</button></td>';
        echo '</tr>';
    }
    if (empty($backups)) echo '<tr><td colspan="3">No backups yet.</td></tr>';
    echo '</table>';
}
?>
<!DOCTYPE html>
<html>
<head><title>Backup &amp; Restore</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Backup &amp; Restore</h2>

    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <p>
        Retention: keep last <b><?= (int) $retention['DAILY'] ?></b> daily,
        <b><?= (int) $retention['WEEKLY'] ?></b> weekly,
        <b><?= (int) $retention['MONTHLY'] ?></b> monthly backups.
        Older ones are cleaned up automatically. Manual backups are never auto-deleted.
    </p>

    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <button type="submit" name="backup_now">Backup Now</button>
    </form>

    <?php render_backup_table('Daily Backups', $dailyBackups); ?>
    <?php render_backup_table('Weekly Backups', $weeklyBackups); ?>
    <?php render_backup_table('Monthly Backups', $monthlyBackups); ?>
    <?php render_backup_table('Manual Backups', $manualBackups); ?>

    <!-- Restore confirmation dialog -->
    <div id="restore-modal" style="display:none; position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.5);">
        <div style="background:#fff; max-width:420px; margin:80px auto; padding:20px; border-radius:8px;">
            <h3>Confirm Restore</h3>
            <p>You are about to restore: <b id="restore-file-name"></b></p>
            <p style="color:#c0392b">This will overwrite ALL current data. A safety backup of the current
               data is taken automatically first, but this action should not be done lightly.</p>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
                <input type="hidden" name="file_id" id="restore-file-id">
                <label>Backup password:<br>
                    <input type="password" name="password" required style="width:100%">
                </label><br><br>
                <label>Type <b>RESTORE</b> to confirm:<br>
                    <input type="text" name="confirm_text" required style="width:100%">
                </label><br><br>
                <button type="submit" name="restore" style="background:#c0392b;color:#fff">Restore Now</button>
                <button type="button" onclick="document.getElementById('restore-modal').style.display='none'">Cancel</button>
            </form>
        </div>
    </div>

    <script>
        document.querySelectorAll('.restore-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                document.getElementById('restore-file-id').value = btn.dataset.fileId;
                document.getElementById('restore-file-name').textContent = btn.dataset.fileName;
                document.getElementById('restore-modal').style.display = 'block';
            });
        });
    </script>
</body>
</html>
