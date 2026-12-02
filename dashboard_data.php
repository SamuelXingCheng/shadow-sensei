<?php
// dashboard_data.php
require_once 'db.php';
$config = require 'config.php';
require_once 'AiService.php'; 

// 型態安全防護網
function safeString($value) {
    if (is_array($value)) return implode(' / ', $value);
    return (string)$value;
}

// 安全解析 JSON 陣列 (防止引號跳脫錯誤)
function safeParseJsonArray($jsonStr) {
    $decoded = json_decode($jsonStr, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $decoded = json_decode(stripslashes($jsonStr), true);
    }
    if (!is_array($decoded)) {
        if (is_string($decoded) && trim($decoded) !== '') {
            $decoded = array_map('trim', explode(',', $decoded));
        } else {
            $decoded = [];
        }
    }
    return $decoded;
}

$aiService = new AiService($config);

// 處理背景 AJAX 影像解析請求 (OCR)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'ocr') {
    header('Content-Type: application/json');
    try {
        $base64 = $_POST['image_base64'] ?? '';
        $mimeType = $_POST['mime_type'] ?? 'image/jpeg';
        if (empty($base64)) throw new Exception("未接收到影像資料。");
        if (strpos($base64, ',') !== false) $base64 = explode(',', $base64)[1];
        $extractedText = $aiService->extractTextFromImage($base64, $mimeType);
        echo json_encode(['success' => true, 'text' => $extractedText]);
    } catch (Exception $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit; // 終止後續 HTML 渲染
}

$resultData = null;
$errorMessage = null;
$successMessage = null;

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';
$searchPlaceholder = (CURRENT_LANG === 'en') ? '輸入情境句或單字，例如：週末要不要一起去看電影？' : '輸入情境句或單字，例如：晚上要不要去打球？';
$customPromptPlaceholder = (CURRENT_LANG === 'en') ? '例如：限用 CEFR B1 單字、限用商務正式場合內容...' : '例如：限用 N4 單字、限用商務敬語...';

$quickRegen1Text = (CURRENT_LANG === 'en') ? '請使用更基礎的單字 (A1程度)' : '請使用更基礎的單字 (N5程度)';
$quickRegen2Text = (CURRENT_LANG === 'en') ? '請使用進階商務單字 (B2程度)' : '請使用進階商務單字 (N2程度)';
$quickRegen3Text = (CURRENT_LANG === 'en') ? '請改用極度正式的商務用語' : '請改用極度禮貌的商務敬語';

// 處理「直接存入單字金庫」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_vocab_direct') {
    $text = $_POST['vocab_text'] ?? '';
    $words = preg_split('/[,\n、\s]+/', $text);
    $words = array_filter(array_map('trim', $words));
    $addedCount = 0;
    
    if (!empty($words)) {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT IGNORE INTO vocabulary (target_lang, word, reading, meaning, sentence_count, last_used_at) 
                VALUES (?, ?, '', '', 0, NOW())
            ");
            foreach ($words as $w) {
                if (mb_strlen($w) > 0) {
                    $stmt->execute([CURRENT_LANG, $w]);
                    if ($stmt->rowCount() > 0) $addedCount++;
                }
            }
            $pdo->commit();
            $successMessage = "已將 {$addedCount} 個單字直接建檔存入金庫。";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "寫入失敗：" . $e->getMessage();
        }
    } else {
        $errorMessage = "沒有偵測到可存入的單字。";
    }
}

