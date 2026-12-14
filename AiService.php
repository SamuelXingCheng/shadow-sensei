<?php
// AiService.php
require_once __DIR__ . '/ai_models.php';

// AI 的安全過濾把請求擋下來（HTTP 200 但沒有內容，finishReason = SAFETY 之類），常是誤判，呼叫的地方可以換說法或換模型再試
class AiBlockedException extends Exception {}

class AiService {
    private $apiKey;
    private $model;      // smart 模型（直接呼叫 API 的舊方法也用這個）
    private $models;     // ['smart' => 模型, 'fast' => 模型]
    private $pdo;
    private $forceTier = null;
    private $taskSet = [];  // models.php 每項工作的個別設定

    // 建構子：初始化時讀取設定檔；模型分級見 ai_models.php
    public function __construct($config) {
        $this->apiKey = $config['GEMINI_API_KEY'] ?? '';
        $this->pdo = (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) ? $GLOBALS['pdo'] : null;
        $m = aiModels((array)$config, $this->pdo);
        $this->models = ['smart' => $m['smart'][0], 'fast' => $m['fast'][0]];
        $this->model = $this->models['smart'];
        try { $this->taskSet = aiTaskOverrides($this->pdo); } catch (Exception $e) { $this->taskSet = []; }
    }

    // 這項工作用哪一級、哪個模型：個別設定 → 預設分級
    private function taskModel($method) {
        $set = $this->taskSet[$method] ?? '';
        if ($set === 'smart' || $set === 'fast') return [$set, $this->models[$set]];
        if ($set !== '' && aiModelValid($set)) return ['custom', $set];
        $tier = aiTaskDefault($method);
        return [$tier, $this->models[$tier]];
    }

    // models.php 的「測試」：用指定分級送一個很小的請求
    public function ping($tier) {
        $this->forceTier = isset($this->models[$tier]) ? $tier : 'smart';
        try {
            $t0 = microtime(true);
            $res = $this->callGeminiApi('只回傳 JSON：{"ok": true, "word": "日本語の「ありがとう」を英語で一語で"}');
            return ['model' => $this->models[$this->forceTier], 'ms' => (int)round((microtime(true) - $t0) * 1000), 'reply' => $res];
        } finally { $this->forceTier = null; }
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
    public function compressVocabIntoSentences($vocabList, $lessonContext = '', $generateCount = 0, $customPrompt = '') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';
        $generateCount = intval($generateCount);

        // 句數：有指定就照數量產出，沒指定才讓 AI 自行決定
        $countRule = ($generateCount > 0)
            ? "3. 句數規定：請產出剛好【{$generateCount}】句「自然、合理、簡短」的句子，以利學生跟讀。若單字太多無法全部自然放入，寧可列入 missed_words，也不要超過句數或硬塞。"
            : "3. 句數彈性：請根據單字數量自行決定句數。比起硬塞，請產出 5~10 句「自然、合理、簡短」的句子，以利學生跟讀。";

        $extraRule = "";
        if (!empty($customPrompt)) {
            $extraRule = "8. 【特別客製化條件】：使用者特別指示「{$customPrompt}」。請在所有例句中嚴格貫徹此條件。";
        }
        
        $prompt = <<<PROMPT
你是一位專業的語言教材工程師。使用者目前正在學習「{$lessonContext}」，並提供了一份單字清單。
請利用這些單字，結合該情境的文法重點，生成包含這些單字的【{$langName}】例句。

【單字清單】：
{$vocabList}

【生成原則】：
1. 語意自然優先 (CRITICAL)：目標語言必須是【{$langName}】。句子必須符合真實生活邏輯。絕對禁止為了涵蓋單字，而把一堆同類型的名詞硬串在一起。
2. 分散配置：如果單字庫中有互斥或同類的詞（例如多個不同的時間點、多種交通工具、多個人物），請務必將它們「分散」到不同的獨立句子中。每句話安插 1~3 個目標單字即可。
{$countRule}
4. 單句原則：`practice_sentences` 陣列中的每一筆資料，必須是「單一獨立的句子」，只能包含一個句號（。或 .），嚴禁將兩句以上的話寫在同一個項目中！
5. 詞彙檢查：請確實核對清單，並在 `usage_analysis` 欄位中分別列出「已成功使用」與「未能涵蓋」的單字；每一句的 `words` 欄位也要列出該句用到的清單單字（照清單原寫法）。若為了保持語意自然而必須捨棄某些單字，這是允許的。
6. 絕對不要在回傳內容中使用任何表情符號。
7. JSON的 key 必須維持系統要求的原命名（如 jp_html, jp_plain 等），但內容請確實填入【{$langName}】。
{$extraRule}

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
    {"jp_html": "含 HTML 的單一{$langName}句子1", "jp_plain": "純文字單一{$langName}句子1", "tw": "中文翻譯1", "words": ["這一句用到的清單單字，照單字清單上的原寫法"]}
  ]
}
PROMPT;

        return $this->callGeminiApi($prompt);
    }

    /**
     * 課本掃描：只讀出句型頁的句型與單字頁的單字，讓使用者先確認、調整，再生成句子
     * $grammarImages / $vocabImages 為 [['mime'=>..,'data'=>..], ...]
     */
    public function scanTextbookPages($grammarImages = [], $vocabImages = []) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        if (empty($grammarImages) && empty($vocabImages)) throw new Exception("請至少選擇一張句型頁或單字頁的照片。");

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';

        $parts = [];
        $desc = [];
        $no = 0;
        $rangeText = function ($start, $count) {
            return $count === 1 ? "第 {$start} 張圖片" : "第 {$start} 到第 " . ($start + $count - 1) . " 張圖片";
        };
        if (!empty($grammarImages)) {
            $desc[] = $rangeText($no + 1, count($grammarImages)) . "是【句型/文法頁】。";
            foreach ($grammarImages as $img) { $parts[] = ["inlineData" => ["mimeType" => $img['mime'], "data" => $img['data']]]; $no++; }
        }
        if (!empty($vocabImages)) {
            $desc[] = $rangeText($no + 1, count($vocabImages)) . "是【單字頁】。";
            foreach ($vocabImages as $img) { $parts[] = ["inlineData" => ["mimeType" => $img['mime'], "data" => $img['data']]]; $no++; }
        }
        $descText = implode("\n", $desc);

        $prompt = <<<PROMPT
你是一位{$langName}教材整理助手。請閱讀以下課本照片，只做「整理」，不要造句。
{$descText}

【規則】
1. 句型：從句型/文法頁找出本課要學的每一個句型，寫成簡短公式，例如「V て ください」「V ないで ください」「N を ください」。同一個句型不要重複列出。沒有句型頁就回傳空陣列。
2. 單字：從單字頁列出所有{$langName}單字 (忽略頁碼、插圖、標題)。reading 填假名讀音 (英文則留空)，meaning 填繁體中文意思。沒有單字頁就回傳空陣列。
3. 所有欄位都是純文字，不要 HTML、不要表情符號。
4. 嚴格回傳 JSON 物件。

【JSON 結構】
{
  "patterns": [{"formula": "句型公式", "meaning": "繁體中文簡短說明"}],
  "vocab": [{"word": "單字", "reading": "讀音", "meaning": "中文意思"}]
}
PROMPT;

        return $this->callGeminiApi($prompt, $parts);
    }

    /**
     * 課本資料庫：把單字頁或文法頁整理成正式清單 (不造句)
     * $images 為 [['mime'=>..,'data'=>..], ...]；$pageType 為 'vocab' 或 'grammar'
     */
    public function extractTextbookLibrary($images, $pageType) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        if (empty($images)) throw new Exception("請至少選擇一張照片。");

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';

        $parts = [];
        foreach ($images as $img) {
            $parts[] = ["inlineData" => ["mimeType" => $img['mime'], "data" => $img['data']]];
        }
        $count = count($images);

        $levelRule = ($langCode === 'en')
            ? 'level 填 CEFR 級數（A1、A2、B1、B2、C1、C2 其中一個）'
            : 'level 填 JLPT 級數（N5、N4、N3、N2、N1 其中一個）';
        $exLevel = ($langCode === 'en') ? 'A1' : 'N5';
        $levelRule .= '，依這個{WHAT}一般在哪一級的考試範圍、教材裡第一次出現來判斷，拿不準時選比較低（比較簡單）的那一級。';

        if ($pageType === 'vocab') {
            $vocabLevelRule = str_replace('{WHAT}', '單字', $levelRule);
            $verbRule = ($langCode === 'en')
                ? "verb_group 與 dict_form 一律填 null。"
                : "動詞要填 verb_group (1=五段/第一類、2=一段/第二類、3=サ變・カ變/第三類，整數) 與 dict_form (辭書形，例如「書きます」→「書く」)；非動詞兩者填 null。";
            $prompt = <<<PROMPT
你是一位{$langName}教材整理助手。以下 {$count} 張圖片都是課本的【單字頁】，請完整、照順序列出頁面上所有{$langName}單字，只做整理，不要造句。

【規則】
1. word 照課本上的寫法 (有漢字就寫漢字；課本寫ます形就照寫ます形)。忽略頁碼、標題、插圖說明。
2. reading 填假名讀音 (英文留空字串)；meaning 填繁體中文意思，簡短即可。
3. part_of_speech 只能是：名詞、動詞、い形容詞、な形容詞、副詞、其他。
4. {$verbRule}
5. {$vocabLevelRule}
6. 同一個單字不要重複列出。所有欄位都是純文字，不要 HTML、不要表情符號。
7. 嚴格回傳 JSON 物件。

【JSON 結構】
{
  "vocab": [{"word": "書きます", "reading": "かきます", "meaning": "寫", "part_of_speech": "動詞", "verb_group": 1, "dict_form": "書く", "level": "{$exLevel}"}]
}
PROMPT;
        } else {
            $grammarLevelRule = str_replace('{WHAT}', '句型', $levelRule);
            $prompt = <<<PROMPT
你是一位{$langName}教材整理助手。以下 {$count} 張圖片都是課本的【文法/句型頁】，請找出本課要學的每一個句型，只做整理，不要自己造新的例句。

【規則】
1. pattern 寫成簡短公式，例如「V て ください」「V ないで ください」「N を ください」。同一個句型不要重複列出。
2. meaning：用繁體中文簡短說明這個句型的意思和用法。
3. connection：接續方式，例如「動詞て形 + ください」。沒有特別規則可留空字串。
4. example_jp / example_tw：抄一句課本上的例句與繁體中文翻譯；課本沒有例句就留空字串。
5. {$grammarLevelRule}
6. 所有欄位都是純文字，不要 HTML、不要表情符號。
7. 嚴格回傳 JSON 物件。

【JSON 結構】
{
  "grammar": [{"pattern": "V て ください", "meaning": "請(對方)做某事", "connection": "動詞て形 + ください", "example_jp": "ここに名前を書いてください。", "example_tw": "請在這裡寫名字。", "level": "{$exLevel}"}]
}
PROMPT;
        }

        return $this->callGeminiApi($prompt, $parts);
    }

    /**
     * 課本一鍵生成：句型頁 + 單字頁 → 同時涵蓋句型與單字的跟讀句
     * 可傳入圖片 (第一次生成)，或傳入先前辨識出的文字 (重新執行時不用再傳圖片)
     */
    public function generateFromTextbookPages($grammarImage = null, $vocabImage = null, $grammarText = '', $vocabText = '', $lessonContext = '', $generateCount = 10, $customPrompt = '', $patternPlan = []) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        // 使用者在掃描後指定「每個句型幾句」時，句型改用這份清單，總句數 = 各句型句數加總
        $planRule = '';
        if (!empty($patternPlan)) {
            $lines = [];
            $total = 0;
            foreach ($patternPlan as $row) {
                $lines[] = "- {$row['pattern']}：剛好 {$row['count']} 句";
                $total += $row['count'];
            }
            $grammarImage = null;
            $grammarText = implode("\n", array_column($patternPlan, 'pattern'));
            $generateCount = $total;
            $planRule = "\n【句數分配 (CRITICAL，必須完全照做)】\n" . implode("\n", $lines) . "\n每一句的 pattern 欄位必須「一字不差」地填上上面清單中的句型寫法。";
        }

        $langCode = defined('CURRENT_LANG') ? CURRENT_LANG : 'ja';
        $langName = ($langCode === 'en') ? '英文' : '日文';
        $generateCount = max(1, min(30, intval($generateCount)));

        // 圖片參數可傳單張 ['mime'=>..,'data'=>..] 或多張陣列
        $normalize = function ($imgs) {
            if (empty($imgs)) return [];
            return isset($imgs['data']) ? [$imgs] : array_values($imgs);
        };
        $grammarImages = $normalize($grammarImage);
        $vocabImages = $normalize($vocabImage);

        $parts = [];
        $sourceDesc = [];
        $imgNo = 0;
        // 依序編號圖片，讓 AI 知道哪幾張是句型頁、哪幾張是單字頁
        $rangeText = function ($start, $count) {
            return $count === 1 ? "第 {$start} 張圖片" : "第 {$start} 到第 " . ($start + $count - 1) . " 張圖片";
        };
        if (!empty($grammarImages)) {
            $sourceDesc[] = $rangeText($imgNo + 1, count($grammarImages)) . "是【句型/文法頁】，請從中找出本課要學的句型。";
            foreach ($grammarImages as $img) {
                $parts[] = ["inlineData" => ["mimeType" => $img['mime'], "data" => $img['data']]];
                $imgNo++;
            }
        } elseif (trim($grammarText) !== '') {
            $sourceDesc[] = "【本課句型】(使用者已確認)：\n{$grammarText}";
        }
        if (!empty($vocabImages)) {
            $sourceDesc[] = $rangeText($imgNo + 1, count($vocabImages)) . "是【單字頁】，請從中找出本課的{$langName}單字 (忽略頁碼、插圖)。";
            foreach ($vocabImages as $img) {
                $parts[] = ["inlineData" => ["mimeType" => $img['mime'], "data" => $img['data']]];
                $imgNo++;
            }
        } elseif (trim($vocabText) !== '') {
            $sourceDesc[] = "【本課單字】(使用者已確認)：\n{$vocabText}";
        }
        if (empty($sourceDesc)) throw new Exception("請至少提供句型頁或單字頁其中一項。");
        $sourceBlock = implode("\n\n", $sourceDesc);

        $lessonLine = trim($lessonContext) !== '' ? "目前課程：「{$lessonContext}」。" : '';
        $extraRule = !empty($customPrompt) ? "8. 【特別客製化條件】：使用者特別指示「{$customPrompt}」。請在所有例句中嚴格貫徹此條件。" : '';

        $htmlRule = ($langCode === 'en')
            ? "目標語言為英文，【絕對不要】使用 <ruby> 或拼音標籤。若需標記重點字彙，請使用 <b> 標籤。"
            : "日文 HTML 欄位 (translated_jp_html 以及 practice_sentences 內的 jp_html) 中【所有漢字必須逐字使用】 <ruby><rt></rt></ruby> 標註平假名，一個漢字配一個 ruby 標籤，例如 `<ruby>漢<rt>かん</rt></ruby><ruby>字<rt>じ</rt></ruby>`。純文字欄位 (jp_plain) 不加標籤。";

        $prompt = <<<PROMPT
你是一位專業的{$langName}教材設計師，正在幫一位在學校上{$langName}課的學生做課後跟讀練習。{$lessonLine}

【教材來源】
{$sourceBlock}
{$planRule}

【任務】
1. 先整理出本課的句型清單 (extracted_patterns) 與單字清單 (extracted_vocab)。句型請寫成簡短公式，例如「V て ください」「V ないで ください」。
2. 生成剛好【{$generateCount}】句練習句，每一句都必須：
   - 使用本課句型清單中的「其中一個」句型 (若沒有句型資料，就用最適合這些單字的初級句型)；
   - 自然地放入 1~3 個本課單字 (若沒有單字資料，就用初級常見單字)；
   - 除了本課單字以外，其他用字盡量選初級常見字，讓學生專心在本課內容。
3. 分配：若上方有【句數分配】就完全照它；否則每個句型都要有句子練到，句數盡量平均。單字盡量全部用到，用不到的寧可列入 missed_words，也不要硬塞成不自然的句子。
4. 動詞、形容詞要依句型正確變化 (例如て形、ない形)，並符合母語人士的自然說法。
5. 每一筆練習句只能是一個獨立的句子，簡短好跟讀。
6. 每一筆練習句的 pattern 欄位，填上它使用的句型公式 (要和 extracted_patterns 的寫法一致)。
6-1. 每一筆練習句的 words 欄位，列出這一句用到的單字清單單字，照清單上的原寫法 (動詞變化後也照清單原寫法列)。
7. 不要使用任何表情符號。JSON 的 key 必須維持下方命名 (jp_html / jp_plain 等)，內容填入{$langName}。
{$extraRule}

【HTML 標籤規則 (CRITICAL)】
{$htmlRule}
中文翻譯、句型公式與說明必須是純文字。

