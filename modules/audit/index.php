<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (($_SESSION['user_role'] ?? '') !== 'Owner') {
    die('Access Denied — audit logs are only visible to the Owner.');
}

$startDate = sanitize_input($_GET['start_date'] ?? date('Y-m-d', strtotime('-7 days')));
$endDate = sanitize_input($_GET['end_date'] ?? date('Y-m-d'));
$actionFilter = sanitize_input($_GET['action'] ?? '');

$logs = $db->read('audit_logs')['records'] ?? [];
$logs = array_values(array_filter($logs, function ($l) use ($startDate, $endDate, $actionFilter) {
    $d = substr($l['created_at'] ?? '', 0, 10);
    if ($d === '' || $d < $startDate || $d > $endDate) return false;
    if ($actionFilter !== '' && ($l['action'] ?? '') !== $actionFilter) return false;
    return true;
}));
usort($logs, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
$logs = array_slice($logs, 0, 200);

$actionTypes = array_unique(array_column($db->read('audit_logs')['records'] ?? [], 'action'));
sort($actionTypes);
?>
<!DOCTYPE html>
<html>
<head><title>Audit Log</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Audit Log</h2>

    <form method="GET">
        <input type="date" name="start_date" value="<?= sanitize_output($startDate) ?>">
        <input type="date" name="end_date" value="<?= sanitize_output($endDate) ?>">
        <select name="action">
            <option value="">All Actions</option>
            <?php foreach ($actionTypes as $a): ?>
                <option value="<?= sanitize_output($a) ?>" <?= $a === $actionFilter ? 'selected' : '' ?>><?= sanitize_output($a) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Filter</button>
    </form>

    <p>Showing latest <?= count($logs) ?> entries (max 200).</p>

    <table border="1" cellpadding="6">
        <tr><th>Date/Time</th><th>User</th><th>Action</th><th>Description</th><th>IP</th></tr>
        <?php foreach ($logs as $l): ?>
        <tr>
            <td><?= sanitize_output($l['created_at'] ?? '') ?></td>
            <td><?= sanitize_output($l['user'] ?? '') ?></td>
            <td><?= sanitize_output($l['action'] ?? '') ?></td>
            <td><?= sanitize_output($l['description'] ?? '') ?></td>
            <td><?= sanitize_output($l['ip'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($logs)): ?><tr><td colspan="5">No log entries in this range.</td></tr><?php endif; ?>
    </table>
</body>
</html>
