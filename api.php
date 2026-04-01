<?php
// 簡單的防盜連機制：只允許從你的網域發出的請求
// $referer = $_SERVER['HTTP_REFERER'] ?? '';
// $myDomain = 'www.finbot.tw'; // 請換成你實際的網域

// if (strpos($referer, $myDomain) === false) {
//     header('HTTP/1.0 403 Forbidden');
//     echo json_encode(['error' => '不合法的請求來源']);
//     exit;
// }

header('Content-Type: application/json');

// 1. 引入資料庫連線 (為了寫入語音快取紀錄)
require_once 'db.php';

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

// 3. 取得前端傳來的文字與語言
$text = $_POST['text'] ?? '';
$lang = $_POST['lang'] ?? 'ja-JP'; // ja-JP 或 cmn-TW

if (empty($text)) {
    echo json_encode(['error' => '沒有提供文字']);
    exit;
}

// 4. 設定聲音模型 (日文女聲，台灣中文女聲)
$voiceName = ($lang === 'ja-JP') ? 'ja-JP-Neural2-B' : 'cmn-TW-Standard-A';

// 5. 確保音檔資料夾存在
$audioDir = 'audio/';
if (!is_dir($audioDir)) {
    mkdir($audioDir, 0777, true);
}

// 6. 建立快取機制 (用文字和語言產生獨一無二的 Hash)
$hash = md5($text . $lang);
$filepath = $audioDir . $hash . ".mp3";

try {
    // 7. 檢查資料庫快取
    $stmt = $pdo->prepare("SELECT file_path FROM audio_cache WHERE text_hash = ?");
    $stmt->execute([$hash]);
    $cacheRecord = $stmt->fetch();

    // 情況 A：資料庫有紀錄，且實體檔案存在 -> 光速回傳
    if ($cacheRecord && file_exists($cacheRecord['file_path'])) {
        echo json_encode(['audioUrl' => $cacheRecord['file_path']]);
        exit;
    }

    // 情況 B：您原本舊有的檔案存在，但資料庫還沒紀錄 -> 補上紀錄並回傳
    if (file_exists($filepath)) {
        $insertStmt = $pdo->prepare("INSERT IGNORE INTO audio_cache (text_hash, plain_text, file_path) VALUES (?, ?, ?)");
        $insertStmt->execute([$hash, $text, $filepath]);
        echo json_encode(['audioUrl' => $filepath]);
        exit;
    }

    // 情況 C：完全沒有快取，正式呼叫 Google API 生成
    $url = "https://texttospeech.googleapis.com/v1/text:synthesize?key=" . $apiKey;
    $data = [
        'input' => ['text' => $text],
        'voice' => ['languageCode' => $lang, 'name' => $voiceName],
        'audioConfig' => ['audioEncoding' => 'MP3', 'speakingRate' => 0.9] // speakingRate 0.9 讓語速稍微慢一點點
    ];
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    
    // 略過 SSL 憑證檢查避免部分主機環境 cURL 報錯
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    
    $response = curl_exec($ch);
    curl_close($ch);
    
    $result = json_decode($response, true);
    if (isset($result['audioContent'])) {
        // 將二進位音檔寫入實體檔案
        file_put_contents($filepath, base64_decode($result['audioContent']));
        
        // 寫入資料庫快取紀錄 (使用 INSERT IGNORE 防止並發寫入衝突)
        $insertStmt = $pdo->prepare("INSERT IGNORE INTO audio_cache (text_hash, plain_text, file_path) VALUES (?, ?, ?)");
        $insertStmt->execute([$hash, $text, $filepath]);
        
        echo json_encode(['audioUrl' => $filepath]);
    } else {
        echo json_encode(['error' => 'Google API 錯誤', 'details' => $result]);
        exit;
    }

} catch (Exception $e) {
    echo json_encode(['error' => '快取系統異常：' . $e->getMessage()]);
}