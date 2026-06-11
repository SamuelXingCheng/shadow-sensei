<?php
// db.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. 原本的切換語言邏輯...
if (isset($_GET['set_lang'])) {
    $allowedLangs = ['ja', 'en'];
    if (in_array($_GET['set_lang'], $allowedLangs)) {
        $_SESSION['target_lang'] = $_GET['set_lang'];
    }
    $currentUrl = strtok($_SERVER["REQUEST_URI"], '?');
    header("Location: " . $currentUrl);
    exit;
}

// 🚀 2. 新增：隱藏版切換使用者邏輯 (網址帶入 ?u=2)
if (isset($_GET['u'])) {
    $allowedUsers = [1, 2]; // 1 = 你, 2 = 太太
    if (in_array((int)$_GET['u'], $allowedUsers)) {
        $_SESSION['user_id'] = (int)$_GET['u'];
        // 🚀 終極解法：寫入 Cookie，保存 10 年！讓這台手機永遠記住她是誰
        setcookie('user_id', (int)$_GET['u'], time() + (10 * 365 * 24 * 60 * 60), '/'); 
    }
    // 轉址清除參數，保持網址乾淨 (這行保留沒關係，因為已經存入 Cookie 了)
    $currentUrl = strtok($_SERVER["REQUEST_URI"], '?');
    header("Location: " . $currentUrl);
    exit;
}

// 3. 預設值設定
if (!isset($_SESSION['target_lang'])) {
    $_SESSION['target_lang'] = 'ja';
}

// 🚀 判斷當前使用者：優先看 Session，沒有的話找 Cookie，最後才預設為 1
if (!isset($_SESSION['user_id'])) {
    if (isset($_COOKIE['user_id']) && in_array((int)$_COOKIE['user_id'], [1, 2])) {
        $_SESSION['user_id'] = (int)$_COOKIE['user_id'];
    } else {
        $_SESSION['user_id'] = 1; // 預設你自己
    }
}

define('CURRENT_LANG', $_SESSION['target_lang']); 
define('TTS_LANG_CODE', CURRENT_LANG === 'ja' ? 'ja-JP' : 'en-US');
define('CURRENT_USER_ID', $_SESSION['user_id']);
$config = require_once __DIR__ . '/config.php';

$dbHost = $config['DB_HOST'] ?? 'localhost'; 
$dbName = $config['DB_NAME'] ?? 'wlqqsjda_jp_driller_db';
$dbUser = $config['DB_USER'] ?? '';
$dbPass = $config['DB_PASS'] ?? '';

$dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, $options);
} catch (\PDOException $e) {
    die('Database Connection Failed: ' . $e->getMessage());
}