// 處理「儲存至候補清單」與「更新單字金庫」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save') {
    try {
        $pdo->beginTransaction();

        $selectedPractice = $_POST['selected_practice'] ?? [];
        $finalPracticeArray = [];
        foreach ($selectedPractice as $jsonStr) {
            $decoded = json_decode($jsonStr, true);
            if ($decoded) $finalPracticeArray[] = $decoded;
        }

        // 🚀 新增：遞補邏輯防護網
        $mainJpHtml = $_POST['translated_jp_html'] ?? '';
        $mainJpPlain = $_POST['translated_jp_plain'] ?? '';
        $mainTw = $_POST['translated_tw'] ?? '';
        $originalInput = $_POST['original_input'] ?? '';
        $patternFormula = $_POST['pattern_formula'] ?? '';
        $grammarPoint = $_POST['grammar_point'] ?? '';

        // 如果主要句子是空白的 (被取消勾選)，且有勾選其他衍生句
        if (empty(trim($mainJpPlain)) && count($finalPracticeArray) > 0) {
            // 把第一句衍生句抽出來「升級」當作主要句子
            $promoted = array_shift($finalPracticeArray); 
            $mainJpHtml = $promoted['jp_html'] ?? '';
            $mainJpPlain = $promoted['jp_plain'] ?? '';
            $mainTw = $promoted['tw'] ?? '';
            
            if (empty(trim($originalInput))) {
                $originalInput = "（由衍生句升級遞補）";
            }
        } elseif (empty(trim($mainJpPlain)) && count($finalPracticeArray) === 0) {
            // 防呆：如果全部的勾勾都被取消了
            throw new Exception("請至少保留一句要存入的句子！");
        }

        $practiceSentencesJsonToSave = json_encode($finalPracticeArray, JSON_UNESCAPED_UNICODE);

        // 1. 儲存至候補清單 (改用處理過的新變數 $mainJpHtml 等)
        $stmt = $pdo->prepare("INSERT INTO waitlist (target_lang, original_input, translated_jp_html, translated_jp_plain, translated_tw, pattern_formula, grammar_point, practice_sentences) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            CURRENT_LANG, 
            $originalInput, $mainJpHtml, $mainJpPlain,
            $mainTw, $patternFormula, $grammarPoint,
            $practiceSentencesJsonToSave
        ]);

        // 2. 更新單字金庫 (Vocabulary Bank) - 雙重打撈
        $usedWords = safeParseJsonArray($_POST['used_words_json'] ?? '[]');
        $missedWords = safeParseJsonArray($_POST['missed_words_json'] ?? '[]');

        // 寫入「已使用」單字 (增加句數覆蓋率)
        if (!empty($usedWords)) {
            foreach ($usedWords as $word) {
                $word = trim($word);
                if (empty($word)) continue;
                $vStmt = $pdo->prepare("
                    INSERT INTO vocabulary (target_lang, word, reading, meaning, sentence_count, last_used_at) 
                    VALUES (?, ?, '', '', 1, NOW()) 
                    ON DUPLICATE KEY UPDATE 
                    sentence_count = sentence_count + 1,
                    last_used_at = NOW()
                ");
                $vStmt->execute([CURRENT_LANG, $word]);
            }
        }
        
        // 寫入「未涵蓋」單字 (僅建檔，句數覆蓋率為 0)
        if (!empty($missedWords)) {
            foreach ($missedWords as $word) {
                $word = trim($word);
                if (empty($word)) continue;
                $vStmt = $pdo->prepare("
                    INSERT IGNORE INTO vocabulary (target_lang, word, reading, meaning, sentence_count, last_used_at) 
                    VALUES (?, ?, '', '', 0, NOW())
                ");
                $vStmt->execute([CURRENT_LANG, $word]);
            }
        }

        $pdo->commit();
        $successMessage = "資料已成功歸檔至候補清單，涵蓋與遺珠單字皆已同步存入金庫。";
    } catch (Exception $e) {
        $pdo->rollBack();
        $errorMessage = "系統寫入失敗：" . $e->getMessage();
    }
}

// 處理「一般句型解構」或「重新生成」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'search' && !empty($_POST['sentence'])) {
    $inputSentence = trim($_POST['sentence']);
    $customPrompt = trim($_POST['custom_prompt'] ?? ''); 
    $generateCount = intval($_POST['generate_count'] ?? 3);
    try {
        $resultData = $aiService->analyzeSentence($inputSentence, $customPrompt, $generateCount);
    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
    }
}

// 處理「單字壓縮」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'vocab_compress') {
    $vocabList = trim($_POST['vocab_list'] ?? '');
    $context = trim($_POST['lesson_context'] ?? '');
    $customPrompt = trim($_POST['custom_prompt'] ?? '');
    $generateCount = max(1, min(10, intval($_POST['generate_count'] ?? 5)));
    try {
        if (empty($vocabList)) throw new Exception("請提供需處理的文字內容。");
        $resultData = $aiService->compressVocabIntoSentences($vocabList, $context, $generateCount, $customPrompt);
        // 記住原始單字清單與參數，讓「重新執行」能用同一份清單重跑
        $resultData['source_vocab_list'] = $vocabList;
        $resultData['source_context'] = $context;
        $resultData['source_count'] = $generateCount;
    } catch (Exception $e) {
        $errorMessage = "資料處理失敗：" . $e->getMessage();
    }
}

