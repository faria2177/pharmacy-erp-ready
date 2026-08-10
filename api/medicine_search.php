<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../auth/permissions.php';
require_once __DIR__ . '/../modules/stock/functions.php';

header('Content-Type: application/json');
check_auth();

if (!has_permission('pos') && !has_permission('medicines_view') && !has_permission('medicines')) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit();
}

$query = trim($_GET['q'] ?? '');
if ($query === '') { echo json_encode([]); exit(); }

$medicines = $db->read('medicines')['records'] ?? [];
$results = [];

foreach ($medicines as $med) {
    if (($med['status'] ?? 'active') === 'deleted') continue;

    $nameMatch = mb_stripos($med['name'] ?? '', $query) !== false;
    $barcodeMatch = ($med['barcode'] ?? '') !== '' && $med['barcode'] === $query;
    if (!$nameMatch && !$barcodeMatch) continue;

    $stock = get_medicine_stock($db, $med['id']);
    if ($stock <= 0) continue; // nothing to sell

    // Price shown/charged is the FEFO (earliest-expiry) batch's sale price —
    // that's the batch that will actually be sold from first.
    $batches = get_batches_for_medicine($db, $med['id'], false);
    $price = $batches[0]['sale_price'] ?? 0;

    $results[] = [
        'id'      => $med['id'],
        'name'    => $med['name'],
        'generic' => $med['generic'] ?? '',
        'unit'    => $med['unit'] ?? '',
        'barcode' => $med['barcode'] ?? '',
        'price'   => $price,
        'stock'   => $stock,
    ];
    if (count($results) >= 15) break;
}

echo json_encode($results);
