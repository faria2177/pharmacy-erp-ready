<?php
/**
 * GoogleDriveManager
 * Handles all Google Drive access: auth, idempotent folder/file setup,
 * file read/write/update, and an advisory lock (implemented as a Drive
 * file) so 2-3 concurrent employees never overwrite each other's writes.
 */
class GoogleDriveManager {
    private $client;
    private $service;
    private $tokenPath;
    private $rootFolderIdPath;
    private $dbFolderIdPath;
    private $fileIdCachePath;
    private $fileIdCache = [];

    const ROOT_FOLDER_NAME = 'PHARMACY_SYSTEM';
    const DB_FOLDER_NAME   = 'DATABASE';
    const FOLDER_MIME      = 'application/vnd.google-apps.folder';

    public function __construct() {
        $this->tokenPath        = STORAGE_PATH . 'token.json';
        $this->rootFolderIdPath = CACHE_PATH . 'root_folder_id.txt';
        $this->dbFolderIdPath   = CACHE_PATH . 'db_folder_id.txt';
        $this->fileIdCachePath  = CACHE_PATH . '_file_ids.json';

        $this->client = new Google_Client();
        $this->client->setApplicationName('Pharmacy Management System');
        // DRIVE_FILE scope = app can only see files/folders it created itself (least privilege).
        $this->client->setScopes([Google_Service_Drive::DRIVE_FILE]);

        $credPath = STORAGE_PATH . 'credentials.json';
        if (!file_exists($credPath)) {
            die("Error: credentials.json not found in /storage/ folder.");
        }
        $this->client->setAuthConfig($credPath);
        $this->client->setAccessType('offline');
        $this->client->setPrompt('select_account consent');

        if (file_exists($this->tokenPath)) {
            $accessToken = json_decode(file_get_contents($this->tokenPath), true);
            if (is_array($accessToken)) {
                $this->client->setAccessToken($accessToken);
            }
        }

        // Refresh expired token, but never lose the refresh_token itself
        // (Google's refresh response usually omits it — earlier code silently
        // overwrote the stored token and could brick auth after first refresh).
        if ($this->client->getAccessToken() && $this->client->isAccessTokenExpired()) {
            $refreshToken = $this->client->getRefreshToken();
            if ($refreshToken) {
                $newToken = $this->client->fetchAccessTokenWithRefreshToken($refreshToken);
                if (!isset($newToken['refresh_token'])) {
                    $newToken['refresh_token'] = $refreshToken;
                }
                file_put_contents($this->tokenPath, json_encode($newToken));
                $this->client->setAccessToken($newToken);
            }
        }

        $this->service = new Google_Service_Drive($this->client);

        if (file_exists($this->fileIdCachePath)) {
            $decoded = json_decode(file_get_contents($this->fileIdCachePath), true);
            $this->fileIdCache = is_array($decoded) ? $decoded : [];
        }
    }

    public function isAuthenticated() {
        $token = $this->client->getAccessToken();
        return $token && !$this->client->isAccessTokenExpired();
    }

    public function getAuthUrl() { return $this->client->createAuthUrl(); }

    public function authenticate($authCode) {
        $token = $this->client->fetchAccessTokenWithAuthCode($authCode);
        if (isset($token['error'])) return false;
        $this->client->setAccessToken($token);
        file_put_contents($this->tokenPath, json_encode($token));
        return true;
    }

    // ---------------------------------------------------------------
    // Folder helpers (idempotent — safe to call setupDrive() many times)
    // ---------------------------------------------------------------

    private function escapeQueryValue($value) {
        return str_replace("'", "\\'", $value);
    }

    public function findFolder($name, $parentId = null) {
        $q = "mimeType='" . self::FOLDER_MIME . "' and name='" . $this->escapeQueryValue($name) . "' and trashed=false";
        if ($parentId) $q .= " and '" . $parentId . "' in parents";
        $result = $this->service->files->listFiles([
            'q' => $q, 'fields' => 'files(id, name)', 'pageSize' => 1
        ]);
        $files = $result->getFiles();
        return count($files) > 0 ? $files[0]->getId() : null;
    }

    public function findOrCreateFolder($name, $parentId = null) {
        $id = $this->findFolder($name, $parentId);
        return $id ?: $this->createFolder($name, $parentId);
    }