// 處理「課本一鍵生成」的請求 (句型頁 + 單字頁)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'textbook_combo') {
    // 把前端傳來的 data URL 拆成 Gemini 需要的 mime + base64
    $parseImage = function ($dataUrl) {
        $dataUrl = trim($dataUrl ?? '');
        if ($dataUrl === '') return null;
        if (!preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $dataUrl, $m)) {
            throw new Exception("圖片格式無法辨識，請重新選擇圖片。");
        }
        return ['mime' => $m[1], 'data' => $m[2]];
    };
    $context = trim($_POST['lesson_context'] ?? '');
    $customPrompt = trim($_POST['custom_prompt'] ?? '');
    $generateCount = max(1, min(20, intval($_POST['generate_count'] ?? 10)));
    $grammarText = trim($_POST['grammar_text'] ?? '');
    $vocabText = trim($_POST['vocab_text_src'] ?? '');
    try {
        // 前端送來的是 data URL 的 JSON 陣列 (可多張)；也相容單一 data URL
        $parseImageList = function ($raw) use ($parseImage) {
            $raw = trim($raw ?? '');
            if ($raw === '') return [];
            $list = json_decode($raw, true);
            if (!is_array($list)) $list = [$raw];
            $images = [];
            foreach ($list as $item) {
                $img = $parseImage(is_string($item) ? $item : '');
                if ($img) $images[] = $img;
            }
            if (count($images) > 6) throw new Exception("每一種照片最多 6 張，請分批處理。");
            return $images;
        };
        $grammarImage = $parseImageList($_POST['grammar_image'] ?? '');
        $vocabImage = $parseImageList($_POST['vocab_image'] ?? '');
        $resultData = $aiService->generateFromTextbookPages($grammarImage, $vocabImage, $grammarText, $vocabText, $context, $generateCount, $customPrompt);

        // 記住辨識出的句型與單字 (純文字)，讓「重新執行」不用再傳一次圖片，也可以手動修正
        $patterns = $resultData['extracted_patterns'] ?? [];
        $vocab = $resultData['extracted_vocab'] ?? [];
        $resultData['source_mode'] = 'textbook';
        $resultData['source_grammar_text'] = is_array($patterns) ? implode("\n", array_map('safeString', $patterns)) : safeString($patterns);
        $resultData['source_vocab_text'] = is_array($vocab) ? implode("、", array_map('safeString', $vocab)) : safeString($vocab);
        if ($resultData['source_grammar_text'] === '') $resultData['source_grammar_text'] = $grammarText;
        if ($resultData['source_vocab_text'] === '') $resultData['source_vocab_text'] = $vocabText;
        $resultData['source_context'] = $context;
        $resultData['source_count'] = $generateCount;
    } catch (Exception $e) {
        $errorMessage = "課本一鍵生成失敗：" . $e->getMessage();
    }
}

// 處理「靈感推薦」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'recommend') {
    $customPrompt = trim($_POST['custom_prompt'] ?? ''); 
    $generateCount = intval($_POST['generate_count'] ?? 3);
    try {
        $resultData = $aiService->generateRecommendation($customPrompt, $generateCount);
    } catch (Exception $e) {
        $errorMessage = "系統生成失敗：" . $e->getMessage();
    }
}

// 取得候補清單數量
$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

// 🚀 新增：OCR 流程文字與參數記憶機制 (防止下一步解析失敗或重載時內容遺失)
$fromOcr = (isset($_POST['from_ocr']) && $_POST['from_ocr'] === '1');
$preservedExtractedText = '';
$preservedCommonContext = '';
$preservedCommonCount = 5;

if ($fromOcr) {
    // 記憶使用者剛才設定的情境與數量
    $preservedCommonContext = $_POST['lesson_context'] ?? '';
    $preservedCommonCount = isset($_POST['generate_count']) ? intval($_POST['generate_count']) : 5;
    
    // 根據不同的處理引擎，把文字重新打撈出來暫存
    $currentAction = $_POST['action'] ?? '';
    if ($currentAction === 'search') {
        $preservedExtractedText = $_POST['sentence'] ?? '';
    } elseif ($currentAction === 'vocab_compress') {
        $preservedExtractedText = $_POST['vocab_list'] ?? '';
    } elseif ($currentAction === 'save_vocab_direct') {
        $preservedExtractedText = $_POST['vocab_text'] ?? '';
    }
}
?>