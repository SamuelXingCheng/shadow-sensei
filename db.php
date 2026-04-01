<?php
// db.php (正式版：安全讀取 .env + 多語系支援)

// 1. 啟動 Session 以記憶使用者的語言設定
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 2. 處理切換語言的請求 (若網址帶有 ?set_lang=en 或 ?set_lang=ja)
if (isset($_GET['set_lang'])) {
    $allowedLangs = ['ja', 'en'];
    if (in_array($_GET['set_lang'], $allowedLangs)) {
        $_SESSION['target_lang'] = $_GET['set_lang'];
    }
    // 切換後去除網址參數，重新導向回原頁面，維持網址乾淨
    $currentUrl = strtok($_SERVER["REQUEST_URI"], '?');
    header("Location: " . $currentUrl);
    exit;
}

// 3. 預設語言為日文 (若無設定過)
if (!isset($_SESSION['target_lang'])) {
    $_SESSION['target_lang'] = 'ja';
}

// 4. 定義全域常數，讓整個系統隨時知道現在的語境
define('CURRENT_LANG', $_SESSION['target_lang']); 
// 設定傳給 TTS API 的語系代碼 (日文: ja-JP, 英文: en-US)
define('TTS_LANG_CODE', CURRENT_LANG === 'ja' ? 'ja-JP' : 'en-US');

// 5. 原本的資料庫連線邏輯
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