【JSON 結構】
{
  "original_input": "課本一鍵生成：{$lessonContext}",
  "translated_jp_html": "本組練習的簡短標題 ({$langName}, HTML格式, 20 字以內)",
  "translated_jp_plain": "簡短標題 (純文字)",
  "translated_tw": "本課句型與單字已整合進以下練習句。",
  "pattern_formula": "本課句型彙整 (純文字，用「／」分隔)",
  "grammar_point": "各句型的用法重點與注意事項 (純文字，繁體中文)",
  "extracted_patterns": ["句型公式1", "句型公式2"],
  "extracted_vocab": ["單字1", "單字2"],
  "usage_analysis": {
    "used_words": ["已用到的單字"],
    "missed_words": ["未用到的單字"]
  },
  "practice_sentences": [
    {"jp_html": "含 HTML 的句子1", "jp_plain": "純文字句子1", "tw": "中文翻譯1", "pattern": "使用的句型公式", "words": ["這一句用到的清單單字，照單字清單上的原寫法"]}
  ]
}
PROMPT;

        $result = $this->callGeminiApi($prompt, $parts);
        foreach (($result['practice_sentences'] ?? []) as $i => $ps) {
            if (isset($ps['jp_html'])) $result['practice_sentences'][$i]['jp_html'] = self::fixKuruReading($ps['jp_html']);
        }
        if (isset($result['translated_jp_html'])) $result['translated_jp_html'] = self::fixKuruReading($result['translated_jp_html']);
        return $result;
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
2. 如果判斷為「句子、文章或文法解說」，請提取出最完整的【{$langName}】內容。
3. 【重要】：如果句子開頭有「經節出處」或「書卷章節」（例如：ヨハネ 1:14、I コリント 15:45 等），請務必【完整保留】在對應句子的最前面，絕對不可以將其刪除或忽略！
4. 僅回傳純文字結果，切勿加入 Markdown 標記、額外解釋。
5. 絕對不可使用任何表情符號 (Emojis)。
PROMPT;

        $url = "https://generativelanguage.googleapis.com/v1beta/models/" . $this->taskModel(__FUNCTION__)[1] . ":generateContent?key=" . $this->apiKey;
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
     * 新增功能：長文圖片辨識與主恢復專屬解析 (含自訂發音字典與經節判斷)
     */
    public function extractAndParseArticleImage($base64Image, $mimeType, $customDict = []) {
        if (empty($this->apiKey)) throw new Exception("找不到 Gemini API Key。");

        $dictPrompt = "";
        if (!empty($customDict)) {
            $dictPrompt = "【專屬發音強制規則 (CRITICAL)】\n若遇到以下漢字，請務必標註指定的平假名拼音：\n";
            foreach ($customDict as $kanji => $reading) {
                $dictPrompt .= "- 「{$kanji}」請標音為「{$reading}」\n";
            }
        }

        $prompt = <<<PROMPT
你是一個精通日文與繁體中文，且非常熟悉「主恢復」真理與專有名詞的專家。
請辨識這張圖片中的日文文章，並將其「一句一句」拆解。

【嚴格翻譯與拼音標準 (CRITICAL)】
1. 中文翻譯必須嚴格遵循「主恢復」及「聖經恢復本」的專有名詞 (如：神、靈、經綸、召會、分賜等)。
2. 每個漢字都必須使用 HTML 的 <ruby> 標籤標註平假名。
3. 【經節出處極重要規則 (CRITICAL)】：
   - 圖片中位於句首的「經節出處」必須【完整且強制保留】，絕對不可刪除！
   - 包括包含書卷名與章節者（例如：「ローマ 6:19」），或是省略書卷名僅有章節者（例如：「8:11」），都請務必保留在句首（例如：「ローマ 6:19 今や自分の...」、「8:11 そして、イエスを...」）。
   - 但是，若是一般句子【句尾括號內】附帶的參考引經（例如：...です。(ローマ 6:19)），這種括號則直接刪除不保留。
{$dictPrompt}

請嚴格回傳以下 JSON 陣列格式：
[
  {
    "jp_html": "含 ruby 的日文單句（必須包含句首經節出處）",
    "jp_plain": "純文字日文單句（必須包含句首經節出處）",
    "tw": "符合主恢復用語的中文翻譯"
  }
]
PROMPT;

        $url = "https://generativelanguage.googleapis.com/v1beta/models/" . $this->taskModel(__FUNCTION__)[1] . ":generateContent?key=" . $this->apiKey;
        $data = [
            "contents" => [["parts" => [["text" => $prompt], ["inlineData" => ["mimeType" => $mimeType, "data" => $base64Image]]]]],
            "generationConfig" => ["temperature" => 0.2, "responseMimeType" => "application/json"]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        
        $response = curl_exec($ch);
        curl_close($ch);
        
        $responseData = json_decode($response, true);
        $rawText = $responseData['candidates'][0]['content']['parts'][0]['text'] ?? '[]';
        
        $rawText = preg_replace('/^[`]{3}(?:json)?\s*/i', '', trim($rawText));
        $rawText = preg_replace('/\s*[`]{3}$/', '', $rawText);
        
        return json_decode(trim($rawText), true);
    }

    /**
     * 升級功能：將純文字解析為「書籍閱讀」專屬的長文格式 (速度更快、相容使用者編輯)
     */
    public function extractAndParseArticleText($textContent, $customDict = []) {
        if (empty($this->apiKey)) throw new Exception("找不到 Gemini API Key。");

        $dictPrompt = "";
        if (!empty($customDict)) {
            $dictPrompt = "【專屬發音強制規則 (CRITICAL)】\n若遇到以下漢字，請務必標註指定的平假名拼音：\n";
            foreach ($customDict as $kanji => $reading) {
                $dictPrompt .= "- 「{$kanji}」請標音為「{$reading}」\n";
            }
        }

        $prompt = <<<PROMPT
你是一個精通日文與繁體中文，且熟悉「主恢復」真理的翻譯專家。
請將以下這段日文文本「一句一句」拆解。

【嚴格標音與斷句規則 (CRITICAL)】
1. 【絕對禁止】使用括號或半形括號來標示讀音（嚴禁寫成：神(かみ) 或 神（かみ））。
2. 所有漢字必須且只能使用 HTML 的 `<ruby>` 與 `<rt>` 標籤標註平假名，並且必須「逐字」標示。
3. 【語調斷句提示 (CRITICAL)】：為幫助學習者掌握朗讀節奏，請務必將日文原句依據自然的語意群或文節 (Bunsetsu) 進行切分，並將每一個斷句區塊使用 `<span class='phrase-chunk'>` 包起來。
   - 範例：`<span class='phrase-chunk'><ruby>主<rt>しゅ</rt></ruby>と</span><span class='phrase-chunk'><ruby>協<rt>きょう</rt></ruby><ruby>力<rt>りょく</rt></ruby>して、</span>`
【經文處理規則 (CRITICAL)】
1. 若文本中遇到「經節出處」(如：ローマ 6:19 或 8:11)，請務必保留在句首，絕對不可刪除！
2. 若是句尾括號內的參考引經(如：(ローマ 6:19))，則請刪除該括號不保留。
{$dictPrompt}

【待解析文本】：
{$textContent}

請直接回傳 JSON 陣列格式：
[
  {
    "jp_html": "含 ruby 的單句",
    "jp_plain": "純文字單句",
    "tw": "繁體中文翻譯"
  }
]
PROMPT;

        $url = "https://generativelanguage.googleapis.com/v1beta/models/" . $this->taskModel(__FUNCTION__)[1] . ":generateContent?key=" . $this->apiKey;
        $data = [
            "contents" => [["parts" => [["text" => $prompt]]]],
            "generationConfig" => ["temperature" => 0.2, "responseMimeType" => "application/json"]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        // 💡 關鍵修正：給 cURL 充足的 120 秒，避免太早斷線
        curl_setopt($ch, CURLOPT_TIMEOUT, 120); 
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($response === false) {
            throw new Exception("cURL 連線超時或失敗: " . $curlError);
        }

        if ($httpCode !== 200) {
            throw new Exception("API 連線失敗 (HTTP {$httpCode})：{$response}");
        }

        $responseData = json_decode($response, true);
        $rawText = $responseData['candidates'][0]['content']['parts'][0]['text'] ?? '[]';
        
        $rawText = preg_replace('/^[`]{3}(?:json)?\s*/i', '', trim($rawText));
        $rawText = preg_replace('/\s*[`]{3}$/', '', $rawText);
        
        $result = json_decode(trim($rawText), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("JSON 格式解析失敗：" . json_last_error_msg() . " 原始字串: " . $rawText);
        }
        
        return $result;
    }

    // 句庫相關 AI 功能共用：依目前語言（日文／英文）給提示用的說法
    private function libLang() {
        $isEn = (defined('CURRENT_LANG') ? CURRENT_LANG : 'ja') === 'en';
        return $isEn
            ? ['en' => true, 'name' => '英文', 'native' => '母語人士', 'learner' => '想提升英文聽說能力的台灣大學生', 'exam' => '日常會話與英文檢定（例如多益）', 'book' => '']
            : ['en' => false, 'name' => '日文', 'native' => '日本人', 'learner' => '準備 JLPT 的台灣大學生', 'exam' => 'JLPT（預計 2027 年 12 月考）', 'book' => '課本是《大學的日本語》，「未指定課本」的課是以前自己建的舊課程。'];
    }

    /**
     * 刷單字：幫沒有例句的單字造一句短例句。$words: [id => ['word','reading','meaning','level']]
     * 回傳 [id => ['jp_html','jp_plain','tw','reading','meaning']]
     */
    public function generateVocabExamples(array $words) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $lines = [];
        foreach ($words as $id => $w) {
            $extra = array_filter([$w['reading'] ?? '', $w['meaning'] ?? '', $w['level'] ?? '']);
            $lines[] = "{$id}: {$w['word']}" . ($extra ? '（' . implode('／', $extra) . '）' : '');
        }
        $text = implode("\n", $lines);
        $count = count($words);
        if ($L['en']) {
            $fmt = <<<FMT
- jp_html：英文例句，不要用任何 HTML 標籤。
- jp_plain：跟 jp_html 一樣的純文字。
- reading：留空字串。
FMT;
            $level = '句子程度大約 CEFR A2–B1，除了這個單字，其他用字盡量簡單。';
        } else {
            $fmt = <<<FMT
- jp_html：日文例句，所有漢字都用 <ruby> 與 <rt> 標平假名，例如 `<ruby>勉強<rt>べんきょう</rt></ruby>します`，照這句裡的實際讀音標（連濁也要標對，例如 大丈夫＝だいじょうぶ、一本＝いっぽん）；除了 ruby、rt 不要用其他標籤。
- jp_plain：同一句的純文字，要跟 jp_html 拿掉 rt 後完全一樣。
- reading：這個單字的平假名讀音。
FMT;
            $level = '句子程度大約 JLPT N5–N4（單字本身比較難時可以到 N3），除了這個單字，其他用字盡量簡單，用です・ます體。';
        }
        $prompt = <<<PROMPT
你是{$L['name']}老師。學生在刷單字，下面每個單字都要一句例句，幫助學生記住這個字怎麼用。

規則：
1. 每個單字造一句 8–20 字（英文 6–14 個字）的自然短句，一定要用到這個單字，照括號裡的意思用。
2. {$level}
3. 情境要具體、日常（學校、打工、吃飯、購物、旅行、朋友），讓人看了容易聯想。
4. 動詞、形容詞可以變化（例如ます形、て形、過去式），但要看得出是這個字。
5. 不要用表情符號。

格式：
{$fmt}
- tw：例句的繁體中文翻譯。
- meaning：這個單字在這句的繁體中文意思，10 字以內。

【單字】(編號: 單字（讀音／意思／級數）)
{$text}

只回傳 JSON：
{"items": [{"id": 編號, "jp_html": "...", "jp_plain": "...", "tw": "...", "reading": "...", "meaning": "..."}]}
一共 {$count} 個，items 必須剛好 {$count} 筆。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            if (!isset($words[$id])) continue;
            if ($L['en']) {
                $plain = trim(strip_tags((string)($row['jp_plain'] ?? $row['jp_html'] ?? '')));
                $html = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
            } else {
                $raw = preg_replace('/<rp>.*?<\/rp>/us', '', (string)($row['jp_html'] ?? ''));
                $html = preg_replace('/>\s+</u', '><', trim(strip_tags($raw, '<ruby><rt>')));
                $plain = trim(strip_tags(preg_replace('/<rt>.*?<\/rt>/us', '', $html)));
                if ($plain === '') { $plain = trim(strip_tags((string)($row['jp_plain'] ?? ''))); $html = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8'); }
                else $html = self::fixKuruReading($html);
            }
            if ($plain === '') continue;
            $out[$id] = [
                'jp_html' => $html,
                'jp_plain' => mb_substr($plain, 0, 500),
                'tw' => mb_substr(trim((string)($row['tw'] ?? '')), 0, 500),
                'reading' => mb_substr(trim((string)($row['reading'] ?? '')), 0, 100),
                'meaning' => mb_substr(trim((string)($row['meaning'] ?? '')), 0, 255),
            ];
        }
        return $out;
    }

    /**
     * 刷單字：延伸單字。$words: [id => ['word','reading','meaning']]，回傳 [id => 延伸資料陣列]
     * 英文：字首／字根／字尾拆解、同根字、詞性變化。
     * 日文：同漢字同音讀的詞群、自他動詞配對、跟中文意思不同的提醒、反義／類義詞。
     */
    public function generateVocabExtensions(array $words) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $lines = [];
        foreach ($words as $id => $w) {
            $extra = array_filter([$w['reading'] ?? '', $w['meaning'] ?? '']);
            $lines[] = "{$id}: {$w['word']}" . ($extra ? '（' . implode('／', $extra) . '）' : '');
        }
        $text = implode("\n", $lines);
        $count = count($words);
        if ($L['en']) {
            $prompt = <<<PROMPT
你是英文單字老師，學生是母語中文、程度約 B1 的台灣研究生。學生在刷單字，請幫每個單字做「延伸」，讓他一次記住一群相關的字。

規則：
1. parts：把單字拆成字首、字根、字尾（只拆真的有意義、對記憶有幫助的；沒有可拆的就給空陣列）。type 是 prefix／root／suffix，meaning 用繁體中文 8 字以內。
2. family：同字根的其他常用字 2–4 個（優先 B1–C1 常見字，不要罕用字），每個附繁體中文意思和一句 15 字以內的關聯說明（例如「dict 說 → 判決是說出來的結論」）。沒有就給空陣列。
3. forms：這個字的詞性變化 0–4 個（名詞、動詞、形容詞、副詞），pos 用 n./v./adj./adv.，附中文意思。不要重複單字本身。
4. related：常用搭配或反義／類義詞 0–3 個，rel 寫「搭配」「反義」「類義」其中一個。
5. tip：一句 30 字以內的繁體中文記憶提示，沒有好提示就給空字串。
6. family、forms、related 的每個字都要標：level＝CEFR 程度（A1、A2、B1、B2、C1、C2 其中一個）；use＝實用程度，1＝很常用（日常、工作、研究常碰到，值得背）、2＝偶爾用到、3＝少見或太專門（先不用背）。照實際使用頻率判斷，不要全部標 1。
   key＝在它那個程度裡是不是重要字：1＝這一級的核心字（該級教材、考試常出、該級一定要會），0＝這一級裡比較次要。跟 use 分開判斷：C1 的字整體用得少，但仍可能是 C1 的核心字。
7. 不要用表情符號，不要編造不存在的字源。

【單字】(編號: 單字（讀音／意思）)
{$text}

只回傳 JSON：
{"items": [{"id": 編號, "parts": [{"part": "pre-", "type": "prefix", "meaning": "之前"}], "family": [{"word": "...", "meaning": "...", "note": "...", "level": "B1", "use": 1, "key": 1}], "forms": [{"word": "...", "pos": "n.", "meaning": "...", "level": "B1", "use": 1, "key": 1}], "related": [{"word": "...", "meaning": "...", "rel": "搭配", "level": "B1", "use": 2, "key": 0}], "tip": "..."}]}
一共 {$count} 個，items 必須剛好 {$count} 筆。
PROMPT;
        } else {
            $prompt = <<<PROMPT
你是日文老師，學生是母語中文的台灣大學生，看得懂漢字，難的是讀音和用法，準備 JLPT。學生在刷單字，請幫每個單字做「延伸」，讓他一次記住一群相關的字。

規則：
1. kanji：這個字裡每個漢字（最多 2 個），給這個字裡的讀音 on（平假名），再列 2–4 個「同一個漢字、同樣讀音」的常用詞（優先 N5–N3，不要罕用字，不要重複單字本身）。讀音要正確，連濁、促音也要照實際讀音。純假名的字給空陣列。
2. pair：動詞有自他動詞配對時（開く／開ける、出る／出す、始まる／始める），給對方的字、讀音、意思，note 寫哪個是自動詞、哪個是他動詞，例如「開く：門自己開（自）／開ける：把門打開（他）」。沒有就給 null。
3. false_friend：這個字跟中文同樣漢字的意思不同或容易誤用時（勉強、手紙、大丈夫、汽車、新聞⋯⋯），用繁體中文一句話說差在哪；沒有就給空字串。
4. related：反義詞、類義詞或常用搭配 0–3 個，rel 寫「反義」「類義」「搭配」其中一個，附讀音和中文意思。
5. tip：一句 30 字以內的繁體中文記憶提示（例如讀音和中文發音的對應：「安」中文唸 an，日文唸あん），沒有好提示就給空字串。
6. kanji 詞群、pair、related 的每個字都要標：level＝JLPT 程度（N5、N4、N3、N2、N1 其中一個）；use＝實用程度，1＝很常用（日常、學校、工作常碰到，值得背）、2＝偶爾用到、3＝少見、書面或太專門（先不用背）。照實際使用頻率判斷，不要全部標 1。
   key＝在它那個程度裡是不是重要字：1＝這一級的核心字（JLPT 該級常考、該級教材一定會教），0＝這一級裡比較次要。跟 use 分開判斷：N1 的字整體用得少，但仍可能是 N1 的核心字。
7. 意思都用繁體中文、10 字以內。不要用表情符號。

【單字】(編號: 單字（讀音／意思）)
{$text}

只回傳 JSON：
{"items": [{"id": 編號, "kanji": [{"kanji": "会", "on": "かい", "words": [{"word": "会社", "reading": "かいしゃ", "meaning": "公司", "level": "N5", "use": 1, "key": 1}]}], "pair": {"word": "...", "reading": "...", "meaning": "...", "note": "...", "level": "N4", "use": 1, "key": 1}, "false_friend": "", "related": [{"word": "...", "reading": "...", "meaning": "...", "rel": "反義", "level": "N4", "use": 2, "key": 0}], "tip": ""}]}
一共 {$count} 個，items 必須剛好 {$count} 筆。
PROMPT;
        }
        $res = $this->callGeminiApi($prompt);
        $str = fn($v, $n) => mb_substr(trim(strip_tags((string)$v)), 0, $n);
        // 程度、實用程度：日文 N5–N1，英文 A1–C2；實用 1 很常用、2 偶爾、3 少見
        $levels = $L['en'] ? ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'] : ['N5', 'N4', 'N3', 'N2', 'N1'];
        $grade = function (array $r) use ($levels) {
            $lv = strtoupper(trim((string)($r['level'] ?? '')));
            $use = (int)($r['use'] ?? 0);
            $ok = in_array($lv, $levels, true);
            return ['level' => $ok ? $lv : '', 'use' => $use >= 1 && $use <= 3 ? $use : 0, 'key' => $ok && (int)($r['key'] ?? 0) === 1 ? 1 : 0];
        };
        $list = function ($rows, array $keys, $max) use ($str, $grade) {
            $out = [];
            foreach (is_array($rows) ? $rows : [] as $r) {
                if (!is_array($r) || $str($r['word'] ?? $r['part'] ?? '', 60) === '') continue;
                $o = [];
                foreach ($keys as $k => $n) $o[$k] = $str($r[$k] ?? '', $n);
                if (isset($r['word'])) $o += $grade($r);
                $out[] = $o;
                if (count($out) >= $max) break;
            }
            // 實用的排前面
            usort($out, fn($a, $b) => [(($a['use'] ?? 0) ?: 9), -($a['key'] ?? 0)] <=> [(($b['use'] ?? 0) ?: 9), -($b['key'] ?? 0)]);
            return $out;
        };
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            if (!isset($words[$id])) continue;
            if ($L['en']) {
                $d = [
                    'parts' => $list($row['parts'] ?? [], ['part' => 30, 'type' => 10, 'meaning' => 30], 4),
                    'family' => $list($row['family'] ?? [], ['word' => 60, 'meaning' => 40, 'note' => 80], 4),
                    'forms' => $list($row['forms'] ?? [], ['word' => 60, 'pos' => 10, 'meaning' => 40], 4),
                    'related' => $list($row['related'] ?? [], ['word' => 60, 'meaning' => 40, 'rel' => 10], 3),
                    'tip' => $str($row['tip'] ?? '', 120),
                ];
            } else {
                $kanji = [];
                foreach (is_array($row['kanji'] ?? null) ? $row['kanji'] : [] as $k) {
                    if (!is_array($k) || $str($k['kanji'] ?? '', 4) === '') continue;
                    $ws = array_values(array_filter($list($k['words'] ?? [], ['word' => 30, 'reading' => 40, 'meaning' => 40], 4), fn($w) => $w['word'] !== $words[$id]['word']));
                    if ($ws) $kanji[] = ['kanji' => $str($k['kanji'], 4), 'on' => $str($k['on'] ?? '', 20), 'words' => $ws];
                    if (count($kanji) >= 2) break;
                }
                $pair = is_array($row['pair'] ?? null) && $str($row['pair']['word'] ?? '', 30) !== ''
                    ? ['word' => $str($row['pair']['word'], 30), 'reading' => $str($row['pair']['reading'] ?? '', 40), 'meaning' => $str($row['pair']['meaning'] ?? '', 40), 'note' => $str($row['pair']['note'] ?? '', 120)] + $grade($row['pair']) : null;
                $d = [
                    'kanji' => $kanji, 'pair' => $pair, 'false_friend' => $str($row['false_friend'] ?? '', 160),
                    'related' => $list($row['related'] ?? [], ['word' => 30, 'reading' => 40, 'meaning' => 40, 'rel' => 10], 3),
                    'tip' => $str($row['tip'] ?? '', 120),
                ];
            }
            $out[$id] = $d + ['v' => 3]; // v3：每個字有程度、實用程度、是不是該級重要字
        }
        return $out;
    }

    /**
     * 單字覆蓋度補強：從標準單字表某一級還沒碰過的字裡，挑最常用、最值得先背的 $n 個，附繁體中文意思。
     * $cands: [id => ['word','reading','gloss'(英文意思或詞性)]]，回傳 [id => 中文意思]（照重要程度排）
     */
    public function pickUsefulVocab(array $cands, $n, $level) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $lines = [];
        foreach ($cands as $id => $c) {
            $extra = array_filter([$c['reading'] ?? '', $c['gloss'] ?? '']);
            $lines[] = "{$id}: {$c['word']}" . ($extra ? '（' . implode('／', $extra) . '）' : '');
        }
        $text = implode("\n", $lines);
        $n = (int)$n;
        $who = $L['en'] ? '母語中文、在日本讀研究所、研究報告用英文的台灣學生' : '母語中文、看得懂漢字、準備 JLPT 的台灣大學生（在日本讀書）';
        $prompt = <<<PROMPT
