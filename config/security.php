<?php
// ---------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------
function generate_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token($token) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', (string) ($token ?? ''))) {
        http_response_code(403);
        die('CSRF Token Validation Failed!');
    }
}

// ---------------------------------------------------------------
// Output escaping — always escape when PRINTING data into HTML.
// ---------------------------------------------------------------
function sanitize_output($data) {
    return htmlspecialchars((string) ($data ?? ''), ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------
// Input normalization — strips tags and trims, but does NOT
// html-encode. Encoding belongs at output time (sanitize_output)
// only: encoding on input corrupts stored data (e.g. a medicine
// name containing "&" or "'") and causes double-encoding when the
// value is later escaped again for display.
// ---------------------------------------------------------------
function sanitize_input($data) {
    if (is_array($data)) return array_map('sanitize_input', $data);
    return trim(strip_tags((string) $data));
}

function hash_password($password) { return password_hash($password, PASSWORD_BCRYPT); }
function verify_password($password, $hash) { return password_verify($password, $hash); }

// ---------------------------------------------------------------
// Login attempt rate limiting (spec section 31).
// Stored per "username|ip" so brute-forcing one account, or
// hammering from one IP with many usernames, both get throttled.
// ---------------------------------------------------------------
const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_LOCKOUT_SECONDS = 900; // 15 minutes

function login_attempts_path() {
    return CACHE_PATH . 'login_attempts.json';
}

function login_identifier($username) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return strtolower(trim($username)) . '|' . $ip;
}

function load_login_attempts() {
    $file = login_attempts_path();
    if (!file_exists($file)) return [];
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

function save_login_attempts($data) {
    file_put_contents(login_attempts_path(), json_encode($data));
}

// Returns false if not locked, or the number of seconds remaining if locked.
function is_login_locked($username) {
    $attempts = load_login_attempts();
    $entry = $attempts[login_identifier($username)] ?? null;
    if ($entry && ($entry['locked_until'] ?? 0) > time()) {
        return $entry['locked_until'] - time();
    }
    return false;
}

function record_failed_login($username) {
    $key = login_identifier($username);
    $attempts = load_login_attempts();
    $entry = $attempts[$key] ?? ['count' => 0, 'locked_until' => 0];
    $entry['count']++;
    if ($entry['count'] >= LOGIN_MAX_ATTEMPTS) {
        $entry['locked_until'] = time() + LOGIN_LOCKOUT_SECONDS;
        $entry['count'] = 0;
    }
    $attempts[$key] = $entry;
    save_login_attempts($attempts);
}

function clear_login_attempts($username) {
    $attempts = load_login_attempts();
    unset($attempts[login_identifier($username)]);
    save_login_attempts($attempts);
}
