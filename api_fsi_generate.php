<?php
require_once 'db.php';
$config = require 'config.php'; 
require_once 'AiService.php'; 

// 設定回傳格式為 JSON
header('Content-Type: application/json; charset=utf-8');

// 阻擋非 POST 請求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => '無效的請求方法']);
    exit;
}

$sentenceId = intval($_POST['sentence_id'] ?? 0);
if ($sentenceId <= 0) {
    echo json_encode(['status' => 'error', 'message' => '缺少句子 ID']);
    exit;
}

try {
    // 1. 從資料庫撈取被選中的「母句」
    $stmt = $pdo->prepare("SELECT * FROM sentences WHERE id = ? AND target_lang = ?");
    $stmt->execute([$sentenceId, CURRENT_LANG]);
    $baseSentence = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$baseSentence) {
        echo json_encode(['status' => 'error', 'message' => '找不到該句子']);
        exit;
    }

    // 整理母句內容給 AI (純日文 + 中文翻譯，幫助 AI 判斷語境)
    $baseText = "{$baseSentence['jp_plain']} ({$baseSentence['tw_translation']})";

    // 2. 呼叫 AI 引擎進行「單句榨汁」
    $aiService = new AiService($config);
    $aiResponse = $aiService->upgradeToFsiDrill($baseText);

    // 3. 解析 AI 回傳資料 (智慧防呆：判斷是否已經是陣列)
    if (is_array($aiResponse)) {
        $data = $aiResponse; // 已經是陣列，直接使用
    } else {
        // 如果是字串，則濾掉 Markdown 標記並進行 JSON 解碼
        $cleanJson = preg_replace('/```json\s*/i', '', $aiResponse);
        $cleanJson = preg_replace('/```/i', '', $cleanJson);
        $data = json_decode(trim($cleanJson), true);
    }

    if (!$data || empty($data['drills'])) {
        echo json_encode([
            'status' => 'error', 
            'message' => 'AI 回傳格式錯誤或生成失敗',
            'debug' => $aiResponse 
        ]);
        exit;
    }

    // 4. 將生成的 3 題 FSI 變形題存入資料庫
    $pdo->beginTransaction();
    $insertStmt = $pdo->prepare("
        INSERT INTO sentences (target_lang, lesson_id, jp_html, jp_plain, tw_translation, is_drill, base_sentence, drill_cue)
        VALUES (?, ?, ?, ?, ?, 1, ?, ?)
    ");

    $insertedCount = 0;
    $generatedItems = []; // 新增一個陣列用來收集產生的資料

    foreach ($data['drills'] as $drill) {
        // 繼承母句的 lesson_id
        $insertStmt->execute([
            CURRENT_LANG,
            $baseSentence['lesson_id'], 
            $drill['jp_html'],
            $drill['jp_plain'],
            $drill['tw'],
            $drill['base_sentence'],
            $drill['drill_cue']
        ]);
        $insertedCount++;

        // 將產生出來的結果存入陣列，準備回傳給前端小視窗
        $generatedItems[] = [
            'drill_cue' => $drill['drill_cue'],
            'jp_html'   => $drill['jp_html'],
            'tw'        => $drill['tw']
        ];
    }
    $pdo->commit();

    // 5. 回報前端成功並附上資料
    echo json_encode([
        'status' => 'success', 
        'message' => "成功產生 {$insertedCount} 題變形題",
        'count' => $insertedCount,
        'items' => $generatedItems // 將生成的內容回傳給 JS
    ]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['status' => 'error', 'message' => '系統發生錯誤: ' . $e->getMessage()]);
}
?>