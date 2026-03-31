<?php
// db.php (正式版：安全讀取 .env)

$config = require_once __DIR__ . '/config.php';

// 根據剛才的測試結果，這裡維持 localhost 即可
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