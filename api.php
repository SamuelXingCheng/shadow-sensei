<?php
// 簡單的防盜連機制：只允許從你的網域發出的請求
// $referer = $_SERVER['HTTP_REFERER'] ?? '';
// $myDomain = 'www.finbot.tw'; // 請換成你實際的網域

// if (strpos($referer, $myDomain) === false) {
//     header('HTTP/1.0 403 Forbidden');
//     echo json_encode(['error' => '不合法的請求來源']);
//     exit;
// }

header('Content-Type: application/json; charset=utf-8');

// 1. 引入資料庫連線
require_once 'db.php';

// =================================================================
// 模組 A：處理深度文法解析請求
// =================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_grammar_analysis') {
    try {
        require_once 'config.php';
        require_once 'AiService.php';

        $sentenceId = (int)$_POST['sentence_id'];
        
        // 1. 查詢資料庫是否已經有這張卡片的解析
        $stmt = $pdo->prepare("SELECT jp_plain, ai_grammar_analysis FROM sentences WHERE id = ?");
        $stmt->execute([$sentenceId]);
        $sentence = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sentence) throw new Exception("找不到該句子資料。");

        // 2. 如果已經有快取，直接回傳 (秒開)
        if (!empty($sentence['ai_grammar_analysis'])) {
            echo json_encode(['success' => true, 'analysis' => $sentence['ai_grammar_analysis']]);
            exit;
        }

        // 3. 如果沒有，呼叫 AI 生成
        $config = require 'config.php';
        $ai = new AiService($config);
        $result = $ai->generateGrammarAnalysis($sentence['jp_plain']);
        
        if (!isset($result['analysis_text'])) throw new Exception("AI 回傳格式異常。");
        
        // 處理換行符號以符合 HTML 顯示
        $analysisHtml = nl2br(htmlspecialchars($result['analysis_text'])); 

        // 4. 存入資料庫以便下次使用
        $updateStmt = $pdo->prepare("UPDATE sentences SET ai_grammar_analysis = ? WHERE id = ?");
        $updateStmt->execute([$analysisHtml, $sentenceId]);

        echo json_encode(['success' => true, 'analysis' => $analysisHtml]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// =================================================================
// 模組 B：處理 Google TTS 語音生成請求
// =================================================================

// 2. 讀取 .env
$envFile = __DIR__ . '/.env';
if (!file_exists($envFile)) {
    echo json_encode(['error' => '.env 檔案不存在']);
    exit;
}
$env = parse_ini_file($envFile);
$apiKey = $env['GOOGLE_TTS_API_KEY'] ?? '';

if (empty($apiKey)) {
    echo json_encode(['error' => 'API Key 未設定']);
    exit;
}

// 3. 取得前端傳來的文字與語言 (預設為日文)
$text = trim($_POST['text'] ?? '');
$lang = trim($_POST['lang'] ?? 'ja-JP'); 

if (empty($text)) {
    echo json_encode(['error' => '沒有提供文字內容']);
    exit;
}

// 4. 動態設定聲音模型 (支援日文、英文、中文)
if ($lang === 'en-US') {
    $voiceName = 'en-US-Neural2-F'; // 英文高音質女聲
} elseif ($lang === 'ja-JP') {
    $voiceName = 'ja-JP-Neural2-B'; // 日文高音質女聲
} else {
    $voiceName = 'cmn-TW-Standard-A'; // 預設台灣中文女聲
}
// 4.5 聽解會話可指定聲音：male / female / narrator（不指定就照上面的預設）
$voice = trim($_POST['voice'] ?? '');
$VOICES = [
    'ja-JP' => ['female' => 'ja-JP-Neural2-B', 'male' => 'ja-JP-Neural2-C', 'narrator' => 'ja-JP-Neural2-D'],
    'en-US' => ['female' => 'en-US-Neural2-F', 'male' => 'en-US-Neural2-D', 'narrator' => 'en-US-Neural2-J'],
];
if ($voice !== '' && isset($VOICES[$lang][$voice])) $voiceName = $VOICES[$lang][$voice];
else $voice = '';

// 5. 確保音檔資料夾存在
$audioDir = 'audio/';
if (!is_dir($audioDir)) {
    mkdir($audioDir, 0777, true);
}

// 5.5 日文：照句子上標好的假名念 (避免 TTS 自己猜錯讀音)
//      找得到有 ruby 的句子就改送 SSML；快取 Hash 也跟著換，舊的念錯音檔會重新生成
require_once __DIR__ . '/tts_ruby.php';
$ttsText = $text;
if ($lang === 'ja-JP' && strpos($text, '<speak>') !== 0) {
    $ssml = buildRubySsml($pdo, $text, (string)($_POST['html'] ?? ''));
    if ($ssml !== null) $ttsText = $ssml;
}

// 6. 建立快取機制 (用文字和語言產生獨一無二的 Hash)
$hash = md5($ttsText . $lang . ($voice !== '' ? '|' . $voiceName : ''));
$filepath = $audioDir . $hash . ".mp3";

try {
    // 7. 檢查資料庫快取紀錄
    $stmt = $pdo->prepare("SELECT file_path FROM audio_cache WHERE text_hash = ?");
    $stmt->execute([$hash]);
    $cacheRecord = $stmt->fetch(PDO::FETCH_ASSOC);

    // 雙重防護：只要實體檔案存在，就視為快取命中，絕對不呼叫 API
    if (file_exists($filepath)) {
        if (!$cacheRecord) {
            $insertStmt = $pdo->prepare("INSERT IGNORE INTO audio_cache (text_hash, plain_text, file_path) VALUES (?, ?, ?)");
            $insertStmt->execute([$hash, $text, $filepath]);
        }
        echo json_encode([
            'success' => true,
            'cached' => true,
            'message' => '音檔已存在，自動完成關聯。',
            'audioUrl' => $filepath,
            'hash' => $hash
        ]);
        exit;
    }

    // 8. 情況 C：完全沒有快取，正式呼叫 Google API 生成
    $url = "https://texttospeech.googleapis.com/v1/text:synthesize?key=" . $apiKey;
    
    // 判斷是否為 SSML 標記語言 (用於多重語音對話)
    $isSsml = (strpos(trim($ttsText), '<speak>') === 0);
    $inputData = $isSsml ? ['ssml' => $ttsText] : ['text' => $ttsText];

    $data = [
        'input' => $inputData,
        'voice' => ['languageCode' => $lang, 'name' => $voiceName],
        'audioConfig' => ['audioEncoding' => 'MP3', 'speakingRate' => 0.9] 
    ];
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode !== 200) {
        echo json_encode(['error' => "Google API 連線失敗 (HTTP狀態碼: $httpCode)", 'details' => $response]);
        exit;
    }

    $result = json_decode($response, true);
    if (isset($result['audioContent'])) {
        file_put_contents($filepath, base64_decode($result['audioContent']));
        $insertStmt = $pdo->prepare("INSERT IGNORE INTO audio_cache (text_hash, plain_text, file_path) VALUES (?, ?, ?)");
        $insertStmt->execute([$hash, $text, $filepath]);
        
        echo json_encode([
            'success' => true, 
            'cached' => false, 
            'message' => '全新音檔生成完畢。',
            'audioUrl' => $filepath,
            'hash' => $hash
        ]);
    } else {
        echo json_encode(['error' => 'Google API 未回傳音檔資料', 'details' => $result]);
        exit;
    }

} catch (Exception $e) {
    echo json_encode(['error' => '系統異常：' . $e->getMessage()]);
}