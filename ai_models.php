<?php
// ai_models.php
// AI 模型分級管理：
//   - smart：出題、評分、聽錄音、改錯、解析這類需要判斷品質的工作
//   - fast ：標級數、分類、標單字這類簡單的工作，用輕量模型省錢省時間
// 用哪個模型的優先順序：model.php 頁面存在資料庫的設定 → config.php 的 GEMINI_MODEL_SMART／GEMINI_MODEL_FAST → 內建預設。
// 模型下架（API 回 404）時，AiService 會自動改用內建預設，並把警告存起來顯示在 models.php。

// 內建預設（2026-12-06 依 Google 官方模型頁）：
//   gemini-3.8-flash：目前最強的 Flash（2026-09 GA）
//   gemini-3.5-flash-lite：目前的 Flash-Lite（2026-07 GA）
// 注意：gemini-2.5-flash 在 2026-12-01 下架，呼叫會被自動轉到 gemini-3.5-flash-lite；gemini-2.5-pro 轉到 gemini-3.8-flash。
const AI_MODEL_DEFAULTS = ['smart' => 'gemini-3.8-flash', 'fast' => 'gemini-3.5-flash-lite'];
const AI_MODEL_TIERS = ['smart' => '出題與評分', 'fast' => '簡單工作'];

// 每一項 AI 工作（AiService 的方法）：分類、名稱、預設分級。models.php 可以每一項分開改成另一級或指定模型。
const AI_TASKS = [
    '口說與輸出' => [
        'judgeOutput'             => ['輸出模式：錄音／打字判斷說得對不對', 'smart'],
        'generateOutputVariants'  => ['輸出模式：換情境出新題', 'smart'],
        'generateSpeechTopic'     => ['一段話：出題', 'smart'],
        'evaluateSpeech'          => ['一段話：聽錄音評分與修正', 'smart'],
    ],
    '聽解與 FSI' => [
        'generateListeningSet'      => ['聽解：出一組題目', 'smart'],
        'generateListeningVariants' => ['聽解：錯題變化題', 'smart'],
        'generateFsiChains'         => ['FSI：連續變換出題', 'smart'],
        'generateFsiFocus'          => ['FSI：單一變換出題', 'smart'],
        'upgradeToFsiDrill'         => ['FSI：舊句子轉成變換題', 'smart'],
    ],
    '造句與課本' => [
        'analyzeSentence'            => ['內容解析台：解析句子並造練習句', 'smart'],
        'generateRecommendation'     => ['內容解析台：推薦練習句', 'smart'],
        'compressVocabIntoSentences' => ['單字造句（把單字編進句子）', 'smart'],
        'generateFromTextbookPages'  => ['依課本頁和句型造句（補句）', 'smart'],
        'scanTextbookPages'          => ['掃描課本照片', 'smart'],
        'extractTextbookLibrary'     => ['課本資料庫：照片擷取單字和句型', 'smart'],
        'extractTextFromImage'       => ['照片文字辨識', 'smart'],
        'generateSyllabus'           => ['AI 課本：排課表', 'smart'],
        'generateLessonLibrary'      => ['AI 課本：產生每課單字和句型', 'smart'],
        'extractLibraryFromText'     => ['AI 課本：從貼上的材料擷取', 'smart'],
        'generateVocabExamples'      => ['刷單字：沒有例句時造例句', 'smart'],
        'generateVocabExtensions'    => ['刷單字：延伸單字（字根、漢字詞群、自他動詞）', 'smart'],
        'pickUsefulVocab'            => ['單字覆蓋度：補強時挑常用字', 'smart'],
        'translateRefVocab'          => ['單字覆蓋度：標準單字翻中文', 'fast'],
        'transcribeMaterial'         => ['錄音／文件：轉逐字稿', 'smart'],
        'extractMaterial'            => ['錄音／文件：擷取專業單字和句型', 'smart'],
        'matchMaterialPatterns'      => ['錄音／文件：待學句型對課本句型', 'fast'],
    ],
    '句庫整理' => [
        'evaluateLessonSentences' => ['句子管理：AI 評估這一課', 'smart'],
        'evaluateWholeLibrary'    => ['句子管理：AI 評估整個句庫', 'smart'],
        'fixSentence'             => ['句子管理：AI 修改句子', 'smart'],
        'tagGrammarLevels'        => ['標單字和句型的級數', 'fast'],
        'tagSentenceVocab'        => ['句庫健檢：標句子用到哪些單字', 'fast'],
        'classifyVerbForms'       => ['句子管理：依動詞變化形分類', 'fast'],
    ],
    '解析與分析' => [
        'generateGrammarAnalysis'         => ['複習時的「深度解析」', 'smart'],
        'extractAndParseArticleImage'     => ['書籍閱讀：拍照解析文章', 'smart'],
        'extractAndParseArticleText'      => ['書籍閱讀：解析貼上的文章', 'smart'],
        'generateArticleSentenceAnalysis' => ['書籍閱讀：句子解析', 'smart'],
        'diagnoseWeakness'                => ['弱點分析：AI 診斷', 'smart'],
    ],
    '模擬考出題' => [
        'generateMockGrammarQuestions'          => ['文法題', 'smart'],
        'generateMockReadingQuestions'          => ['閱讀題', 'smart'],
        'generateMockKanjiQuestions'            => ['漢字題', 'smart'],
        'generateMockPictureQuestions'          => ['看圖題', 'smart'],
        'generateMockListeningResponse'         => ['聽力：即時回應', 'smart'],
        'generateMockListeningConversation'     => ['聽力：會話', 'smart'],
        'generateMockListeningReadingQuestions' => ['聽讀題', 'smart'],
    ],
];