你是{$L['name']}老師。學生是{$who}。下面是 {$level} 程度的單字，學生還沒學過。
請從中挑出最常用、最值得先背的 {$n} 個（日常生活、學校、工作、考試最常碰到的優先；太書面、罕用、過時或寫法很少見的不要挑），照重要程度排序。
每個附上繁體中文意思（10 字以內，照最常用的意思）。不要用表情符號。

【單字】(編號: 單字（讀音／英文意思或詞性）)
{$text}

只回傳 JSON：
{"items": [{"id": 編號, "meaning": "中文意思"}]}
items 剛好 {$n} 筆，編號一定要是上面列的。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            if (!isset($cands[$id]) || isset($out[$id])) continue;
            $out[$id] = mb_substr(trim(strip_tags((string)($row['meaning'] ?? ''))), 0, 255);
        }
        return $out;
    }

    /**
     * 單字覆蓋度：標準單字表的字翻成繁體中文（表裡只有英文意思或詞性）
     * $words: [id => ['word','reading','gloss']]，回傳 [id => 中文意思]
     */
    public function translateRefVocab(array $words) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $lines = [];
        foreach ($words as $id => $c) {
            $extra = array_filter([$c['reading'] ?? '', $c['gloss'] ?? '']);
            $lines[] = "{$id}: {$c['word']}" . ($extra ? '（' . implode('／', $extra) . '）' : '');
        }
        $text = implode("\n", $lines);
        $hint = $L['en'] ? '括號裡是詞性，照那個詞性翻' : '括號裡是讀音和英文意思，照那個意思翻';
        $prompt = <<<PROMPT
你是{$L['name']}老師，學生母語是繁體中文（台灣）。把下面每個單字翻成繁體中文意思，給背單字用。
{$hint}。最常用的意思放前面，有兩三個常用意思用「、」隔開，整個 16 字以內；動詞照中文動詞翻，不用加詞性。不要用表情符號，不要用簡體字。

【單字】(編號: 單字（補充）)
{$text}

只回傳 JSON：
{"items": [{"id": 編號, "zh": "中文意思"}]}
每個編號都要有。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            $zh = mb_substr(trim(strip_tags((string)($row['zh'] ?? ''))), 0, 255);
            if (isset($words[$id]) && $zh !== '') $out[$id] = $zh;
        }
        return $out;
    }

    /**
     * 弱點分析：幫課本句型標程度級數（日文 N5–N1，英文 A1–C2）
     * $patterns: [句型id => "句型（意思）"]，回傳 [句型id => 級數]
     */
    public function tagGrammarLevels(array $patterns, $kind = 'grammar') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $levels = $L['en'] ? ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'] : ['N5', 'N4', 'N3', 'N2', 'N1'];
        $scale = $L['en'] ? 'CEFR（A1、A2、B1、B2、C1、C2）' : 'JLPT（N5、N4、N3、N2、N1）';
        $lines = [];
        foreach ($patterns as $id => $p) $lines[] = "{$id}: {$p}";
        $text = implode("\n", $lines);
        $count = count($patterns);
        $what = $kind === 'vocab' ? '單字' : '句型';
        $rule2 = $kind === 'vocab' ? '同一個字有好幾個意思時，依課本寫的意思判斷；動詞以ます形或辭書形判斷都可以。' : '同一個句型有好幾種用法時，依課本寫的意思判斷。';
        $prompt = <<<PROMPT
你是{$L['name']}老師。請判斷下面每個課本{$what}屬於 {$scale} 的哪一級。

判斷規則：
1. 依這個{$what}一般在哪一級的考試範圍、教材裡第一次出現來判斷。
2. {$rule2}
3. 拿不準時選比較低（比較簡單）的那一級。

【{$what}】(編號: {$what}（意思）)
{$text}

只回傳 JSON：
{"items": [{"id": {$what}編號, "level": "級數"}]}
一共 {$count} 個，items 必須剛好 {$count} 筆。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            $lv = strtoupper(trim((string)($row['level'] ?? '')));
            if (isset($patterns[$id]) && in_array($lv, $levels, true)) $out[$id] = $lv;
        }
        return $out;
    }

    /**
     * 弱點分析：看學習數據寫診斷和接下來一週的加強計畫
     * $dataText: analysis_lib 整理好的數據文字
     * 回傳 ['summary' => 一段話, 'points' => [['title','why','action']], 'week_plan' => [字串]]
     */
    public function diagnoseWeakness($dataText) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $prompt = <<<PROMPT
你是{$L['name']}學習教練。學生是{$L['learner']}，目標是{$L['exam']}。他用跟讀系統練習：聽解（AI 出的會話與廣播題，抓重點、接下來做什麼、廣播、即時回應）、口說（看中文說出來）、輸出（看提示自己造句）、FSI（句型變換卡片，以及連續變換：一個句子連續換 5 個提示，記錄秒數）、主題特訓（動詞變化、數字等選擇題）。
「掌握」是指複習間隔已經拉到 21 天以上的句子。評分 1=困難、2=勉強、3=流利、4=太簡單。「卡在哪」是學生按困難或勉強時自己選的原因。

下面是他的學習數據：
{$dataText}

請用繁體中文寫一份簡短的診斷：
1. summary：2–3 句話說目前的程度和最大的問題，要引用數據（例如「口說的掌握率只有聽力的一半」）。
2. points：最多 4 個要優先處理的弱點，每個有 title（短標題）、why（數據上的證據）、action（具體做法，要能在這個系統裡做到，例如「這週每天先複習第 3 課口說 15 句」「把〜てもいいです補 6 句練習句」「主題特訓練て形 2 輪」）。
3. week_plan：接下來 7 天的每日練習安排，3–5 條，每條一句話，總時間要符合他最近的每日平均。
不要空泛的鼓勵，不要建議系統做不到的事。

只回傳 JSON：
{"summary": "...", "points": [{"title": "...", "why": "...", "action": "..."}], "week_plan": ["..."]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $points = [];
        foreach (array_slice((array)($res['points'] ?? []), 0, 4) as $p) {
            if (!is_array($p)) continue;
            $points[] = ['title' => (string)($p['title'] ?? ''), 'why' => (string)($p['why'] ?? ''), 'action' => (string)($p['action'] ?? '')];
        }
        return [
            'summary' => (string)($res['summary'] ?? ''),
            'points' => $points,
            'week_plan' => array_values(array_map('strval', array_slice((array)($res['week_plan'] ?? []), 0, 5))),
        ];
    }

    /**
     * FSI 連續變換：每個母句連續出 $steps 個提示，每個提示都在「上一步的句子」上變換
     * $bases: [句子id => ['jp' => 日文, 'tw' => 中文]]
     * $types: [代號 => 說明]，$focus: 要優先出的代號，$patterns: [句型id => 句型]（可套用的課本句型）
     * 回傳 [句子id => [['type','grammar_id','cue','jp_html','jp_plain','tw'], ...]]
     */
    public function generateFsiChains(array $bases, array $types, array $focus, array $patterns, $steps = 5, array $newPatterns = []) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $bLines = [];
        foreach ($bases as $id => $b) $bLines[] = "{$id}: {$b['jp']}｜{$b['tw']}";
        $tLines = [];
        foreach ($types as $code => $desc) $tLines[] = "- {$code}：{$desc}";
        $pLines = [];
        foreach ($patterns as $gid => $pt) $pLines[] = "- {$gid}：{$pt}" . (in_array($gid, $newPatterns, true) ? '（還沒練過，能自然套用就優先用）' : '');
        $bText = implode("\n", $bLines);
        $tText = implode("\n", $tLines);
        $pText = $pLines ? implode("\n", $pLines) : '（沒有）';
        $fText = $focus ? implode('、', $focus) : '（沒有特別指定）';
        $html = $L['en'] ? '英文欄位 html 跟 text 一樣，不要加任何標籤。' : 'html 欄位：所有漢字都要用 <ruby>漢<rt>かん</rt></ruby> 標假名，一個漢字一個 ruby 標籤；text 欄位是純文字。';
        $langRules = $L['en'] ? <<<'RULES'
- 不要選句子已經是的形：已經是問句不選 question、已經是過去式不選 past、已經是進行式不選 progressive、已經有完成式不選 perfect、已經有這個句型就不要選這個 pattern。
- 有兩個子句的句子（because / when / if / but 連接）只改主要子句的動詞，從屬子句不動；cue 要寫出改哪個動詞，例如「finish → present perfect」。
- substitute：cue 寫要換進去的英文詞，例如 "the library"；這個詞一定要原樣出現在 text 裡，而且要換掉名詞、地點、時間或人，不要用疑問詞，換完句子仍要合理。
- 其他 type 的 cue 寫具體目標形，讓學生看了只有一個答案，不要只寫 "have done"、"will" 這種文法名。例如 "finish → past"、"hasn't been able to"、"ask with Why"、"use should"、"she → they"、"going to + V"。
- cue 最多 25 個字元，只寫目標形，不要解釋、不要把答案整句寫出來；cue 裡寫的英文詞一定要出現在答案裡。
- 每一步只改提示說的那一個地方，其他用字保持原樣；但改了之後搭配不起來要一起調整（例如 already/yet、時間副詞 yesterday/tomorrow 跟著時態改）。
- 每一句都要文法完全正確：冠詞（a / the）、單複數、第三人稱 -s 都要對。前一步如果有錯，不要沿用。
- modal 要選意思合理的：must not 是「禁止」，不能拿來表示推測；推測過去用 must have / can't have / might have。改完意思說不通就換別的 type。
- negative：肯定改否定；已經是否定就改回肯定，cue 寫 "make it affirmative"，時態不變。
- 出完每一步先自己念一遍，確認是英文母語人士真的會說、意思說得通的句子；tw 要跟答案意思一致。
RULES
            : <<<'RULES'
- 句子已經是問句就不要選 question；已經是普通形就不要選 plain；選了請求、邀請、たい 之後，後面不要再改時態。
- 母句太短或只是附和（例如「うん。いつごろ？」）時，先用 substitute 或 pattern 把它補成完整的一句，再做其他變換。
- type 是 substitute 時，cue 寫要換進去的日文詞，例如「図書館」；這個詞一定要原樣出現在變換後的 text 裡，而且要換掉名詞、地點、時間或人，不要用疑問詞。
- 其他 type 的 cue 寫具體要說成什麼樣子，讓學生看了只有一個答案，不要只寫文法名稱。例如「〜ませんでした」「對朋友說（普通形）」「用 どこ 問」「〜てください」「〜たいです」。
- cue 最多 12 個字，只寫目標形，不要解釋、不要把答案整句寫出來。
- 每一步只改提示說的那一個地方：時態、用字（平假名或漢字）保持原樣。但如果改了之後跟句子裡其他詞搭不起來，要一起改到自然，例如「まだ〜ていません」改肯定要變成「もう〜ました」；搭配「おかげさまで」的句子不能改成壞消息。真的改不自然就換別的 type。
- cue 裡寫的語尾（例如「〜ました」）一定要出現在答案裡，tw 要跟答案的意思一致。出完每一步先自己念一遍，確認是日本人真的會說的句子。
- negative：句子是肯定就改否定；句子已經是否定就改回肯定，cue 寫「改成肯定（〜でした）」這類，時態不變。
- substitute 換進去的詞要讓句子仍然合理（醫院可以換成診所，不要換成讓句子意思不通的詞）。
RULES;
        $prompt = <<<PROMPT
你是 FSI（美國外交學院）句型操練老師。學生是{$L['learner']}，要練「聽到提示，馬上把句子變換說出來」。
請幫下面每個母句設計連續 {$steps} 個變換提示，像真正的 FSI 操練一樣一個接一個：
- 第 1 個提示是對母句變換；第 2 個提示是對第 1 步的結果再變換，依此類推（句子會一路累積變化）。
- 每一步只改一個地方，學生 2–3 秒內要能說出來；變換後的句子要自然、像母語人士會說的。
- 每一步的 type 從【變換種類】選；同一個母句裡不要連續兩步用同一種。
- 每一步都要真的讓句子變得不一樣，而且不能把句子變回前面出現過的樣子（不要這步改成問句、下一步又改回來）。
{$langRules}
- 優先多用這些 type（學生比較弱）：{$fText}
- 每個母句至少用一次 pattern（有標「還沒練過」的優先），除非真的套不上去。
- type 是 pattern 時，從【課本句型】選一個能自然套用的，grammar_id 填句型編號，cue 寫句型；句子裡本來就有這個句型的不算套用；用不上就不要選 pattern。
- 句型是加上も、だけ、しか、まで這類助詞（英文 too / also / only）時，cue 要寫出加在哪個詞上，例如「論文も」「彼も」「水だけ」（英文 "the essay too"），不能只寫「Nも」讓學生猜。
- {$html}
- tw 是變換後句子的繁體中文翻譯。不要用任何表情符號。

【變換種類】
{$tText}

【課本句型】(編號：句型)
{$pText}

【母句】(編號: {$L['name']}｜中文)
{$bText}

只回傳 JSON，key 是母句編號：
{"母句編號": [{"type": "past", "grammar_id": 0, "cue": "過去式", "html": "...", "text": "...", "tw": "..."}]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 出題失敗，回傳格式無法解析。");
        $out = [];
        foreach ($bases as $id => $_) {
            $steps_ = $res[$id] ?? $res[(string)$id] ?? null;
            if (!is_array($steps_)) continue;
            // 檢查連續變換：句子沒變、變回前面出現過的句子、換單字的詞沒出現在答案裡，就從這一步截斷（後面的步驟是接著它變的）
            $norm = fn($t) => preg_replace('/[\s、。，,.？?！!「」]/u', '', mb_strtolower((string)$t));
            $seen = [$norm($bases[$id]['jp'] ?? '')];
            $prevText = (string)($bases[$id]['jp'] ?? '');
            foreach ($steps_ as $st) {
                if (!is_array($st) || trim((string)($st['text'] ?? '')) === '') break;
                $nt = $norm($st['text']);
                if ($nt === '' || in_array($nt, $seen, true)) break;
                if (($st['type'] ?? '') === 'substitute' && ($c = $norm($st['cue'] ?? '')) !== '' && mb_strpos($nt, $c) === false) break;
                // 提示寫了語尾（〜ました、〜くないです），答案裡就要有，否則提示和答案對不起來
                if (preg_match('/[〜~]([\p{Hiragana}\p{Katakana}ー]{2,})/u', (string)($st['cue'] ?? ''), $em) && mb_strpos($nt, $norm($em[1])) === false) break;
                if ($L['en'] && !$this->fsiEnStepOk($st, $prevText)) break;
                $seen[] = $nt;
                $prevText = (string)$st['text'];
                // 提示太長通常是在解釋或把答案寫出來了，改用種類名稱
                if (mb_strlen((string)($st['cue'] ?? '')) > ($L['en'] ? 30 : 16) && ($st['type'] ?? '') !== 'pattern') $st['cue'] = '';
                $type = (string)($st['type'] ?? '');
                if (!isset($types[$type])) $type = 'substitute';
                $gid = (int)($st['grammar_id'] ?? 0);
                if ($type === 'pattern' && !isset($patterns[$gid])) $type = 'substitute';
                $out[$id][] = [
                    'type' => $type, 'grammar_id' => $type === 'pattern' ? $gid : null,
                    'cue' => mb_substr(trim((string)($st['cue'] ?? '')), 0, 100),
                    'jp_html' => trim((string)($st['html'] ?? $st['text'])), 'jp_plain' => trim((string)$st['text']), 'tw' => trim((string)($st['tw'] ?? '')),
                ];
            }
            if (isset($out[$id]) && count($out[$id]) < 2) unset($out[$id]);
        }
        return $out;
    }

    /**
     * FSI 單一變換連發：每個母句都做同一種變換（從母句直接變，不累積），提示用中文說要表達的意思
     * $type: 變換代號，$typeDesc: 說明，$pattern: type 是 pattern 時的課本句型（[id, 句型]）
     * 回傳 [母句編號 => ['form', 'cue', 'jp_html', 'jp_plain', 'tw']]，不適合這種變換的母句不回傳
     */
    public function generateFsiFocus(array $bases, $type, $typeDesc, array $pattern = []) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $bLines = [];
        foreach ($bases as $id => $b) $bLines[] = "{$id}: {$b['jp']}｜{$b['tw']}";
        $bText = implode("\n", $bLines);
        $what = $type === 'pattern' && $pattern ? "套用課本句型「{$pattern[1]}」" : "{$type}（{$typeDesc}）";
        $html = $L['en'] ? '英文欄位 html 跟 text 一樣，不要加任何標籤。' : 'html 欄位：所有漢字都要用 <ruby>漢<rt>かん</rt></ruby> 標假名，一個漢字一個 ruby 標籤；text 欄位是純文字。';
        $form = $L['en']
            ? 'form 寫具體目標形，例如 "didn\'t + V"、"have been -ing"、"should + V"，最多 25 個字元；form 裡的英文詞要出現在答案裡。'
            : 'form 寫具體目標形，例如「〜ませんでした」「〜てください」「〜たいです」，最多 12 個字；form 裡的語尾一定要出現在答案裡。';
        $extra = $L['en']
            ? '有兩個子句的句子只改主要子句的動詞。答案要文法完全正確（冠詞、單複數、第三人稱 -s），modal 意思要合理（must not 是禁止，不是推測）。'
            : '改了之後跟句子裡其他詞搭不起來要一起改到自然（例如「まだ〜ていません」改肯定要變成「もう〜ました」）。時態、用字（平假名或漢字）其他地方保持原樣。';
        $prompt = <<<PROMPT
你是 FSI（美國外交學院）句型操練老師。學生是{$L['learner']}。這一組操練只練一種變換，連續很多句，讓學生練到反射。
這組要練的變換：{$what}

請把下面每個母句都做這個變換（每句都從母句直接變，不是接著上一句）：
- 母句已經是這個形、或做這個變換會不自然的，就不要回傳那個母句。
- 只改這個變換需要改的地方，其他保持原樣；變換後要是{$L['native']}真的會說的句子。{$extra}
- cue 是給學生看的中文提示：用一句很短的中文說「要表達什麼意思」，讓學生要懂意思才說得出來，例如「（說你昨天沒去）」「（請對方等一下）」「（問他為什麼遲到）」。最多 15 個字（下一條的情況可以到 20 個字），用全形括號包起來；不要寫文法名稱，也不要把整句答案翻譯出來。
- cue 要讓學生只想得到一個答案。特別是加上も、だけ、しか、まで、でも這類助詞（英文 too / also / only / even）時，一定要說出「跟什麼比、加在哪個詞上」，例如「（除了刷牙，也要沖澡）」「（不只報告，論文也在寫）」「（不只我，他也在寫）」；只寫「（說他也在寫論文）」看不出是「他也」還是「論文也」，不可以。
- 套用之後句子要像真的會在對話裡說的話。單獨一句聽起來沒頭沒尾時，可以在句子前面加一小段讓它自然（例如加上「レポートだけじゃなくて、」「歯を磨いてから、」），cue 也照這個意思寫；加了還是不自然才不要回傳那個母句。盡量讓大部分母句都能出題。
- {$form}
- {$html}
- tw 是變換後句子的繁體中文翻譯，要跟答案的意思一致。不要用任何表情符號。

【母句】(編號: {$L['name']}｜中文)
{$bText}

