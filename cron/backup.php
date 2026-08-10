<?php
/**
 * Run from a real cron job on the hosting server, e.g.:
 *   0 2 * * *   php /path/to/pharmacy/cron/backup.php daily
 *   0 3 * * 0   php /path/to/pharmacy/cron/backup.php weekly
 *   0 4 1 * *   php /path/to/pharmacy/cron/backup.php monthly
 *
 * If your host only supports "visit a URL" cron (no SSH/CLI access), use
 * api/cron_backup.php instead.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../modules/backup/functions.php';

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

$type = $argv[1] ?? 'daily';
if (!in_array($type, ['daily', 'weekly', 'monthly'], true)) {
    fwrite(STDERR, "Usage: php cron/backup.php [daily|weekly|monthly]\n");
    exit(1);
}

try {
    $result = create_backup($db, $gDrive, $type);
    echo "Backup created: {$result['name']}\n";
    exit(0);
} catch (Exception $e) {
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
