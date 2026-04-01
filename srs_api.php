<?php
// srs_api.php
require_once 'db.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'Invalid request method']);
    exit;
}

$sentenceId = isset($_POST['sentence_id']) ? (int)$_POST['sentence_id'] : 0;
$score = isset($_POST['score']) ? (int)$_POST['score'] : 0;
// 接收前端傳來的是聽力還是口說模式 (預設為口說)
$mode = isset($_POST['mode']) ? $_POST['mode'] : 'speaking'; 

if ($sentenceId <= 0 || $score < 1 || $score > 4) {
    echo json_encode(['error' => 'Invalid parameters']);
    exit;
}

try {
    // 🚀 新增安全防護：確認該句子的 ID 真的存在於資料庫中，防止寫入孤兒資料
    $checkStmt = $pdo->prepare("SELECT id FROM sentences WHERE id = ?");
    $checkStmt->execute([$sentenceId]);
    if (!$checkStmt->fetch()) {
        echo json_encode(['error' => '找不到指定的句子，無法寫入進度']);
        exit;
    }

    // 1. 查詢該句子在「特定模式」下的歷史進度
    $stmt = $pdo->prepare("SELECT * FROM user_progress WHERE sentence_id = ? AND review_mode = ?");
    $stmt->execute([$sentenceId, $mode]);
    $progress = $stmt->fetch();

    // 預設初始值
    $easeFactor = 2.5;
    $intervalDays = 0;
    $repetitions = 0;

    if ($progress) {
        $easeFactor = (float)$progress['ease_factor'];
        $intervalDays = (int)$progress['interval_days'];
        $repetitions = (int)$progress['repetitions'];
    }

    // 2. 核心優化 SRS 演算法 (SM-2)
    if ($score === 1) { 
        // 忘記 (Again)
        $repetitions = 0;
        $intervalDays = 0; // 歸零，明天（或稍後）重考
        $easeFactor -= 0.2;
    } 
    elseif ($score === 2) { 
        // 困難 (Hard)
        $intervalDays = $intervalDays > 0 ? ceil($intervalDays * 1.2) : 1;
        $easeFactor -= 0.15;
        // 連續答對次數不變，維持學習狀態
    } 
    elseif ($score === 3) { 
        // 記得 (Good)
        if ($repetitions === 0) {
            $intervalDays = 1;
        } elseif ($repetitions === 1) {
            $intervalDays = 3;
        } else {
            $intervalDays = ceil($intervalDays * $easeFactor);
        }
        $repetitions++;
    } 
    elseif ($score === 4) { 
        // 太簡單 (Easy)
        if ($repetitions === 0) {
            $intervalDays = 4; // 初次就覺得太簡單，直接跳 4 天
        } else {
            $intervalDays = ceil($intervalDays * $easeFactor * 1.3);
        }
        $repetitions++;
        $easeFactor += 0.15;
    }

    // 3. 實作優化限制 (保底與上限)
    if ($easeFactor < 1.3) $easeFactor = 1.3; // 避免地獄卡片
    if ($intervalDays > 180) $intervalDays = 180; // 最長半年複習一次

    // 計算下一次出現的精確時間
    $nextReviewTime = date('Y-m-d H:i:s', strtotime("+{$intervalDays} days"));

    // 4. 寫入或更新資料庫
    if ($progress) {
        $updateStmt = $pdo->prepare("
            UPDATE user_progress 
            SET ease_factor = ?, interval_days = ?, repetitions = ?, next_review_time = ?, last_reviewed_at = NOW() 
            WHERE id = ?
        ");
        $updateStmt->execute([
            $easeFactor, $intervalDays, $repetitions, $nextReviewTime, $progress['id']
        ]);
    } else {
        $insertStmt = $pdo->prepare("
            INSERT INTO user_progress (sentence_id, review_mode, ease_factor, interval_days, repetitions, next_review_time, last_reviewed_at) 
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $insertStmt->execute([
            $sentenceId, $mode, $easeFactor, $intervalDays, $repetitions, $nextReviewTime
        ]);
    }

    echo json_encode([
        'success' => true, 
        'new_interval' => $intervalDays,
        'next_review' => $nextReviewTime
    ]);

} catch (Exception $e) {
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
}