只回傳 JSON，key 是母句編號：
{"母句編號": {"form": "...", "cue": "（...）", "html": "...", "text": "...", "tw": "..."}}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 出題失敗，回傳格式無法解析。");
        $norm = fn($t) => preg_replace('/[\s、。，,.？?！!「」]/u', '', mb_strtolower((string)$t));
        $out = [];
        foreach ($bases as $id => $b) {
            $st = $res[$id] ?? $res[(string)$id] ?? null;
            if (!is_array($st) || trim((string)($st['text'] ?? '')) === '') continue;
            $nt = $norm($st['text']);
            if ($nt === '' || $nt === $norm($b['jp'])) continue;
            $formTxt = (string)($st['form'] ?? '');
            if (preg_match('/[〜~]([\p{Hiragana}\p{Katakana}ー]{2,})/u', $formTxt, $em) && mb_strpos($nt, $norm($em[1])) === false) continue;
            if ($L['en'] && !$this->fsiEnStepOk(['type' => $type, 'text' => $st['text']], (string)$b['jp'])) continue;
            $cue = trim((string)($st['cue'] ?? ''));
            if (mb_strlen($cue) > 28) $cue = '';
            $out[$id] = [
                'form' => mb_substr(trim($formTxt), 0, 40), 'cue' => $cue,
                'jp_html' => trim((string)($st['html'] ?? $st['text'])), 'jp_plain' => trim((string)$st['text']), 'tw' => trim((string)($st['tw'] ?? '')),
            ];
        }
        return $out;
    }

    /**
     * 英文 FSI 每一步的基本檢查：答案要真的是這個種類的形（future 要有 will / going to 等），
     * 句型步驟不能只是換一個字（母句本來就有這個句型時 AI 常這樣交差）
     */
    private function fsiEnStepOk(array $st, $prevText) {
        $t = ' ' . strtolower((string)($st['text'] ?? '')) . ' ';
        $type = (string)($st['type'] ?? '');
        $need = [
            'future' => "/\b(will|won't|going to)\b|'ll\b/",
            'progressive' => "/\b(am|is|are|was|were|be|been|isn't|aren't|wasn't|weren't)\b.*\b\w{2,}ing\b|'(m|s|re)\s+(not\s+)?\w{2,}ing\b/",
            'perfect' => "/\b(have|has|had|haven't|hasn't|hadn't)\b|'ve\b/",
            'modal' => "/\b(can|can't|cannot|could|couldn't|should|shouldn't|must|mustn't|might|may|would|wouldn't|will|won't)\b/",
        ];
        if (isset($need[$type]) && !preg_match($need[$type], $t)) return false;
        if ($type === 'question' && !preg_match('/\?\s*$/', trim($t))) return false;
        if ($type === 'pattern') {
            $tok = fn($x) => preg_split('/\s+/', trim(preg_replace("/[^a-z0-9' ]/", ' ', strtolower($x))), -1, PREG_SPLIT_NO_EMPTY);
            $a = $tok($prevText); $b = $tok($t);
            // 兩句只差一個字（或更少）就不算套用了句型
            $diff = max(count(array_diff($a, $b)), count(array_diff($b, $a)));
            if ($diff <= 1 && abs(count($a) - count($b)) <= 1) return false;
        }
        return true;
    }

    /**
     * 一段話口說：出一個題目（$type 題型代號，$desc 題型說明，$avoid 最近出過的題目標題，$level 目標等級）
     * 回傳 ['title', 'prompt', 'points' => [...], 'prompt_tw']
     */
    // 一段話口說各等級要用到的表達與題目範圍（日文用 JLPT，英文用 CEFR）
    private function speechLevelSpec($level) {
        $spec = [
            'N5' => '只用最基本的：です／ます（現在、過去、否定）、〜が好きです、〜があります／います、〜たいです、〜に行きます、は／が／を／に／で 等基本助詞、N5 單字。題目只能是自己身邊的事（自我介紹、家人、一天的作息、喜歡的食物、週末做了什麼、住的地方）。講 3 到 5 句短句就夠。',
            'N4' => '可以用：て形連接動作、〜から（理由）、〜たことがあります、〜と思います、〜より〜のほうが、〜つもりです、〜たり〜たり、N4 單字。題目是生活經驗、計畫、簡單的喜好和理由（旅行、打工、學校生活、日本和台灣的不同）。講 5 到 8 句。',
            'N3' => '可以用：〜ために、〜ようにしています、〜し〜し、〜ば／〜たら、〜そうです、〜ばかり、〜ことにしました、N3 單字。題目是日常意見和經驗說明（生活習慣、學習方法、選擇的理由），要有理由和一個例子。',
            'N2' => '要用到說明理由、舉例、比較、讓步（〜ものの、〜とはいえ）、下結論（〜というわけです）等 N2 表達，題目可以是學校、研究或社會議題。',
            'N1' => '要用到抽象、正式、學術的表達（〜に関して、〜を踏まえて、〜と言わざるを得ない），題目可以是研究或社會議題，要有清楚的論證。',
            'A2' => '只用簡單句和常見連接詞（and、but、because），現在式、過去式、will。題目是自己身邊的事（家人、作息、喜歡的東西、上週做了什麼）。講 4 到 6 句。',
        ];
        return $spec[$level] ?? "需要用到 {$level} 程度的表達（說明理由、舉例、比較、讓步、下結論），題目可以跟生活、學校、研究或社會議題有關。";
    }

    // 低程度（N5、N4、A2）題目、提示用最簡單的說法，並附開頭可以用的句型
    private function speechIsLow($level) { return in_array($level, ['N5', 'N4', 'A2'], true); }

    // 只留振假名標籤
    private function rubyOnly($v, $plain) {
        $v = trim((string)$v);
        if ($v === '' || strip_tags($v) === '' || stripos($v, '<ruby') === false) return htmlspecialchars((string)$plain, ENT_QUOTES, 'UTF-8');
        $v = strip_tags($v, '<ruby><rt>');
        return mb_substr(preg_replace('/<(ruby|rt)\b[^>]*>/i', '<$1>', $v), 0, 2000);
    }

    // 純文字欄位：AI 有時會在 title、points 裡塞振假名標籤（甚至不成對），把讀音拿掉只留原文
    private function plainJa($v) {
        // <rt> 裡是假名就是讀音，拿掉；裡面有漢字代表 AI 標錯位置，保留文字
        $v = preg_replace_callback('#<rt>(.*?)</rt>#isu', fn($m) => preg_match('/^[\p{Hiragana}\p{Katakana}ー\s]*$/u', strip_tags($m[1])) ? '' : strip_tags($m[1]), (string)$v);
        $v = preg_replace('#<rp>.*?</rp>#isu', '', $v);
        return trim(html_entity_decode(strip_tags($v), ENT_QUOTES, 'UTF-8'));
    }

    public function generateSpeechTopic($type, $desc, array $avoid, $level) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $avoidText = $avoid ? implode('、', $avoid) : '（無）';
        $scale = $L['en'] ? "CEFR {$level}" : "JLPT {$level}";
        $spec = $this->speechLevelSpec($level);
        $low = $this->speechIsLow($level);
        $length = $low ? '講 30 秒到 1 分鐘' : '講 1 到 2 分鐘';
        $ruby = $L['en'] ? '' : "\n- prompt_html、starters 的 html：日文所有漢字逐字用 <ruby>漢<rt>かん</rt></ruby> 標平假名（一個漢字一個 ruby）。英文不用。";
        $starterRule = $low
            ? "- starters：給 3 到 4 個這題開口就能用的句型或句子開頭（{$L['name']}，例如「わたしは〜が好きです」「週末は〜ました」），tw 是中文意思，html 是加振假名的版本。"
            : "- starters：給 2 到 3 個這題用得到、這個程度的表達（{$L['name']}），tw 是中文意思與用法，html 是加振假名的版本。";
        $prompt = <<<PROMPT
你是{$L['name']}口說老師。學生是在日本念書的台灣學生，目標等級是 {$scale}。
請出一個「{$length}」的口說題目，題型：{$desc}
【這個等級】{$spec}
- 題型對這個等級太難時，改成這個等級做得到的版本（例如「表達立場」變成「喜歡還是不喜歡、為什麼」，「比較」變成「A 和 B 哪個好、為什麼」）。
- 題目和提示只能用這個等級學過的單字和句型，學生要看得懂。
- 不要跟這些最近出過的題目重複：{$avoidText}
- points 是 3 個提示，告訴學生可以講哪些內容（用{$L['name']}，每個不超過 12 個字），points_tw 是對應的繁體中文。
- prompt 用{$L['name']}寫，1 到 3 句；prompt_tw 是繁體中文翻譯。title 是 3 到 8 個字的簡短標題（{$L['name']}）。
- title、prompt、points、starters 的 text 都是純文字，不能有任何 HTML 標籤；振假名只放在 prompt_html 和 starters 的 html。
{$starterRule}{$ruby}
- 不要用表情符號。

只回傳 JSON：{"title": "...", "prompt": "...", "prompt_html": "...", "points": ["...", "...", "..."], "points_tw": ["...", "...", "..."], "prompt_tw": "...", "starters": [{"text": "...", "html": "...", "tw": "..."}]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res) || empty($res['prompt'])) throw new Exception("AI 出題失敗，請再試一次。");
        $prompt = mb_substr($this->plainJa($res['prompt']), 0, 600);
        $starters = [];
        foreach ((array)($res['starters'] ?? []) as $x) {
            if (!is_array($x) || trim((string)($x['text'] ?? '')) === '') continue;
            $t = mb_substr($this->plainJa($x['text']), 0, 120);
            $starters[] = ['text' => $t, 'html' => $L['en'] ? htmlspecialchars($t, ENT_QUOTES, 'UTF-8') : $this->rubyOnly($x['html'] ?? '', $t), 'tw' => mb_substr(trim((string)($x['tw'] ?? '')), 0, 120)];
            if (count($starters) >= 4) break;
        }
        $clean = fn($arr) => array_slice(array_values(array_filter(array_map(fn($p) => mb_substr($this->plainJa($p), 0, 80), (array)$arr), 'strlen')), 0, 4);
        return [
            'title' => mb_substr($this->plainJa($res['title'] ?? ''), 0, 80),
            'prompt' => $prompt,
            'prompt_html' => $L['en'] ? '' : $this->rubyOnly($res['prompt_html'] ?? '', $prompt),
            'points' => $clean($res['points'] ?? []),
            'points_tw' => $clean($res['points_tw'] ?? []),
            'prompt_tw' => mb_substr($this->plainJa($res['prompt_tw'] ?? ''), 0, 400),
            'starters' => $starters,
        ];
    }

    /**
     * 一段話口說評分：直接聽錄音（不先轉文字），依 CEFR 口說標準給各項等級、修正和範例說法
     * $topic: generateSpeechTopic 的結果，$audio: ['mime', 'data'(base64)]，$sec: 錄音秒數，$level: 學生的目標等級
     */
    public function evaluateSpeech(array $topic, array $audio, $sec, $level) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $points = implode(' / ', $topic['points'] ?? []);
        $spec = $this->speechLevelSpec($level);
        $scaleName = $L['en'] ? ' CEFR 口說標準' : ' JLPT 等級（N5 到 N1）對應的口說程度';
        $scaleList = $L['en'] ? 'A1、A2、B1、B2、C1、C2' : 'N5、N4、N3、N2、N1（還不到 N5 就給 N5 並在 focus 說明）';
        $plusEx = $L['en'] ? 'B2+' : 'N4+';
        $strict = $L['en'] ? '只有用字精準、句型多變、很少錯誤、流暢自然、組織清楚才算 C1。' : '依學生實際用出來的句型和單字判斷，例如只會用ます形和基本助詞是 N5，會用て形、から、たことがある並且大致正確是 N4。';
        $langRule = $L['en']
            ? "- 英文欄位不要用任何 HTML 標籤，html 欄位跟 fix 一樣放純文字。"
            : "- 日文的 html 欄位：所有漢字逐字用 <ruby>漢<rt>かん</rt></ruby> 標平假名（一個漢字一個 ruby），其他欄位放純文字不加標籤。\n- 日文特別注意：敬體常體混用、助詞（は／が、に／で、を）、動詞變化、自然的語序，發音注意長音、促音、拗音、ん、高低音調。\n- 逐字稿用假名漢字照聽到的寫，聽不清楚的字用（？）。";
        $prompt = <<<PROMPT
你是嚴格但友善的{$L['name']}口說老師，用{$scaleName}評分。學生是{$L['learner']}，這次目標是 {$level}。
【這個等級】{$spec}附上的錄音是學生針對下面題目講的一段話（約 {$sec} 秒）。
題目：{$topic['prompt']}
提示：{$points}

教學原則（很重要）：學生要的是「從自己現在的講法出發、最容易學會的改法」，不是直接換成完美的句子。
- 修正時保留他的用字、句型和意思，只改「不改就錯或聽起來很怪」的地方，改動越少越好。改完的句子是他下次馬上講得出來的程度（大約比他現在高一點，不要一下子跳到目標等級）。
- 完美的說法只當參考，另外放。
- 每個修正都要給一個好記的規則或方法，讓他下次自己會改。

請直接聽錄音評分（發音、語調、停頓、流暢度都要從聲音判斷，不要只看內容）：
1. transcript：把學生說的話原樣聽寫下來，說錯、重複、口頭禪（um、uh、えーと）也照實寫，不要幫他修正。
2. overall：整體等級，用 {$scaleList}，可以加 + 表示接近上一級（例如 {$plusEx}）。要嚴格：{$strict}
3. criteria：五個項目各給等級（同樣用 {$scaleList}）和一兩句繁體中文評語（具體指出聽到的問題或優點）：
   range（用字與句型的廣度）、accuracy（文法正確度）、fluency（流暢度、停頓、找字）、coherence（組織與連接詞）、pronunciation（發音、重音、語調）。
4. corrections：最多 6 個，挑「最常犯、最容易改、改了效果最大」的，先挑會影響理解或等級的錯。每個：
   - original：他說的那一句（照聽寫，可以只取有問題的那一段，但要是完整的意思單位）
   - fix：最小改法。用他原本的句子，只改必要的字，其他照舊。
   - kind：grammar（文法）、word（用字）、natural（文法對但不自然）、missing（缺連接或主詞等）其中一個
   - why：繁體中文一句說明錯在哪
   - tip：繁體中文一句好記的規則或方法（例如「look forward to 後面接 -ing」「先講結論再講理由」）
   - natural：（選填）程度更高或更道地的說法，只在跟 fix 差很多、值得參考時才給，否則空字串
   - tw：fix 的繁體中文意思
   - html：fix 的版本（日文加振假名，英文純文字）
5. pronunciation_notes：最多 4 個發音問題，word 是那個字、issue 用繁體中文說明（例如重音位置、th 發成 s、字尾子音不見、長音不夠長），tip 是一句練習方法。沒有就給空陣列。
6. phrases：3 到 5 個「依他這次的講法可以升級」的表達。said 是他這次用的較簡單說法（照聽寫的一小段，沒有對應就空字串），expr 是可以換成的表達或句型（他現在的程度學得會的，大約高半級到一級），tw 是中文意思與什麼時候用，example 是用他這次的內容造的一句例句，example_tw 是例句的中文，example_html 是例句（日文加振假名，英文純文字）。
7. vocab：最多 5 個他想講但不會講的字（例如停下來找字、用母語或繞一大圈說明的地方），或用錯的字。word 是正確的字，tw 是中文意思，note 是繁體中文說明他當時怎麼講的。沒有就給空陣列。
8. plan：同一題再講一次時的做法，繁體中文 3 到 4 個短步驟（例如「先用一句講結論」「第一個理由用 First of all 帶出」），要具體到他這個題目。
9. model：用學生自己的內容和想法，改寫成 {$level} 程度的範例說法（大約同樣長度），當作參考。
10. focus：下次最該加強的一件事，繁體中文一兩句。
11. strengths：做得好的地方，繁體中文一兩句。
錄音聽不清楚或幾乎沒說話時，overall 給 null，並在 focus 說明。
{$langRule}
- 不要用表情符號。

只回傳 JSON：
{"transcript": "...", "overall": "B2", "criteria": {"range": {"level": "B2", "comment": "..."}, "accuracy": {...}, "fluency": {...}, "coherence": {...}, "pronunciation": {...}}, "corrections": [{"original": "...", "fix": "...", "kind": "grammar", "why": "...", "tip": "...", "natural": "", "tw": "...", "html": "..."}], "pronunciation_notes": [{"word": "...", "issue": "...", "tip": "..."}], "phrases": [{"said": "...", "expr": "...", "tw": "...", "example": "...", "example_tw": "...", "example_html": "..."}], "vocab": [{"word": "...", "tw": "...", "note": "..."}], "plan": ["..."], "model": "...", "focus": "...", "strengths": "..."}
PROMPT;
        $res = $this->callGeminiApi($prompt, [["inlineData" => ["mimeType" => $audio['mime'], "data" => $audio['data']]]]);
        if (!is_array($res) || !isset($res['transcript'])) throw new Exception("AI 評分失敗，請再送一次。");
        $lvRe = $L['en'] ? '/^(A1|A2|B1|B2|C1|C2)\+?$/' : '/^(N5|N4|N3|N2|N1)\+?$/';
        $lv = fn($v) => preg_match($lvRe, strtoupper(trim((string)$v))) ? strtoupper(trim((string)$v)) : null;
        $txt = fn($v, $n = 600) => mb_substr(trim((string)$v), 0, $n);
        // 振假名只留 ruby/rt，英文不留任何標籤
        $html = function ($v, $plain) use ($L) {
            $v = trim((string)$v);
            if ($L['en'] || $v === '' || strip_tags($v) === '') return htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
            $v = strip_tags($v, '<ruby><rt>');
            $v = preg_replace('/<(ruby|rt)\b[^>]*>/i', '<$1>', $v);
            return mb_substr($v, 0, 2000);
        };
        $crit = [];
        foreach (['range', 'accuracy', 'fluency', 'coherence', 'pronunciation'] as $k) {
            $c = (array)($res['criteria'][$k] ?? []);
            $crit[$k] = ['level' => $lv($c['level'] ?? ''), 'comment' => $txt($c['comment'] ?? '', 300)];
        }
        $list = fn($v, $keys, $max) => array_slice(array_values(array_filter(array_map(function ($x) use ($keys, $txt) {
            if (!is_array($x)) return null;
            $o = [];
            foreach ($keys as $k) $o[$k] = $txt($x[$k] ?? '', 400);
            return $o[$keys[0]] !== '' ? $o : null;
        }, (array)$v))), 0, $max);
        $fixes = [];
        foreach ((array)($res['corrections'] ?? []) as $x) {
            if (!is_array($x)) continue;
            $fix = $txt($x['fix'] ?? ($x['better'] ?? ''), 400);
            $orig = $txt($x['original'] ?? '', 400);
            if ($fix === '' || $orig === '') continue;
            $nat = $txt($x['natural'] ?? '', 400);
            $fixes[] = ['original' => $orig, 'fix' => $fix, 'kind' => in_array($x['kind'] ?? '', ['grammar', 'word', 'natural', 'missing'], true) ? $x['kind'] : 'grammar',
                'why' => $txt($x['why'] ?? '', 300), 'tip' => $txt($x['tip'] ?? '', 200), 'natural' => $nat === $fix ? '' : $nat,
                'tw' => $txt($x['tw'] ?? '', 300), 'html' => $html($x['html'] ?? '', $fix)];
            if (count($fixes) >= 6) break;
        }
        $phrases = [];
        foreach ((array)($res['phrases'] ?? []) as $x) {
            if (!is_array($x) || $txt($x['expr'] ?? '') === '') continue;
            $ex = $txt($x['example'] ?? '', 400);
            $phrases[] = ['said' => $txt($x['said'] ?? '', 200), 'expr' => $txt($x['expr'], 200), 'tw' => $txt($x['tw'] ?? '', 300),
                'example' => $ex, 'example_tw' => $txt($x['example_tw'] ?? '', 300), 'example_html' => $ex === '' ? '' : $html($x['example_html'] ?? '', $ex)];
            if (count($phrases) >= 5) break;
        }
        return [
            'transcript' => $txt($res['transcript'], 4000),
            'overall' => $lv($res['overall'] ?? ''),
            'criteria' => $crit,
            'corrections' => $fixes,
            'pronunciation_notes' => $list($res['pronunciation_notes'] ?? [], ['word', 'issue', 'tip'], 4),
            'phrases' => $phrases,
            'vocab' => $list($res['vocab'] ?? [], ['word', 'tw', 'note'], 5),
            'plan' => array_slice(array_values(array_filter(array_map(fn($p) => $txt(is_string($p) ? $p : '', 160), (array)($res['plan'] ?? [])))), 0, 4),
            'model' => $txt($res['model'] ?? '', 4000),
            'focus' => $txt($res['focus'] ?? '', 400),
            'strengths' => $txt($res['strengths'] ?? '', 400),
        ];
    }

    /**
     * 聽解練習：一次出四題（抓重點、接下來做什麼、廣播、即時回應各一題）
     * $skills: [題型 => 訓練目的說明]，$hints: lsHints() 的結果
     * 回傳 [題型 => 原始題目陣列]，格式由 lsNormalizeItem() 檢查
     */
    public function generateListeningSet($level, array $skills, array $hints) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $spec = $this->listeningSpec($level);
        $vocab = $hints['vocab'] ? implode('、', $hints['vocab']) : '（沒有資料，用這個級數常見的字）';
        $grammar = $hints['grammar'] ? implode('、', $hints['grammar']) : '（沒有資料，用這個級數常見的句型）';
        $avoid = $hints['scenes'] ? implode('、', $hints['scenes']) : '（無）';
        $skillText = '';
        foreach ($skills as $type => $desc) $skillText .= "- {$type}：{$desc}\n";
        $shapeText = '';
        foreach (['point', 'task', 'announce'] as $type) if (isset($skills[$type])) $shapeText .= "- {$type}：" . $this->listeningShape($type) . "\n";
        $prompt = <<<PROMPT
