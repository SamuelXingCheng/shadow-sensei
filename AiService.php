<?php
// AiService.php

class AiService {
    private $apiKey;
    private $model;

    // 建構子：初始化時讀取設定檔
    public function __construct($config) {
        $this->apiKey = $config['GEMINI_API_KEY'] ?? '';
        $this->model = $config['GEMINI_MODEL'] ?? 'gemini-2.5-flash';
    }

    /**
     * 核心功能 1：解構句型並生成衍生句 (加入自訂生成數量與禁用表情符號)
     * @param string $inputSentence 使用者輸入的句子
     * @param string $customPrompt 使用者自訂的生成條件 (選填)
     * @param int $generateCount 期望生成的練習句數量 (預設為3)
     * @return array 解析後的陣列資料
     * @throws Exception 當 API 呼叫失敗時拋出例外
     */
    public function analyzeSentence($inputSentence, $customPrompt = '', $generateCount = 3) {
        if (empty($this->apiKey)) {
            throw new Exception("系統錯誤：找不到 Gemini API Key。");
        }

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';
        $generateCount = max(1, intval($generateCount)); // 確保數量至少為 1

        $htmlRule = ($langCode === 'en') 
            ? "1. 目標語言為英文，【絕對不要】使用 <ruby> 或拼音標籤。若需標記重點字彙，可使用 <b> 標籤即可。" 
            : "1. 只要目標語言為日文，在所有日文欄位 (translated_jp_html, practice_sentences 中的 jp_html) 裡，【所有漢字必須強制、逐字使用】 <ruby> 與 <rt> 標籤標註平假名。請務必「一個漢字配一個 ruby 標籤」，例如「漢字」必須分開寫成 `<ruby>漢<rt>かん</rt></ruby><ruby>字<rt>じ</rt></ruby>`，嚴禁把多個漢字包在同一個標籤內，也嚴禁出現沒有標音的漢字！";
        $extraRule = "";
        if (!empty($customPrompt)) {
            $extraRule = "4. 【特別客製化條件】：使用者特別指示「{$customPrompt}」。請務必在生成的 {$generateCount} 句衍生句中，嚴格貫徹此條件。";
        }

        $prompt = <<<PROMPT
你是一位精通中{$langName}雙語的資深母語教師與語料庫專家。請將以下句子進行語意解構，並自動生成 {$generateCount} 句「生活或職場中最常用、最實用」的替換單字練習句。

【衍生句生成原則】
1. 實用至上：請優先考慮母語人士真實生活、職場、社交中最常出現的頻率。
2. 情境貼合：替換的單字必須是高頻詞彙，並符合真實交際場景。
3. 語氣自然：根據情境自動調整最自然的時態或敬語級別。
{$extraRule}

【格式與標籤嚴格限制 (CRITICAL)】
{$htmlRule}
2. 「中文翻譯 (translated_tw, tw)」、「句型公式 (pattern_formula)」與「文法解說 (grammar_point)」這幾個欄位，必須是「純文字 (Plain Text)」，【絕對不可以】包含任何 HTML 標籤！
3. 嚴格回傳 JSON 物件，開頭與結尾直接是大括號 {}，不要包含 ```json 標記。
4. 【重要】：為配合系統底層架構，無論生成哪種語言，JSON 的 key 請務必維持「jp_html / jp_plain」等原命名，但請在裡面填入正確的{$langName}內容。
5. 【重要】：絕對不要在回傳的任何內容中使用表情符號 (Emojis)。

【JSON 結構】
{
  "original_input": "{$inputSentence}",
  "translated_jp_html": "標準{$langName}翻譯 (HTML格式)",
  "translated_jp_plain": "標準{$langName}翻譯 (純文字)",
  "translated_tw": "繁體中文翻譯 (純文字)",
  "pattern_formula": "提取出的句型公式 (純文字，例如動詞變化公式)",
  "grammar_point": "文法解說 (純文字)",
  "practice_sentences": [
    {"jp_html": "衍生句1(HTML格式)", "jp_plain": "衍生句1(純文字)", "tw": "中文翻譯1(純文字)"}
  ]
}

請分析以下句子並輸出 JSON：
"{$inputSentence}"
PROMPT;

        return $this->callGeminiApi($prompt);
    }

    /**
     * 🚀 核心功能 2：隨機推薦高頻實用句型 (已修復：支援動態數量)
     */
    public function generateRecommendation($customPrompt = '', $generateCount = 3) {
        if (empty($this->apiKey)) {
            throw new Exception("系統錯誤：找不到 Gemini API Key。");
        }

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';
        $difficulty = ($langCode === 'en') ? 'CEFR A1 到 B2 之間' : 'N5 到 N3 之間';
        $generateCount = max(1, intval($generateCount)); // 確保數量至少為 1

        $htmlRule = ($langCode === 'en') 
            ? "1. 目標語言為英文，【絕對不要】使用 <ruby> 或拼音標籤。若需標記重點字彙，可使用 <b> 標籤即可。" 
            : "1. 只有在「日文」欄位裡的漢字才可以使用 <ruby> 與 <rt> 標籤。";

        $extraRule = "";
        if (!empty($customPrompt)) {
            $extraRule = "4. 【特別客製化條件】：使用者特別指示「{$customPrompt}」。請務必在挑選情境與生成練習句時，嚴格貫徹此條件。";
        }

        $prompt = <<<PROMPT
你是一位精通中{$langName}雙語的資深母語教師。請隨機挑選一個「生活、職場、旅遊或社交中最常用，但外國學習者常忽略」的{$langName}句型（難度約 {$difficulty}），擬定一句常用母句並解構，接著生成剛好 {$generateCount} 句練習句。

【原則】
1. 實用至上：必須是母語人士每天都在用的句型。
2. 避免冷門：不要給太像教科書死板的文法，要給有「真實語境」的句子。
3. 衍生句數量：必須且只能產出剛好【{$generateCount}】句。
{$extraRule}

【格式與標籤嚴格限制 (CRITICAL)】
{$htmlRule}
2. 中文翻譯、句型公式與文法解說必須是「純文字」，絕對不可包含 HTML 標籤。
3. 嚴格回傳 JSON 物件，開頭與結尾直接是大括號 {}，絕對不要包含 ```json 標記。
4. 【重要】：JSON 的 key 請務必維持不變，但在對應的值中填入{$langName}。
5. 【重要】：絕對不要在回傳的任何內容中使用表情符號 (Emojis)。

【JSON 結構】
{
  "original_input": "AI 隨機推薦：請在這裡用繁體中文簡述情境 (例如: 委婉拒絕邀約)",
  "translated_jp_html": "標準{$langName}翻譯 (HTML格式)",
  "translated_jp_plain": "標準{$langName}翻譯 (純文字)",
  "translated_tw": "繁體中文翻譯 (純文字)",
  "pattern_formula": "提取出的句型公式 (純文字)",
  "grammar_point": "文法解說 (純文字)",
  "practice_sentences": [
    {"jp_html": "衍生句1(HTML格式)", "jp_plain": "衍生句1(純文字)", "tw": "中文翻譯1(純文字)"}
    // 注意：這裡必須包含剛好 {$generateCount} 個物件，請確實展開並補齊！
  ]
}
PROMPT;

        return $this->callGeminiApi($prompt);
    }

