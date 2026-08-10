<?php
/**
 * JsonDB
 * Local cache = fast reads + offline support.
 * Every write (insert/update) re-downloads the latest file from Drive
 * under an advisory lock, applies the change, then uploads — so one
 * employee's change can never silently overwrite another's.
 */
class JsonDB {
    private $cachePath;
    private $driveManager;

    public function __construct($driveManager) {
        $this->cachePath = CACHE_PATH;
        $this->driveManager = $driveManager;
    }

    // ---------------------------------------------------------------
    // Read — cache-first (fast, works offline). Falls back to Drive
    // the first time a table has never been cached locally.
    // ---------------------------------------------------------------

    public function read($table) {
        $file = $this->cachePath . $table . '.json';
        if (file_exists($file)) {
            $data = json_decode(file_get_contents($file), true);
            if (is_array($data)) return $data;
        }
        return $this->pullFromDrive($table);
    }

    // Force-refresh a table from Drive, bypassing the local cache.
    public function pullFromDrive($table) {
        $fileId = $this->driveManager->getOrCreateDataFile($table);
        $content = $this->driveManager->downloadFile($fileId);
        $data = json_decode($content, true);
        if (!is_array($data)) $data = ['records' => [], 'meta' => []];
        if (!isset($data['meta']['version'])) $data['meta']['version'] = 0;
        if (!isset($data['records'])) $data['records'] = [];
        $this->writeLocalCache($table, $data);
        return $data;
    }

    private function writeLocalCache($table, $data) {
        $file = $this->cachePath . $table . '.json';
        $lockFile = $file . '.local.lock';
        $fp = fopen($lockFile, 'c');
        if ($fp && flock($fp, LOCK_EX)) {
            file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
            flock($fp, LOCK_UN);
        }
        if ($fp) fclose($fp);
    }

    // ---------------------------------------------------------------
    // Write — always goes through Drive under an advisory lock.
    // $mutator receives the freshest possible data and returns the
    // modified version; this is where "read latest -> modify -> save"
    // happens atomically with respect to other employees.
    // ---------------------------------------------------------------

    public function transaction($table, callable $mutator) {
        $this->driveManager->acquireLock($table);
        try {
            $data = $this->pullFromDrive($table); // guaranteed fresh, we hold the lock
            $data = $mutator($data);
            $data['meta']['version'] = ($data['meta']['version'] ?? 0) + 1;
            $data['meta']['last_updated'] = date('Y-m-d H:i:s');
            $data['meta']['updated_by'] = $_SESSION['user_id'] ?? 'system';

            $fileId = $this->driveManager->getOrCreateDataFile($table);
            $this->driveManager->updateFile($fileId, json_encode($data, JSON_PRETTY_PRINT));
            $this->writeLocalCache($table, $data);
            return $data;
        } finally {
            $this->driveManager->releaseLock($table);
        }
    }

    public function insert($table, $record) {
        $newId = $this->generateUUID();
        $userId = $_SESSION['user_id'] ?? 'system';
        $this->transaction($table, function ($data) use (&$record, $newId, $userId) {
            $now = date('Y-m-d H:i:s');
            $record['id']         = $newId;
            $record['created_at'] = $now;
            $record['created_by'] = $userId;
            $record['updated_at'] = $now;
            $record['updated_by'] = $userId;
            $data['records'][] = $record;
            return $data;
        });
        return $newId;
    }

    public function update($table, $id, array $changes) {
        $found = false;
        $userId = $_SESSION['user_id'] ?? 'system';
        $this->transaction($table, function ($data) use ($id, $changes, $userId, &$found) {
            foreach ($data['records'] as &$rec) {
                if (($rec['id'] ?? null) === $id) {
                    $rec = array_merge($rec, $changes);
                    $rec['updated_at'] = date('Y-m-d H:i:s');
                    $rec['updated_by'] = $userId;
                    $found = true;
                    break;
                }
            }
            unset($rec);
            return $data;
        });
        return $found;
    }

    // Spec section 33: never hard-delete critical records — mark instead.
    public function softDelete($table, $id) {
        return $this->update($table, $id, ['status' => 'deleted']);
    }

    public function findById($table, $id) {
        $records = $this->read($table)['records'] ?? [];
        foreach ($records as $rec) {
            if (($rec['id'] ?? null) === $id) return $rec;
        }
        return null;
    }

    // ---------------------------------------------------------------
    // Manual "Sync Now" — pulls every table fresh from Drive into cache.
    // ---------------------------------------------------------------

    public function syncNow($tables = null) {
        $tables = $tables ?: ['medicines', 'batches', 'sales', 'sales_returns', 'purchases', 'purchase_returns',
                               'customers', 'suppliers', 'expenses', 'stock_adjustments', 'users', 'payments',
                               'settings', 'audit_logs'];
        $results = [];
        foreach ($tables as $table) {
            try {
                $this->pullFromDrive($table);
                $results[$table] = 'ok';
            } catch (Exception $e) {
                $results[$table] = 'failed';
            }
        }
        return $results;
    }

    private function generateUUID() {
        return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }
}

$db = new JsonDB($gDrive);