你是 {$L['exam']} 聽力測驗的出題老師。學生是{$L['learner']}，程度約 {$level}。請出 4 題{$L['name']}聽力題，每種題型一題，每題要練到指定的訓練目的。

【程度】{$spec}
【盡量用到這些學生學過的單字】{$vocab}
【可以用的句型】{$grammar}
【最近用過的情境，這次不要再用】{$avoid}

【這次每題的訓練目的】
{$skillText}
【這次每題的結構】（每次隨機指定，避免學生猜到「答案都在最後轉折」，一定要照做）
{$shapeText}
【題型】
1. point（抓重點）：兩個人的對話。question.prompt 是先告訴學生要聽什麼的問題（例如「女の人はどうして遅れましたか」）。對話裡要有干擾：會提到其他看起來像答案的東西，正解要靠聽懂關鍵那一句。4 個選項。
2. task（接下來做什麼）：兩個人的對話，通常一方請另一方做事，中間會提到好幾件事，有的已經做了、有的不用做、有的改了。question.prompt 例如「男の人はこのあとまず何をしますか」。4 個選項。
3. announce（廣播）：一個人（speaker 用 N）的廣播或通知，例如車站、店裡、學校、活動。要有數字、時間或地點，並且常有變更或注意事項。question.prompt 問其中一個資訊。4 個選項，干擾選項要用廣播裡出現過的其他數字或地點。
4. response（即時回應）：script 只有一句話（一個人說的，例如拜託、道謝、邀請、提問）。question.prompt 留空字串。3 個回答選項，只有一個自然，另外兩個要像「聽錯關鍵字」或「文法上看似對但不合情境」的回答。

【規則】
- script 每一行有 speaker（M=男、F=女、N=旁白或廣播）、text（{$L['name']}原文）、tw（繁體中文翻譯）。對話要男女各一人。
- 選項 options 每個有 text（{$L['name']}）和 tw（繁體中文）。answer 是正解在 options 的索引（0 起算）。
- explain_tw：用繁體中文說明為什麼選這個，指出關鍵那一句，並說明干擾選項錯在哪。
- key_line：關鍵那一句在 script 的索引（0 起算）。
- scene：情境，短短幾個字（例如「車站月台」「公司茶水間」），四題的情境都要不一樣。
- 說話要自然，像真的會聽到的{$L['name']}，不要像課本例句一句一句念。
- 句數照【程度】的範圍，不要超過上限；每一句一到兩個短句就好，不要每句都很長。
- 不要老是用固定的轉折開場白（例如 Actually / The truth is / Wait, scratch that / 実は / やっぱり），轉折要自然，四題不要用同一種說法。
- 不要用任何表情符號或特殊符號。

只回傳 JSON：
{"point": {"scene": "...", "script": [{"speaker": "F", "text": "...", "tw": "..."}], "question": {"prompt": "...", "prompt_tw": "...", "options": [{"text": "...", "tw": "..."}], "answer": 0, "explain_tw": "...", "key_line": 0}}, "task": {...}, "announce": {...}, "response": {...}}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 出題失敗，回傳格式無法解析。");
        return $res;
    }

    /**
     * 聽解錯題的變化題：同題型、同訓練目的、同程度，但換情境、人物、數字和問法，避免背答案
     * $items: [原題 id => ['type','skill','level','scene','script','question']]
     * 回傳 [原題 id => 原始題目陣列]
     */
    public function generateListeningVariants(array $items, array $skillDesc) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $blocks = [];
        foreach ($items as $id => $it) {
            $lines = implode(' / ', array_map(fn($l) => "{$l['speaker']}: {$l['text']}", $it['script']));
            $q = $it['question'];
            $right = $q['options'][$q['answer']]['text'] ?? '';
            $blocks[] = "[{$id}] 題型 {$it['type']}，程度 {$it['level']}，訓練目的：" . ($skillDesc[$id] ?? $it['skill']) . "\n情境：{$it['scene']}\n原文：{$lines}\n問題：{$q['prompt']}\n正解：{$right}";
        }
        $text = implode("\n\n", $blocks);
        $prompt = <<<PROMPT
你是 {$L['exam']} 聽力測驗的出題老師。學生是{$L['learner']}，下面這些題目他答錯了。他已經看過原文和解答，所以不能再出同一題。
請每題出一題「變化題」：題型、訓練目的、程度都一樣，讓他再練一次同一種聽力技巧，但是：
- 換一個情境和人物，數字、時間、地點、物品都要換掉；
- 換一個問法或問的角度（例如原本問理由，可以改成問「不是因為什麼」；原本問第一件事，可以改成問最後決定的事），但仍然練同一個訓練目的；
- 正解不能跟原題一樣，干擾要設計在同樣容易聽錯的地方；
- 關鍵句的位置和結構要跟原題不一樣（原題答案在最後轉折，就改成答案在前面或中間、後面再講別的；或者沒有轉折、要把兩句合起來才知道），不要讓學生學到「只聽最後」；
- 句數照原題程度的範圍，不要比原題長，每一句一到兩個短句就好；不要用 Actually / The truth is / Wait, scratch that / 実は 這類固定開場白。

{$text}

格式規則跟原題一樣：
- script 每一行有 speaker（M=男、F=女、N=旁白或廣播）、text（{$L['name']}原文）、tw（繁體中文翻譯）。
- response 題型：script 只有一句，question.prompt 留空字串，3 個選項；其他題型 4 個選項。
- options 每個有 text 和 tw；answer 是正解索引（0 起算）；explain_tw 用繁體中文說明關鍵句和干擾；key_line 是關鍵句索引；scene 是短短的情境。
- 不要用任何表情符號或特殊符號。

只回傳 JSON，key 是原題編號：
{"原題編號": {"scene": "...", "script": [...], "question": {"prompt": "...", "prompt_tw": "...", "options": [...], "answer": 0, "explain_tw": "...", "key_line": 0}}}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 出變化題失敗，回傳格式無法解析。");
        return $res;
    }

    /**
     * 輸出模式：每個原句出幾題「換情境」的中文題，保留原句的句型與結構，讓學生不能背答案
     * $bases: [句子id => ['jp','tw','patterns'=>[], 'vocab'=>[]]]，$weakWords: 學生常卡的單字
     * 回傳 [句子id => [['tw','html','text','focus'], ...]]
     */
    public function generateOutputVariants(array $bases, array $weakWords, $each = 3) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $blocks = [];
        foreach ($bases as $id => $b) {
            $blocks[] = "[{$id}] {$b['jp']}｜{$b['tw']}\n用到的課本句型：" . ($b['patterns'] ? implode('、', $b['patterns']) : '（沒對到，請自己判斷這句的重點句型）')
                . "\n同一課的單字（可以換進去）：" . ($b['vocab'] ? implode('、', $b['vocab']) : '（沒有）');
        }
        $text = implode("\n\n", $blocks);
        $weak = $weakWords ? implode('、', $weakWords) : '（沒有）';
        $html = $L['en'] ? '英文的 html 跟 text 一樣，不要加任何標籤。' : 'html：所有漢字都要用 <ruby>漢<rt>かん</rt></ruby> 標假名，一個漢字一個 ruby 標籤；text 是純文字。';
        $prompt = <<<PROMPT
你是{$L['name']}口說老師。學生是{$L['learner']}，正在練「看中文，馬上說出{$L['name']}」。
下面每個原句他都練過，已經背得出原句，所以要換題目，讓他練到「用同一個句型自己組句子」。
請每個原句出 {$each} 題：
- 保留原句的重點句型和句子結構（同樣的文法、同樣的變化形、同樣的禮貌程度），長度差不多。
- 換情境：人物、地點、時間、物品、動作至少換兩個，{$each} 題彼此也要不一樣。
- 換進去的單字優先用「同一課的單字」，其次用學生常卡的單字：{$weak}；不要用比原句難的單字。
- tw 是題目：自然的台灣繁體中文，不要逐字翻譯腔，也不要在中文裡夾{$L['name']}。中文要說得清楚，讓正解只有一種主要說法。
- {$html}
- focus 寫這題練的句型（例如「V-てください」），沒有就寫重點單字。
- 不要用任何表情符號或特殊符號。

{$text}

