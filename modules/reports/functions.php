<?php
require_once __DIR__ . '/../stock/functions.php';

function filter_by_date_range($records, $dateField, $startDate, $endDate) {
    return array_values(array_filter($records, function ($r) use ($dateField, $startDate, $endDate) {
        $d = substr($r[$dateField] ?? '', 0, 10);
        return $d !== '' && $d >= $startDate && $d <= $endDate;
    }));
}

function sum_field($records, $field) {
    return array_sum(array_column($records, $field));
}

// Cached per-request lookup — several profit calculations may hit the same batch.
function get_batch_purchase_price($db, $batchId) {
    static $cache = [];
    if (isset($cache[$batchId])) return $cache[$batchId];
    $batch = $db->findById('batches', $batchId);
    return $cache[$batchId] = $batch['purchase_price'] ?? 0;
}

// Gross profit for a set of sales, using the actual FEFO batches each sale drew
// from (batches_taken, recorded at sale time) — not today's purchase price.
function calculate_profit($db, $sales) {
    $revenue = 0;
    $cost = 0;
    foreach ($sales as $sale) {
        if (($sale['status'] ?? 'completed') === 'cancelled') continue;
        foreach ($sale['items'] ?? [] as $item) {
            $revenue += $item['line_total'] ?? 0;
            foreach ($item['batches_taken'] ?? [] as $batchId => $qty) {
                $cost += $qty * get_batch_purchase_price($db, $batchId);
            }
        }
    }
    return ['revenue' => $revenue, 'cost' => $cost, 'profit' => $revenue - $cost];
}

function get_total_stock_value($db) {
    $batches = $db->read('batches')['records'] ?? [];
    $value = 0;
    foreach ($batches as $b) {
        if (($b['status'] ?? 'active') === 'deleted') continue;
        $value += ($b['remaining_quantity'] ?? 0) * ($b['purchase_price'] ?? 0);
    }
    return $value;
}

function get_low_stock_medicines($db) {
    $medicines = array_filter($db->read('medicines')['records'] ?? [], fn($m) => ($m['status'] ?? 'active') !== 'deleted');
    $low = [];
    foreach ($medicines as $m) {
        $stock = get_medicine_stock($db, $m['id']);
        if ($stock <= ($m['minimum_stock'] ?? 0)) {
            $low[] = ['medicine' => $m, 'stock' => $stock];
        }
    }
    return $low;
}

function get_expiry_alert_medicines($db, $nearExpiryDays = 30) {
    $medicines = array_filter($db->read('medicines')['records'] ?? [], fn($m) => ($m['status'] ?? 'active') !== 'deleted');
    $expired = [];
    $nearExpiry = [];
    foreach ($medicines as $m) {
        foreach (get_batches_for_medicine($db, $m['id'], false) as $b) {
            $status = expiry_status($b['expiry_date'] ?? null, $nearExpiryDays);
            if ($status === 'expired') $expired[] = ['medicine' => $m, 'batch' => $b];
            elseif ($status === 'near_expiry') $nearExpiry[] = ['medicine' => $m, 'batch' => $b];
        }
    }
    return ['expired' => $expired, 'near_expiry' => $nearExpiry];
}

function get_top_selling_medicines($sales, $limit = 5) {
    $qtyByMedicine = [];
    foreach ($sales as $sale) {
        if (($sale['status'] ?? 'completed') === 'cancelled') continue;
        foreach ($sale['items'] ?? [] as $item) {
            $name = $item['name'] ?? 'Unknown';
            $qtyByMedicine[$name] = ($qtyByMedicine[$name] ?? 0) + $item['qty'];
        }
    }
    arsort($qtyByMedicine);
    return array_slice($qtyByMedicine, 0, $limit, true);
}

function get_daily_sales_series($sales, $days = 7) {
    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $series[date('Y-m-d', strtotime("-$i days"))] = 0;
    }
    foreach ($sales as $sale) {
        if (($sale['status'] ?? 'completed') === 'cancelled') continue;
        $date = substr($sale['created_at'] ?? '', 0, 10);
        if (isset($series[$date])) $series[$date] += $sale['total'] ?? 0;
    }
    return $series;
}