    /**
     * 新增功能 3：單字壓縮特訓 (加入防窮舉機制與語意自然優先原則)
     */
    public function compressVocabIntoSentences($vocabList, $lessonContext = '') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';
        
        $prompt = <<<PROMPT
你是一位專業的語言教材工程師。使用者目前正在學習「{$lessonContext}」，並提供了一份單字清單。
請利用這些單字，結合該情境的文法重點，生成包含這些單字的【{$langName}】例句。

【單字清單】：
{$vocabList}

【生成原則】：
1. 語意自然優先 (CRITICAL)：目標語言必須是【{$langName}】。句子必須符合真實生活邏輯。絕對禁止為了涵蓋單字，而把一堆同類型的名詞硬串在一起。
2. 分散配置：如果單字庫中有互斥或同類的詞（例如多個不同的時間點、多種交通工具、多個人物），請務必將它們「分散」到不同的獨立句子中。每句話安插 1~3 個目標單字即可。
3. 句數彈性：請根據單字數量自行決定句數。比起硬塞，請產出 5~10 句「自然、合理、簡短」的句子，以利學生跟讀。
4. 單句原則：`practice_sentences` 陣列中的每一筆資料，必須是「單一獨立的句子」，只能包含一個句號（。或 .），嚴禁將兩句以上的話寫在同一個項目中！
5. 詞彙檢查：請確實核對清單，並在 `usage_analysis` 欄位中分別列出「已成功使用」與「未能涵蓋」的單字。若為了保持語意自然而必須捨棄某些單字，這是允許的。
6. 絕對不要在回傳內容中使用任何表情符號。
7. JSON的 key 必須維持系統要求的原命名（如 jp_html, jp_plain 等），但內容請確實填入【{$langName}】。

【HTML 標籤規則 (CRITICAL)】:
1. 若目前為【日文】模式，所有包含日文漢字的欄位 (translated_jp_html 以及 practice_sentences 內的 jp_html)，【所有漢字必須強制、逐字使用】 <ruby><rt></rt></ruby> 標籤標註平假名。請務必「一個漢字配一個 ruby 標籤」，例如「漢字」必須分開寫成 `<ruby>漢<rt>かん</rt></ruby><ruby>字<rt>じ</rt></ruby>`，嚴禁把多個漢字包在同一個標籤內！純文字欄位 (jp_plain) 則維持純漢字與假名，不加標籤。
2. 若目前為【英文】模式，【絕對不要】使用任何 <ruby> 或拼音標籤。若需標記重點字彙，請使用 <b> 標籤。

【JSON 結構】：
{
  "original_input": "單字壓縮特訓：{$lessonContext}",
  "translated_jp_html": "請為本組特訓下一個簡短的標題 (使用{$langName}, HTML格式, 限 20 字以內)",
  "translated_jp_plain": "簡短的標題 (使用{$langName}, 純文字, 限 20 字以內)",
  "translated_tw": "單字已成功揉合進以下單句中。",
  "pattern_formula": "本次使用的核心文型彙整",
  "grammar_point": "單字運用與情境設計提示",
  "usage_analysis": {
    "used_words": ["單字1", "單字2"],
    "missed_words": ["未用到的單字1"]
  },
  "practice_sentences": [
    {"jp_html": "含 HTML 的單一{$langName}句子1", "jp_plain": "純文字單一{$langName}句子1", "tw": "中文翻譯1"}
  ]
}
PROMPT;

