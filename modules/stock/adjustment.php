<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
// Spec section 20: "Stock adjustment শুধুমাত্র authorized user করতে পারবে"
if (!has_permission('stock')) {
    die('Access Denied');
}

const ADJUSTMENT_REASONS = ['Damaged', 'Expired write-off', 'Stock count correction', 'Theft/Loss', 'Other'];

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adjust'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $medicineId = sanitize_input($_POST['medicine_id'] ?? '');
    $batchId = sanitize_input($_POST['batch_id'] ?? '');
    $direction = sanitize_input($_POST['direction'] ?? 'decrease'); // increase | decrease
    $qty = intval($_POST['quantity'] ?? 0);
    $reason = sanitize_input($_POST['reason'] ?? '');
    $notes = sanitize_input($_POST['notes'] ?? '');

    $medicine = $db->findById('medicines', $medicineId);
    $batch = $db->findById('batches', $batchId);

    if (!$medicine || !$batch || ($batch['medicine_id'] ?? '') !== $medicineId) {
        $error = 'Medicine/batch not found.';
    } elseif ($qty <= 0) {
        $error = 'Quantity must be greater than 0.';
    } elseif (!in_array($reason, ADJUSTMENT_REASONS, true)) {
        $error = 'Please select a valid reason.';
    } elseif ($direction === 'decrease' && $qty > $batch['remaining_quantity']) {
        $error = 'Cannot remove more than the current remaining quantity (' . $batch['remaining_quantity'] . ').';
    } else {
        $signedQty = $direction === 'increase' ? $qty : -$qty;

        $db->transaction('batches', function ($data) use ($batchId, $signedQty) {
            foreach ($data['records'] as $i => $b) {
                if ($b['id'] === $batchId) {
                    $data['records'][$i]['remaining_quantity'] += $signedQty;
                    $data['records'][$i]['updated_at'] = date('Y-m-d H:i:s');
                    break;
                }
            }
            return $data;
        });

        $db->insert('stock_adjustments', [
            'medicine_id' => $medicineId,
            'medicine_name' => $medicine['name'],
            'batch_id' => $batchId,
            'batch_number' => $batch['batch_number'],
            'direction' => $direction,
            'quantity' => $qty,
            'reason' => $reason,
            'notes' => $notes,
        ]);

        log_audit($db, 'stock_adjusted', "{$direction} {$qty} x {$medicine['name']} (batch {$batch['batch_number']}) — {$reason}");

        $success = 'Stock adjusted.';
    }
}

$selectedMedicineId = sanitize_input($_GET['medicine_id'] ?? '');
$medicines = array_filter($db->read('medicines')['records'] ?? [], fn($m) => ($m['status'] ?? 'active') !== 'deleted');
$batches = $selectedMedicineId ? get_batches_for_medicine($db, $selectedMedicineId, true) : [];

$history = $db->read('stock_adjustments')['records'] ?? [];
usort($history, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
$history = array_slice($history, 0, 30);
?>
<!DOCTYPE html>
<html>
<head><title>Stock Adjustment</title></head>
<body>
    <a href="/dashboard.php">&larr; Dashboard</a>
    <h2>Stock Adjustment</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <form method="GET">
        <select name="medicine_id" onchange="this.form.submit()">
            <option value="">Select Medicine</option>
            <?php foreach ($medicines as $m): ?>
                <option value="<?= sanitize_output($m['id']) ?>" <?= $m['id'] === $selectedMedicineId ? 'selected' : '' ?>>
                    <?= sanitize_output($m['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>

    <?php if ($selectedMedicineId && !empty($batches)): ?>
    <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="hidden" name="medicine_id" value="<?= sanitize_output($selectedMedicineId) ?>">

        <select name="batch_id" required>
            <option value="">Select Batch</option>
            <?php foreach ($batches as $b): ?>
                <option value="<?= sanitize_output($b['id']) ?>">
                    <?= sanitize_output($b['batch_number']) ?> — remaining: <?= (int) $b['remaining_quantity'] ?>, expires <?= sanitize_output($b['expiry_date']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <select name="direction" required>
            <option value="decrease">Decrease (damaged/lost/correction)</option>
            <option value="increase">Increase (found extra/correction)</option>
        </select>

        <input type="number" name="quantity" placeholder="Quantity" min="1" required>

        <select name="reason" required>
            <option value="">Reason</option>
            <?php foreach (ADJUSTMENT_REASONS as $r): ?>
                <option value="<?= sanitize_output($r) ?>"><?= sanitize_output($r) ?></option>
            <?php endforeach; ?>
        </select>

        <input type="text" name="notes" placeholder="Notes (optional)">
        <button type="submit" name="adjust">Apply Adjustment</button>
    </form>
    <?php elseif ($selectedMedicineId): ?>
        <p>No batches found for this medicine.</p>
    <?php endif; ?>

    <h3>Recent Adjustments</h3>
    <table border="1" cellpadding="6">
        <tr><th>Date</th><th>Medicine</th><th>Batch</th><th>Direction</th><th>Qty</th><th>Reason</th><th>By</th></tr>
        <?php foreach ($history as $h): ?>
        <tr>
            <td><?= sanitize_output($h['created_at']) ?></td>
            <td><?= sanitize_output($h['medicine_name']) ?></td>
            <td><?= sanitize_output($h['batch_number']) ?></td>
            <td><?= sanitize_output($h['direction']) ?></td>
            <td><?= (int) $h['quantity'] ?></td>
            <td><?= sanitize_output($h['reason']) ?></td>
            <td><?= sanitize_output($h['created_by'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($history)): ?><tr><td colspan="7">No adjustments yet.</td></tr><?php endif; ?>
    </table>
</body>
</html>
