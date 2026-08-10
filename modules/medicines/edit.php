<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';
require_once __DIR__ . '/../audit/functions.php';

check_auth();
if (!has_permission('medicines')) {
    die('Access Denied');
}

const ALLOWED_IMAGE_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const MAX_IMAGE_SIZE = 2 * 1024 * 1024; // 2MB

$id = sanitize_input($_GET['id'] ?? $_POST['id'] ?? '');
$medicine = $db->findById('medicines', $id);
if (!$medicine) {
    die('Medicine not found.');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    verify_csrf_token($_POST['csrf_token'] ?? '');

    $name = sanitize_input($_POST['name'] ?? '');
    if ($name === '') {
        $error = 'Medicine name is required.';
    } else {
        $updates = [
            'name'          => $name,
            'generic'       => sanitize_input($_POST['generic'] ?? ''),
            'brand_name'    => sanitize_input($_POST['brand_name'] ?? ''),
            'manufacturer'  => sanitize_input($_POST['manufacturer'] ?? ''),
            'category'      => sanitize_input($_POST['category'] ?? ''),
            'dosage_form'   => sanitize_input($_POST['dosage_form'] ?? ''),
            'strength'      => sanitize_input($_POST['strength'] ?? ''),
            'unit'          => sanitize_input($_POST['unit'] ?? ''),
            'pack_size'     => sanitize_input($_POST['pack_size'] ?? ''),
            'barcode'       => sanitize_input($_POST['barcode'] ?? ''),
            'wholesale_price' => floatval($_POST['wholesale_price'] ?? 0),
            'minimum_stock' => intval($_POST['minimum_stock'] ?? 0),
            'supplier'      => sanitize_input($_POST['supplier'] ?? ''),
            'rack'          => sanitize_input($_POST['rack'] ?? ''),
            'description'   => sanitize_input($_POST['description'] ?? ''),
            'status'        => sanitize_input($_POST['status'] ?? 'active'),
        ];

        // Product image upload (spec sections 10 & 31: validate MIME type + size)
        if (!empty($_FILES['product_image']['tmp_name']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
            if ($_FILES['product_image']['size'] > MAX_IMAGE_SIZE) {
                $error = 'Image is too large (max 2MB).';
            } else {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $_FILES['product_image']['tmp_name']);
                finfo_close($finfo);

                if (!isset(ALLOWED_IMAGE_MIMES[$mime])) {
                    $error = 'Only JPG, PNG, or WEBP images are allowed (detected: ' . $mime . ').';
                } else {
                    $ext = ALLOWED_IMAGE_MIMES[$mime];
                    $imageContent = file_get_contents($_FILES['product_image']['tmp_name']);
                    $folderId = $gDrive->getProductImagesFolderId();
                    $fileName = 'medicine_' . $id . '_' . time() . '.' . $ext;
                    $fileId = $gDrive->uploadFile($fileName, $imageContent, $folderId, $mime);
                    $updates['product_image_file_id'] = $fileId;
                    $updates['product_image_mime'] = $mime;
                }
            }
        }

        if ($error === '') {
            $db->update('medicines', $id, $updates);
            log_audit($db, 'medicine_edited', "Edited medicine '{$name}' (id {$id})");
            $success = 'Medicine updated.';
            $medicine = $db->findById('medicines', $id);
        }
    }
}
?>
<!DOCTYPE html>
<html>
<head><title>Edit Medicine</title></head>
<body>
    <a href="index.php">&larr; Medicines</a>
    <h2>Edit Medicine</h2>
    <?php if ($error): ?><p style="color:red"><?= sanitize_output($error) ?></p><?php endif; ?>
    <?php if ($success): ?><p style="color:green"><?= sanitize_output($success) ?></p><?php endif; ?>

    <?php if (!empty($medicine['product_image_file_id'])): ?>
        <p><img src="image.php?id=<?= urlencode($id) ?>" alt="Product image" style="max-width:150px;max-height:150px"></p>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= generate_csrf_token() ?>">
        <input type="hidden" name="id" value="<?= sanitize_output($id) ?>">

        <label>Product Image<br><input type="file" name="product_image" accept="image/jpeg,image/png,image/webp"></label><br><br>

        <input type="text" name="name" value="<?= sanitize_output($medicine['name']) ?>" placeholder="Medicine Name" required>
        <input type="text" name="generic" value="<?= sanitize_output($medicine['generic'] ?? '') ?>" placeholder="Generic Name">
        <input type="text" name="brand_name" value="<?= sanitize_output($medicine['brand_name'] ?? '') ?>" placeholder="Brand Name">
        <input type="text" name="manufacturer" value="<?= sanitize_output($medicine['manufacturer'] ?? '') ?>" placeholder="Manufacturer">
        <input type="text" name="category" value="<?= sanitize_output($medicine['category'] ?? '') ?>" placeholder="Category">
        <input type="text" name="dosage_form" value="<?= sanitize_output($medicine['dosage_form'] ?? '') ?>" placeholder="Dosage Form">
        <input type="text" name="strength" value="<?= sanitize_output($medicine['strength'] ?? '') ?>" placeholder="Strength">
        <input type="text" name="unit" value="<?= sanitize_output($medicine['unit'] ?? '') ?>" placeholder="Unit">
        <input type="text" name="pack_size" value="<?= sanitize_output($medicine['pack_size'] ?? '') ?>" placeholder="Pack Size">
        <input type="text" name="barcode" value="<?= sanitize_output($medicine['barcode'] ?? '') ?>" placeholder="Barcode">
        <input type="number" step="0.01" name="wholesale_price" value="<?= sanitize_output($medicine['wholesale_price'] ?? 0) ?>" placeholder="Wholesale Price">
        <input type="number" name="minimum_stock" value="<?= sanitize_output($medicine['minimum_stock'] ?? 0) ?>" placeholder="Minimum Stock">
        <input type="text" name="supplier" value="<?= sanitize_output($medicine['supplier'] ?? '') ?>" placeholder="Supplier">
        <input type="text" name="rack" value="<?= sanitize_output($medicine['rack'] ?? '') ?>" placeholder="Rack/Shelf">
        <textarea name="description" placeholder="Description"><?= sanitize_output($medicine['description'] ?? '') ?></textarea>

        <select name="status">
            <option value="active" <?= ($medicine['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="deleted" <?= ($medicine['status'] ?? '') === 'deleted' ? 'selected' : '' ?>>Deleted (hidden from lists)</option>
        </select><br><br>

        <button type="submit" name="save">Save</button>
    </form>
</body>
</html>
