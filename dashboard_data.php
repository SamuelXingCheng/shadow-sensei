<?php
// dashboard_data.php
require_once 'db.php';
$config = require 'config.php';
require_once 'AiService.php';
require_once 'library_check_lib.php';
require_once 'waitlist_pack.php';

// 句庫健檢或句子管理的任務卡送來補句時帶的課程 ID：必須是目前語言的課，否則回傳 0
function returnLessonId(PDO $pdo, $id) {
    $id = (int)$id;
    if ($id <= 0) return 0;
    $st = $pdo->prepare("SELECT id FROM lessons WHERE id = ? AND target_lang = ?");
    $st->execute([$id, CURRENT_LANG]);
    return (int)$st->fetchColumn();
} 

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

// 把前端傳來的 data URL 拆成 Gemini 需要的 mime + base64
function parseImageDataUrl($dataUrl) {
    $dataUrl = trim($dataUrl ?? '');
    if ($dataUrl === '') return null;
    if (!preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $dataUrl, $m)) {
        throw new Exception("圖片格式無法辨識，請重新選擇圖片。");
    }
    return ['mime' => $m[1], 'data' => $m[2]];
}

// 前端送來的是 data URL 的 JSON 陣列 (可多張)；也相容單一 data URL
function parseImageList($raw) {
    $raw = trim($raw ?? '');
    if ($raw === '') return [];
    $list = json_decode($raw, true);
    if (!is_array($list)) $list = [$raw];
    $images = [];
    foreach ($list as $item) {
        $img = parseImageDataUrl(is_string($item) ? $item : '');
        if ($img) $images[] = $img;
    }
    if (count($images) > 6) throw new Exception("每一種照片最多 6 張，請分批處理。");
    return $images;
}

// 把表單的句型與句數整理成 [['pattern'=>..,'count'=>..]]；句數 0 代表這次不練
function buildPatternPlan($patterns, $counts) {
    $plan = [];
    foreach ((array)$patterns as $i => $p) {
        $p = trim((string)$p);
        $c = max(0, min(10, intval(((array)$counts)[$i] ?? 0)));
        if ($p === '' || $c === 0) continue;
        $plan[] = ['pattern' => $p, 'count' => $c];
    }
    if (array_sum(array_column($plan, 'count')) > 30) throw new Exception("總句數最多 30 句，請減少一些句型的句數。");
    return $plan;
}

