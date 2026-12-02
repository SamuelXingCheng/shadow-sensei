<?php
// archive_api.php
// 句子封存 / 取消封存（每個使用者各自封存）
// 封存是分模式的：在聽力封存，口說還是會出現
// POST: action = archive | unarchive, sentence_id = 句子 ID, mode = listening | speaking | output | fsi
ob_start();
require_once 'db.php';
ob_clean();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => '無效的請求方法']);
    exit;
}

$action = $_POST['action'] ?? '';
$sentenceId = isset($_POST['sentence_id']) ? (int)$_POST['sentence_id'] : 0;
$mode = $_POST['mode'] ?? '';

if (!in_array($action, ['archive', 'unarchive'], true) || $sentenceId <= 0
    || !in_array($mode, ['listening', 'speaking', 'output', 'fsi'], true)) {
    echo json_encode(['success' => false, 'error' => '參數傳遞錯誤']);
    exit;
}

try {
    if ($action === 'archive') {
        $check = $pdo->prepare("SELECT id FROM sentences WHERE id = ?");
        $check->execute([$sentenceId]);
        if (!$check->fetch()) {
            echo json_encode(['success' => false, 'error' => '找不到指定的句子']);
            exit;
        }
        $stmt = $pdo->prepare("INSERT IGNORE INTO sentence_archives (user_id, sentence_id, review_mode) VALUES (?, ?, ?)");
        $stmt->execute([CURRENT_USER_ID, $sentenceId, $mode]);
    } else {
        $stmt = $pdo->prepare("DELETE FROM sentence_archives WHERE user_id = ? AND sentence_id = ? AND review_mode = ?");
        $stmt->execute([CURRENT_USER_ID, $sentenceId, $mode]);
    }
    echo json_encode(['success' => true, 'archived' => $action === 'archive', 'mode' => $mode]);
} catch (Exception $e) {
    error_log("封存操作失敗: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => '資料庫寫入異常，請確認已執行 migrations/2026-12-02_add_sentence_archives.sql']);
}
