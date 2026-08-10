<?php
/**
 * Manual / auto "Sync Now" endpoint.
 * Called by assets/js/app.js (syncWithDrive) — this file did not exist
 * before, so every sync attempt from the browser was silently failing.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../auth/permissions.php';

header('Content-Type: application/json');
check_auth();

// CSRF check for the custom header sent by app.js
$headers = function_exists('getallheaders') ? getallheaders() : [];
$token = $headers['X-CSRF-Token'] ?? ($headers['X-Csrf-Token'] ?? '');
if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
    exit();
}

try {
    $results = $db->syncNow();
    $failed = array_filter($results, fn($r) => $r !== 'ok');

    echo json_encode([
        'status' => empty($failed) ? 'success' : 'partial',
        'time' => date('Y-m-d H:i:s'),
        'tables' => $results
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Sync failed. Check Google Drive connection.']);
}