// 課本一鍵生成第一步：掃描照片，回傳讀到的句型與單字 (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'textbook_scan') {
    header('Content-Type: application/json');
    try {
        $scan = $aiService->scanTextbookPages(parseImageList($_POST['grammar_image'] ?? ''), parseImageList($_POST['vocab_image'] ?? ''));
        $patterns = [];
        foreach ((array)($scan['patterns'] ?? []) as $p) {
            $f = trim(safeString(is_array($p) ? ($p['formula'] ?? '') : $p));
            if ($f !== '') $patterns[] = ['formula' => $f, 'meaning' => trim(safeString(is_array($p) ? ($p['meaning'] ?? '') : ''))];
        }
        $vocab = [];
        foreach ((array)($scan['vocab'] ?? []) as $v) {
            $w = trim(safeString(is_array($v) ? ($v['word'] ?? '') : $v));
            if ($w !== '') $vocab[] = ['word' => $w, 'reading' => trim(safeString(is_array($v) ? ($v['reading'] ?? '') : '')), 'meaning' => trim(safeString(is_array($v) ? ($v['meaning'] ?? '') : ''))];
        }
        echo json_encode(['success' => true, 'patterns' => $patterns, 'vocab' => $vocab], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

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

        // 每句沒有自己的 words（舊格式）時，記下這一組 AI 標的已用單字，打包歸檔時用來標記句子用到哪些課本單字
        $batchUsedWords = safeParseJsonArray($_POST['used_words_json'] ?? '[]');
        foreach ($finalPracticeArray as &$fp) {
            if (empty($fp['words']) && $batchUsedWords) $fp['batch_words'] = array_values($batchUsedWords);
        }
        unset($fp);

        $practiceSentencesJsonToSave = json_encode($finalPracticeArray, JSON_UNESCAPED_UNICODE);

        // 1. 儲存至候補清單 (改用處理過的新變數 $mainJpHtml 等)
        $stmt = $pdo->prepare("INSERT INTO waitlist (target_lang, original_input, translated_jp_html, translated_jp_plain, translated_tw, pattern_formula, grammar_point, practice_sentences) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            CURRENT_LANG, 
            $originalInput, $mainJpHtml, $mainJpPlain,
            $mainTw, $patternFormula, $grammarPoint,
            $practiceSentencesJsonToSave
        ]);
        $newWaitlistId = (int)$pdo->lastInsertId();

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

        // 從句庫健檢來的補句：直接打包進那一課，再回句庫健檢補下一批
        $returnLesson = returnLessonId($pdo, $_POST['return_lesson'] ?? 0);
        $packed = $returnLesson ? packWaitlistItems($pdo, [$newWaitlistId], $returnLesson) : 0;

        $pdo->commit();
        if ($returnLesson && $packed) {
            $n = count($finalPracticeArray) + 1;
            if (($_POST['return_to'] ?? '') === 'analysis') {
                header('Location: analysis.php?' . http_build_query(['msg' => "已把 {$n} 句放進這一課。"]));
            } elseif (($_POST['return_to'] ?? '') === 'manager') {
                // 從句子管理的 AI 報告任務卡來的：回報告，並把這張任務卡標成完成
                $q = ['msg' => "已把 {$n} 句放進這一課。", 'task_done' => mb_substr((string)($_POST['return_task'] ?? ''), 0, 40)];
                header('Location: audio_manager.php?' . http_build_query($q));
            } else {
                header('Location: library_check.php?tab=coverage&lesson=' . $returnLesson . '&packed=' . $n);
            }
            exit;
        }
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

// 處理「課本一鍵生成」第二步：依使用者確認過的句型句數與單字生成句子
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'textbook_combo') {
    $context = trim($_POST['lesson_context'] ?? '');
    $customPrompt = trim($_POST['custom_prompt'] ?? '');
    try {
        $plan = buildPatternPlan($_POST['plan_pattern'] ?? [], $_POST['plan_count'] ?? []);

        // 單字：掃描畫面送的是勾選的 vocab_words[]；重新執行畫面送的是文字框 vocab_text_src
        $vocabWords = array_values(array_filter(array_map('trim', (array)($_POST['vocab_words'] ?? [])), 'strlen'));
        if (empty($vocabWords) && trim($_POST['vocab_text_src'] ?? '') !== '') {
            $vocabWords = array_values(array_filter(array_map('trim', preg_split('/[、,，\n]+/u', $_POST['vocab_text_src'])), 'strlen'));
        }
        if (empty($plan) && empty($vocabWords)) throw new Exception("請至少保留一個句型或一個單字。");

        $vocabText = implode("、", $vocabWords);
        $generateCount = empty($plan) ? max(1, min(30, intval($_POST['generate_count'] ?? 10))) : 0;
        $resultData = $aiService->generateFromTextbookPages(null, null, '', $vocabText, $context, $generateCount, $customPrompt, $plan);

        // 句型涵蓋檢查：依每句標的句型，算出實際句數和原本設定的句數
        $norm = function ($t) { return preg_replace('/[\s　]+/u', '', (string)$t); };
        $coverage = [];
        foreach ($plan as $row) $coverage[$norm($row['pattern'])] = ['pattern' => $row['pattern'], 'planned' => $row['count'], 'actual' => 0];
        foreach ($resultData['practice_sentences'] ?? [] as $ps) {
            $key = $norm($ps['pattern'] ?? '');
            if (isset($coverage[$key])) $coverage[$key]['actual']++;
        }
        $resultData['pattern_coverage'] = array_values($coverage);

        // 記住這次的設定，讓「重新執行」可以直接微調
        $resultData['source_mode'] = 'textbook';
        $resultData['source_plan'] = $plan;
        $resultData['source_vocab_text'] = $vocabText;
        $resultData['source_context'] = $context;
        $resultData['return_lesson'] = returnLessonId($pdo, $_POST['return_lesson'] ?? 0);
        $resultData['return_to'] = in_array($_POST['return_to'] ?? '', ['manager', 'analysis'], true) ? $_POST['return_to'] : '';
        $resultData['return_task'] = mb_substr((string)($_POST['return_task'] ?? ''), 0, 40);
        $resultData['source_count'] = empty($plan) ? $generateCount : array_sum(array_column($plan, 'count'));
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