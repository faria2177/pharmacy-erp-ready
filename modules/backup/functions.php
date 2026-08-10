<?php
/**
 * Backup & Restore engine (spec sections 26-29).
 *
 * Requires the PHP "zip" extension (ext-zip) for encrypted archives.
 * Backups are named pharmacy_backup_YYYY-MM-DD_HH-MM-SS.zip and contain one
 * JSON file per table plus a manifest.json — pulled fresh from Drive so the
 * backup always reflects the true source of truth, not just local cache.
 */

const BACKUP_TABLES = ['medicines', 'batches', 'sales', 'sales_returns', 'purchases', 'purchase_returns',
                        'customers', 'suppliers', 'expenses', 'stock_adjustments', 'users', 'payments',
                        'settings', 'audit_logs'];

require_once __DIR__ . '/../audit/functions.php';

const DEFAULT_RETENTION = ['DAILY' => 7, 'WEEKLY' => 4, 'MONTHLY' => 12];

// Encryption key: never hardcoded, never committed. Checked in order:
// 1) BACKUP_ENCRYPTION_KEY environment variable (preferred on real hosting)
// 2) storage/backup_key.txt (already covered by .gitignore alongside credentials.json/token.json)
function get_backup_password() {
    $envKey = getenv('BACKUP_ENCRYPTION_KEY');
    if ($envKey) return $envKey;

    $keyFile = STORAGE_PATH . 'backup_key.txt';
    if (file_exists($keyFile)) {
        $key = trim(file_get_contents($keyFile));
        if ($key !== '') return $key;
    }

    throw new Exception(
        'Backup encryption key not configured. Set the BACKUP_ENCRYPTION_KEY environment ' .
        'variable, or create storage/backup_key.txt with a strong passphrase (that file is ' .
        'already excluded from git via .gitignore).'
    );
}

function backup_filename($prefix = 'pharmacy_backup') {
    return $prefix . '_' . date('Y-m-d_H-i-s') . '.zip';
}

/**
 * Builds an encrypted zip of every table (fresh from Drive) and uploads it
 * to BACKUPS/DAILY, BACKUPS/WEEKLY, BACKUPS/MONTHLY, or BACKUPS/ directly
 * for manual/safety backups. Returns ['id' => ..., 'name' => ...].
 */
function create_backup($db, $gDrive, $type = 'manual', $filenamePrefix = 'pharmacy_backup') {
    if (!class_exists('ZipArchive')) {
        throw new Exception("PHP 'zip' extension (ext-zip) is required for backups.");
    }

    $password = get_backup_password();
    $typeUpper = strtoupper($type); // daily -> DAILY, manual -> MANUAL (falls back to BACKUPS root)

    $tmpDir = sys_get_temp_dir() . '/pharmacy_backup_' . uniqid();
    mkdir($tmpDir, 0700, true);

    $manifest = ['created_at' => date('Y-m-d H:i:s'), 'created_by' => $_SESSION['user_id'] ?? 'system', 'type' => $type];

    foreach (BACKUP_TABLES as $table) {
        $data = $db->pullFromDrive($table); // always the true, current state
        file_put_contents($tmpDir . '/' . $table . '.json', json_encode($data));
    }
    file_put_contents($tmpDir . '/manifest.json', json_encode($manifest));

    $zipPath = $tmpDir . '.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    foreach (BACKUP_TABLES as $table) {
        $localFile = $tmpDir . '/' . $table . '.json';
        $zip->addFile($localFile, $table . '.json');
        // AES-256 encryption per entry (requires libzip >= 1.2, PHP >= 7.2)
        if (method_exists($zip, 'setEncryptionName')) {
            $zip->setEncryptionName($table . '.json', ZipArchive::EM_AES_256, $password);
        }
    }
    $zip->addFile($tmpDir . '/manifest.json', 'manifest.json');
    if (method_exists($zip, 'setEncryptionName')) {
        $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256, $password);
    }
    $zip->close();

    $content = file_get_contents($zipPath);
    $fileName = backup_filename($filenamePrefix);
    $folderId = $gDrive->getBackupFolderId($typeUpper);
    $fileId = $gDrive->uploadFile($fileName, $content, $folderId, 'application/zip');

    // Cleanup temp files immediately — never leave decrypted data sitting on disk.
    foreach (BACKUP_TABLES as $table) @unlink($tmpDir . '/' . $table . '.json');
    @unlink($tmpDir . '/manifest.json');
    @rmdir($tmpDir);
    @unlink($zipPath);

    if (in_array($typeUpper, ['DAILY', 'WEEKLY', 'MONTHLY'], true)) {
        $retention = get_retention_settings($db);
        cleanup_old_backups($gDrive, $folderId, $retention[$typeUpper]);
    }

    log_audit($db, 'backup_created', "Backup created: $fileName ($type)");

    return ['id' => $fileId, 'name' => $fileName];
}