    public function createFolder($name, $parentId = null) {
        $metadata = ['name' => $name, 'mimeType' => self::FOLDER_MIME];
        if ($parentId) $metadata['parents'] = [$parentId];
        $folder = $this->service->files->create(new Google_Service_Drive_DriveFile($metadata), ['fields' => 'id']);
        return $folder->id;
    }

    public function fileExists($fileId) {
        try {
            $f = $this->service->files->get($fileId, ['fields' => 'id, trashed']);
            return !$f->getTrashed();
        } catch (Exception $e) {
            return false;
        }
    }

    public function getRootFolderId() {
        if (file_exists($this->rootFolderIdPath)) {
            $id = trim(file_get_contents($this->rootFolderIdPath));
            if ($id && $this->fileExists($id)) return $id;
        }
        $id = $this->findOrCreateFolder(self::ROOT_FOLDER_NAME);
        file_put_contents($this->rootFolderIdPath, $id);
        return $id;
    }

    public function getDatabaseFolderId() {
        if (file_exists($this->dbFolderIdPath)) {
            $id = trim(file_get_contents($this->dbFolderIdPath));
            if ($id && $this->fileExists($id)) return $id;
        }
        $id = $this->findOrCreateFolder(self::DB_FOLDER_NAME, $this->getRootFolderId());
        file_put_contents($this->dbFolderIdPath, $id);
        return $id;
    }

    // ---------------------------------------------------------------
    // File helpers
    // ---------------------------------------------------------------

    public function findFile($name, $parentId) {
        if (isset($this->fileIdCache[$name]) && $this->fileExists($this->fileIdCache[$name])) {
            return $this->fileIdCache[$name];
        }
        $q = "name='" . $this->escapeQueryValue($name) . "' and '" . $parentId . "' in parents and trashed=false";
        $result = $this->service->files->listFiles(['q' => $q, 'fields' => 'files(id, name)', 'pageSize' => 1]);
        $files = $result->getFiles();
        if (count($files) > 0) {
            $id = $files[0]->getId();
            $this->cacheFileId($name, $id);
            return $id;
        }
        return null;
    }

    private function cacheFileId($name, $id) {
        $this->fileIdCache[$name] = $id;
        file_put_contents($this->fileIdCachePath, json_encode($this->fileIdCache));
    }

    private function uncacheFileId($name) {
        unset($this->fileIdCache[$name]);
        file_put_contents($this->fileIdCachePath, json_encode($this->fileIdCache));
    }

    public function uploadFile($name, $content, $folderId, $mimeType = 'application/json') {
        $fileMetadata = new Google_Service_Drive_DriveFile(['name' => $name, 'parents' => [$folderId]]);
        $file = $this->service->files->create($fileMetadata, [
            'data' => $content, 'mimeType' => $mimeType, 'uploadType' => 'multipart', 'fields' => 'id'
        ]);
        $this->cacheFileId($name, $file->id);
        return $file->id;
    }

    // Overwrites an existing Drive file's content (was completely missing before —
    // without this, every write would just keep creating duplicate files).
    public function updateFile($fileId, $content, $mimeType = 'application/json') {
        $file = new Google_Service_Drive_DriveFile();
        $this->service->files->update($fileId, $file, [
            'data' => $content, 'mimeType' => $mimeType, 'uploadType' => 'multipart'
        ]);
        return true;
    }

    public function downloadFile($fileId) {
        $response = $this->service->files->get($fileId, ['alt' => 'media']);
        return (string) $response->getBody();
    }

    public function deleteFile($fileId) {
        try {
            $this->service->files->delete($fileId);
        } catch (Exception $e) {
            // already gone — fine
        }
    }

    // Find a table's JSON file inside DATABASE/, creating it with default
    // content the first time it's needed.
    public function getOrCreateDataFile($tableName) {
        $dbFolderId = $this->getDatabaseFolderId();
        $fileName = $tableName . '.json';
        $fileId = $this->findFile($fileName, $dbFolderId);
        if ($fileId) return $fileId;
        $defaultContent = json_encode([
            'records' => [],
            'meta' => ['version' => 0, 'last_updated' => date('Y-m-d H:i:s')]
        ]);
        return $this->uploadFile($fileName, $defaultContent, $dbFolderId);
    }

    // ---------------------------------------------------------------
    // Advisory lock — a small Drive file acts as a mutex so two employees
    // writing at the same moment can't silently overwrite each other.
    // ---------------------------------------------------------------

