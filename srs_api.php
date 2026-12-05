<?php
// srs_api.php
ob_start(); 
require_once 'db.php';

// 建立日誌寫入函數
$logFile = __DIR__ . '/srs_debug.log';
function writeLog($msg) {
    global $logFile;
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents($logFile, "[$timestamp] $msg\n", FILE_APPEND);
}

writeLog("=====================================");
writeLog("=== 收到新的評分請求 ===");
writeLog("POST 接收到的資料: " . json_encode($_POST, JSON_UNESCAPED_UNICODE));

// 系統自我修復：確保資料庫欄位存在
try {
    $pdo->query("SELECT dictation_passed FROM user_progress LIMIT 1");
} catch (Exception $e) {
    writeLog("修復：正在新增 dictation_passed 欄位");
    $pdo->exec("ALTER TABLE user_progress ADD COLUMN dictation_passed TINYINT(1) DEFAULT 1");
}

ob_clean(); // 清除前面的任何輸出，確保 JSON 乾淨
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    writeLog("錯誤：非 POST 請求");
    echo json_encode(['success' => false, 'error' => '無效的請求方法']);
    exit;
}

$sentenceId = isset($_POST['sentence_id']) ? (int)$_POST['sentence_id'] : 0;
$score = isset($_POST['score']) ? (int)$_POST['score'] : 0;
$mode = isset($_POST['mode']) ? $_POST['mode'] : 'speaking';
if (!in_array($mode, ['listening', 'speaking', 'output', 'fsi'], true)) $mode = 'speaking';
$dictationPassed = isset($_POST['dictation_passed']) ? (int)$_POST['dictation_passed'] : 1;
$isRelearn = !empty($_POST['is_relearn']) ? 1 : 0;

// 卡在哪 (只接受固定的代號)：vocab=單字不熟, listening=聽不懂, shadowing=跟讀卡卡, recall=想不出來, grammar=文法/變化不會
$allowedReasons = ['vocab', 'listening', 'shadowing', 'recall', 'grammar'];
$reasons = array_values(array_intersect($allowedReasons, explode(',', (string)($_POST['reasons'] ?? ''))));
$reasonsText = $reasons ? implode(',', $reasons) : null;

// 不熟的單字：前端用「、」分隔，去掉空白與重複，最多 255 字
$weakWords = [];
foreach (preg_split('/[、,，\s　]+/u', (string)($_POST['weak_words'] ?? '')) as $w) {
    $w = trim($w);
    if ($w !== '' && mb_strlen($w) <= 50) $weakWords[$w] = true;
}
$weakWordsText = $weakWords ? mb_substr(implode('、', array_keys($weakWords)), 0, 255) : null;

$userId = CURRENT_USER_ID;

if ($sentenceId <= 0 || $score < 1 || $score > 4) {
    writeLog("錯誤：參數異常 (SentenceID: $sentenceId, Score: $score)");
    echo json_encode(['success' => false, 'error' => '參數傳遞錯誤']);
    exit;
}

