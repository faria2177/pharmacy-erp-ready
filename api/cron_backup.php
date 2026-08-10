<?php
/**
 * URL-triggerable backup endpoint for shared hosting where cron can only
 * "visit a URL" (e.g. cPanel cron, or an external pinger like cron-job.org).
 * Protected by a secret token — NOT by login session, since cron has none.
 *
 * Example cron entry (cPanel "cron visits a URL" style):
 *   https://yourdomain.com/api/cron_backup.php?type=daily&token=YOUR_SECRET
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../modules/backup/functions.php';

header('Content-Type: application/json');

function get_cron_secret() {
    $envSecret = getenv('CRON_SECRET');
    if ($envSecret) return $envSecret;

    $file = STORAGE_PATH . 'cron_secret.txt';
    if (file_exists($file)) {
        $secret = trim(file_get_contents($file));
        if ($secret !== '') return $secret;
    }

    throw new Exception(
        'CRON_SECRET not configured. Set the CRON_SECRET environment variable, or create ' .
        'storage/cron_secret.txt with a random secret string.'
    );
}

try {
    $secret = get_cron_secret();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    exit();
}

if (!hash_equals($secret, (string) ($_GET['token'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid token']);
    exit();
}

$type = $_GET['type'] ?? 'daily';
if (!in_array($type, ['daily', 'weekly', 'monthly'], true)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid type, must be daily|weekly|monthly']);
    exit();
}

try {
    $result = create_backup($db, $gDrive, $type);
    echo json_encode(['status' => 'success', 'file' => $result['name']]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