    public function acquireLock($tableName, $maxWaitSeconds = 10, $staleSeconds = 30) {
        $dbFolderId = $this->getDatabaseFolderId();
        $lockName = $tableName . '.lock';
        $waited = 0.0;

        while ($waited < $maxWaitSeconds) {
            $existingId = $this->findFile($lockName, $dbFolderId);

            if (!$existingId) {
                $lockContent = json_encode(['locked_at' => time(), 'by' => $_SESSION['user_id'] ?? 'system']);
                return $this->uploadFile($lockName, $lockContent, $dbFolderId);
            }

            // Someone else holds the lock — check whether it's stale
            // (e.g. a crashed request never released it).
            try {
                $data = json_decode($this->downloadFile($existingId), true);
                $lockedAt = $data['locked_at'] ?? 0;
                if ((time() - $lockedAt) > $staleSeconds) {
                    $this->deleteFile($existingId);
                    $this->uncacheFileId($lockName);
                    continue; // retry immediately, we just freed it
                }
            } catch (Exception $e) {
                $this->deleteFile($existingId);
                $this->uncacheFileId($lockName);
                continue;
            }

            usleep(400000); // 0.4s
            $waited += 0.4;
        }

        throw new Exception("System is busy (another employee is saving '$tableName'). Please try again.");
    }

    public function releaseLock($tableName) {
        $dbFolderId = $this->getDatabaseFolderId();
        $lockName = $tableName . '.lock';
        $lockFileId = $this->findFile($lockName, $dbFolderId);
        if ($lockFileId) {
            $this->deleteFile($lockFileId);
            $this->uncacheFileId($lockName);
        }
    }

    // ---------------------------------------------------------------
    // Backup folder helpers
    // ---------------------------------------------------------------

    public function getBackupsRootFolderId() {
        return $this->findOrCreateFolder('BACKUPS', $this->getRootFolderId());
    }

    public function getProductImagesFolderId() {
        $docsId = $this->findOrCreateFolder('DOCUMENTS', $this->getRootFolderId());
        return $this->findOrCreateFolder('product_images', $docsId);
    }

    public function getBackupFolderId($type) {
        // $type: DAILY, WEEKLY, MONTHLY — MANUAL backups live directly under BACKUPS/
        $backupsRoot = $this->getBackupsRootFolderId();
        if (!in_array($type, ['DAILY', 'WEEKLY', 'MONTHLY'], true)) {
            return $backupsRoot;
        }
        return $this->findOrCreateFolder($type, $backupsRoot);
    }

    // Files in a folder, newest first.
    public function listFilesInFolder($folderId) {
        $result = $this->service->files->listFiles([
            'q' => "'" . $folderId . "' in parents and trashed=false",
            'fields' => 'files(id, name, createdTime, size)',
            'orderBy' => 'createdTime desc',
            'pageSize' => 100,
        ]);
        $files = [];
        foreach ($result->getFiles() as $f) {
            $files[] = ['id' => $f->getId(), 'name' => $f->getName(), 'createdTime' => $f->getCreatedTime(), 'size' => $f->getSize()];
        }
        return $files;
    }

    // ---------------------------------------------------------------
    // Setup — safe to run more than once, never creates duplicate folders/files
    // ---------------------------------------------------------------

    public function setupDrive() {
        $rootFolderId = $this->getRootFolderId();
        $this->getDatabaseFolderId();

        $tables = ['medicines', 'batches', 'sales', 'sales_returns', 'purchases', 'purchase_returns',
                   'customers', 'suppliers', 'expenses', 'stock_adjustments', 'users', 'payments',
                   'settings', 'audit_logs'];
        foreach ($tables as $table) {
            $this->getOrCreateDataFile($table);
        }

        $docsId = $this->findOrCreateFolder('DOCUMENTS', $rootFolderId);
        $this->findOrCreateFolder('invoices', $docsId);
        $this->findOrCreateFolder('prescriptions', $docsId);
        $this->findOrCreateFolder('product_images', $docsId);
        $this->findOrCreateFolder('attachments', $docsId);

        $backupsId = $this->findOrCreateFolder('BACKUPS', $rootFolderId);
        $this->findOrCreateFolder('DAILY', $backupsId);
        $this->findOrCreateFolder('WEEKLY', $backupsId);
        $this->findOrCreateFolder('MONTHLY', $backupsId);

        $this->findOrCreateFolder('REPORTS', $rootFolderId);

        return true;
    }
}

$gDrive = new GoogleDriveManager();
