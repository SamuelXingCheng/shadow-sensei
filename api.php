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

// 1. 讀取 .env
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

// 2. 取得前端傳來的文字與語言
$text = $_POST['text'] ?? '';
$lang = $_POST['lang'] ?? 'ja-JP'; // ja-JP 或 cmn-TW

if (empty($text)) {
    echo json_encode(['error' => '沒有提供文字']);
    exit;
}

// 3. 設定聲音模型 (日文女聲，台灣中文女聲)
$voiceName = ($lang === 'ja-JP') ? 'ja-JP-Neural2-B' : 'cmn-TW-Standard-A';

// 4. 建立快取機制 (用文字和語言產生獨一無二的檔名)
$hash = md5($text . $lang);
$filepath = "audio/{$hash}.mp3";

// 5. 如果音檔不存在，才呼叫 Google API
if (!file_exists($filepath)) {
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
    $response = curl_exec($ch);
    curl_close($ch);
    
    $result = json_decode($response, true);
    if (isset($result['audioContent'])) {
        file_put_contents($filepath, base64_decode($result['audioContent']));
    } else {
        echo json_encode(['error' => 'Google API 錯誤', 'details' => $result]);
        exit;
    }
}

// 6. 回傳音檔網址給前端
echo json_encode(['audioUrl' => $filepath]);