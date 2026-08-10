<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/auth/permissions.php';
require_once __DIR__ . '/modules/reports/functions.php';

check_auth();
$user = $_SESSION['user_name'] ?? 'User';

$today = date('Y-m-d');
$nearExpiryDays = $config['expiry_alert_days'] ?? 30;

$allSales = $db->read('sales')['records'] ?? [];
$allPurchases = $db->read('purchases')['records'] ?? [];
$allExpenses = $db->read('expenses')['records'] ?? [];
$customers = $db->read('customers')['records'] ?? [];
$suppliers = $db->read('suppliers')['records'] ?? [];
$medicines = array_filter($db->read('medicines')['records'] ?? [], fn($m) => ($m['status'] ?? 'active') !== 'deleted');

$salesToday = filter_by_date_range($allSales, 'created_at', $today, $today);
$purchasesToday = filter_by_date_range($allPurchases, 'purchase_date', $today, $today);
$expensesToday = filter_by_date_range($allExpenses, 'date', $today, $today);

$todaysSales = sum_field($salesToday, 'total');
$todaysPurchase = sum_field($purchasesToday, 'total');
$todaysExpense = sum_field($expensesToday, 'amount');
$todaysProfit = calculate_profit($db, $salesToday)['profit'] - $todaysExpense;

$totalSales = sum_field($allSales, 'total');
$totalPurchase = sum_field($allPurchases, 'total');
$totalStockValue = get_total_stock_value($db);
$totalMedicines = count($medicines);

$lowStock = get_low_stock_medicines($db);
$expiryAlerts = get_expiry_alert_medicines($db, $nearExpiryDays);

$customerDue = sum_field($customers, 'total_due');
$supplierDue = sum_field($suppliers, 'total_due');

$netProfit = calculate_profit($db, $allSales)['profit'] - sum_field($allExpenses, 'amount');

$dailySeries = get_daily_sales_series($allSales, 7);
$topSelling = get_top_selling_medicines($allSales, 5);
?>
<!DOCTYPE html>
<html>
<head>
    <title>Dashboard</title>
    <meta name="csrf-token" content="<?= generate_csrf_token() ?>">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.0/chart.umd.min.js"></script>
    <style>
        body { font-family: sans-serif; margin: 20px; }
        .cards { display: flex; flex-wrap: wrap; gap: 12px; }
        .card { border: 1px solid #ddd; border-radius: 8px; padding: 12px 16px; min-width: 160px; }
        .card .label { font-size: 12px; color: #666; }
        .card .value { font-size: 20px; font-weight: bold; }
        .warn { color: #b8860b; }
        .danger { color: #c0392b; }
        canvas { max-width: 500px; margin-top: 20px; }
    </style>
</head>
<body>
    <h1>Welcome, <?= sanitize_output($user) ?></h1>
    <p>
        Sync status: <span id="sync-status">Not synced yet</span>
        <button id="sync-now-btn" type="button">Sync Now</button>
        | <a href="logout.php">Logout</a>
    </p>

    <nav style="margin:16px 0; padding:12px; background:#f5f5f5; border-radius:8px;">
        <a href="modules/pos/index.php">POS</a> |
        <a href="modules/medicines/index.php">Medicines</a> |
        <a href="modules/purchases/index.php">Purchases</a> |
        <a href="modules/customers/index.php">Customers</a> |
        <a href="modules/suppliers/index.php">Suppliers</a> |
        <a href="modules/expenses/index.php">Expenses</a> |
        <a href="modules/stock/adjustment.php">Stock Adjustment</a> |
        <a href="modules/pos/return.php">Sales Return</a> |
        <a href="modules/purchases/return.php">Purchase Return</a> |
        <a href="modules/reports/index.php">Reports</a> |
        <a href="modules/backup/index.php">Backup &amp; Restore</a>
        <?php if (($_SESSION['user_role'] ?? '') === 'Owner'): ?>
            | <a href="modules/users/index.php">Users</a>
            | <a href="modules/audit/index.php">Audit Log</a>
            | <a href="modules/settings/index.php">Settings</a>
        <?php endif; ?>
    </nav>

    <div class="cards">
        <div class="card"><div class="label">Today's Sales</div><div class="value"><?= number_format($todaysSales, 2) ?></div></div>
        <div class="card"><div class="label">Today's Purchase</div><div class="value"><?= number_format($todaysPurchase, 2) ?></div></div>
        <div class="card"><div class="label">Today's Profit</div><div class="value"><?= number_format($todaysProfit, 2) ?></div></div>
        <div class="card"><div class="label">Today's Expenses</div><div class="value"><?= number_format($todaysExpense, 2) ?></div></div>
        <div class="card"><div class="label">Total Sales (all time)</div><div class="value"><?= number_format($totalSales, 2) ?></div></div>
        <div class="card"><div class="label">Total Purchase (all time)</div><div class="value"><?= number_format($totalPurchase, 2) ?></div></div>
        <div class="card"><div class="label">Total Stock Value</div><div class="value"><?= number_format($totalStockValue, 2) ?></div></div>
        <div class="card"><div class="label">Total Medicines</div><div class="value"><?= $totalMedicines ?></div></div>
        <div class="card"><div class="label">Low Stock</div><div class="value <?= count($lowStock) ? 'warn' : '' ?>"><?= count($lowStock) ?></div></div>
        <div class="card"><div class="label">Expired Batches</div><div class="value <?= count($expiryAlerts['expired']) ? 'danger' : '' ?>"><?= count($expiryAlerts['expired']) ?></div></div>
        <div class="card"><div class="label">Near Expiry</div><div class="value <?= count($expiryAlerts['near_expiry']) ? 'warn' : '' ?>"><?= count($expiryAlerts['near_expiry']) ?></div></div>
        <div class="card"><div class="label">Customer Due</div><div class="value"><?= number_format($customerDue, 2) ?></div></div>
        <div class="card"><div class="label">Supplier Due</div><div class="value"><?= number_format($supplierDue, 2) ?></div></div>
        <div class="card"><div class="label">Net Profit (all time)</div><div class="value"><?= number_format($netProfit, 2) ?></div></div>
    </div>

    <canvas id="salesChart" height="220"></canvas>
    <canvas id="topSellingChart" height="220"></canvas>

    <p><a href="modules/reports/index.php">Full Reports &rarr;</a></p>

    <script src="/assets/js/app.js"></script>
    <script>
        new Chart(document.getElementById('salesChart'), {
            type: 'line',
            data: {
                labels: <?= json_encode(array_keys($dailySeries)) ?>,
                datasets: [{ label: 'Daily Sales (last 7 days)', data: <?= json_encode(array_values($dailySeries)) ?>, borderColor: '#2c7be5', tension: 0.3 }]
            }
        });
        new Chart(document.getElementById('topSellingChart'), {
            type: 'bar',
            data: {
                labels: <?= json_encode(array_keys($topSelling)) ?>,
                datasets: [{ label: 'Top Selling Medicines (qty)', data: <?= json_encode(array_values($topSelling)) ?>, backgroundColor: '#2ecc71' }]
            }
        });
    </script>
</body>
</html>