只回傳 JSON，key 是原句編號：
{"原句編號": [{"tw": "...", "html": "...", "text": "...", "focus": "..."}]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 出題失敗，回傳格式無法解析。");
        $out = [];
        foreach ($bases as $id => $_) {
            $list = $res[$id] ?? $res[(string)$id] ?? null;
            if (!is_array($list)) continue;
            foreach ($list as $v) {
                if (!is_array($v) || empty($v['tw']) || empty($v['text'])) continue;
                $out[$id][] = ['tw' => trim($v['tw']), 'html' => trim($v['html'] ?? $v['text']), 'text' => trim($v['text']), 'focus' => trim($v['focus'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * AI 課本：沒有課本時，依程度和方向排一套課表
     * $o: from, to（級數）, count, tracks（方向）, notes（學生補充）
     * 回傳 ['title' => 課本名, 'lessons' => [['title','level','theme','goals']]]
     */
    public function generateSyllabus(array $o) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $scale = $L['en'] ? 'CEFR（A1、A2、B1、B2、C1、C2）' : 'JLPT（N5、N4、N3、N2、N1）';
        $tracks = implode('、', $o['tracks']);
        $notes = $o['notes'] !== '' ? $o['notes'] : '（沒有）';
        $prompt = <<<PROMPT
你是{$L['name']}課程設計老師。學生是{$L['learner']}，沒有固定課本，想全面提升{$L['name']}的使用能力（聽、說、讀、寫）。
請幫他排一套 {$o['count']} 課的課表，程度從 {$o['from']} 循序漸進到 {$o['to']}（級數用 {$scale}）。
- 方向（每個方向都要有課，依比重平均分配，可以穿插排）：{$tracks}
- 學生補充：{$notes}
- 每一課是一個「真實情境＋溝通功能」，例如「在研討會上說明研究方法」「和同事委婉拒絕邀約」「描述圖表的趨勢」，不是單純的文法名稱。
- 每一課也要有一個文法重點，整套課表的文法要由淺入深、不重複，涵蓋這個程度範圍考試和實際使用最重要的文法。
- title：繁體中文短標題，例如「第 3 課 描述研究方法」；level：這課的級數；theme：情境與方向；goals：繁體中文一句話，上完這課能做到什麼，並寫出文法重點。
- 課本名稱 book_title：繁體中文，簡短。不要用表情符號。

只回傳 JSON：
{"book_title": "...", "lessons": [{"title": "...", "level": "B1", "theme": "...", "goals": "..."}]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res) || empty($res['lessons'])) throw new Exception("AI 排課表失敗，請再試一次。");
        return $res;
    }

    /**
     * AI 課本：幫一課產生單字表與句型表（像課本的單字頁和文法頁）
     * $lesson: title, level, description；$prevPatterns / $prevWords: 前面課程已經教過的，不要重複
     */
    public function generateLessonLibrary(array $lesson, array $prevPatterns, array $prevWords, $notes = '') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $pp = $prevPatterns ? implode('、', array_slice($prevPatterns, -80)) : '（沒有）';
        $pw = $prevWords ? implode('、', array_slice($prevWords, -200)) : '（沒有）';
        $notes = $notes !== '' ? $notes : '（沒有）';
        $pos = $L['en'] ? '名詞、動詞、副詞、其他（形容詞、片語動詞、慣用語都填其他）' : '名詞、動詞、い形容詞、な形容詞、副詞、其他';
        $verbRule = $L['en'] ? 'reading 留空字串，verb_group 與 dict_form 填 null。' : 'reading 填假名；動詞填 verb_group（1/2/3）與 dict_form（辭書形），其他填 null。';
        $prompt = <<<PROMPT
你是{$L['name']}教材編寫老師。學生是{$L['learner']}。請幫下面這一課寫「單字頁」和「文法頁」，就像一本好課本一樣。
【這一課】{$lesson['title']}（程度 {$lesson['level']}）
{$lesson['description']}
【學生補充】{$notes}

單字 vocab：16–20 個這個情境真的會用到、程度在 {$lesson['level']} 左右的單字或片語（含片語動詞、常用搭配）。
- 前面課程已經教過的單字不要再出：{$pw}
- word 照一般寫法；meaning 繁體中文簡短；part_of_speech 只能是：{$pos}；{$verbRule}
- level：這個單字的級數。

句型 grammar：4–6 個這一課要練的句型或功能用語，包含這課的文法重點，以及這個情境常用的說法（例如委婉、比較、強調的固定句型）。
- 前面課程已經教過的句型不要再出：{$pp}
- pattern 寫成簡短公式，例如「It seems that + S + V」「I was wondering if + S + could + V」；meaning 用繁體中文說明意思和使用時機；connection 寫接續或用法重點；
- example_jp 寫一句這個情境的自然例句（{$L['name']}），example_tw 是繁體中文翻譯；level 是這個句型的級數。
- 不要用表情符號或特殊符號，所有欄位都是純文字。

只回傳 JSON：
{"vocab": [{"word": "...", "reading": "", "meaning": "...", "part_of_speech": "名詞", "verb_group": null, "dict_form": null, "level": "B1"}],
 "grammar": [{"pattern": "...", "meaning": "...", "connection": "...", "example_jp": "...", "example_tw": "...", "level": "B1"}]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 產生單字句型失敗，請再試一次。");
        return $res;
    }

    /**
     * AI 課本：從學生貼的文章、報告或信件，挑出值得學的單字和句型
     */
    public function extractLibraryFromText($text, $lessonTitle, $level) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $pos = $L['en'] ? '名詞、動詞、副詞、其他（形容詞、片語動詞、慣用語都填其他）' : '名詞、動詞、い形容詞、な形容詞、副詞、其他';
        $verbRule = $L['en'] ? 'reading 留空字串，verb_group 與 dict_form 填 null。' : 'reading 填假名；動詞填 verb_group（1/2/3）與 dict_form（辭書形），其他填 null。';
        $prompt = <<<PROMPT
你是{$L['name']}老師。學生是{$L['learner']}，程度大約 {$level}。下面是他貼上的材料（文章、報告、信件或講稿），要加進課程「{$lessonTitle}」。
請挑出值得他學、之後自己也用得到的東西，不要把每個字都列出來：
- vocab：最多 20 個單字或片語（程度在 {$level} 或以上、或是這個領域的重要用詞、常用搭配）。word 照材料裡的原形；meaning 繁體中文；part_of_speech 只能是：{$pos}；{$verbRule} level 是級數。
- grammar：最多 6 個好用的句型或表達方式。pattern 寫成簡短公式；meaning 繁體中文說明；connection 寫用法；example_jp 抄材料裡的原句（太長可以截短），example_tw 翻成繁體中文；level 是級數。
- 不要用表情符號或特殊符號。

【材料】
{$text}

只回傳 JSON：
{"vocab": [...], "grammar": [...]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        if (!is_array($res)) throw new Exception("AI 整理失敗，請再試一次。");
        return $res;
    }

    /**
     * 輸出模式：學生的說法跟正解不一樣時，判斷他的說法對不對
     * $said 是打字的內容；$audio = ['mime','data'(base64)] 是錄音（有錄音時先聽寫）
     * 回傳 ['heard','verdict'(correct|ok|wrong),'fixed','explain']
     */
    public function judgeOutput($tw, $target, $said = '', $audio = null) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $src = $audio ? "學生的回答是附上的錄音，請先把他說的{$L['name']}原樣聽寫下來（說錯也照實寫，不要幫他修正）。" : "學生的回答（打字）：{$said}";
        $prompt = <<<PROMPT
你是{$L['name']}老師。學生在練「看中文，馬上說出{$L['name']}」，他的說法跟參考答案不一樣，請判斷他的說法可不可以。
題目（中文）：{$tw}
參考答案：{$target}
{$src}

判斷標準：
- correct：意思和參考答案一樣，文法、用字都自然正確（換個說法、換同義詞、語序不同都可以）。
- ok：每個字的意思都對，只是語氣、禮貌程度或語序稍微不自然。
- wrong：只要有一個字用錯意思（例如該說「置く」說成「持つ」）、漏掉資訊、或文法／變化形／助詞錯，就是 wrong，即使大概聽得懂也一樣。
欄位：heard 是學生說的內容（打字時照抄）；fixed 是把學生的說法改成正確自然的版本（盡量保留他的說法，correct 時照抄）；explain 用繁體中文一兩句說明差在哪、為什麼可以或不行。
reasons：學生的問題出在哪，可複選，correct 時給空陣列：vocab（單字用錯、想不到或漏掉單字）、grammar（文法、變化形、助詞、時態錯）、recall（句子結構組不出來、漏掉一大段）。
weak_words：他用錯或漏掉的單字，寫參考答案裡的寫法（動詞寫原本在句子裡的形），最多 4 個，沒有就給空陣列。不要用表情符號。

只回傳 JSON：{"heard": "...", "verdict": "correct", "fixed": "...", "explain": "...", "reasons": [], "weak_words": []}
PROMPT;
        $parts = $audio ? [["inlineData" => ["mimeType" => $audio['mime'], "data" => $audio['data']]]] : [];
        $res = $this->callGeminiApi($prompt, $parts);
        if (!is_array($res) || empty($res['verdict'])) throw new Exception("AI 判斷失敗，請再試一次。");
        $v = in_array($res['verdict'], ['correct', 'ok', 'wrong'], true) ? $res['verdict'] : 'ok';
        $reasons = $v === 'correct' ? [] : array_values(array_intersect(['vocab', 'grammar', 'recall'], (array)($res['reasons'] ?? [])));
        $words = $v === 'correct' ? [] : array_slice(array_values(array_filter(array_map(fn($w) => mb_substr(trim((string)$w), 0, 40), (array)($res['weak_words'] ?? [])), 'strlen')), 0, 4);
        if ($words && !in_array('vocab', $reasons, true)) $reasons[] = 'vocab';
        return ['heard' => trim((string)($res['heard'] ?? $said)), 'verdict' => $v, 'fixed' => trim((string)($res['fixed'] ?? '')), 'explain' => trim((string)($res['explain'] ?? '')), 'reasons' => $reasons, 'weak_words' => $words];
    }

    // 聽解：各級數的長度與說話方式
    // 程度＝用字、速度、暗示的難度，不是越長越難：實際考試的對話題大約 6–12 句，高級也不會無限拉長
    private function listeningSpec($level) {
        $map = [
            'N5' => '對話 4–6 句、每句很短，用です・ます形，速度慢，只用最基本的單字。',
            'N4' => '對話 6–8 句，です・ます形為主，可以有一點普通體，日常生活話題。',
            'N3' => '對話 8–10 句，自然速度，普通體與です・ます形混用，有省略和口語說法（〜ちゃう、〜てる）。',
            'N2' => '對話 8–11 句，自然速度，職場與社會話題，有敬語和委婉說法。',
            'N1' => '對話 9–12 句（最多 12 句），自然快速，抽象或專業話題，難在委婉、暗示與敬語，不是靠拉長。',
            'A1' => 'Dialogue of 4–6 very short lines, slow and clear, basic everyday words.',
            'A2' => 'Dialogue of 6–8 lines, everyday topics, simple past and future.',
            'B1' => 'Dialogue of 7–9 lines at natural speed, some phrasal verbs and contractions.',
            'B2' => 'Dialogue of 8–10 lines at natural speed, work and social topics, idioms.',
            'C1' => 'Dialogue of 8–11 lines (11 at most), fast natural speech; difficulty comes from implied meaning, nuance and vocabulary, not from length.',
            'C2' => 'Dialogue of 9–12 lines (12 at most), fast natural speech, abstract topics, subtle implication; not longer, just harder.',
        ];
        return $map[$level] ?? $map['N4'];
    }

    // 每題隨機指定關鍵句的位置和結構，避免題目都是「前面干擾、最後一句轉折」
    private function listeningShape($type) {
        $shapes = [
            'point' => [
                '答案在前三分之一就說了，後面在聊別的或提到看似相關、但不是被問的事（干擾在後面）。',
                '答案在中間，前後都有干擾。',
                '沒有轉折：一路講下來，答案要把兩句的資訊合起來才知道（key_line 填比較關鍵的那句）。',
                '有轉折，但轉了兩次：先說 A，改成 B，最後又回到 A 或變成 C。',
                '答案是對方確認或補充出來的（例如另一人追問後才說清楚），不是用「其實」開頭的那句。',
                '經典的轉折：前面講表面理由，後面才講真正的。這種結構這次可以用。',
            ],
            'task' => [
                '第一件要做的事在前半就決定了，後半在講之後才做或不用做的事。',
                '中途改過一次，改的地方在中間，後面還有幾句在講其他已經做完的事。',
                '沒有改變決定：從幾件事裡靠條件判斷（例如「那個要等某人回來才能做」）找出第一件。',
                '改了兩次：先 A，改 B，最後因為某原因又決定 A 或 C。',
                '最後一句才改變決定。這種結構這次可以用。',
            ],
            'announce' => [
                '被問的資訊在廣播一開始就說了，後面是其他注意事項。',
                '被問的資訊在中間，前後有其他數字或地點。',
                '廣播最後才補充變更。這種結構這次可以用。',
                '同一件事說了兩次但第二次有更正（例如人數或時間），要聽更正後的。',
            ],
        ];
        $list = $shapes[$type] ?? [''];
        return $list[array_rand($list)];
    }

    /**
     * 評估一課的句子拿來練習值不值得：太簡單、不自然、離題、跟別句幾乎一樣的建議刪除。
     * $sentences: [id => ['jp' => 日文, 'tw' => 中文, 'reviews' => 已複習次數]]
     * $lessonInfo: 這一課的單字和句型（文字），可以是空字串
     * 回傳 [id => ['score' => 1-5, 'verdict' => keep|fix|delete, 'reason' => 理由, 'dup_of' => 重複的句子編號或 0]]
     */
    public function evaluateLessonSentences(array $sentences, $lessonTitle, $lessonInfo = '', $focus = '') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $sLines = [];
        foreach ($sentences as $id => $s) {
            $fsi = !empty($s['drill']) ? "[FSI 變形題，母句：{$s['base']}，提示：{$s['cue']}] " : '';
            $sLines[] = "{$id}: {$fsi}{$s['jp']}｜{$s['tw']}｜已複習 {$s['reviews']} 次";
        }
        $sText = implode("\n", $sLines);
        $info = $lessonInfo !== '' ? "【這一課的單字和句型】\n{$lessonInfo}\n" : '';
        $count = count($sentences);
        $L = $this->libLang();
        $focusText = trim((string)$focus) !== '' ? "\n這次特別要處理：" . trim($focus) . "\n符合這個要處理的問題的句子請標 delete（或 fix），不要手軟；但同一類句子要留下 1–2 句代表句。\n" : '';
        $prompt = <<<PROMPT
你是{$L['name']}老師，學生是{$L['learner']}，正在用跟讀和複習卡片練習下面這一課（{$lessonTitle}）的句子。
請評估每一句「拿來反覆練習」的效益，幫學生把浪費時間的句子挑出來。
{$focusText}
{$info}
【句子】(編號: {$L['name']}｜中文｜已複習次數)
{$sText}

評分（score 1–5）：
5 = 很值得練：自然、實用，用到這一課的重點單字或句型
3 = 普通
1 = 沒什麼練習價值

verdict 只能是：
- "keep"：留著
- "fix"：值得留但有問題（{$L['name']}不自然或錯誤、中文翻譯不對），reason 寫要怎麼改
- "delete"：建議刪除，例如：太短太簡單沒有練習點（只有一個單字、打招呼）、{$L['name']}明顯錯誤難以修、跟這一課無關又太難、和另一句幾乎一樣（只換了一個名詞、句型和用字都相同）

FSI 變形題（標 [FSI 變形題] 的句子）：
- 它們是同一個母句依提示（過去式、否定、請求…）刻意做的變化，用來練「換一個條件馬上說出來」，本來就跟母句和彼此很像，不算重複，不要因為相似而建議刪除
- 只判斷：變化後的句子自然正確嗎？提示清楚嗎？如果同一個母句、同一種提示出現兩次以上，才把多的標 delete（dup_of 填保留的那句）
- 母句和它的變形題之間也不算重複

重複的判斷（一般句子）：
- 兩句意思和句型幾乎相同時，只建議刪掉其中一句，dup_of 填保留的那句編號
- 保留已複習次數多、比較自然的那句
- 同一個句型換不同單字是正常的練習，不算重複；只有連單字和語境都差不多才算

reason 用繁體中文，15 字以內，講重點。
只回傳 JSON，不要說明：
{"items": [{"id": 句子編號, "score": 1-5, "verdict": "keep|fix|delete", "reason": "理由", "dup_of": 0}]}
一共 {$count} 句，items 必須剛好 {$count} 筆，每個編號都要有，不要漏。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            if (!isset($sentences[$id])) continue;
            $verdict = in_array($row['verdict'] ?? '', ['keep', 'fix', 'delete'], true) ? $row['verdict'] : 'keep';
            $dup = (int)($row['dup_of'] ?? 0);
            $out[$id] = [
                'score' => max(1, min(5, (int)($row['score'] ?? 3))),
                'verdict' => $verdict,
                'reason' => mb_substr(trim((string)($row['reason'] ?? '')), 0, 60),
                'dup_of' => ($dup !== $id && isset($sentences[$dup])) ? $dup : 0,
            ];
        }
        return $out;
    }

    /**
     * 整個句庫的評估報告。$libraryText：依課程整理好的句子與複習狀況（純文字）。
     */
    public function evaluateWholeLibrary($libraryText, $lessonIds) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $prompt = <<<PROMPT
你是{$L['name']}老師，學生是{$L['learner']}，目標是{$L['exam']}，用跟讀和間隔複習卡片練習下面這個句庫。
{$L['book']}
請看完整個句庫，寫一份整體評估，幫學生決定接下來怎麼整理句庫、補什麼、刪什麼。

標 [FSI] 的是 FSI 變形題：同一個母句依提示刻意做的變化，本來就很相似，不要把它們當成重複句或建議精簡，除非同一種變化出現太多次。
每句格式：{$L['name']}｜複習次數｜平均評分（1=困難 2=勉強 3=流利 4=太簡單，沒練過是 -）

{$libraryText}

請評估：
- 整體品質：句子自然、實用嗎？難度跟課本進度搭不搭？
- 分配：哪些課句子太多（重複、太簡單、浪費複習時間），哪些課太少或缺少課本重點
- 複習狀況：哪些課一直練不起來（評分低），哪些已經熟到可以減少
- 缺口：對{$L['exam']}來說還缺哪些常用文法、句型或主題
- 具體要做的事，依優先順序

只回傳 JSON，用繁體中文，不要說明：
{
  "overall_score": 1-10,
  "summary": "兩三句總評",
  "strengths": ["做得好的地方"],
  "problems": ["主要問題"],
  "gaps": ["還缺的文法、句型或主題"],
  "actions": ["接下來要做的事，最重要的放前面，最多 6 項"],
  "lessons": [{"lesson_id": 課程編號, "verdict": "good|trim|add|fix", "note": "20 字以內", "trim_estimate": 建議刪掉大約幾句}],
  "tasks": [{"type": "gap|reinforce|trim|fix", "title": "15 字以內的任務名稱", "why": "為什麼要做，30 字以內", "lesson_id": 課程編號或 0, "patterns": ["要練的句型"], "words": ["要用到的單字"], "count": 句數, "instruction": "給產生句子的 AI 的具體指示"}]
}
verdict：good=狀況好、trim=句子太多或重複要精簡、add=句子太少或缺重點要補、fix=品質問題要修。lessons 每一課都要有。

tasks 是學生可以馬上動手的任務，最重要的放前面，最多 8 項：
- gap：句庫還沒練到的重要文法或句型。patterns 寫句型公式（例如「V-たことがあります」），lesson_id 填最適合放的課（看課本進度），沒有適合的填 0；count 3–8。
- reinforce：複習評分一直很低的課或句型。patterns 寫卡關的句型，words 寫常出現在低分句的單字，instruction 寫怎麼讓句子更好練（例如更短、更常用的情境），lesson_id 填那一課；count 3–8。
- trim：要精簡的課，lesson_id 填那一課，patterns、words 給空陣列，count 填建議刪掉的句數。
- fix：品質問題多的課，lesson_id 填那一課，patterns、words 給空陣列。
instruction 用繁體中文，具體寫出情境、難度或要避免的事。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $lessons = [];
        foreach (($res['lessons'] ?? []) as $row) {
            $id = (int)($row['lesson_id'] ?? 0);
            if (!in_array($id, $lessonIds, true)) continue;
            $lessons[] = [
                'lesson_id' => $id,
                'verdict' => in_array($row['verdict'] ?? '', ['good', 'trim', 'add', 'fix'], true) ? $row['verdict'] : 'good',
                'note' => mb_substr(trim((string)($row['note'] ?? '')), 0, 80),
                'trim_estimate' => max(0, (int)($row['trim_estimate'] ?? 0)),
            ];
        }
        $list = fn($k) => array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 200), (array)($res[$k] ?? [])), 'strlen'));
        $strs = fn($a, $n) => array_slice(array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 60), (array)$a), 'strlen')), 0, $n);
        $tasks = [];
        foreach (array_slice((array)($res['tasks'] ?? []), 0, 8) as $t) {
            $type = in_array($t['type'] ?? '', ['gap', 'reinforce', 'trim', 'fix'], true) ? $t['type'] : null;
            if (!$type) continue;
            $lid = (int)($t['lesson_id'] ?? 0);
            $tasks[] = [
                'type' => $type,
                'title' => mb_substr(trim((string)($t['title'] ?? '')), 0, 40),
                'why' => mb_substr(trim((string)($t['why'] ?? '')), 0, 120),
                'lesson_id' => in_array($lid, $lessonIds, true) ? $lid : 0,
                'patterns' => $strs($t['patterns'] ?? [], 5),
                'words' => $strs($t['words'] ?? [], 15),
                'count' => max(1, min(10, (int)($t['count'] ?? 5))),
                'instruction' => mb_substr(trim((string)($t['instruction'] ?? '')), 0, 300),
            ];
        }
        return [
            'overall_score' => max(1, min(10, (int)($res['overall_score'] ?? 5))),
            'summary' => trim((string)($res['summary'] ?? '')),
            'strengths' => $list('strengths'),
            'problems' => $list('problems'),
            'gaps' => $list('gaps'),
            'actions' => array_slice($list('actions'), 0, 6),
            'lessons' => $lessons,
            'tasks' => $tasks,
        ];
    }

    /**
     * 依建議修改一句：回傳 ['jp_html' => 有假名標注的日文, 'jp_plain' => 純日文, 'tw' => 中文, 'note' => 改了什麼]
     */
    public function fixSentence($jpPlain, $tw, $reason, $lessonTitle = '') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        if ($L['en']) {
            $lesson = $lessonTitle !== '' ? "這句是「{$lessonTitle}」的練習句，修改後盡量保留原本練習的句型和單字。\n" : '';
            $prompt = <<<PROMPT
你是英文老師。下面這句是學生拿來跟讀練習的英文句子，評估時被標為需要修改。
{$lesson}
原本英文：{$jpPlain}
原本中文：{$tw}
評估時寫的問題：{$reason}

步驟：
1. 先自己仔細檢查整句：文法、時態、介系詞、冠詞、搭配詞、用字是否自然、中文翻譯是否準確。評估寫的問題只是參考，以你檢查的結果為準。
2. 寫出真正的問題（problem）。
3. 改成母語人士會說的自然句子，必須真的解決問題；原句其實沒問題就原樣回傳並在 problem 說明。
4. 句子長度和難度跟原本差不多，保留原本要練的句型和單字。

格式：
- jp_html：修改後的英文句子，不要用任何 HTML 標籤。
- jp_plain：跟 jp_html 一樣的純文字。
- tw：修改後句子的中文翻譯。
- problem、note 用繁體中文；note 20 字以內，說明改了什麼。

只回傳 JSON：
{"problem": "...", "jp_html": "...", "jp_plain": "...", "tw": "...", "note": "..."}
PROMPT;
            $res = $this->callGeminiApi($prompt);
            $plain = trim(strip_tags((string)($res['jp_plain'] ?? $res['jp_html'] ?? '')));
            if ($plain === '') throw new Exception('AI 沒有回傳修改後的句子');
            return [
                'jp_html' => htmlspecialchars($plain, ENT_QUOTES, 'UTF-8'),
                'jp_plain' => $plain,
                'tw' => trim((string)($res['tw'] ?? $tw)),
                'note' => mb_substr(trim((string)($res['note'] ?? '')), 0, 60),
                'problem' => mb_substr(trim((string)($res['problem'] ?? '')), 0, 120),
                'ruby_ok' => true,
            ];
        }
        $lesson = $lessonTitle !== '' ? "這句是「{$lessonTitle}」的練習句，修改後盡量保留原本練習的句型和單字。\n" : '';
        $prompt = <<<PROMPT
你是日文老師。下面這句是學生拿來跟讀練習的句子，評估時被標為需要修改。
{$lesson}
原本日文：{$jpPlain}
原本中文：{$tw}
評估時寫的問題：{$reason}

步驟：
1. 先自己仔細檢查整句：文法、助詞、接續（例如「〜ですが、しかし」重複轉折）、用字是否自然、中文翻譯是否準確。評估寫的問題只是參考，可能不完整或不準，以你檢查的結果為準。
2. 寫出真正的問題（problem）。
3. 改成日本人會說的自然句子。必須真的解決問題，不能只換標點或幾乎沒改；如果原句其實沒問題，就原樣回傳並在 problem 說明。
4. 句子長度和難度跟原本差不多，保留原本要練的句型和單字。

格式：
- jp_html：所有漢字都逐字用 <ruby> 與 <rt> 標註平假名，一個漢字配一個 ruby 標籤，例如 `<ruby>漢<rt>かん</rt></ruby><ruby>字<rt>じ</rt></ruby>`；除了 ruby、rt 不要用其他標籤，標籤之間不要加空白。漢字要照「在這句裡的實際讀音」標，例如「来ます」的来讀き、「来ない」讀こ、「来る」讀く。
- jp_plain：同一句的純文字，不加標籤，要跟 jp_html 拿掉 rt 後完全一樣。
- tw：修改後句子的中文翻譯。
- problem、note 用繁體中文；note 20 字以內，說明改了什麼。

只回傳 JSON：
{"problem": "...", "jp_html": "...", "jp_plain": "...", "tw": "...", "note": "..."}
PROMPT;
        // 以有假名的 jp_html 為準，純文字從它推出來（AI 常把純文字寫成「来ます」、標注寫成「きます」，兩邊對不上）
        // 拿掉 rp（括號）和其他標籤；標注裡沒有日文就重問一次，還是不行才只存純文字
        $rubyOk = false;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $res = $this->callGeminiApi($prompt);
            $plain = trim((string)($res['jp_plain'] ?? ''));
            $raw = preg_replace('/<rp>.*?<\/rp>/us', '', (string)($res['jp_html'] ?? ''));
            $html = preg_replace('/>\s+</u', '><', trim(strip_tags($raw, '<ruby><rt>')));
            $fromHtml = trim(strip_tags(preg_replace('/<rt>.*?<\/rt>/us', '', $html)));
            if ($fromHtml !== '' && preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $fromHtml)) {
                $plain = $fromHtml;
                $rubyOk = true;
                break;
            }
            if ($plain === '') throw new Exception('AI 沒有回傳修改後的句子');
        }
        if ($rubyOk) $html = self::fixKuruReading($html);
        else $html = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
        return [
            'jp_html' => $html,
            'jp_plain' => $plain,
            'tw' => trim((string)($res['tw'] ?? $tw)),
            'note' => mb_substr(trim((string)($res['note'] ?? '')), 0, 60),
            'problem' => mb_substr(trim((string)($res['problem'] ?? '')), 0, 120),
            'ruby_ok' => $rubyOk,
        ];
    }

    /**
     * 修正「来る」變化時的假名：AI 常一律標「く」。依後面接的字改成 き／く／こ。
     * 只處理單字「来」（来年、来週等複合詞讀「らい」，標注是整個詞或另外標，不會被這裡改到）
     */
    public static function fixKuruReading($html) {
        return preg_replace_callback('/<ruby>来<rt>([^<]*)<\/rt><\/ruby>(\S{0,3})/u', function ($m) {
            $next = $m[2];
            if (in_array($m[1], ['らい'], true)) return $m[0];
            if (preg_match('/^(ます|まし|ませ|て|た|たい|ちゃ|すぎ|なさい|ながら)/u', $next)) $r = 'き';
            elseif (preg_match('/^(ない|なか|なく|よう|られ|させ|い$|い[。、！？])/u', $next)) $r = 'こ';
            elseif (preg_match('/^(る|れ)/u', $next)) $r = 'く';
            else return $m[0];
            return "<ruby>来<rt>{$r}</rt></ruby>{$next}";
        }, (string)$html);
    }

    /**
     * 判斷每句練的是哪一種動詞變化。$sentences: [id => 日文]；$forms: [key => 說明]
     * 回傳 [id => form key]
     */
    public function classifyVerbForms(array $sentences, array $forms) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $fLines = [];
        foreach ($forms as $k => $label) $fLines[] = "{$k}: {$label}";
        $sLines = [];
        foreach ($sentences as $id => $t) $sLines[] = "{$id}: {$t}";
        $fText = implode("\n", $fLines);
        $sText = implode("\n", $sLines);
        $count = count($sentences);
        $prompt = <<<PROMPT
你是日文老師。學生做了一批練「動詞變化語感」的句子，請判斷每一句主要在練哪一種動詞變化，分到下面的類別。

【類別】(代號: 說明)
{$fText}

判斷規則：
1. 看句子的「練習重點」，也就是句尾或主要句型用的是哪個變化形。例如「窓を開けてください」是 te_request；「日本語を話すことができます」是 dict；「ここで写真を撮らないでください」是 nai。
2. 一句有好幾個變化時，選句型重點的那個（通常是句尾）。
3. 只是一般的「〜ます」「〜ました」陳述句（例如「毎日学校へ行きます」），這是課本本身的句子，選 none；masu 只給「〜ませんか」「〜ましょう」「〜たいです」「〜ながら」這類用ます形接句型的。
4. 拿不準是不是刻意練變化的，選 none（留在原課比搬錯好）。
5. 句子裡沒有動詞，或明顯不是在練動詞變化（例如名詞句、形容詞句），選 none。

【句子】(編號: 日文)
{$sText}

