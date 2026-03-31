<?php
$config = require_once __DIR__ . '/config.php';
$geminiApiKey = $config['GEMINI_API_KEY'] ?? '';
// 讀取模型設定，若未設定則預設使用 gemini-1.5-flash
$geminiModel = $config['GEMINI_MODEL'] ?? 'gemini-1.5-flash';

$resultData = null;
$errorMessage = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['sentence'])) {
    $inputSentence = trim($_POST['sentence']);
    
    if (empty($geminiApiKey)) {
        $errorMessage = "系統錯誤：找不到 Gemini API Key，請檢查 .env 檔案。";
    } else {
        // ==========================================
        // 核心 Prompt Engineering (提示詞工程)
        // ==========================================
        $prompt = <<<PROMPT
你是一位專業的日語母語教師與語言學專家。
我會提供一句中文或日文，請你進行語意解構，找出核心的「句型框架 (Sentence Pattern)」，並自動生成 3 句使用相同框架但抽換單字的練習句。

【嚴格要求】
1. 所有日文句子如果有漢字，必須使用 HTML 的 <ruby> 標籤標註平假名，例如：<ruby>食堂<rt>しょくどう</rt></ruby>。
2. 必須嚴格回傳格式化的 JSON 物件，不要包含任何 Markdown 標記 (如 ```json)，直接輸出 JSON 字串本身即可。

【JSON 資料結構要求】
{
  "original_input": "使用者輸入的原始句子",
  "translated_jp_html": "標準日文翻譯 (含 ruby 標音)",
  "translated_jp_plain": "標準日文翻譯 (純文字，無標音)",
  "translated_tw": "精準的繁體中文翻譯",
  "pattern_formula": "提取出的句型公式，例如：[時間] + [動作/目的] + に行きませんか",
  "grammar_point": "簡短解說這個句型的使用時機與語氣",
  "slots": [
    {"name": "可替換的變數名稱1 (例如: 時間)", "value": "句子中的原始單字 (例如: 後で)"},
    {"name": "可替換的變數名稱2 (例如: 動作)", "value": "句子中的原始單字 (例如: 昼ご飯を食べる)"}
  ],
  "practice_sentences": [
    {
      "jp_html": "替換單字後的日文句1 (含 ruby 標音)",
      "jp_plain": "替換單字後的日文句1 (純文字)",
      "tw": "繁體中文翻譯1"
    },
    // ...共產生 3 句
  ]
}

請分析以下句子並輸出 JSON：
"{$inputSentence}"
PROMPT;

        // 準備呼叫 Gemini API (使用 1.5 Flash 模型，速度快且適合結構化任務)
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$geminiModel}:generateContent?key=" . $geminiApiKey;
        
        // 啟用 JSON 模式，強制模型輸出 JSON 格式
        $data = [
            "contents" => [
                ["parts" => [["text" => $prompt]]]
            ],
            "generationConfig" => [
                "responseMimeType" => "application/json"
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode === 200) {
            $responseData = json_decode($response, true);
            if (isset($responseData['candidates'][0]['content']['parts'][0]['text'])) {
                $rawJson = $responseData['candidates'][0]['content']['parts'][0]['text'];
                $resultData = json_decode($rawJson, true);
                
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errorMessage = "Gemini 回傳的資料無法解析為 JSON：" . json_last_error_msg();
                }
            } else {
                $errorMessage = "API 回傳格式異常。";
            }
        } else {
            $errorMessage = "API 呼叫失敗，HTTP 狀態碼：" . $httpCode . "。回應內容：" . $response;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI 句型解構孵化器 - 測試環境</title>
    <style>
        :root {
            --primary-color: #0052cc;
            --primary-hover: #0047b3;
            --bg-color: #f4f5f7;
            --card-bg: #ffffff;
            --text-main: #172b4d;
            --border-color: #dfe1e6;
        }
        body { font-family: 'Segoe UI', sans-serif; background: var(--bg-color); color: var(--text-main); max-width: 800px; margin: 0 auto; padding: 30px 20px; line-height: 1.6; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 24px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(9,30,66,0.05); }
        h1, h2, h3 { margin-top: 0; color: #172b4d; }
        .form-group { display: flex; gap: 10px; }
        input[type="text"] { flex-grow: 1; padding: 12px; border: 2px solid var(--border-color); border-radius: 4px; font-size: 1rem; outline: none; }
        input[type="text"]:focus { border-color: var(--primary-color); }
        button { padding: 12px 24px; background: var(--primary-color); color: white; border: none; border-radius: 4px; font-size: 1rem; cursor: pointer; font-weight: bold; }
        button:hover { background: var(--primary-hover); }
        .error { color: #de350b; background: #ffebe6; padding: 15px; border-radius: 4px; margin-bottom: 20px; }
        pre { background: #172b4d; color: #00ff00; padding: 15px; border-radius: 4px; overflow-x: auto; font-size: 0.9rem; }
        
        ruby { ruby-position: over; margin-right: 0.1em; }
        rt { font-size: 0.6em; color: var(--primary-color); }
        
        .box { border: 1px solid var(--border-color); padding: 15px; border-radius: 4px; margin-bottom: 15px; background: #fafbfc; }
        .pill { display: inline-block; background: #e9f2ff; color: var(--primary-color); padding: 4px 10px; border-radius: 15px; font-size: 0.85rem; margin: 0 5px 5px 0; font-weight: 600; }
    </style>
</head>
<body>

    <div class="card">
        <h1>AI 句型解構孵化器 (測試版)</h1>
        <p>輸入一句你想學的中文或日文，讓 Gemini 為你提取公式並生成練習句。</p>
        <form method="POST">
            <div class="form-group">
                <input type="text" name="sentence" placeholder="例如：待會要不要去吃午餐？" required value="<?= htmlspecialchars($_POST['sentence'] ?? '') ?>">
                <button type="submit">開始解構</button>
            </div>
        </form>
    </div>

    <?php if ($errorMessage): ?>
        <div class="error"><?= htmlspecialchars($errorMessage) ?></div>
    <?php endif; ?>

    <?php if ($resultData): ?>
        <div class="card">
            <h2>解構結果</h2>
            
            <div class="box">
                <div style="font-size: 1.5rem; font-weight: bold; margin-bottom: 10px;"><?= $resultData['translated_jp_html'] ?></div>
                <div style="color: #5e6c84;"><?= htmlspecialchars($resultData['translated_tw']) ?></div>
            </div>

            <h3>🧠 句型框架與文法</h3>
            <div class="box">
                <div style="font-weight: bold; font-size: 1.1rem; color: #de350b; margin-bottom: 10px;">
                    公式：<?= htmlspecialchars($resultData['pattern_formula']) ?>
                </div>
                <p style="margin-bottom: 15px;"><?= htmlspecialchars($resultData['grammar_point']) ?></p>
                
                <div>
                    <strong>可替換變數 (Slots)：</strong><br>
                    <?php foreach ($resultData['slots'] as $slot): ?>
                        <span class="pill">[<?= htmlspecialchars($slot['name']) ?>] <?= htmlspecialchars($slot['value']) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <h3>🔁 衍生練習句 (自動生成)</h3>
            <?php foreach ($resultData['practice_sentences'] as $index => $ps): ?>
                <div class="box">
                    <div style="font-size: 1.2rem; font-weight: bold;"><?= $ps['jp_html'] ?></div>
                    <div style="color: #5e6c84; font-size: 0.9rem; margin-top: 5px;"><?= htmlspecialchars($ps['tw']) ?></div>
                </div>
            <?php endforeach; ?>

            <details>
                <summary style="cursor: pointer; color: #5e6c84; margin-top: 20px;">查看原始 JSON 資料 (未來寫入資料庫用)</summary>
                <pre><?= htmlspecialchars(json_encode($resultData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
            </details>
        </div>
    <?php endif; ?>

</body>
</html>