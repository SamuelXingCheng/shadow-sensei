<?php
// db.php

require_once __DIR__ . '/auth.php';
authStartSession();
$config = require_once __DIR__ . '/config.php';
if (!is_array($config)) $config = require __DIR__ . '/config.php'; // 已經被別的檔案載入過時 require_once 只回 true

// 1. 切換語言
if (isset($_GET['set_lang'])) {
    $allowedLangs = ['ja', 'en'];
    if (in_array($_GET['set_lang'], $allowedLangs)) {
        $_SESSION['target_lang'] = $_GET['set_lang'];
    }
    $currentUrl = strtok($_SERVER["REQUEST_URI"], '?');
    header("Location: " . $currentUrl);
    exit;
}

// 2. 一定要登入（login.php 不走這裡）。目前使用者就是登入的人，不能再用 ?u= 或 cookie 切換。
$_SESSION['user_id'] = authRequire($config);

// 3. 預設值設定
if (!isset($_SESSION['target_lang'])) {
    $_SESSION['target_lang'] = 'ja';
}

define('CURRENT_LANG', $_SESSION['target_lang']);
define('TTS_LANG_CODE', CURRENT_LANG === 'ja' ? 'ja-JP' : 'en-US');
define('CURRENT_USER_ID', $_SESSION['user_id']);

// 之後的程式只讀 session、不寫：先放掉 session 鎖。PHP 同一個人的請求會排隊等 session，
// 不放的話一個慢的請求（例如請 AI 造例句、出題要好幾秒）會讓評分、播放語音、換頁全部跟著等。
session_write_close();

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