只回傳 JSON：
{"items": [{"id": 句子編號, "form": "類別代號"}]}
一共 {$count} 句，items 必須剛好 {$count} 筆，不要漏。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['items'] ?? []) as $row) {
            $id = (int)($row['id'] ?? 0);
            $form = (string)($row['form'] ?? '');
            if (isset($sentences[$id]) && isset($forms[$form])) $out[$id] = $form;
        }
        return $out;
    }

    /**
     * 句庫健檢：請 AI 判斷每一句用到課本單字表的哪些單字（動詞、形容詞變化後也算）
     * $sentences: [句子id => 日文]，$vocab: [單字id => "單字（讀音）意思"]
     * 回傳 [句子id => [單字id, ...]]
     */
    public function tagSentenceVocab(array $sentences, array $vocab) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $vLines = [];
        foreach ($vocab as $id => $w) $vLines[] = "{$id}: {$w}";
        $sLines = [];
        foreach ($sentences as $id => $t) $sLines[] = "{$id}: {$t}";
        $vText = implode("\n", $vLines);
        $sText = implode("\n", $sLines);
        $L = $this->libLang();
        $rules = $L['en']
            ? "1. 動詞、名詞、形容詞變化後也算用到（例如單字 go，句子裡是 went、going、goes 都算；child 和 children 算同一個）。\n2. 片語要整個片語都出現才算（例如 look after）。\n3. 只是字面上剛好包含、但意思不同的不算（例如單字 car，句子裡的 careful 不算）。"
            : "1. 動詞、形容詞變化後也算用到（例如單字「書きます」，句子裡是「書いて」「書かない」都算）。\n2. 寫成漢字或假名都算（「季節」和「きせつ」是同一個單字）。\n3. 單字表裡的「-時間」「-か月(間)」這類接尾詞，句子裡有「3時間」「2か月」就算。\n4. 只是字面上剛好包含、但意思不同的不算（例如單字「年」(期間)，句子裡的「去年」不算）。\n5. 助詞、只有一個假名的項目（と、が）照意思判斷。";
        $prompt = <<<PROMPT
你是{$L['name']}老師。下面是一課的【單字表】和【句子】，請判斷每一句用到了單字表裡的哪些單字。

判斷規則：
{$rules}

【單字表】(編號: 單字)
{$vText}

【句子】(編號: 句子)
{$sText}

只回傳 JSON，不要說明：
{"tags": [{"sentence_id": 句子編號, "vocab_ids": [用到的單字編號]}]}
沒用到任何單字的句子 vocab_ids 給空陣列。
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach (($res['tags'] ?? []) as $row) {
            $sid = (int)($row['sentence_id'] ?? 0);
            if (!isset($sentences[$sid])) continue;
            $out[$sid] = array_values(array_filter(array_map('intval', (array)($row['vocab_ids'] ?? [])), fn($id) => isset($vocab[$id])));
        }
        return $out;
    }

    // =====================================================================
    // 錄音／文件（materials.php）
    // =====================================================================

    // 大檔（開會錄音、PDF）先傳到 Gemini Files API，再在請求裡用網址引用。回傳 ['name' => 'files/...', 'uri' => ..., 'state' => ...]
    // 用串流上傳，不把整個檔案讀進記憶體
    public function geminiUploadFile($path, $mime, $displayName) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $size = filesize($path);
        if (!$size) throw new Exception('檔案是空的。');
        $headers = [];
        $ch = curl_init("https://generativelanguage.googleapis.com/upload/v1beta/files?key=" . $this->apiKey);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER => ['X-Goog-Upload-Protocol: resumable', 'X-Goog-Upload-Command: start',
                "X-Goog-Upload-Header-Content-Length: {$size}", "X-Goog-Upload-Header-Content-Type: {$mime}", 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['file' => ['display_name' => mb_substr($displayName, 0, 100)]], JSON_UNESCAPED_UNICODE),
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) {
                if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $headers[strtolower(trim($k))] = trim($v); }
                return strlen($line);
            },
        ]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $uploadUrl = $headers['x-goog-upload-url'] ?? '';
        if ($code !== 200 || $uploadUrl === '') throw new Exception("上傳到 AI 失敗（開始上傳 HTTP {$code}）：" . mb_substr((string)$res, 0, 300));

        $fp = fopen($path, 'rb');
        $ch = curl_init($uploadUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_UPLOAD => true, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILE => $fp, CURLOPT_INFILESIZE => $size, CURLOPT_TIMEOUT => 600,
            CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER => ["Content-Length: {$size}", 'X-Goog-Upload-Offset: 0', 'X-Goog-Upload-Command: upload, finalize', 'Expect:'],
        ]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);
        $data = json_decode((string)$res, true);
        if ($code !== 200 || empty($data['file']['uri'])) throw new Exception("上傳到 AI 失敗（HTTP {$code}）" . ($err ? "：{$err}" : '：' . mb_substr((string)$res, 0, 300)));
        return ['name' => $data['file']['name'], 'uri' => $data['file']['uri'], 'state' => $data['file']['state'] ?? 'ACTIVE'];
    }

    // 檔案處理好了沒（音檔上傳後 Gemini 要處理一下才可以用）：ACTIVE / PROCESSING / FAILED；找不到（超過 48 小時被刪）回傳 MISSING
    public function geminiFileState($name) {
        $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/{$name}?key=" . $this->apiKey);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 404 || $code === 403) return 'MISSING';
        $data = json_decode((string)$res, true);
        return $data['state'] ?? ($code === 200 ? 'ACTIVE' : 'PROCESSING');
    }

    public function geminiDeleteFile($name) {
        if (!$name) return;
        $ch = curl_init("https://generativelanguage.googleapis.com/v1beta/{$name}?key=" . $this->apiKey);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
        curl_exec($ch);
        curl_close($ch);
    }

    // 日文 HTML 只留 ruby/rt，拿掉 rt 後要跟純文字一樣；英文直接跳脫
    private function materialHtml($html, $plain) {
        $plain = trim((string)$plain);
        if ((defined('CURRENT_LANG') ? CURRENT_LANG : 'ja') === 'en') return htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
        $raw = preg_replace('/<rp>.*?<\/rp>/us', '', (string)$html);
        $clean = preg_replace('/>\s+</u', '><', trim(strip_tags($raw, '<ruby><rt>')));
        $clean = preg_replace('/<(ruby|rt)\b[^>]*>/i', '<$1>', $clean);
        $bare = trim(strip_tags(preg_replace('/<rt>.*?<\/rt>/us', '', $clean)));
        if ($clean === '' || ($plain !== '' && $bare !== $plain)) return htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
        return self::fixKuruReading($clean);
    }

    // 被安全過濾擋下時備用的提示：只講要做什麼，不帶場合說明和角色設定（場合說明裡的「防災、事故、安全分析」這類字容易被誤判）
    private function materialPlainPrompt($from, $to, $langName) {
        $mmss = fn($s) => sprintf('%02d:%02d', intdiv((int)$s, 60), (int)$s % 60);
        $lang = $langName === '英文' ? 'English' : 'Japanese';
        if ($to === null) {
            return "This is a document used for language study. Copy its {$lang} text as written, split into paragraphs (up to about 20000 characters). Do not translate or summarize.\n"
                . 'Return only JSON: {"segments": [{"t": null, "speaker": "", "text": "..."}]}';
        }
        return "This is a recording of a university study meeting, used for language study. Write down what is said between " . $mmss($from) . " and " . $mmss($to)
            . " word for word in {$lang} (no translation, no summary), one sentence per item. t is the start time in seconds from the beginning of the recording; speaker is A/B/C or empty.\n"
            . "ended is true if the recording ends within this range.\n"
            . 'Return only JSON: {"segments": [{"t": 0, "speaker": "A", "text": "..."}], "ended": false}';
    }

    // 錄音／文件的 AI 呼叫：被安全過濾擋下時依序 1. 換成不帶場合說明的提示 2. 用另一級的模型再試，都不行才丟出去
    private function materialCall($method, $prompt, $plainPrompt, array $extra = [], $ctx = '') {
        [$tier, $model] = $this->taskModel($method);
        $other = $tier === 'fast' ? 'smart' : 'fast';
        $tries = [[$prompt, null]];
        if ($plainPrompt !== null) $tries[] = [$plainPrompt, null];
        if ($this->models[$other] !== $model) $tries[] = [$plainPrompt ?? $prompt, $other];
        $last = null;
        foreach ($tries as [$p, $force]) {
            $this->forceTier = $force;
            try { return $this->callGeminiApi($p, $extra); }
            catch (AiBlockedException $e) { $last = $e; }
            finally { $this->forceTier = null; }
        }
        throw new AiBlockedException('AI 的安全過濾擋下了這段內容，換了說法和模型也一樣（多半是誤判，例如討論災害、事故、安全分析的內容）。');
    }

    /**
     * 錄音／文件：把錄音的一段（$from–$to 秒）聽寫成逐字稿；$to 為 null 時是文件，整份抄出文字。
     * $file = ['uri' => ..., 'mime' => ...]。回傳 ['segments' => [['t' => 秒數或 null, 'sp' => 說話者, 'text' => ...], ...], 'ended' => 錄音在這段內結束]
     */
    public function transcribeMaterial(array $file, $from, $to, $field = '') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $ctx = $field !== '' ? "這是「{$field}」的內容，專業用語請照這個領域的正確寫法。" : '';
        $mmss = fn($s) => sprintf('%02d:%02d', intdiv((int)$s, 60), (int)$s % 60);
        if ($to !== null) {
            $range = $mmss($from) . ' 到 ' . $mmss($to);
            $prompt = <<<PROMPT
你是專業的{$L['name']}聽寫員。{$ctx}
請把這個錄音從 {$range} 這一段（只要這一段）逐字聽寫下來，照說話的原文寫，不要翻譯、不要摘要、不要修飾文法。
- 一句一段（說話者換人或停頓就分段），每段標開始的時間 t（從錄音開頭算的秒數，整數）。
- 說話者不同時，在 speaker 填 A、B、C 區分；分不出來就填空字串。
- 嗯、あの、えー這類填充詞可以省略。聽不清楚的地方寫（聽不清楚）。
- 這一段沒有人說話就回傳空陣列。
- ended：錄音在 {$range} 之內就結束了（後面沒有內容）填 true，否則 false。
- 不要用表情符號。

只回傳 JSON：
{"segments": [{"t": 秒數, "speaker": "A", "text": "..."}], "ended": false}
PROMPT;
        } else {
            $prompt = <<<PROMPT
請把這份文件裡的文字照原文抄出來。{$ctx}
- 依段落或句子分段，每段一筆，t 填 null，speaker 填空字串。
- 頁首頁尾、頁碼、參考文獻清單不用抄；表格可以一列一段。
- 太長時抄前面大約 20000 字就好。
- 不要翻譯、不要摘要，不要用表情符號。

只回傳 JSON：
{"segments": [{"t": null, "speaker": "", "text": "..."}]}
PROMPT;
        }
        $res = $this->materialCall('transcribeMaterial', $prompt, $this->materialPlainPrompt($from, $to, $L['name']), [["fileData" => ["mimeType" => $file['mime'], "fileUri" => $file['uri']]]], $ctx);
        $out = [];
        foreach ((array)($res['segments'] ?? (isset($res[0]) ? $res : [])) as $s) {
            $text = trim((string)($s['text'] ?? ''));
            if ($text === '') continue;
            $t = isset($s['t']) && is_numeric($s['t']) ? max(0, (int)$s['t']) : null;
            if ($to !== null && $t !== null && ($t < $from - 5 || $t > $to + 30)) $t = null; // AI 給的時間不合理就不用
            $out[] = ['t' => $t, 'sp' => mb_substr(trim((string)($s['speaker'] ?? '')), 0, 3), 'text' => mb_substr($text, 0, 1000)];
        }
        return ['segments' => $out, 'ended' => !empty($res['ended'])];
    }

    /**
     * 錄音／文件：從逐字稿擷取專業單字和句型。
     * $grammar: [課本句型 id => "句型（意思）"]（學生學過的）。回傳 ['summary', 'vocab' => [...], 'patterns' => [...]]
     */
    public function extractMaterial($transcript, $field, array $grammar) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");
        $L = $this->libLang();
        $gLines = [];
        foreach ($grammar as $id => $g) $gLines[] = "{$id}: {$g}";
        $gText = $gLines ? implode("\n", $gLines) : '（還沒有）';
        $ctx = $field !== '' ? "場合／領域：{$field}" : '場合／領域：請從內容判斷';
        $lvRange = $L['en'] ? 'A1–C2' : 'N5–N1';
        if ($L['en']) {
            $fmt = '- html 欄位：跟純文字一樣，不要用任何 HTML 標籤。reading 留空字串。';
        } else {
            $fmt = '- html 欄位：同一句，所有漢字都用 <ruby> 與 <rt> 標平假名（例如 <ruby>会議<rt>かいぎ</rt></ruby>），照實際讀音標；除了 ruby、rt 不要用其他標籤，拿掉 rt 後要跟純文字完全一樣。reading 填平假名讀音。';
        }
        $prompt = <<<PROMPT
你是{$L['name']}老師。學生是{$L['learner']}，他把自己參加的會議或特定場合的錄音（已轉成逐字稿）或文件給你，想學會這個場合用得到的{$L['name']}。
{$ctx}

請做三件事：
1. summary：用繁體中文寫 2–4 句摘要，說明內容在講什麼。
2. vocab：挑最多 30 個這個領域的專業用語，或這個場合常用、學生可能不會的詞（不要挑最基礎的日常單字，也不要挑人名）。
   - word：辭書形或原形；reading；meaning（繁體中文，15 字以內）；level（{$lvRange}，專業用語可以填 null）。
   - context：逐字稿裡出現這個詞的原句（照抄，太長可以截短到 80 字以內，但一定要包含這個詞）；context_html；context_tw（繁體中文翻譯）。
3. patterns：挑最多 12 個這份內容裡實際用到、在這個場合好用的句型或表達方式（例如 〜について報告します、〜ざるを得ない、〜と考えております）。不要列 です／ます、て形這種最基礎的變化，除非它在下面的課本句型表裡。
   - 先看【學生學過的課本句型】：如果這個句型就是表裡的某一個（意思和用法相同，寫法可以略有不同），lesson_grammar_id 填那個編號；表裡沒有就填 null（代表學生還沒學過）。學過的句型也要列，讓學生看到學過的東西在實際場合怎麼用。
   - pattern：簡短公式；meaning：繁體中文；explain：什麼場合、怎麼用（繁體中文 40 字以內）；level：級數。
   - examples：1–2 句逐字稿裡用到這個句型的原句，每句有 jp（原句照抄，可截短到 80 字以內）、html、tw，
     另外照這句改一句練習用的短句 short_jp（10–25 字，保留這個句型和場合，其他用字簡單、句子完整）、short_html、short_tw。
規則：
{$fmt}
- 原句要真的在逐字稿裡出現，不要自己編。
- 不要用表情符號。

【學生學過的課本句型】（編號: 句型（意思））
{$gText}

【逐字稿／文件】
{$transcript}

只回傳 JSON：
{"summary": "...", "vocab": [{"word": "", "reading": "", "meaning": "", "level": null, "context": "", "context_html": "", "context_tw": ""}],
 "patterns": [{"pattern": "", "meaning": "", "explain": "", "level": "", "lesson_grammar_id": null, "examples": [{"jp": "", "html": "", "tw": "", "short_jp": "", "short_html": "", "short_tw": ""}]}]}
