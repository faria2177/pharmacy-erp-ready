<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../stock/functions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('medicines')) {
    die('Access Denied');
}

const IMPORT_COLUMNS = ['Medicine Name', 'Generic', 'Company', 'Category', 'Strength', 'Barcode',
                         'Purchase Price', 'Sale Price', 'Stock', 'Minimum Stock', 'Batch', 'Expiry'];
const MAX_IMPORT_SIZE = 2 * 1024 * 1024; // 2MB
const MAX_IMPORT_ROWS = 2000;

// Downloadable CSV template (spec section 46)
if (($_GET['template'] ?? '') === '1') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="medicine_import_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, IMPORT_COLUMNS);
    fputcsv($out, ['Napa', 'Paracetamol', 'Beximco', 'Tablet', '500mg', '8901234567890', '1.20', '1.50', '500', '50', 'B2026A', '2027-06-30']);
    fclose($out);
    exit();
}

$error = '';
$results = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    if (empty($_FILES['csv_file']['tmp_name']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $error = 'Please choose a CSV file to upload.';
    } elseif ($_FILES['csv_file']['size'] > MAX_IMPORT_SIZE) {
        $error = 'File is too large (max 2MB).';
    } elseif (strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION)) !== 'csv') {
        $error = 'Only .csv files are accepted.';
    } else {
        // Basic content-type sniff — extension alone isn't trustworthy.
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $_FILES['csv_file']['tmp_name']);
        finfo_close($finfo);
        $allowedMimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'];

        if (!in_array($mime, $allowedMimes, true)) {
            $error = 'File does not look like a valid CSV (detected: ' . $mime . ').';
        } else {
            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            $header = fgetcsv($handle);
            $rowNum = 1;
            $imported = 0;
            $errors = [];

            if ($handle && $header) {
                while (($row = fgetcsv($handle)) !== false) {
                    $rowNum++;
                    if ($rowNum > MAX_IMPORT_ROWS) {
                        $errors[] = "Row {$rowNum}: import row limit (" . MAX_IMPORT_ROWS . ") reached, stopping.";
                        break;
                    }
                    if (count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) continue; // skip blank rows

                    $data = array_pad($row, count(IMPORT_COLUMNS), '');
                    [$name, $generic, $company, $category, $strength, $barcode,
                     $purchasePrice, $salePrice, $stock, $minStock, $batchNumber, $expiry] = $data;

                    $name = sanitize_input($name);
                    if ($name === '') {
                        $errors[] = "Row {$rowNum}: medicine name is required, skipped.";
                        continue;
                    }

                    try {
                        $medicineId = $db->insert('medicines', [
                            'name' => $name,
                            'generic' => sanitize_input($generic),
                            'manufacturer' => sanitize_input($company),
                            'category' => sanitize_input($category),
                            'strength' => sanitize_input($strength),
                            'barcode' => sanitize_input($barcode),
                            'minimum_stock' => intval($minStock ?: 0),
                            'status' => 'active',
                        ]);

                        $qty = intval($stock ?: 0);
                        if ($qty > 0) {
                            add_batch($db, $medicineId, [
                                'batch_number' => sanitize_input($batchNumber ?: 'IMPORT'),
                                'purchase_date' => date('Y-m-d'),
                                'expiry_date' => sanitize_input($expiry),
                                'purchase_price' => floatval($purchasePrice ?: 0),
                                'sale_price' => floatval($salePrice ?: 0),
                                'quantity' => $qty,
                            ]);
                        }
                        $imported++;
                    } catch (Exception $e) {
                        $errors[] = "Row {$rowNum}: failed — " . $e->getMessage();
                    }
                }
                fclose($handle);
            } else {
                $errors[] = 'Could not read the CSV file.';
            }

            $results = ['imported' => $imported, 'errors' => $errors];
            log_audit($db, 'medicines_imported', "Bulk imported {$imported} medicines via CSV");
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head><title>Bulk Import Medicines</title></head>
<body>
    <a href="index.php">&larr; Medicines</a>
    <h2>Bulk Import Medicines (CSV)</h2>

    <p><a href="?template=1">Download CSV Template</a></p>
    <p>Columns expected: <?= sanitize_output(implode(', ', IMPORT_COLUMNS)) ?></p>

    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>

    <?php if ($results): ?>
        <p style="color:green">Imported <?= (int) $results['imported'] ?> medicines.</p>
        <?php if (!empty($results['errors'])): ?>
            <p style="color:#b8860b">Some rows had issues:</p>
            <ul>
                <?php foreach ($results['errors'] as $e): ?><li><?= sanitize_output($e) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="file" name="csv_file" accept=".csv" required>
        <button type="submit" name="import">Import</button>
    </form>
</body>
</html>
