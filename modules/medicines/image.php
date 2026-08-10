<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../auth/permissions.php';

check_auth();
if (!has_permission('medicines') && !has_permission('pos')) {
    die('Access Denied');
}

$id = sanitize_input($_GET['id'] ?? '');
$medicine = $db->findById('medicines', $id);
if (!$medicine || empty($medicine['product_image_file_id'])) {
    http_response_code(404);
    exit();
}

try {
    $content = $gDrive->downloadFile($medicine['product_image_file_id']);
    header('Content-Type: ' . ($medicine['product_image_mime'] ?? 'image/jpeg'));
    header('Cache-Control: private, max-age=3600');
    echo $content;
} catch (Exception $e) {
    http_response_code(404);
}
