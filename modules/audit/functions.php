<?php
/**
 * Shared audit trail helper (spec section 30).
 * Logging failures never block the actual operation that triggered them.
 */
function log_audit($db, $action, $description) {
    try {
        $db->insert('audit_logs', [
            'action' => $action,
            'description' => $description,
            'user' => $_SESSION['user_name'] ?? 'system',
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]);
    } catch (Exception $e) {
        // never let audit logging break the real operation
    }
}
