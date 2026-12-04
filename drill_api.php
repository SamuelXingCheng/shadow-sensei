<?php
// drill_api.php
// 主題特訓的作答紀錄
// POST action=log, topic, item_key, prompt, answer, user_answer, is_correct, response_ms
// POST action=save_time, duration_sec：主題特訓的練習時間計入學習時數 (study_logs, study_mode = drill)
ob_start();
require_once 'db.php';
ob_clean();
header('Content-Type: application/json; charset=utf-8');

function respond($data) {
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_time') {
    $sec = (int)($_POST['duration_sec'] ?? 0);
    if ($sec <= 5 || $sec > 4 * 3600) respond(['success' => false, 'error' => '時間不合理']);
    try {
        $pdo->prepare("INSERT INTO study_logs (user_id, target_lang, study_mode, duration_sec) VALUES (?, ?, 'drill', ?)")
            ->execute([CURRENT_USER_ID, CURRENT_LANG, $sec]);
        respond(['success' => true]);
    } catch (PDOException $e) {
        respond(['success' => false, 'error' => '尚未執行 migrations/2026-12-03_add_drill_study_mode.sql']);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'log') {
    respond(['success' => false, 'error' => '無效的請求']);
}

$topic = $_POST['topic'] ?? '';
if (!in_array($topic, ['verb', 'adj', 'number', 'date', 'family', 'reltime', 'period', 'kosoado', 'color', 'adjword', 'en_irr', 'en_cmp', 'en_emo', 'en_prep', 'en_word'], true)) {
    respond(['success' => false, 'error' => '未知的主題']);
}
$itemKey = mb_substr(trim((string)($_POST['item_key'] ?? '')), 0, 100);
if ($itemKey === '') respond(['success' => false, 'error' => '缺少題目代號']);
$cut = fn($k) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, 100);
$ms = (int)($_POST['response_ms'] ?? 0);
$ms = ($ms > 0 && $ms < 600000) ? $ms : null;

try {
    $stmt = $pdo->prepare("
        INSERT INTO drill_logs (user_id, topic, item_key, prompt, answer, user_answer, is_correct, response_ms)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([CURRENT_USER_ID, $topic, $itemKey, $cut('prompt'), $cut('answer'), $cut('user_answer'), !empty($_POST['is_correct']) ? 1 : 0, $ms]);
    respond(['success' => true]);
} catch (PDOException $e) {
    // 還沒建表時不影響練習
    respond(['success' => false, 'error' => '紀錄失敗 (是否尚未執行 migrations/2026-12-03_add_drill_logs.sql？)']);
}
