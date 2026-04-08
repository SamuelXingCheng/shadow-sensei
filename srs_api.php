<?php
// srs_api.php
ob_start(); // 開啟輸出緩衝，防止其他檔案有空白字元干擾 JSON
require_once 'db.php';

// 清除緩衝區，確保只輸出純淨的 JSON
ob_clean();
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'Invalid request method']);
    exit;
}
// 1. 接收變數區段，加入 dictation_passed
$sentenceId = isset($_POST['sentence_id']) ? (int)$_POST['sentence_id'] : 0;
$score = isset($_POST['score']) ? (int)$_POST['score'] : 0;
$mode = isset($_POST['mode']) ? $_POST['mode'] : 'speaking';
$dictationPassed = isset($_POST['dictation_passed']) ? (int)$_POST['dictation_passed'] : 1;

if ($sentenceId <= 0 || $score < 1 || $score > 4) {
    echo json_encode(['error' => 'Invalid parameters']);
    exit;
}

try {
    $checkStmt = $pdo->prepare("SELECT id FROM sentences WHERE id = ?");
    $checkStmt->execute([$sentenceId]);
    if (!$checkStmt->fetch()) {
        echo json_encode(['error' => '找不到指定的句子，無法寫入進度']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM user_progress WHERE sentence_id = ? AND review_mode = ?");
    $stmt->execute([$sentenceId, $mode]);
    $progress = $stmt->fetch();

    $easeFactor = 2.5;
    $intervalDays = 0;
    $repetitions = 0;
// 2. 寫入資料庫區段，將 dictation_passed 加入 SQL 語法中
    if ($progress) {
        $updateStmt = $pdo->prepare("
            UPDATE user_progress 
            SET ease_factor = ?, interval_days = ?, repetitions = ?, next_review_time = ?, last_reviewed_at = NOW(), dictation_passed = ? 
            WHERE id = ?
        ");
        $updateStmt->execute([$easeFactor, $intervalDays, $repetitions, $nextReviewTime, $dictationPassed, $progress['id']]);
    } else {
        $insertStmt = $pdo->prepare("
            INSERT INTO user_progress (sentence_id, review_mode, ease_factor, interval_days, repetitions, next_review_time, last_reviewed_at, dictation_passed) 
            VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $insertStmt->execute([$sentenceId, $mode, $easeFactor, $intervalDays, $repetitions, $nextReviewTime, $dictationPassed]);
    }

    // SM-2 演算法
    if ($score === 1) { 
        $repetitions = 0;
        $intervalDays = 0; 
        $easeFactor -= 0.2;
    } elseif ($score === 2) { 
        $intervalDays = $intervalDays > 0 ? ceil($intervalDays * 1.2) : 1;
        $easeFactor -= 0.15;
    } elseif ($score === 3) { 
        if ($repetitions === 0) $intervalDays = 1;
        elseif ($repetitions === 1) $intervalDays = 3;
        else $intervalDays = ceil($intervalDays * $easeFactor);
        $repetitions++;
    } elseif ($score === 4) { 
        if ($repetitions === 0) $intervalDays = 4;
        else $intervalDays = ceil($intervalDays * $easeFactor * 1.3);
        $repetitions++;
        $easeFactor += 0.15;
    }

    if ($easeFactor < 1.3) $easeFactor = 1.3; 
    if ($intervalDays > 180) $intervalDays = 180; 

    $nextReviewTime = date('Y-m-d H:i:s', strtotime("+{$intervalDays} days"));

    if ($progress) {
        $updateStmt = $pdo->prepare("
            UPDATE user_progress 
            SET ease_factor = ?, interval_days = ?, repetitions = ?, next_review_time = ?, last_reviewed_at = NOW() 
            WHERE id = ?
        ");
        $updateStmt->execute([$easeFactor, $intervalDays, $repetitions, $nextReviewTime, $progress['id']]);
    } else {
        $insertStmt = $pdo->prepare("
            INSERT INTO user_progress (sentence_id, review_mode, ease_factor, interval_days, repetitions, next_review_time, last_reviewed_at) 
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $insertStmt->execute([$sentenceId, $mode, $easeFactor, $intervalDays, $repetitions, $nextReviewTime]);
    }

    // 成功回傳
    echo json_encode([
        'success' => true, 
        'new_interval' => $intervalDays,
        'next_review' => $nextReviewTime
    ]);

} catch (PDOException $e) {
    echo json_encode(['error' => '資料庫寫入異常: ' . $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(['error' => '系統發生異常: ' . $e->getMessage()]);
}