<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/functions.php';

check_auth();
if (!has_permission('reports')) {
    die('Access Denied');
}

$startDate = sanitize_input($_GET['start_date'] ?? date('Y-m-01'));
$endDate = sanitize_input($_GET['end_date'] ?? date('Y-m-d'));

$allSales = $db->read('sales')['records'] ?? [];
$sales = filter_by_date_range($allSales, 'created_at', $startDate, $endDate);
$sales = array_values(array_filter($sales, fn($s) => ($s['status'] ?? 'completed') !== 'cancelled'));

$totalAmount = sum_field($sales, 'total');
$totalDue = sum_field($sales, 'due');
$profit = calculate_profit($db, $sales);

// CSV export (spec section 23/45)
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="sales_report_' . $startDate . '_to_' . $endDate . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Invoice', 'Date', 'Customer ID', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Due', 'Payment Method']);
    foreach ($sales as $s) {
        fputcsv($out, [
            $s['invoice_number'], $s['created_at'], $s['customer_id'] ?? '',
            $s['subtotal'], $s['discount'], $s['tax'], $s['total'], $s['paid'], $s['due'], $s['payment_method'],
        ]);
    }
    fclose($out);
    exit();
}
?>
<!DOCTYPE html>
<html>
<head><title>Sales Report</title></head>
<body>
    <a href="index.php">&larr; Reports</a>
    <h2>Sales Report</h2>

    <form method="GET">
        <label>From <input type="date" name="start_date" value="<?= sanitize_output($startDate) ?>"></label>
        <label>To <input type="date" name="end_date" value="<?= sanitize_output($endDate) ?>"></label>
        <button type="submit">Filter</button>
        <a href="?start_date=<?= urlencode($startDate) ?>&end_date=<?= urlencode($endDate) ?>&export=csv">Export CSV</a>
    </form>

    <p>
        Total Sales: <b><?= number_format($totalAmount, 2) ?></b> |
        Total Due: <b><?= number_format($totalDue, 2) ?></b> |
        Gross Profit: <b><?= number_format($profit['profit'], 2) ?></b>
        (Revenue <?= number_format($profit['revenue'], 2) ?> − COGS <?= number_format($profit['cost'], 2) ?>)
    </p>

    <table border="1" cellpadding="6">
        <tr><th>Invoice</th><th>Date</th><th>Total</th><th>Paid</th><th>Due</th><th>Payment</th></tr>
        <?php foreach ($sales as $s): ?>
        <tr>
            <td><a href="/modules/pos/invoice.php?sale_id=<?= urlencode($s['id']) ?>"><?= sanitize_output($s['invoice_number']) ?></a></td>
            <td><?= sanitize_output($s['created_at']) ?></td>
            <td><?= number_format($s['total'], 2) ?></td>
            <td><?= number_format($s['paid'], 2) ?></td>
            <td><?= number_format($s['due'], 2) ?></td>
            <td><?= sanitize_output($s['payment_method']) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($sales)): ?><tr><td colspan="6">No sales in this range.</td></tr><?php endif; ?>
    </table>
</body>
</html>
