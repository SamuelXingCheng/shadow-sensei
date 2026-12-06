<?php
// auth.php
// 登入：只有 AUTH_USERS 裡的人能用。密碼放在 config.php 的 LOGIN_PASSWORDS（建議放 password_hash 產生的雜湊）。
// 登入後發一個簽章過的 cookie，記住一年；改密碼後舊的 cookie 和登入狀態都會失效。

const AUTH_USERS = [1 => '信呈', 2 => '倚恩'];
const AUTH_COOKIE = 'ss_auth';
const AUTH_DAYS = 365;

function authPasswords(array $config) {
    $p = $config['LOGIN_PASSWORDS'] ?? [];
    return is_array($p) ? $p : [];
}

// 至少一個人有設密碼
function authConfigured(array $config) {
    foreach (authPasswords($config) as $uid => $pw) if (isset(AUTH_USERS[$uid]) && (string)$pw !== '') return true;
    return false;
}

function authVerify(array $config, int $uid, string $password) {
    if (!isset(AUTH_USERS[$uid])) return false;
    $stored = (string)(authPasswords($config)[$uid] ?? '');
    if ($stored === '' || $password === '') return false;
    if (preg_match('/^\$(2y|2a|argon2i|argon2id)\$/', $stored)) return password_verify($password, $stored);
    return hash_equals($stored, $password); // 直接寫明碼也能用，但建議換成雜湊
}

// 簽章用的金鑰：跟這個人的密碼和主機設定綁在一起，改密碼就換一把
function authKey(array $config, int $uid) {
    return hash('sha256', 'shadow-sensei-auth|' . $uid . '|' . (authPasswords($config)[$uid] ?? '') . '|'
        . ($config['DB_PASS'] ?? '') . '|' . ($config['GEMINI_API_KEY'] ?? '') . '|' . ($config['AUTH_SECRET'] ?? ''), true);
}

function authFingerprint(array $config, int $uid) {
    return substr(hash_hmac('sha256', 'session', authKey($config, $uid)), 0, 16);
}

function authHttps() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

// cookie 只給這個網站所在的資料夾（例如 /jp-driller/），不會送到同網域的其他網站
function authCookiePath() {
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($dir, '/') . '/';
}

function authCookieOptions($expires) {
    return ['expires' => $expires, 'path' => authCookiePath(), 'httponly' => true, 'samesite' => 'Lax', 'secure' => authHttps()];
}

function authStartSession() {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params(['lifetime' => 0, 'path' => authCookiePath(), 'httponly' => true, 'samesite' => 'Lax', 'secure' => authHttps()]);
        session_start();
    }
}

function authLogin(array $config, int $uid) {
    session_regenerate_id(true);
    $_SESSION['auth_uid'] = $uid;
    $_SESSION['auth_fp'] = authFingerprint($config, $uid);
    $exp = time() + AUTH_DAYS * 86400;
    $payload = $uid . '.' . $exp;
    setcookie(AUTH_COOKIE, $payload . '.' . hash_hmac('sha256', $payload, authKey($config, $uid)), authCookieOptions($exp));
}

function authLogout() {
    unset($_SESSION['auth_uid'], $_SESSION['auth_fp'], $_SESSION['user_id']);
    setcookie(AUTH_COOKIE, '', authCookieOptions(time() - 3600));
    session_regenerate_id(true);
}

function authFromCookie(array $config) {
    $parts = explode('.', (string)($_COOKIE[AUTH_COOKIE] ?? ''));
    if (count($parts) !== 3) return 0;
    [$uid, $exp, $sig] = $parts;
    $uid = (int)$uid;
    if (!isset(AUTH_USERS[$uid]) || (int)$exp < time()) return 0;
    if ((string)(authPasswords($config)[$uid] ?? '') === '') return 0;
    return hash_equals(hash_hmac('sha256', $uid . '.' . (int)$exp, authKey($config, $uid)), $sig) ? $uid : 0;
}

// 目前登入的人；沒登入回 0
function authCurrentUser(array $config) {
    $uid = (int)($_SESSION['auth_uid'] ?? 0);
    if ($uid && isset(AUTH_USERS[$uid]) && (string)(authPasswords($config)[$uid] ?? '') !== ''
        && hash_equals(authFingerprint($config, $uid), (string)($_SESSION['auth_fp'] ?? ''))) return $uid;
    if ($uid) unset($_SESSION['auth_uid'], $_SESSION['auth_fp']);
    $uid = authFromCookie($config);
    if ($uid) {
        session_regenerate_id(true);
        $_SESSION['auth_uid'] = $uid;
        $_SESSION['auth_fp'] = authFingerprint($config, $uid);
    }
    return $uid;
}

// 沒登入：網頁轉到登入頁，API 回 401
function authRequire(array $config) {
    $uid = authCurrentUser($config);
    if ($uid) return $uid;
    $wantsPage = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') !== false;
    if (!$wantsPage) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => '請先登入', 'message' => '請先登入', 'login' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? ''));
    exit;
}
