<?php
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
    exit;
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
        $practiceSentencesJsonToSave = json_encode($finalPracticeArray, JSON_UNESCAPED_UNICODE);

        // 1. 儲存至候補清單
        $stmt = $pdo->prepare("INSERT INTO waitlist (target_lang, original_input, translated_jp_html, translated_jp_plain, translated_tw, pattern_formula, grammar_point, practice_sentences) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            CURRENT_LANG, 
            $_POST['original_input'], $_POST['translated_jp_html'], $_POST['translated_jp_plain'],
            $_POST['translated_tw'], $_POST['pattern_formula'], $_POST['grammar_point'],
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
    try {
        if (empty($vocabList)) throw new Exception("請提供需處理的文字內容。");
        $resultData = $aiService->compressVocabIntoSentences($vocabList, $context);
    } catch (Exception $e) {
        $errorMessage = "資料處理失敗：" . $e->getMessage();
    }
}

// 處理「靈感推薦」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'recommend') {
    $customPrompt = trim($_POST['custom_prompt'] ?? ''); 
    // 🚀 接收 generate_count 參數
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

?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $langName ?>內容解析台 - 語言加強中心</title>
    <style>
        :root { 
            --primary-color: #0052cc; --primary-hover: #0047b3; --success-color: #00875a; --success-hover: #006644;
            --danger-color: #de350b; --bg-color: #f4f5f7; --card-bg: #ffffff; --text-main: #172b4d; 
            --text-muted: #5e6c84; --border-color: #dfe1e6; 
        }
        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 4px; padding: 32px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin-top: 0; margin-bottom: 16px; font-size: 1.1rem; font-weight: 600; color: var(--text-main); text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid var(--border-color); padding-bottom: 12px;}
        
        .form-group { margin-bottom: 16px; }
        .form-label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.02em; }
        
        .input-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; box-sizing: border-box; outline: none; background: #fff; transition: border-color 0.2s; }
        .input-control:focus { border-color: var(--primary-color); }
        textarea.input-control { resize: vertical; min-height: 80px; }

        .flex-row { display: flex; gap: 12px; align-items: flex-start; }
        
        .btn { padding: 10px 20px; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: 600; font-size: 0.95rem; transition: background-color 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-primary { background: var(--primary-color); }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-secondary { background: white; color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-secondary:hover { background: #fafbfc; border-color: #c1c7d0; }
        .btn-success { background: var(--success-color); }
        .btn-success:hover { background: var(--success-hover); }
        .btn-block { width: 100%; margin-top: 16px; }

        .quick-btn { background: white; border: 1px solid var(--border-color); color: var(--text-muted); padding: 6px 12px; border-radius: 16px; font-size: 0.85rem; cursor: pointer; transition: 0.2s; white-space: nowrap; margin-bottom: 6px; }
        .quick-btn:hover { border-color: var(--primary-color); color: var(--primary-color); background: #e9f2ff; }

        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }
        .alert-info { background: #e9f2ff; color: #172b4d; border-color: #b3d4ff; border-left-color: var(--primary-color); display: flex; justify-content: space-between; align-items: center; }
        
        .history-pill { display: inline-block; background: #ebecf0; color: #5e6c84; padding: 4px 12px; border-radius: 4px; font-size: 0.8rem; cursor: pointer; transition: 0.2s; font-weight: 500; margin-right: 6px; margin-bottom: 6px; }
        .history-pill:hover { background: var(--primary-color); color: white; }

        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); }
        
        .result-section { margin-bottom: 24px; }
        .jp-main-text { font-size: 1.5rem; font-weight: 600; margin-bottom: 8px; }
        .tw-sub-text { color: var(--text-muted); font-size: 1rem; }

        .formula-box { background: #fafbfc; border: 1px solid var(--border-color); padding: 16px 20px; border-radius: 4px; }
        .formula-label { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; margin-bottom: 4px; }
        .formula-content { font-weight: 600; color: var(--text-main); font-size: 1.05rem; margin-bottom: 12px; }
        
        .section-title { font-size: 1rem; font-weight: 600; color: var(--text-main); margin-bottom: 16px; border-bottom: 1px solid var(--border-color); padding-bottom: 8px; }

        .file-upload-wrapper { position: relative; overflow: hidden; display: inline-block; }
        .file-upload-wrapper input[type=file] { font-size: 100px; position: absolute; left: 0; top: 0; opacity: 0; cursor: pointer; height: 100%; }

        #loadingOverlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.9); z-index: 9999; flex-direction: column; justify-content: center; align-items: center; }
        .spinner { width: 40px; height: 40px; border: 4px solid #e9f2ff; border-top: 4px solid var(--primary-color); border-radius: 50%; animation: spin 1s linear infinite; margin-bottom: 16px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; padding: 4px 0; }
            
            .flex-row { flex-direction: column; }
        }
    </style>
</head>
<body>

    <div id="loadingOverlay">
        <div class="spinner"></div>
        <div style="font-size: 1rem; font-weight: 600; color: var(--text-main);">系統處理中，請稍候...</div>
    </div>

    <nav class="navbar">
        <div class="navbar-brand">
            語言加強中心
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link active">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">逐句特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="vocab_manager.php" class="nav-link">單字管理</a>
            <a href="audio_manager.php" class="nav-link">句子管理</a>
        </div>
    </nav>

    <div class="container">

        <?php if ($successMessage): ?>
            <div class='alert alert-success' style="display: flex; justify-content: space-between; align-items: center;">
                <span><?= $successMessage ?></span>
            </div>
        <?php endif; ?>
        <?php if ($errorMessage) echo "<div class='alert alert-error'>{$errorMessage}</div>"; ?>
        <?php if ($waitlistCount > 0 && !$successMessage): ?>
            <div class="alert alert-info">
                <div>系統提示：您的<?= $langName ?>資料庫有 <strong><?= $waitlistCount ?></strong> 筆項目等待歸檔。</div>
                <a href="waitlist.php" class="btn btn-primary" style="padding: 6px 12px; font-size: 0.85rem;">檢視</a>
            </div>
        <?php endif; ?>

        <div class="card" style="border-left: 4px solid var(--primary-color);">
            <h2 class="card-header">OCR 影像解析模組</h2>
            
            <div class="form-group">
                <span class="form-label">步驟一：影像輸入</span>
                <div class="file-upload-wrapper">
                    <button class="btn btn-secondary" type="button" onclick="document.getElementById('cameraInput').click()">開啟相機或上傳圖片</button>
                    <input type="file" accept="image/*" id="cameraInput" onchange="previewAndProcessImage(this)">
                </div>
                <div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 6px;">支援實體教材拍攝或截圖上傳。</div>
            </div>

            <div id="editorArea" style="display:none; margin-top: 24px; border-top: 1px solid var(--border-color); padding-top: 20px;">
                <div class="form-group">
                    <label class="form-label">步驟二：資料核對與編輯</label>
                    <textarea id="extractedText" class="input-control" rows="5"></textarea>
                    <div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 6px;">可手動修正辨識錯誤，或刪除已熟悉的內容。</div>
                </div>
                
                <div class="form-group">
                    <label class="form-label">選擇處理引擎參數</label>
                    <div class="flex-row" style="margin-bottom: 12px;">
                        <div style="flex: 1;">
                            <input type="text" id="commonContext" class="input-control" placeholder="情境/文法條件設定 (例如: 商務情境)">
                        </div>
                        <div style="width: 150px;">
                            <input type="number" id="commonCount" class="input-control" value="5" min="1" max="10" placeholder="生成數量">
                        </div>
                    </div>
                </div>

                <div class="flex-row">
                    <button type="button" class="btn btn-primary" style="flex: 1;" onclick="routeToAction('vocab_compress')">送入單字壓縮引擎</button>
                    <button type="button" class="btn btn-secondary" style="flex: 1;" onclick="routeToAction('search')">送入句型解構引擎</button>
                </div>
                
                <div style="margin-top: 12px; padding-top: 12px; border-top: 1px dashed var(--border-color);">
                    <button type="button" class="btn btn-success" style="width: 100%;" onclick="routeToAction('save_vocab_direct')">僅直接存入單字庫 (不生成句子)</button>
                </div>
            </div>
        </div>

        <form id="routingForm" method="POST" style="display: none;">
            <input type="hidden" name="action" id="routeAction">
            <input type="hidden" name="sentence" id="routeSentence">
            <input type="hidden" name="vocab_list" id="routeVocab">
            <input type="hidden" name="lesson_context" id="routeContext1">
            <input type="hidden" name="custom_prompt" id="routeContext2">
            <input type="hidden" name="generate_count" id="routeCount">
            <input type="hidden" name="vocab_text" id="routeVocabText">
        </form>

        <div class="card">
            <h2 class="card-header">智能文字解構模組</h2>
            <form method="POST" id="searchForm" onsubmit="saveHistory()">
                <input type="hidden" name="action" value="search">
                
                <div class="form-group">
                    <label class="form-label">來源文字</label>
                    <textarea name="sentence" id="searchInput" class="input-control" placeholder="<?= $searchPlaceholder ?>" required></textarea>
                </div>

                <div class="flex-row">
                    <div class="form-group" style="flex: 3;">
                        <label class="form-label">進階條件設定</label>
                        <input type="text" name="custom_prompt" id="customPromptInput" class="input-control" placeholder="<?= $customPromptPlaceholder ?>">
                    </div>
                    <div class="form-group" style="flex: 1;">
                        <label class="form-label">衍生句數量</label>
                        <input type="number" name="generate_count" id="generateCountInput" class="input-control" value="3" min="1" max="10">
                    </div>
                </div>
                
                <div id="history-container" style="margin-bottom: 16px;"></div>

                <div class="flex-row">
                    <button type="submit" class="btn btn-primary" style="flex: 1;" onclick="showLoading()">執行句型解構</button>
                    <button type="button" class="btn btn-secondary" onclick="triggerRecommendation()">隨機情境生成</button>
                </div>
            </form>
        </div>

        <?php if ($resultData): ?>
            <div class="card" id="resultCard">
                <div class="result-section">
                    <div class="jp-main-text"><?= safeString($resultData['translated_jp_html']) ?></div>
                    <div class="tw-sub-text"><?= htmlspecialchars(safeString($resultData['translated_tw']), ENT_QUOTES, 'UTF-8') ?></div>
                </div>

                <div class="result-section formula-box">
                    <div class="formula-label">系統分析模型</div>
                    <div class="formula-content"><?= htmlspecialchars(safeString($resultData['pattern_formula']), ENT_QUOTES, 'UTF-8') ?></div>
                    <p style="font-size: 0.95rem; color: var(--text-muted); margin: 0;"><?= htmlspecialchars(safeString($resultData['grammar_point']), ENT_QUOTES, 'UTF-8') ?></p>
                </div>

                <?php if (!empty($resultData['usage_analysis'])): ?>
                    <div style="margin-bottom: 24px; padding: 16px 20px; background: #fff; border: 1px solid var(--border-color); border-radius: 4px; box-shadow: 0 1px 2px rgba(9,30,66,0.03);">
                        <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 12px; text-transform: uppercase; letter-spacing: 0.02em;">單字涵蓋率檢查</div>
                        
                        <?php if (!empty($resultData['usage_analysis']['used_words'])): ?>
                            <div style="margin-bottom: 10px;">
                                <span style="font-size: 0.85rem; color: var(--success-color); font-weight: 600; margin-right: 8px;">已涵蓋單字：</span>
                                <?php foreach ($resultData['usage_analysis']['used_words'] as $w): ?>
                                    <span style="display: inline-block; background: #e3fcef; color: #006644; padding: 4px 10px; border-radius: 4px; font-size: 0.85rem; margin-right: 6px; margin-bottom: 6px; font-weight: 500;"><?= htmlspecialchars(safeString($w), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        
                        <?php if (!empty($resultData['usage_analysis']['missed_words'])): ?>
                            <div>
                                <span style="font-size: 0.85rem; color: var(--danger-color); font-weight: 600; margin-right: 8px;">未涵蓋單字：</span>
                                <?php foreach ($resultData['usage_analysis']['missed_words'] as $w): ?>
                                    <span style="display: inline-block; background: #ffebe6; color: #de350b; padding: 4px 10px; border-radius: 4px; font-size: 0.85rem; margin-right: 6px; margin-bottom: 6px; font-weight: 500;"><?= htmlspecialchars(safeString($w), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div style="margin-bottom: 24px; padding: 20px; background: #f4f5f7; border-radius: 4px; border: 1px dashed var(--border-color);">
                    <div class="section-title" style="border:none; margin-bottom: 8px;">參數調整與重試</div>
                    <form method="POST" id="regenerateForm" onsubmit="saveRegenHistory()">
                        <input type="hidden" name="action" value="search">
                        <input type="hidden" name="sentence" value="<?= htmlspecialchars(safeString($resultData['original_input']), ENT_QUOTES, 'UTF-8') ?>">
                        
                        <div style="display: flex; gap: 8px; margin-bottom: 12px; flex-wrap: wrap;">
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen1Text ?>')">基礎單字</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen2Text ?>')">進階單字</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('請換一批完全不同的替換單字')">更換字彙</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen3Text ?>')">正式商務</button>
                        </div>
                        
                        <div class="flex-row">
                            <input type="text" name="custom_prompt" id="regenPromptInput" placeholder="輸入其他調整條件..." class="input-control" style="flex: 2;">
                            <input type="number" name="generate_count" class="input-control" value="3" min="1" max="10" style="flex: 1;">
                            <button type="submit" class="btn btn-primary" onclick="showLoading()">重新執行</button>
                        </div>
                    </form>
                </div>

                <form method="POST">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="original_input" value="<?= htmlspecialchars(safeString($resultData['original_input']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="translated_jp_html" value="<?= htmlspecialchars(safeString($resultData['translated_jp_html']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="translated_jp_plain" value="<?= htmlspecialchars(safeString($resultData['translated_jp_plain']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="translated_tw" value="<?= htmlspecialchars(safeString($resultData['translated_tw']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="pattern_formula" value="<?= htmlspecialchars(safeString($resultData['pattern_formula']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="grammar_point" value="<?= htmlspecialchars(safeString($resultData['grammar_point']), ENT_QUOTES, 'UTF-8') ?>">
                    
                    <input type="hidden" name="used_words_json" value="<?= htmlspecialchars(json_encode($resultData['usage_analysis']['used_words'] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="missed_words_json" value="<?= htmlspecialchars(json_encode($resultData['usage_analysis']['missed_words'] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">

                    <div class="result-section">
                        <div class="section-title">生成資料庫明細</div>
                        <div style="display: flex; flex-direction: column; gap: 10px;">
                            <?php foreach ($resultData['practice_sentences'] as $ps): ?>
                                <label style="display: flex; align-items: flex-start; gap: 12px; padding: 16px; border: 1px solid var(--border-color); border-radius: 4px; cursor: pointer; background: #fafbfc;">
                                    <div style="padding-top: 2px;">
                                        <input type="checkbox" name="selected_practice[]" value="<?= htmlspecialchars(json_encode($ps, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" checked style="width: 16px; height: 16px; cursor: pointer;">
                                    </div>
                                    <div style="flex-grow: 1;">
                                        <div style="font-size: 1.15rem; font-weight: 600; margin-bottom: 4px;"><?= safeString($ps['jp_html']) ?></div>
                                        <div style="font-size: 0.95rem; color: var(--text-muted);"><?= htmlspecialchars(safeString($ps['tw']), ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-success btn-block">確認存入資料庫</button>
                </form>
            </div>
            
            <script>
                // 結果產出後自動捲動至結果區塊
                document.getElementById('resultCard').scrollIntoView({ behavior: 'smooth' });
            </script>
        <?php endif; ?>
    </div>

    <script>
        const HISTORY_KEY = 'ai_prompt_history_<?= CURRENT_LANG ?>';

        function loadHistory() {
            const container = document.getElementById('history-container');
            if (!container) return;
            let history = JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]');
            container.innerHTML = '';
            
            if(history.length > 0) {
                let label = document.createElement('span');
                label.style.cssText = 'font-size: 0.8rem; color: var(--text-muted); margin-top: 5px; margin-right: 4px;';
                label.innerText = '近期條件設定：';
                container.appendChild(label);
            }

            history.forEach(item => {
                let pill = document.createElement('span');
                pill.className = 'history-pill';
                pill.innerText = item;
                pill.onclick = () => { document.getElementById('customPromptInput').value = item; };
                container.appendChild(pill);
            });
        }

        function saveHistoryText(val) {
            if (!val) return;
            let history = JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]');
            history = history.filter(item => item !== val); 
            history.unshift(val); 
            if (history.length > 4) history.pop(); 
            localStorage.setItem(HISTORY_KEY, JSON.stringify(history));
        }

        function saveHistory() {
            const val = document.getElementById('customPromptInput').value.trim();
            saveHistoryText(val);
        }

        function saveRegenHistory() {
            const val = document.getElementById('regenPromptInput').value.trim();
            saveHistoryText(val);
        }

        window.onload = loadHistory;

        function quickRegen(promptText) {
            document.getElementById('regenPromptInput').value = promptText;
            showLoading();
            saveRegenHistory();
            document.getElementById('regenerateForm').submit();
        }

        function showLoading() { document.getElementById('loadingOverlay').style.display = 'flex'; }

        // 🚀 將數量也傳給隨機推薦的方法
        function triggerRecommendation() {
            showLoading();
            saveHistory(); 
            const form = document.createElement('form');
            form.method = 'POST';
            
            const actionInput = document.createElement('input');
            actionInput.type = 'hidden';
            actionInput.name = 'action';
            actionInput.value = 'recommend';
            
            const customPromptInput = document.createElement('input');
            customPromptInput.type = 'hidden';
            customPromptInput.name = 'custom_prompt';
            customPromptInput.value = document.getElementById('customPromptInput').value;

            const countInput = document.createElement('input');
            countInput.type = 'hidden';
            countInput.name = 'generate_count';
            countInput.value = document.getElementById('generateCountInput').value || 3;
            
            form.appendChild(actionInput);
            form.appendChild(customPromptInput);
            form.appendChild(countInput);
            
            document.body.appendChild(form);
            form.submit();
        }

        function previewAndProcessImage(input) {
            if (input.files && input.files[0]) {
                const file = input.files[0];
                const reader = new FileReader();
                
                reader.onload = function(e) {
                    showLoading();
                    
                    const formData = new FormData();
                    formData.append('action', 'ocr');
                    formData.append('image_base64', e.target.result);
                    formData.append('mime_type', file.type);
                    
                    fetch('dashboard.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        document.getElementById('loadingOverlay').style.display = 'none';
                        if (data.success) {
                            document.getElementById('editorArea').style.display = 'block';
                            document.getElementById('extractedText').value = data.text;
                        } else {
                            alert("解析失敗：" + (data.error || "未知錯誤"));
                        }
                    })
                    .catch(error => {
                        document.getElementById('loadingOverlay').style.display = 'none';
                        alert("通訊失敗，請檢查網路連線。");
                    });
                };
                reader.readAsDataURL(file);
            }
        }

        function routeToAction(actionType) {
            const textContent = document.getElementById('extractedText').value.trim();
            const contextContent = document.getElementById('commonContext').value.trim();
            const genCount = document.getElementById('commonCount').value;

            if (!textContent) {
                alert("文字內容不得為空。");
                return;
            }

            document.getElementById('routeAction').value = actionType;
            
            if (actionType === 'vocab_compress') {
                document.getElementById('routeVocab').value = textContent;
                document.getElementById('routeContext1').value = contextContent;
                document.getElementById('routeCount').value = genCount;
                showLoading();
            } else if (actionType === 'search') {
                document.getElementById('routeSentence').value = textContent;
                document.getElementById('routeContext2').value = contextContent;
                document.getElementById('routeCount').value = genCount;
                showLoading();
            } else if (actionType === 'save_vocab_direct') {
                document.getElementById('routeVocabText').value = textContent;
            }

            document.getElementById('routingForm').submit();
        }
    </script>
</body>
</html>