        return $this->callGeminiApi($prompt);
    }

    /**
     * 新增功能 4：視覺文字萃取 (OCR) - 透過 Gemini 處理圖片
     */
    public function extractTextFromImage($base64Image, $mimeType) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        // 🚀 新增：動態取得當前語系
        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';

        // 🚀 修改：將 $langName 嵌入 Prompt，強迫 AI 只能抓該語言的字
        $prompt = <<<PROMPT
你現在是一個精準的外語學習文字萃取系統。
請辨識這張圖片中的文字，並遵守以下規則：
1. 如果判斷為「單字表」，請只提取【{$langName}】的單字（忽略中文翻譯、頁碼、插圖），並用半形逗號或換行隔開。
2. 如果判斷為「句子或文法解說」，請提取出最完整的【{$langName}】例句。
3. 僅回傳純文字結果，切勿加入 Markdown 標記、額外解釋。
4. 絕對不可使用任何表情符號 (Emojis)。
PROMPT;

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key=" . $this->apiKey;
        $data = [
            "contents" => [
                [
                    "parts" => [
                        ["text" => $prompt],
                        ["inlineData" => ["mimeType" => $mimeType, "data" => $base64Image]]
                    ]
                ]
            ],
            "generationConfig" => ["temperature" => 0.2] 
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_TIMEOUT, 45);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch); 
        curl_close($ch);

        if ($response === false) {
            throw new Exception("伺服器連線中斷 (cURL Error): " . $curlError);
        }

        if ($httpCode === 200) {
            $responseData = json_decode($response, true);
            if (isset($responseData['candidates'][0]['content']['parts'][0]['text'])) {
                return trim($responseData['candidates'][0]['content']['parts'][0]['text']);
            }
        }
        
        throw new Exception("影像解析失敗 (HTTP {$httpCode})。伺服器回應：" . $response);
    }

    /**
     * 底層共用的 API 呼叫方法 (處理純文字 prompt)
     */
    private function callGeminiApi($prompt) {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key=" . $this->apiKey;
        $data = [
            "contents" => [["parts" => [["text" => $prompt]]]],
            "generationConfig" => ["responseMimeType" => "application/json"]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        
        // 略過 SSL 憑證驗證
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        
        // 設定連線超時
        curl_setopt($ch, CURLOPT_TIMEOUT, 90);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch); 
        curl_close($ch);

        if ($response === false) {
            throw new Exception("伺服器連線中斷 (cURL Error): " . $curlError);
        }

        if ($httpCode === 200) {
            $responseData = json_decode($response, true);
            if (isset($responseData['candidates'][0]['content']['parts'][0]['text'])) {
                
                $rawJson = $responseData['candidates'][0]['content']['parts'][0]['text'];
                
                // 🚀 新增防護罩：用正規表達式強制挖出大括號 {} 包圍的 JSON 區塊
                if (preg_match('/\{[\s\S]*\}/', $rawJson, $matches)) {
                    $rawJson = $matches[0];
                }

                $result = json_decode($rawJson, true);
                
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $result;
                }
                
                throw new Exception("JSON 格式錯誤：" . json_last_error_msg() . "。AI 回傳內容：" . htmlspecialchars($rawJson));
            }
        }
        
        throw new Exception("API 呼叫失敗 (HTTP {$httpCode})。伺服器回應：" . $response);
    }

    /**
     * 新增功能 5：FSI 語料淬鍊引擎 (Pattern Drill Generator)
     */
    public function upgradeToFsiDrill($baseSentences) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';

        // 繼承我們剛才設定好的鐵血拼音規則
        $htmlRule = ($langCode === 'en') 
            ? "1. 目標語言為英文，【絕對不要】使用 <ruby> 或拼音標籤。若需標記重點字彙，請使用 <b> 標籤。" 
            : "1. 只要目標語言為日文，在所有日文欄位 (jp_html) 裡，【所有漢字必須強制、逐字使用】 <ruby><rt></rt></ruby> 標籤標註平假名。請務必「一個漢字配一個 ruby 標籤」，例如「漢字」必須分開寫成 `<ruby>漢<rt>かん</rt></ruby><ruby>字<rt>じ</rt></ruby>`，嚴禁把多個漢字包在同一個標籤內！純文字欄位 (jp_plain) 則維持純漢字與假名，不加標籤。";

        $prompt = <<<PROMPT