try {
    writeLog("開始處理句子 ID: $sentenceId, 模式: $mode");
    
    // 檢查句子是否存在
    $checkStmt = $pdo->prepare("SELECT id FROM sentences WHERE id = ?");
    $checkStmt->execute([$sentenceId]);
    if (!$checkStmt->fetch()) {
        writeLog("錯誤：找不到句子 ID $sentenceId");
        echo json_encode(['success' => false, 'error' => '找不到指定的句子']);
        exit;
    }

    // 取得舊有進度
    $stmt = $pdo->prepare("SELECT * FROM user_progress WHERE sentence_id = ? AND review_mode = ? AND user_id = ?");
    $stmt->execute([$sentenceId, $mode, $userId]);
    $progress = $stmt->fetch(PDO::FETCH_ASSOC);

    $easeFactor = $progress ? (float)$progress['ease_factor'] : 2.5;
    $intervalDays = $progress ? (int)$progress['interval_days'] : 0;
    $repetitions = $progress ? (int)$progress['repetitions'] : 0;
    
    writeLog("讀取進度成功 - 難度: $easeFactor, 間隔: $intervalDays, 次數: $repetitions");

    // 口說模式「聽不懂、但跟讀順」：口說本身沒問題，照流利排程；聽不懂的部分改排進聽力模式，今天就出現
    $routeToListening = $mode === 'speaking' && $score <= 2 && $reasons === ['listening'];
    $schedScore = $routeToListening ? 3 : $score;

    // SM-2 演算法計算
    if ($schedScore === 1) { 
        $repetitions = 0;
        $intervalDays = 0; 
        $easeFactor -= 0.2;
    } elseif ($schedScore === 2) { 
        // 勉強：間隔小幅拉長，難度係數只微降 (原本扣 0.15，按幾次勉強就會變成每天都出現)
        $intervalDays = $intervalDays > 0 ? (int)ceil($intervalDays * 1.2) : 1;
        $easeFactor -= 0.05;
    } elseif ($schedScore === 3) { 
        if ($repetitions === 0) $intervalDays = 1;
        elseif ($repetitions === 1) $intervalDays = 3;
        else $intervalDays = (int)ceil($intervalDays * $easeFactor);
        $repetitions++;
    } elseif ($schedScore === 4) { 
        if ($repetitions === 0) $intervalDays = 4;
        else $intervalDays = (int)ceil($intervalDays * $easeFactor * 1.3);
        $repetitions++;
        $easeFactor += 0.15;
    }

    $easeFactor = max(1.3, $easeFactor);
    $intervalDays = min($intervalDays, 180);
    $nextReviewTime = date('Y-m-d H:i:s', strtotime("+{$intervalDays} days"));

    writeLog("計算完成 - 新難度: $easeFactor, 新間隔: $intervalDays, 下次複習: $nextReviewTime");

    // 寫入資料庫 (採用傳統 IF/ELSE 寫法，避免 ON DUPLICATE KEY 引發非預期衝突)
    if ($progress) {
        // UPDATE 維持原本寫法 (用 WHERE id = ?)
        $updateStmt = $pdo->prepare("
            UPDATE user_progress 
            SET ease_factor = ?, interval_days = ?, repetitions = ?, next_review_time = ?, last_reviewed_at = NOW(), dictation_passed = ? 
            WHERE id = ?
        ");
        $updateStmt->execute([$easeFactor, $intervalDays, $repetitions, $nextReviewTime, $dictationPassed, $progress['id']]);
    } else {
        // 🚀 修改 INSERT 語法，把 user_id 放進去
        $insertStmt = $pdo->prepare("
            INSERT INTO user_progress (user_id, sentence_id, review_mode, ease_factor, interval_days, repetitions, next_review_time, last_reviewed_at, dictation_passed) 
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $insertStmt->execute([$userId, $sentenceId, $mode, $easeFactor, $intervalDays, $repetitions, $nextReviewTime, $dictationPassed]);
    }

    if ($routeToListening) {
        $lp = $pdo->prepare("SELECT id FROM user_progress WHERE sentence_id = ? AND review_mode = 'listening' AND user_id = ?");
        $lp->execute([$sentenceId, $userId]);
        $lpId = $lp->fetchColumn();
        if ($lpId) {
            // 已經在聽力模式：拉回今天複習，間隔重新累積
            $pdo->prepare("UPDATE user_progress SET next_review_time = NOW(), interval_days = 0, repetitions = 0 WHERE id = ?")->execute([$lpId]);
        } else {
            $pdo->prepare("INSERT INTO user_progress (user_id, sentence_id, review_mode, ease_factor, interval_days, repetitions, next_review_time, last_reviewed_at, dictation_passed) VALUES (?, ?, 'listening', 2.5, 0, 0, NOW(), NULL, 1)")->execute([$userId, $sentenceId]);
        }
        writeLog("聽不懂但跟讀順：句子 {$sentenceId} 排進聽力模式");
    }

    // 作答紀錄 (之後弱點分析用)；還沒建表時略過，不影響評分
    try {
        // 輸出模式另外記秒數與換說法題（還沒執行 2026-12-04_add_output_variants.sql 時照舊）
        $seconds = isset($_POST['seconds']) && $_POST['seconds'] !== '' ? min(999, max(0, round((float)$_POST['seconds'], 1))) : null;
        $variantId = (int)($_POST['variant_id'] ?? 0) ?: null;
        $hasSec = false;
        try { $pdo->query("SELECT seconds, variant_id FROM review_logs LIMIT 0"); $hasSec = true; } catch (PDOException $e) {}
        if ($hasSec) {
            $logStmt = $pdo->prepare("
                INSERT INTO review_logs (user_id, sentence_id, review_mode, score, reasons, weak_words, is_relearn, interval_days, ease_factor, seconds, variant_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $logStmt->execute([$userId, $sentenceId, $mode, $score, $reasonsText, $weakWordsText, $isRelearn, $intervalDays, $easeFactor, $seconds, $variantId]);
        } else {
            $logStmt = $pdo->prepare("
                INSERT INTO review_logs (user_id, sentence_id, review_mode, score, reasons, weak_words, is_relearn, interval_days, ease_factor)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $logStmt->execute([$userId, $sentenceId, $mode, $score, $reasonsText, $weakWordsText, $isRelearn, $intervalDays, $easeFactor]);
        }
        // 看過答案的換說法題不再出
        if ($variantId) $pdo->prepare("UPDATE output_variants SET seen_at = NOW() WHERE id = ? AND user_id = ? AND seen_at IS NULL")->execute([$variantId, $userId]);
    } catch (PDOException $e) {
        writeLog("作答紀錄寫入失敗 (是否尚未執行 migrations/2026-12-03_add_review_logs.sql？): " . $e->getMessage());
    }

    echo json_encode([
        'success' => true, 
        'new_interval' => $intervalDays,
        'routed_listening' => $routeToListening,
        'next_review' => $nextReviewTime
    ]);
    
    writeLog("=== 流程結束：成功回傳 JSON ===");

} catch (PDOException $e) {
    writeLog("❌ PDO 資料庫錯誤: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => '資料庫寫入異常: ' . $e->getMessage()]);
} catch (Exception $e) {
    writeLog("❌ 一般系統錯誤: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => '系統發生異常: ' . $e->getMessage()]);
}
?>