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
     * 核心功能 1：解構句型並生成衍生句
     * @param string $inputSentence 使用者輸入的句子
     * @param string $customPrompt 使用者自訂的生成條件 (選填)
     * @return array 解析後的陣列資料
     * @throws Exception 當 API 呼叫失敗時拋出例外
     */
    public function analyzeSentence($inputSentence, $customPrompt = '') {
        if (empty($this->apiKey)) {
            throw new Exception("系統錯誤：找不到 Gemini API Key。");
        }

        // 動態判定當前語言
        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';

        $htmlRule = ($langCode === 'en') 
            ? "1. 目標語言為英文，【絕對不要】使用 <ruby> 或拼音標籤。若需標記重點字彙，可使用 <b> 標籤即可。" 
            : "1. 只有在「日文」欄位 (translated_jp_html, practice_sentences 中的 jp_html) 裡的漢字，才可以使用 <ruby> 與 <rt> 標籤標註平假名。";

        // 動態生成使用者的客製化指令
        $extraRule = "";
        if (!empty($customPrompt)) {
            $extraRule = "4. 【特別客製化條件】：使用者特別指示「{$customPrompt}」。請務必在生成的 3 句衍生句中，嚴格貫徹此條件。";
        }

        $prompt = <<<PROMPT
你是一位精通中{$langName}雙語的資深母語教師與語料庫專家。請將以下句子進行語意解構，並自動生成 3 句「生活或職場中最常用、最實用」的替換單字練習句。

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
     * 核心功能 2：隨機推薦高頻實用句型
     * @param string $customPrompt 使用者自訂的生成條件 (選填)
     * @return array 解析後的陣列資料
     * @throws Exception 當 API 呼叫失敗時拋出例外
     */
    public function generateRecommendation($customPrompt = '') {
        if (empty($this->apiKey)) {
            throw new Exception("系統錯誤：找不到 Gemini API Key。");
        }

        // 動態判定當前語言與難度
        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';
        $difficulty = ($langCode === 'en') ? 'CEFR A1 到 B2 之間' : 'N5 到 N3 之間';

        $htmlRule = ($langCode === 'en') 
            ? "1. 目標語言為英文，【絕對不要】使用 <ruby> 或拼音標籤。若需標記重點字彙，可使用 <b> 標籤即可。" 
            : "1. 只有在「日文」欄位裡的漢字才可以使用 <ruby> 與 <rt> 標籤。";

        $extraRule = "";
        if (!empty($customPrompt)) {
            $extraRule = "3. 【特別客製化條件】：使用者特別指示「{$customPrompt}」。請務必在挑選情境與生成練習句時，嚴格貫徹此條件。";
        }

        $prompt = <<<PROMPT
你是一位精通中{$langName}雙語的資深母語教師。請隨機挑選一個「生活、職場、旅遊或社交中最常用，但外國學習者常忽略」的{$langName}句型（難度約 {$difficulty}），擬定一句常用母句並解構，接著生成 3 句練習句。

【原則】
1. 實用至上：必須是母語人士每天都在用的句型。
2. 避免冷門：不要給太像教科書死板的文法，要給有「真實語境」的句子。
{$extraRule}

【格式與標籤嚴格限制 (CRITICAL)】
{$htmlRule}
2. 中文翻譯、句型公式與文法解說必須是「純文字」，絕對不可包含 HTML 標籤。
3. 嚴格回傳 JSON 物件，開頭與結尾直接是大括號 {}，絕對不要包含 ```json 標記。
4. 【重要】：JSON 的 key 請務必維持不變，但在對應的值中填入{$langName}。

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
  ]
}
PROMPT;

        return $this->callGeminiApi($prompt);
    }

    /**
     * 底層共用的 API 呼叫方法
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
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        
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
                
                $rawJson = trim($rawJson);
                
                if (strpos(trim($rawJson), '```') === 0) {
                    $rawJson = preg_replace('/^[`]{3}(?:json)?\s*/i', '', trim($rawJson));
                    $rawJson = preg_replace('/\s*[`]{3}$/', '', $rawJson);
                    $rawJson = trim($rawJson);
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
}