function get_retention_settings($db) {
    $settings = $db->read('settings')['records'][0] ?? [];
    return [
        'DAILY'   => $settings['backup_retention_daily']   ?? DEFAULT_RETENTION['DAILY'],
        'WEEKLY'  => $settings['backup_retention_weekly']  ?? DEFAULT_RETENTION['WEEKLY'],
        'MONTHLY' => $settings['backup_retention_monthly'] ?? DEFAULT_RETENTION['MONTHLY'],
    ];
}

function cleanup_old_backups($gDrive, $folderId, $keepCount) {
    $files = $gDrive->listFilesInFolder($folderId); // newest first
    if (count($files) <= $keepCount) return;
    $toDelete = array_slice($files, $keepCount);
    foreach ($toDelete as $f) {
        $gDrive->deleteFile($f['id']);
    }
}

function list_backups($gDrive, $type) {
    $folderId = $gDrive->getBackupFolderId(strtoupper($type));
    return $gDrive->listFilesInFolder($folderId);
}

/**
 * Restores every table from a backup zip. Always takes a fresh safety
 * backup of the CURRENT data first (spec section 28), so a restore can
 * itself be undone.
 */
function restore_backup($db, $gDrive, $fileId, $password) {
    if (!class_exists('ZipArchive')) {
        throw new Exception("PHP 'zip' extension (ext-zip) is required to restore backups.");
    }

    // Safety backup of current state before touching anything.
    $safety = create_backup($db, $gDrive, 'manual', 'safety_before_restore');

    $content = $gDrive->downloadFile($fileId);
    $tmpZip = sys_get_temp_dir() . '/restore_' . uniqid() . '.zip';
    file_put_contents($tmpZip, $content);

    $extractDir = sys_get_temp_dir() . '/restore_extract_' . uniqid();
    mkdir($extractDir, 0700, true);

    $zip = new ZipArchive();
    if ($zip->open($tmpZip) !== true) {
        @unlink($tmpZip);
        throw new Exception('Could not open backup archive.');
    }
    if (method_exists($zip, 'setPassword')) {
        $zip->setPassword($password);
    }
    if (!$zip->extractTo($extractDir)) {
        $zip->close();
        @unlink($tmpZip);
        throw new Exception('Failed to extract backup — wrong password or corrupted file.');
    }
    $zip->close();
    @unlink($tmpZip);

    $restoredTables = [];
    foreach (BACKUP_TABLES as $table) {
        $file = $extractDir . '/' . $table . '.json';
        if (!file_exists($file)) continue;
        $data = json_decode(file_get_contents($file), true);
        if (!is_array($data)) continue;

        // Goes through the normal locked transaction path, same as any other
        // write, so restore is conflict-safe with anyone else using the system.
        $db->transaction($table, function ($current) use ($data) {
            return $data;
        });
        $restoredTables[] = $table;
        @unlink($file);
    }
    @unlink($extractDir . '/manifest.json');
    @rmdir($extractDir);

    log_audit($db, 'restore_performed', 'Restored tables: ' . implode(', ', $restoredTables) . '. Safety backup: ' . $safety['name']);

    return ['restored_tables' => $restoredTables, 'safety_backup' => $safety];
}