// 某項工作預設的分級（沒列在表上的一律 smart）
function aiTaskDefault($method) {
    foreach (AI_TASKS as $tasks) if (isset($tasks[$method])) return $tasks[$method][1];
    return 'smart';
}

// 每項工作的個別設定：['方法' => 'smart' | 'fast' | 模型名稱]
function aiTaskOverrides(?PDO $pdo) {
    if (!aiSettingsReady($pdo)) return [];
    $out = [];
    foreach ($pdo->query("SELECT k, v FROM app_settings WHERE k LIKE 'task\\_%'") as $r) $out[substr($r['k'], 5)] = $r['v'];
    return $out;
}

// 已下架、會被 Google 自動轉走的舊模型，config.php 裡寫的是這些就不用
function aiModelRetired($m) {
    return (bool)preg_match('/^gemini-(1\.|2\.0-|2\.5-pro$|2\.5-flash$)/', (string)$m);
}

function aiSettingsReady(?PDO $pdo) {
    static $ready = null;
    if ($ready !== null || !$pdo) return (bool)$ready;
    try { $pdo->query("SELECT 1 FROM app_settings LIMIT 1"); $ready = true; } catch (Exception $e) { $ready = false; }
    return $ready;
}

function aiSettingGet(?PDO $pdo, $key) {
    if (!aiSettingsReady($pdo)) return null;
    $st = $pdo->prepare("SELECT v FROM app_settings WHERE k = ?");
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function aiSettingSet(?PDO $pdo, $key, $value) {
    if (!aiSettingsReady($pdo)) return false;
    if ($value === null || $value === '') {
        $pdo->prepare("DELETE FROM app_settings WHERE k = ?")->execute([$key]);
    } else {
        $pdo->prepare("INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$key, (string)$value]);
    }
    return true;
}

// 回傳 ['smart' => [model, source], 'fast' => [model, source]]，source：db／config／default
function aiModels(array $config, ?PDO $pdo = null) {
    $out = [];
    foreach (array_keys(AI_MODEL_DEFAULTS) as $tier) {
        $db = aiSettingGet($pdo, 'model_' . $tier);
        $cfgKey = 'GEMINI_MODEL_' . strtoupper($tier);
        $cfg = $config[$cfgKey] ?? null;
        // 舊設定只有一個 GEMINI_MODEL：沒下架的話當成 smart 用
        if (!$cfg && $tier === 'smart' && !empty($config['GEMINI_MODEL']) && !aiModelRetired($config['GEMINI_MODEL'])) $cfg = $config['GEMINI_MODEL'];
        if ($db) $out[$tier] = [$db, 'db'];
        elseif ($cfg && !aiModelRetired($cfg)) $out[$tier] = [$cfg, 'config'];
        else $out[$tier] = [AI_MODEL_DEFAULTS[$tier], 'default'];
    }
    return $out;
}

function aiModelValid($m) {
    return (bool)preg_match('/^[a-z0-9][a-z0-9.\-]{2,80}$/', (string)$m);
}
