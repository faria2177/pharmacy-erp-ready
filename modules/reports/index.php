<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('reports')) {
    die('Access Denied');
}
?>
<!DOCTYPE html>
<html>
<head><title>Reports</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Reports</h2>
    <ul>
        <li><a href="sales.php">Sales Report</a> — daily/weekly/monthly/custom range, CSV export</li>
        <li><a href="stock.php">Stock Report</a> — current stock, low stock, expired, near expiry</li>
        <li><a href="due.php">Due Report</a> — customer due, supplier due</li>
    </ul>
</body>
</html>
