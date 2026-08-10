<?php
/**
 * Batch-wise stock helpers (spec section 11).
 * A medicine's stock is never stored on the medicine record itself — it's
 * the sum of that medicine's rows in the 'batches' table. Selling always
 * takes from the batch with the earliest expiry_date first (FEFO).
 */

// All non-empty, non-deleted batches for a medicine, sorted oldest-expiry first.
function get_batches_for_medicine($db, $medicineId, $includeEmpty = false) {
    $batches = $db->read('batches')['records'] ?? [];
    $batches = array_filter($batches, function ($b) use ($medicineId, $includeEmpty) {
        if (($b['medicine_id'] ?? null) !== $medicineId) return false;
        if (($b['status'] ?? 'active') === 'deleted') return false;
        if (!$includeEmpty && ($b['remaining_quantity'] ?? 0) <= 0) return false;
        return true;
    });
    usort($batches, fn($a, $b) => strcmp($a['expiry_date'] ?? '', $b['expiry_date'] ?? ''));
    return array_values($batches);
}

// Total sellable stock for a medicine, across all its batches.
function get_medicine_stock($db, $medicineId) {
    $batches = get_batches_for_medicine($db, $medicineId, false);
    return array_sum(array_column($batches, 'remaining_quantity'));
}

// Nearest expiry date across a medicine's active batches, or null if none.
function get_nearest_expiry($db, $medicineId) {
    $batches = get_batches_for_medicine($db, $medicineId, false);
    return $batches[0]['expiry_date'] ?? null;
}

function expiry_status($expiryDate, $nearExpiryDays = 30) {
    if (!$expiryDate) return 'unknown';
    $days = (strtotime($expiryDate) - strtotime(date('Y-m-d'))) / 86400;
    if ($days < 0) return 'expired';
    if ($days <= $nearExpiryDays) return 'near_expiry';
    return 'ok';
}

// Add a new batch of stock for a medicine (e.g. from a purchase).
function add_batch($db, $medicineId, array $batch) {
    $batch['medicine_id'] = $medicineId;
    $batch['remaining_quantity'] = $batch['quantity'];
    $batch['status'] = 'active';
    return $db->insert('batches', $batch);
}

/**
 * Deducts $qty units of a medicine using FEFO order, as a single locked
 * transaction on the 'batches' table — so two simultaneous sales can never
 * both succeed against stock that isn't really there (double-sell bug).
 *
 * Throws Exception if there isn't enough stock; nothing is deducted in that case.
 * Returns [batch_id => qty_taken, ...] so a sale record can reference exactly
 * which batches (and therefore which purchase price / COGS) were used.
 */
function deduct_stock_fefo($db, $medicineId, $qty) {
    $taken = [];
    $db->transaction('batches', function ($data) use ($medicineId, $qty, &$taken) {
        $candidateIndexes = [];
        foreach ($data['records'] as $i => $b) {
            if (($b['medicine_id'] ?? null) === $medicineId
                && ($b['status'] ?? 'active') !== 'deleted'
                && ($b['remaining_quantity'] ?? 0) > 0) {
                $candidateIndexes[] = $i;
            }
        }
        usort($candidateIndexes, fn($a, $b) =>
            strcmp($data['records'][$a]['expiry_date'] ?? '', $data['records'][$b]['expiry_date'] ?? '')
        );

        $totalAvailable = 0;
        foreach ($candidateIndexes as $i) $totalAvailable += $data['records'][$i]['remaining_quantity'];
        if ($totalAvailable < $qty) {
            throw new Exception("Insufficient stock: need {$qty}, only {$totalAvailable} available.");
        }

        $remainingToDeduct = $qty;
        foreach ($candidateIndexes as $i) {
            if ($remainingToDeduct <= 0) break;
            $take = min($data['records'][$i]['remaining_quantity'], $remainingToDeduct);
            $data['records'][$i]['remaining_quantity'] -= $take;
            $data['records'][$i]['updated_at'] = date('Y-m-d H:i:s');
            $remainingToDeduct -= $take;
            $taken[$data['records'][$i]['id']] = $take;
        }

        return $data;
    });
    return $taken;
}

// Reverses a FEFO deduction (e.g. sales return) by adding quantity back to
// the exact batches it was taken from.
function restock_batches($db, array $batchQuantities) {
    if (empty($batchQuantities)) return;
    $db->transaction('batches', function ($data) use ($batchQuantities) {
        foreach ($data['records'] as $i => $b) {
            if (isset($batchQuantities[$b['id']])) {
                $data['records'][$i]['remaining_quantity'] += $batchQuantities[$b['id']];
                $data['records'][$i]['updated_at'] = date('Y-m-d H:i:s');
            }
        }
        return $data;
    });
}

/**
 * Works out which batches a return quantity should go back into, respecting
 * how much of each batch was originally sold (batchesTaken) minus whatever
 * has already been returned against this sale+medicine before. Throws if
 * the requested return quantity exceeds what's actually returnable.
 */
function allocate_return_to_batches(array $batchesTaken, array $alreadyReturnedByBatch, $qtyToReturn) {
    $allocation = [];
    $remaining = $qtyToReturn;
    foreach ($batchesTaken as $batchId => $takenQty) {
        if ($remaining <= 0) break;
        $available = $takenQty - ($alreadyReturnedByBatch[$batchId] ?? 0);
        if ($available <= 0) continue;
        $take = min($available, $remaining);
        $allocation[$batchId] = $take;
        $remaining -= $take;
    }
    if ($remaining > 0) {
        throw new Exception('Return quantity exceeds what was actually sold (and not already returned).');
    }
    return $allocation;
}