PROMPT;
        // 被擋時：拿掉場合說明再試（逐字稿內容不變），再換另一級模型
        $plain = str_replace($ctx, '場合／領域：大學研究室的學術會議（語言學習用）', $prompt);
        $res = $this->materialCall('extractMaterial', $prompt, $plain !== $prompt ? $plain : null);
        if (!is_array($res)) throw new Exception('AI 擷取失敗，請再試一次。');
        $clip = fn($v, $n) => mb_substr(trim(strip_tags((string)($v ?? ''))), 0, $n);
        $out = ['summary' => $clip($res['summary'] ?? '', 1000), 'vocab' => [], 'patterns' => []];
        foreach (array_slice((array)($res['vocab'] ?? []), 0, 40) as $v) {
            $w = $clip($v['word'] ?? '', 100);
            if ($w === '') continue;
            $ctxPlain = $clip($v['context'] ?? '', 500);
            $out['vocab'][] = ['word' => $w, 'reading' => $L['en'] ? '' : $clip($v['reading'] ?? '', 100), 'meaning' => $clip($v['meaning'] ?? '', 255),
                'level' => $clip($v['level'] ?? '', 5), 'context' => $ctxPlain, 'context_html' => $ctxPlain === '' ? '' : $this->materialHtml($v['context_html'] ?? '', $ctxPlain),
                'context_tw' => $clip($v['context_tw'] ?? '', 500)];
        }
        foreach (array_slice((array)($res['patterns'] ?? []), 0, 15) as $p) {
            $pat = $clip($p['pattern'] ?? '', 150);
            if ($pat === '') continue;
            $gid = isset($p['lesson_grammar_id']) && is_numeric($p['lesson_grammar_id']) && isset($grammar[(int)$p['lesson_grammar_id']]) ? (int)$p['lesson_grammar_id'] : null;
            $ex = [];
            foreach (array_slice((array)($p['examples'] ?? []), 0, 2) as $e) {
                $jp = $clip($e['jp'] ?? '', 500);
                if ($jp === '') continue;
                $sj = $clip($e['short_jp'] ?? '', 300);
                $ex[] = ['jp' => $jp, 'html' => $this->materialHtml($e['html'] ?? '', $jp), 'tw' => $clip($e['tw'] ?? '', 500),
                    'short_jp' => $sj, 'short_html' => $sj === '' ? '' : $this->materialHtml($e['short_html'] ?? '', $sj), 'short_tw' => $clip($e['short_tw'] ?? '', 300)];
            }
            if (!$ex) continue;
            $out['patterns'][] = ['pattern' => $pat, 'meaning' => $clip($p['meaning'] ?? '', 255), 'explain' => $clip($p['explain'] ?? '', 500),
                'level' => $clip($p['level'] ?? '', 5), 'lesson_grammar_id' => $gid, 'examples' => $ex];
        }
        return $out;
    }

    /**
     * 錄音／文件：課本加了新句型後，重新看待學句型有沒有變成學過的。
     * $patterns: [待學句型 id => "句型（意思）"]，$grammar: [課本句型 id => "句型（意思）"]；回傳 [待學句型 id => 課本句型 id]（只回對得到的）
     */
    public function matchMaterialPatterns(array $patterns, array $grammar) {
        if (!$patterns || !$grammar) return [];
        $pl = []; foreach ($patterns as $id => $p) $pl[] = "{$id}: {$p}";
        $gl = []; foreach ($grammar as $id => $g) $gl[] = "{$id}: {$g}";
        $pText = implode("\n", $pl); $gText = implode("\n", $gl);
        $prompt = <<<PROMPT
下面 A 是學生在會議錄音裡遇到的句型，B 是他課本學過的句型。請判斷 A 的每一個句型是不是就是 B 裡的某一個（意思和用法相同，寫法可以略有不同，例如「〜ている」和「〜ています」算同一個）。不確定就當作不是。

【A】
{$pText}

【B】
{$gText}

只回傳 JSON（只列對得到的）：
{"matches": [{"id": A的編號, "lesson_grammar_id": B的編號}]}
PROMPT;
        $res = $this->callGeminiApi($prompt);
        $out = [];
        foreach ((array)($res['matches'] ?? []) as $m) {
            $a = (int)($m['id'] ?? 0); $b = (int)($m['lesson_grammar_id'] ?? 0);
            if (isset($patterns[$a], $grammar[$b])) $out[$a] = $b;
        }
        return $out;
    }

    private function callGeminiApi($prompt, $extraParts = []) {
        // 依呼叫的方法選模型：簡單工作用 fast，其他用 smart
        $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $caller = $bt[1]['function'] ?? '';
        if ($caller === 'materialCall') $caller = $bt[2]['function'] ?? ''; // 錄音／文件的重試包裝，模型照原本的工作選
        if ($this->forceTier) { $tier = $this->forceTier; $model = $this->models[$tier]; }
        else { [$tier, $model] = $this->taskModel($caller); }
        $fallback = AI_MODEL_DEFAULTS[$tier === 'custom' ? aiTaskDefault($caller) : $tier];
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . $this->apiKey;
        // $extraParts 可附加圖片等內容 (例如 ["inlineData" => [...]])，排在文字提示之後
        $parts = array_merge([["text" => $prompt]], $extraParts);
        $data = [
            "contents" => [["parts" => $parts]],
            "generationConfig" => ["responseMimeType" => "application/json"],
            // 學習用的內容（會議錄音、文章）偶爾會被安全過濾誤判，能調的類別都放到最寬
            "safetySettings" => array_map(fn($c) => ["category" => $c, "threshold" => "BLOCK_NONE"],
                ["HARM_CATEGORY_HARASSMENT", "HARM_CATEGORY_HATE_SPEECH", "HARM_CATEGORY_SEXUALLY_EXPLICIT", "HARM_CATEGORY_DANGEROUS_CONTENT"]),
        ];

        // AI 偶爾會回傳寫壞的 JSON（例如少了冒號、被截斷），先試著修，修不好就重新呼叫，最多 3 次
        $lastError = '';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

            // 略過 SSL 憑證驗證
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

            // 設定連線超時 (附圖片時需要較長時間)
            curl_setopt($ch, CURLOPT_TIMEOUT, empty($extraParts) ? 90 : 150);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false) {
                throw new Exception("伺服器連線中斷 (cURL Error): " . $curlError);
            }

            $responseData = $httpCode === 200 ? json_decode($response, true) : null;
            // 被安全過濾擋下：HTTP 200 但沒有文字。同一個請求再送通常一樣，交給呼叫的地方換說法或換模型
            if ($httpCode === 200 && !isset($responseData['candidates'][0]['content']['parts'][0]['text'])) {
                $reason = $responseData['promptFeedback']['blockReason'] ?? ($responseData['candidates'][0]['finishReason'] ?? '');
                if (in_array($reason, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION', 'OTHER', 'IMAGE_SAFETY'], true) || isset($responseData['promptFeedback']['blockReason'])) {
                    throw new AiBlockedException("AI 的安全過濾擋下了這個請求（{$model}，原因 {$reason}）。這通常是誤判，可以再按一次，或換一個模型試試。");
                }
            }
            if (!isset($responseData['candidates'][0]['content']['parts'][0]['text'])) {
                // 伺服器忙碌（429/5xx）就稍等再試，其他錯誤直接回報
                if (in_array($httpCode, [429, 500, 502, 503, 504], true) && $attempt < 3) { sleep(2 * $attempt); continue; }
                // 模型下架或名稱打錯（404）：改用內建預設再試，並記下警告給 models.php 顯示
                if ($httpCode === 404 && $model !== $fallback && $attempt < 3) {
                    $wk = $tier === 'custom' ? 'warn_task_' . $caller : 'warn_' . $tier;
                    aiSettingSet($this->pdo, $wk, date('Y-m-d H:i') . " {$model} 呼叫失敗（HTTP 404），已暫時改用 {$fallback}");
                    $model = $fallback;
                    if ($tier !== 'custom') { $this->models[$tier] = $model; if ($tier === 'smart') $this->model = $model; }
                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . $this->apiKey;
                    continue;
                }
                throw new Exception("API 呼叫失敗 (HTTP {$httpCode})。伺服器回應：" . $response);
            }

            $rawJson = $responseData['candidates'][0]['content']['parts'][0]['text'];

            // 用正規表達式挖出大括號 {} 包圍的 JSON 區塊
            if (preg_match('/\[[\s\S]*\]|\{[\s\S]*\}/', $rawJson, $matches)) {
                $rawJson = $matches[0];
            }

            $result = json_decode($rawJson, true);
            if (json_last_error() === JSON_ERROR_NONE) return $result;

            $repaired = self::repairJson($rawJson);
            $result = json_decode($repaired, true);
            if (json_last_error() === JSON_ERROR_NONE) return $result;

            $lastError = json_last_error_msg();
            $finish = $responseData['candidates'][0]['finishReason'] ?? '';
            if ($finish === 'MAX_TOKENS') $lastError .= '（回覆太長被截斷，可以減少句數或單字再試）';
        }

        throw new Exception("AI 連續 3 次回傳的格式都有問題（{$lastError}），請再按一次生成。如果一直發生，可以減少這次的句數或單字。");
    }

    // 修正 AI 常見的 JSON 小錯：鍵後面的冒號寫成 >（"jp_html"><ruby>…）、陣列或物件結尾多一個逗號
    private static function repairJson($json) {
        $json = preg_replace('/"(jp_html|jp_plain|tw|pattern|translated_jp_html|translated_jp_plain|translated_tw|original_input|pattern_formula|grammar_point)">\s*(?!")/u', '"$1": "', $json);
        $json = preg_replace('/"(jp_html|jp_plain|tw|pattern|words|translated_jp_html|translated_jp_plain|translated_tw|original_input|pattern_formula|grammar_point)"\s*(?=["\[])/u', '"$1": ', $json);
        $json = preg_replace('/,\s*([\]}])/u', '$1', $json);
        return $json;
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
// =================================================================
    // 以下為 J.test 模擬考出題引擎 (共 7 大題型，已導入分級情境與難度控制)
    // =================================================================

    /**
     * 1. 文法語彙 (選擇題)
     */
    public function generateMockGrammarQuestions($level = 'F-G', $count = 5) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "難度嚴格控制在 JLPT N5~N4 (J.test F-G級)。【絕對禁用】商務敬語（如承知しました、先ほど等），請完全使用基本的「です/ます形」或普通體。單字請限制在《大家的日本語》1~50課範圍。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "JLPT N3~N2 進階文法、慣用語與職場單字" : "JLPT N1 以上高階文法、商務敬語與報章雜誌用語";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請為我生成 {$count} 題標準的「J.test 文法・語彙」四選一選擇題。

【出題要求】
1. 難度設定：{$levelPrompt}
2. 題目類型：請混合「助詞填空」、「動詞/形容詞變形」、「副詞/連接詞語意」等純文法與單字題型。(請勿出「漢字讀音或寫法題」，漢字題由其他模組負責)
3. 情境限制：為了增加題庫多樣性，本次出題請務必圍繞在【{$randomTheme}】的相關情境與字彙。
4. 題目格式：題目若有挖空處，請使用「（  ）」表示。
5. 選項格式：必須提供剛好 4 個選項。
6. 【重要】絕對不要使用 HTML 標籤或 <ruby> 標音！維持真實考試的樣貌。
7. 【重要】解析 (ai_explanation) 必須用繁體中文，簡潔地解釋正確選項為何，以及其他選項為何錯誤，並附上整句中文翻譯。
8. 絕對不可在生成的內容中使用任何表情符號。
9. 【強制規定】所有生成的題目物件中，"section" 欄位的值必須且只能填寫 "grammar"。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "grammar",
    "question_text": "あの人は いつも（  ）そうに していますね。",
    "options": ["A. 楽しい", "B. 楽しく", "C. 楽し", "D. 楽しみ"],
    "correct_index": 2, 
    "ai_explanation": "正確答案是 C. 楽し。解析：「～そうです」接在形容詞語幹後，表示看起來的樣子。楽しい的語幹是「楽し」。中文翻譯：那個人總是一副看起來很開心的樣子呢。"
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

    /**
     * 2. 讀解問題 (長文閱讀)
     */
    public function generateMockReadingQuestions($level = 'F-G') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "JLPT N5~N4 基礎文章，長度約 150~200 字。【絕對禁用】商務敬語，請完全使用「です/ます形」或普通體。單字限制在《大家的日本語》1~50課範圍。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "N3~N2 進階文章，長度約 300~400 字" : "N1 以上高階文章，長度約 500 字";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請撰寫一篇符合要求的日文短文，並根據該短文出 3 題「四選一」的閱讀測驗題。

【出題要求】
1. 難度與主題：{$levelPrompt}
2. 情境限制：文章主題請設定為【{$randomTheme}】的相關情境。
3. 選項格式：每題必須提供剛好 4 個選項。
4. 【重要】絕對不要使用 HTML 標籤或 <ruby> 標音！維持真實考試的純文字樣貌。
5. 【重要】解析必須用繁體中文，清楚說明為什麼選該答案，並點出文章中的關鍵句。
6. 絕對不可使用任何表情符號。
7. 為了系統相容，請將生成的「文章內容 (context_text)」放在每一個題目物件中。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "reading",
    "context_text": "【閱讀本文】（請將你寫的日文短文放在這裡，支援換行符號）",
    "question_text": "1. 筆者はどうして怒っているのですか。",
    "options": ["A. 選項一", "B. 選項二", "C. 選項三", "D. 選項四"],
    "correct_index": 1, 
    "ai_explanation": "正確答案是 B。解析：文章第二段提到..."
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

    /**
     * 3. 聽解應答問題 (短句回應)
     */
    public function generateMockListeningResponse($level = 'F-G', $count = 5) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "JLPT N5~N4 基礎對話。【絕對禁用】商務敬語，請使用「です/ます形」或普通體。單字限制在《大家的日本語》1~50課範圍。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "N3~N2 職場對話" : "N1 以上高級商務敬語";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請為我生成 {$count} 題標準的「J.test 聽解・應答問題」。

【出題要求】
1. 題型說明：此題型為「聆聽一句簡短的日文（如提問或寒暄），選出最自然的回應」。
2. 難度設定：{$levelPrompt}
3. 情境限制：請務必設計與【{$randomTheme}】相關的情境對話。
4. 提示句 (context_text)：請寫出一句讓使用者聽的簡短發言 (例如：コーヒー、もう一杯いかがですか)。
5. 選項格式：J.test 的應答問題通常是 3 個選項，請統一提供 3 個選項。
6. 解析：請附上情境的繁體中文翻譯，並解釋為何該回應最自然。
7. 絕對不可使用任何表情符號。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "listening_response",
    "context_text": "A: コーヒー、もう一杯いかがですか。",
    "question_text": "（請聆聽語音，選出最適當的回應）",
    "options": ["A. はい、いただきます。", "B. ごちそうさまでした。", "C. どういたしまして。"],
    "correct_index": 0, 
    "ai_explanation": "正確答案是 A。解析：A 問「要不要再來一杯咖啡？」，最自然的回應是接受或委婉拒絕。A「好的，我喝」符合情境。"
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

    /**
     * 4. 漢字問題 (讀音與寫法)
     */
    public function generateMockKanjiQuestions($level = 'F-G', $count = 5) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "JLPT N5~N4 程度的基礎漢字。【絕對禁用】商務敬語與過度生僻的字彙。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "N3~N2 程度的進階與職場漢字" : "N1 以上的高階、報章雜誌與商務漢字";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請為我生成 {$count} 題標準的「J.test 漢字問題」四選一選擇題。

【出題要求】
1. 難度設定：{$levelPrompt}
2. 題目類型：請混合「讀音題」(給漢字選讀音) 與「寫法題」(給平假名選漢字)。
3. 情境限制：題目所使用的句子情境，請盡量設計為【{$randomTheme}】相關的情境。
4. 題目格式：請提供一個完整的日文句子，並用「（  ）」將要測驗的單字挖空。
5. 選項格式：必須提供剛好 4 個選項。
6. 【重要】解析 (ai_explanation) 必須用繁體中文。
7. 絕對不可使用任何表情符號。
8. 絕對不要使用 HTML 標籤或 <ruby> 標音！維持真實考試的純文字樣貌。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "kanji",
    "question_text": "毎日、（ 朝 ）早く起きます。括號中單字的正確讀音為何？",
    "options": ["A. あさ", "B. けさ", "C. よる", "D. ゆうがた"],
    "correct_index": 0, 
    "ai_explanation": "正確答案是 A. あさ。解析：「朝」的訓讀為「あさ」，意思是早上。「けさ」漢字為「今朝」。中文翻譯：我每天早上都很早起床。"
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

    /**
     * 5. 會話・說明問題 (長對話聽力)
     */
    public function generateMockListeningConversation($level = 'F-G') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "JLPT N5~N4 日常生活對話 (約 100 字)。【絕對禁用】商務敬語（如承知しました、先ほど等），請完全使用基本的「です/ます形」或普通體。單字限制在《大家的日本語》1~50課範圍。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "N3~N2 職場溝通或服務業情境對話 (約 200 字)" : "N1 以上商業談判、會議或學術探討 (約 300 字)";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請撰寫一段符合要求的日文對話腳本，並根據該對話出 3 題「四選一」的聽力測驗題。

【出題要求】
1. 難度與主題：{$levelPrompt}
2. 情境限制：請務必將對話情境設定在【{$randomTheme}】的背景下。
3. 文本格式 (context_text)：請撰寫兩人(A與B)的對話，這段對話未來會轉成語音播放。
4. 選項格式：每題必須提供剛好 4 個選項。
5. 【重要】解析必須用繁體中文，清楚說明為什麼選該答案，並點出對話中的關鍵線索。
6. 絕對不可使用任何表情符號。
7. 為了系統相容，請將生成的「對話腳本 (context_text)」放在每一個題目物件中。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "listening_conversation",
    "context_text": "【語音腳本】\nA: 田中さん、昨日の宿題は終わりましたか。\nB: いいえ、まだです。今日の夜、します。\nA: じゃあ、明日一緒に答えを見ましょう。",
    "question_text": "1. Bの人はいつ宿題をしますか。",
    "options": ["A. 今日の夜", "B. 明日の朝", "C. 昨日の夜", "D. しない"],
    "correct_index": 0, 
    "ai_explanation": "正確答案是 A。解析：B 回答「今日の夜、します（今天晚上做）」。"
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

    /**
     * 6. 寫真問題 (以文字情境描述取代圖片)
     */
    public function generateMockPictureQuestions($level = 'F-G', $count = 5) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "JLPT N5~N4 日常生活與基本交際。【絕對禁用】商務敬語，請使用「です/ます形」或普通體。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "N3~N2 職場應對與公共場所" : "N1 以上高級商務與特殊狀況";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請為我生成 {$count} 題標準的「J.test 寫真問題」，但因為系統無法顯示圖片，請改用「情境描述文字」來取代照片。

【出題要求】
1. 題型說明：給定一個情境，請使用者選出在該情境下最適合的日文發言或描述。
2. 難度設定：{$levelPrompt}
3. 情境限制：請設計與【{$randomTheme}】相關的情境。
4. 提示句 (context_text)：請明確寫出【情境描述】（例如：你在餐廳吃飽了，想要結帳，請問要怎麼跟店員說？）。
5. 選項格式：請提供 4 個選項。
6. 解析：必須用繁體中文，解釋為何該選項最符合情境。
7. 絕對不可使用任何表情符號。
8. 絕對不要使用 HTML 標籤或 <ruby> 標音！維持純文字樣貌。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "picture",
    "context_text": "【情境描述】你在餐廳用餐完畢，想要請服務生過來結帳。請問這時你應該說什麼？",
    "question_text": "請選出最符合上述情境的發言。",
    "options": ["A. お会計、お願いします。", "B. ごちそうさまでした。", "C. 注文をお願いします。", "D. メニューを見せてください。"],
    "correct_index": 0, 
    "ai_explanation": "正確答案是 A。解析：在餐廳要結帳時，最標準的說法是「お会計、お願いします」。"
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

    /**
     * 7. 聽讀解問題 (以文字情報取代圖表)
     */
    public function generateMockListeningReadingQuestions($level = 'F-G') {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        if ($level === 'F-G') {
            $levelPrompt = "JLPT N5~N4 簡單的傳單、菜單或時刻表。【絕對禁用】商務敬語，請使用「です/ます形」或普通體。";
            $themes = ['學校生活', '超市購物', '與朋友聊天', '餐廳點餐', '旅行與交通', '休閒興趣', '家庭生活', '看醫生', '問路與指路', '打工日常'];
        } else {
            $levelPrompt = ($level === 'D-E') ? "N3~N2 職場業績圖表、出差行程或公告" : "N1 以上的經濟數據、專案預算或學術統計";
            $themes = ['辦公室日常', '商務會議與簡報', '機場與出差', '客訴處理', '電子郵件往來', '客戶拜訪', '電話預約與確認', '面試與求職', '銀行與郵局業務', '突發事故與道歉'];
        }
        $randomTheme = $themes[array_rand($themes)];

        $prompt = <<<PROMPT
你是一位資深的 J.test 日語檢定出題委員。
請撰寫一段「聽讀解問題」的素材，並根據該素材出 3 題「四選一」的聽力測驗題。

【出題要求】
1. 難度與主題：{$levelPrompt}
2. 情境限制：請務必將背景設定在【{$randomTheme}】的相關情境。
3. 文本格式 (context_text)：因為系統沒有圖表，請務必包含兩個區塊：
   第一部分是【書面資料】(模擬原本寫在圖表上的資訊)。
   第二部分是【語音腳本】(兩人的對話，對話內容必須涉及到上述的書面資料)。
4. 選項格式：每題必須提供剛好 4 個選項。
5. 【重要】解析必須用繁體中文，清楚說明如何結合「書面資料」與「對話內容」推導出正確答案。
6. 絕對不可使用任何表情符號。

【JSON 回傳格式嚴格限制】
請直接回傳 JSON 陣列，開頭和結尾必須是中括號 [ ]。

[
  {
    "section": "listening_reading",
    "context_text": "【書面資料】\nA定食：800円\nB定食：900円\n\n【語音腳本】\n男：お昼、何にする？\n女：昨日お肉だったから、今日は魚がいいな。でも刺身は高いし…。\n男：じゃあ、これにすれば？僕も同じものにするよ。",
    "question_text": "1. 女の人はどの定食にしますか。",
    "options": ["A. A定食", "B. B定食", "C. C定食", "D. お弁当"],
    "correct_index": 0, 
    "ai_explanation": "正確答案是 A。解析：女生說想吃魚，但刺身太貴。因此根據書面資料，她會選擇有魚的 A 定食。"
  }
]
PROMPT;

        $response = $this->callGeminiApi($prompt);
        if (is_array($response)) return $response;
        throw new Exception("AI 生成題目失敗，回傳格式無法解析。");
    }

/**
     * 智能複習：生成深度文法解析 (商務專業風格)
     */
    public function generateGrammarAnalysis($sentence) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        $prompt = <<<PROMPT
你是一位資深的日語文法大師。請為以下句子生成深度的「文法解析」。

【目標句子】
"{$sentence}"

【輸出要求】
請嚴格按照以下格式，以繁體中文撰寫。絕對不可包含任何表情符號 (Emoji)。請將結果包裝在 JSON 格式中回傳。

[輸出結構範例]
1. 句子拆解與單字（詞性與讀音）
(在此逐字拆解，例如：お振り込み（おふりこみ）：【名詞】轉帳...)
を：【助詞】...

2. 核心文法大剖析
(在此詳細剖析核心文法結構、動詞變化規則與語感細節...)

【JSON 格式限制】
{
  "analysis_text": "請將完整的解析內容 (包含 1 與 2 的區塊) 填入這個字串中，可以使用 \\n 來換行排版。"
}
PROMPT;

        return $this->callGeminiApi($prompt);
    }

    /**
     * 書籍閱讀專用：深度解析 (以完整句子為主，加入行內重點標註)
     */
    public function generateArticleSentenceAnalysis($sentence) {
        if (empty($this->apiKey)) throw new Exception("系統錯誤：找不到 Gemini API Key。");

        $prompt = <<<PROMPT
你是一位資深的日語文法大師與「主恢復」真理專家。請為以下這句取自屬靈書報的句子，進行易於閱讀的重點解析。

【目標句子】
"{$sentence}"

【輸出要求】
使用者希望「以完整句子為主視覺」，並且在原句中直接畫底線標註重點單字與簡短中文解釋。
請嚴格以繁體中文撰寫，並包裝在以下的 JSON 格式中回傳：

{
  "translation": "主恢復觀點的精準繁體中文翻譯",
  "annotated_jp_html": "帶有標音與重點標記的日文原句（請參照下方規則）",
  "overall_grammar": "整句核心文法、語境或真理意涵總結 (簡短1-2句話)",
  "key_points": [
    {
      "phrase": "重要片語或單字 (例: キリスト・イエスの中に存在する)",
      "explanation": "詳細的文法或真理意涵解釋"
    }
  ]
}

【annotated_jp_html 標記規則 (CRITICAL)】
1. 必須是完整的日文原句。
2. 所有漢字必須使用 <ruby>漢字<rt>讀音</rt></ruby> 標示平假名。
3. 挑選 2 到 4 個重點單字或片語（如「しかし」、「キリスト・イエスの中に存在する」），使用以下 HTML 格式將其包起來，藉此產生底線與旁邊的中文小字：
   <span class='highlight-phrase'>日文重點片語<span class='phrase-mean'>簡短中文翻譯</span></span>
   範例：<span class='highlight-phrase'>しかし<span class='phrase-mean'>但是</span></span>
PROMPT;

        return $this->callGeminiApi($prompt);
    }
}