你是一位精通雙語的 FSI (美國外交學院) 語言訓練專家。
請利用以下學習者已經熟練的「基底句」，設計出剛好 3 題實用的「FSI 句型操練 (Pattern Drill)」。

【基底句清單】：
{$baseSentences}

【操練設計原則】：
1. 題型可以是「單字替換 (Substitution)」或「句型轉換 (Transformation，如否定、過去式、て形等)」。
2. 提示詞 (Cue) 必須簡短明確，例如「明天」、「請~」、「否定」、「圖書館」等。
3. 輸出的目標句 (Target Sentence) 必須是基底句套用提示詞後的完美變形，且符合真實生活母語人士的自然表達。

【HTML 標籤規則 (CRITICAL)】:
{$htmlRule}
2. 所有的中文翻譯必須是純文字。
3. 絕對不可使用表情符號。

【JSON 結構】：
{
  "drills": [
    {
      "base_sentence": "被選中的基底句 (純文字即可，不含ruby)",
      "drill_cue": "變形提示詞 (例如: 過去式 / 圖書館)",
      "jp_html": "標準{$langName}目標句 (HTML格式，依規定標註)",
      "jp_plain": "標準{$langName}目標句 (純文字)",
      "tw": "繁體中文翻譯 (純文字)"
    }
  ]
}
PROMPT;

        return $this->callGeminiApi($prompt);
    }
}