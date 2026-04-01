<?php
require_once 'db.php';
$config = require 'config.php';
require_once 'AiService.php'; 

$resultData = null;
$errorMessage = null;
$successMessage = null;

$aiService = new AiService($config);

// 判斷當前語言並設定介面文案變數
$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';
$searchPlaceholder = (CURRENT_LANG === 'en') ? '輸入情境句，例如：週末要不要一起去看電影？' : '輸入情境句，例如：晚上要不要去打球？';
$customPromptPlaceholder = (CURRENT_LANG === 'en') ? '例如：限用 CEFR A2 單字、限用商務正式場合內容...' : '例如：限用 N5 單字、限用大家說日語第一課內容...';

$quickRegen1Text = (CURRENT_LANG === 'en') ? '請用更簡單的單字 (A1程度)' : '請用更簡單的單字 (N5程度)';
$quickRegen2Text = (CURRENT_LANG === 'en') ? '請用稍微難一點的單字 (B1程度)' : '請用稍微難一點的單字 (N3程度)';
$quickRegen3Text = (CURRENT_LANG === 'en') ? '請改用極度正式的商務用語' : '請改用極度禮貌的商務敬語';

// 處理「儲存至候補清單」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save') {
    try {
        $selectedPractice = $_POST['selected_practice'] ?? [];
        $finalPracticeArray = [];
        foreach ($selectedPractice as $jsonStr) {
            $decoded = json_decode($jsonStr, true);
            if ($decoded) $finalPracticeArray[] = $decoded;
        }
        $practiceSentencesJsonToSave = json_encode($finalPracticeArray, JSON_UNESCAPED_UNICODE);

        $stmt = $pdo->prepare("INSERT INTO waitlist (target_lang, original_input, translated_jp_html, translated_jp_plain, translated_tw, pattern_formula, grammar_point, practice_sentences) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            CURRENT_LANG, 
            $_POST['original_input'], $_POST['translated_jp_html'], $_POST['translated_jp_plain'],
            $_POST['translated_tw'], $_POST['pattern_formula'], $_POST['grammar_point'],
            $practiceSentencesJsonToSave
        ]);
        $successMessage = "已成功加入候補清單。";
    } catch (Exception $e) {
        $errorMessage = "儲存失敗：" . $e->getMessage();
    }
}

// 處理「AI 查詢」或「再次生成」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'search' && !empty($_POST['sentence'])) {
    $inputSentence = trim($_POST['sentence']);
    $customPrompt = trim($_POST['custom_prompt'] ?? ''); 
    try {
        $resultData = $aiService->analyzeSentence($inputSentence, $customPrompt);
    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
    }
}

// 處理「AI 靈感推薦」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'recommend') {
    $customPrompt = trim($_POST['custom_prompt'] ?? ''); 
    try {
        $resultData = $aiService->generateRecommendation($customPrompt);
    } catch (Exception $e) {
        $errorMessage = "靈感生成失敗：" . $e->getMessage();
    }
}

// 撈取當前語言的候補清單數量
$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $langName ?>特訓系統 - 知識孵化器</title>
    <style>
        :root { 
            --primary-color: #0052cc; --primary-hover: #0047b3; --success-color: #00875a; --success-hover: #006644;
            --danger-color: #de350b; --bg-color: #f4f5f7; --card-bg: #ffffff; --text-main: #172b4d; 
            --text-muted: #5e6c84; --border-color: #dfe1e6; 
        }
        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); display: flex; align-items: center; }
        .navbar-nav { display: flex; align-items: center; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 32px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin-top: 0; margin-bottom: 16px; font-size: 1.1rem; font-weight: 600; color: var(--text-main); }
        
        .form-flex-container { display: flex; gap: 12px; }
        .search-group { display: flex; align-items: center; border: 2px solid var(--border-color); border-radius: 4px; background: #fff; overflow: hidden; flex-grow: 1; }
        .search-group:focus-within { border-color: var(--primary-color); }

        .btn-voice { background: transparent; border: none; color: var(--text-muted); padding: 12px 16px; cursor: pointer; display: flex; align-items: center; justify-content: center; }
        .btn-voice:hover { color: var(--primary-color); background-color: #fafbfc; }
        .btn-voice.recording { color: var(--danger-color); animation: pulse 1.5s infinite; }
        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.5; } 100% { opacity: 1; } }

        .search-input { flex-grow: 1; padding: 14px 12px 14px 0; border: none; font-size: 1rem; outline: none; color: var(--text-main); }
        
        .btn { padding: 12px 24px; background: var(--primary-color); color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: 600; font-size: 0.95rem; transition: background-color 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-success { background: var(--success-color); width: 100%; margin-top: 24px; }
        .btn-success:hover { background: var(--success-hover); }

        .advanced-options { background: #fafbfc; border: 1px dashed var(--border-color); border-radius: 4px; padding: 10px 16px; display: flex; align-items: center; gap: 12px; margin-top: 12px; }
        .advanced-options input { flex-grow: 1; border: none; background: transparent; outline: none; font-size: 0.9rem; color: var(--text-main); width: 100%; }
        
        .history-container { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .history-pill { background: #ebecf0; color: #5e6c84; padding: 4px 12px; border-radius: 12px; font-size: 0.8rem; cursor: pointer; transition: 0.2s; font-weight: 500; }
        .history-pill:hover { background: var(--primary-color); color: white; }

        .quick-btn { background: white; border: 1px solid var(--border-color); color: var(--text-muted); padding: 6px 12px; border-radius: 16px; font-size: 0.85rem; cursor: pointer; transition: 0.2s; white-space: nowrap; }
        .quick-btn:hover { border-color: var(--primary-color); color: var(--primary-color); background: #e9f2ff; }

        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }
        .alert-info { background: #e9f2ff; color: #172b4d; border-color: #b3d4ff; border-left-color: var(--primary-color); }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); }
        
        .result-section { margin-bottom: 24px; }
        .jp-main-text { font-size: 1.75rem; font-weight: 600; margin-bottom: 8px; }
        .tw-sub-text { color: var(--text-muted); font-size: 1.05rem; }

        .formula-box { background: #fafbfc; border: 1px solid var(--border-color); padding: 16px 20px; border-radius: 6px; }
        .formula-label { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; margin-bottom: 4px; }
        .formula-content { font-weight: 600; color: var(--text-main); font-size: 1.1rem; margin-bottom: 12px; }
        
        .section-title { font-size: 1rem; font-weight: 600; color: var(--text-main); margin-bottom: 16px; border-bottom: 1px solid var(--border-color); padding-bottom: 8px; }

        .icon { width: 20px; height: 20px; stroke-width: 2; stroke: currentColor; fill: none; stroke-linecap: round; stroke-linejoin: round; }

        #loadingOverlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.85); backdrop-filter: blur(3px); z-index: 9999; flex-direction: column; justify-content: center; align-items: center; }
        .spinner { width: 48px; height: 48px; border: 5px solid #e9f2ff; border-top: 5px solid var(--primary-color); border-radius: 50%; animation: spin 1s linear infinite; margin-bottom: 16px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        @media (max-width: 600px) {
            .navbar { flex-direction: column; height: auto; padding: 15px 20px; gap: 15px; }
            .navbar-nav { width: 100%; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
            .form-flex-container { flex-direction: column; }
            .btn { width: 100%; }
            .advanced-options { flex-direction: column; align-items: flex-start; gap: 8px; padding: 12px; }
            .advanced-options input { padding: 4px 0; }
        }
    </style>
</head>
<body>

    <div id="loadingOverlay">
        <div class="spinner"></div>
        <div style="font-size: 1.1rem; font-weight: 600; color: var(--text-main);">AI 語意解構中，請稍候...</div>
    </div>

    <nav class="navbar">
        <div class="navbar-brand">
            知識孵化器
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link active">AI 查詢台</a>
            <a href="waitlist.php" class="nav-link">候補清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="audio_manager.php" class="nav-link">語音管理</a>
        </div>
    </nav>

    <div class="container">
        
        <div style="display: flex; justify-content: flex-end; margin-bottom: 24px;">
            <a href="audio_manager.php" class="btn" style="background: white; color: var(--text-main); border: 1px solid var(--border-color); font-size: 0.9rem; padding: 8px 16px;">
                <span style="margin-right: 6px;">⚙️</span> 進入語音資產管理
            </a>
        </div>

        <?php if ($successMessage): ?>
            <div class='alert alert-success' style="display: flex; justify-content: space-between; align-items: center;">
                <span><?= $successMessage ?></span>
                <a href="waitlist.php" class="btn" style="background: var(--success-color); padding: 8px 16px; font-size: 0.9rem;">前往打包 ➔</a>
            </div>
        <?php endif; ?>
        <?php if ($errorMessage) echo "<div class='alert alert-error'>{$errorMessage}</div>"; ?>
        <?php if ($waitlistCount > 0 && !$successMessage): ?>
            <div class="alert alert-info" style="display: flex; justify-content: space-between; align-items: center; padding: 16px 24px;">
                <div><strong style="color: var(--primary-color);">💡 整理提醒：</strong> 您的<?= $langName ?>清單目前有 <strong><?= $waitlistCount ?></strong> 個句型包尚未歸檔。</div>
                <a href="waitlist.php" class="btn btn-primary" style="padding: 8px 16px; font-size: 0.9rem;">檢視與打包</a>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 class="card-header"><?= $langName ?>語境查詢與解構</h2>
            <form method="POST" id="searchForm" onsubmit="saveHistory()">
                <input type="hidden" name="action" value="search">
                <div class="form-flex-container" style="margin-bottom: 12px;">
                    <div class="search-group">
                        <button type="button" class="btn-voice" id="btn-voice" onclick="startDictation()"><svg class="icon" viewBox="0 0 24 24"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"></path><path d="M19 10v2a7 7 0 0 1-14 0v-2"></path><line x1="12" y1="19" x2="12" y2="22"></line></svg></button>
                        <input type="text" name="sentence" id="searchInput" class="search-input" placeholder="<?= $searchPlaceholder ?>" required>
                    </div>
                    <button type="submit" class="btn btn-primary" onclick="showLoading()">查詢</button>
                </div>

                <div class="advanced-options">
                    <span style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); white-space: nowrap;">進階條件</span>
                    <input type="text" name="custom_prompt" id="customPromptInput" placeholder="<?= $customPromptPlaceholder ?>">
                </div>
                
                <div class="history-container" id="history-container"></div>
            </form>

            <div style="margin-top: 16px; display: flex; justify-content: flex-end;">
                <button type="button" class="btn" style="background: transparent; color: var(--primary-color); border: 1px solid var(--primary-color); padding: 8px 16px; font-size: 0.9rem;" onclick="triggerRecommendation()">
                    <svg class="icon" viewBox="0 0 24 24" style="margin-right: 6px;"><path d="M9 21h6"></path><path d="M10 21v-2c0-1.1.9-2 2-2h0c1.1 0 2 .9 2 2v2"></path><path d="M12 17c-2.76 0-5-2.24-5-5 0-1.42.59-2.7 1.54-3.61C9.47 7.49 10 6.27 10 5c0-1.1.9-2 2-2h0c1.1 0 2 .9 2 2 0 1.27.53 2.49 1.46 3.39C16.41 9.3 17 10.58 17 12c0 2.76-2.24 5-5 5z"></path></svg>
                    不知道查什麼？給點靈感
                </button>
            </div>
        </div>

        <?php if ($resultData): ?>
            <div class="card">
                <div class="result-section">
                    <div class="jp-main-text"><?= $resultData['translated_jp_html'] ?></div>
                    <div class="tw-sub-text"><?= htmlspecialchars($resultData['translated_tw']) ?></div>
                </div>

                <div class="result-section formula-box">
                    <div class="formula-label">核心句型框架</div>
                    <div class="formula-content"><?= htmlspecialchars($resultData['pattern_formula']) ?></div>
                    <p style="font-size: 0.95rem; color: var(--text-muted); margin: 0;"><?= htmlspecialchars($resultData['grammar_point']) ?></p>
                </div>

                <div style="margin-bottom: 24px; padding: 20px; background: #f4f5f7; border-radius: 6px; border: 1px dashed #c1c7d0;">
                    <div class="section-title" style="border:none; margin-bottom: 8px;">✨ 對結果不滿意？再次調整</div>
                    <form method="POST" id="regenerateForm" onsubmit="saveRegenHistory()">
                        <input type="hidden" name="action" value="search">
                        <input type="hidden" name="sentence" value="<?= htmlspecialchars($resultData['original_input']) ?>">
                        
                        <div style="display: flex; gap: 8px; margin-bottom: 12px; flex-wrap: wrap;">
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen1Text ?>')">簡單一點</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen2Text ?>')">難一點</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('請換一批完全不同的替換單字')">換單字</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen3Text ?>')">正式商務</button>
                        </div>
                        
                        <div style="display: flex; gap: 8px;">
                            <input type="text" name="custom_prompt" id="regenPromptInput" placeholder="或自行輸入調整條件..." class="search-input" style="background: white; border: 1px solid var(--border-color); border-radius: 4px; padding-left: 12px;">
                            <button type="submit" class="btn btn-primary" onclick="showLoading()">重新生成</button>
                        </div>
                    </form>
                </div>

                <form method="POST">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="original_input" value="<?= htmlspecialchars($resultData['original_input']) ?>">
                    <input type="hidden" name="translated_jp_html" value="<?= htmlspecialchars($resultData['translated_jp_html']) ?>">
                    <input type="hidden" name="translated_jp_plain" value="<?= htmlspecialchars($resultData['translated_jp_plain']) ?>">
                    <input type="hidden" name="translated_tw" value="<?= htmlspecialchars($resultData['translated_tw']) ?>">
                    <input type="hidden" name="pattern_formula" value="<?= htmlspecialchars($resultData['pattern_formula']) ?>">
                    <input type="hidden" name="grammar_point" value="<?= htmlspecialchars($resultData['grammar_point']) ?>">

                    <div class="result-section">
                        <div class="section-title">衍生情境練習 <span style="font-size: 0.85rem; color: var(--text-muted); font-weight: normal;">(勾選想保留的句子)</span></div>
                        <div style="display: flex; flex-direction: column; gap: 10px;">
                            <?php foreach ($resultData['practice_sentences'] as $ps): ?>
                                <label style="display: flex; align-items: flex-start; gap: 12px; padding: 16px; border: 1px solid var(--border-color); border-radius: 6px; cursor: pointer; background: #fafbfc;">
                                    <div style="padding-top: 2px;">
                                        <input type="checkbox" name="selected_practice[]" value="<?= htmlspecialchars(json_encode($ps, JSON_UNESCAPED_UNICODE)) ?>" checked style="width: 18px; height: 18px; cursor: pointer;">
                                    </div>
                                    <div style="flex-grow: 1;">
                                        <div style="font-size: 1.2rem; font-weight: 600; margin-bottom: 4px;"><?= $ps['jp_html'] ?></div>
                                        <div style="font-size: 0.95rem; color: var(--text-muted);"><?= htmlspecialchars($ps['tw']) ?></div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-success">將主句與勾選的練習句存入<?= $langName ?>候補清單</button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <script>
        // 歷史紀錄系統 (針對不同語言使用不同的 Key 儲存，避免日英文混在一起)
        const HISTORY_KEY = 'ai_prompt_history_<?= CURRENT_LANG ?>';

        function loadHistory() {
            const container = document.getElementById('history-container');
            if (!container) return;
            let history = JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]');
            container.innerHTML = '';
            
            if(history.length > 0) {
                let label = document.createElement('span');
                label.style.cssText = 'font-size: 0.8rem; color: var(--text-muted); margin-top: 5px; margin-right: 4px;';
                label.innerText = '近期條件：';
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
            
            form.appendChild(actionInput);
            form.appendChild(customPromptInput);
            document.body.appendChild(form);
            form.submit();
        }

        function startDictation() {
            if (window.SpeechRecognition || window.webkitSpeechRecognition) {
                const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
                const recognition = new SpeechRecognition();
                const btnVoice = document.getElementById('btn-voice');
                const searchInput = document.getElementById('searchInput');
                
                recognition.lang = 'zh-TW';
                recognition.onstart = function() { btnVoice.classList.add('recording'); searchInput.placeholder = "聆聽中..."; };
                recognition.onresult = function(e) { searchInput.value = e.results[0][0].transcript; showLoading(); document.getElementById('searchForm').submit(); };
                recognition.onerror = function() { btnVoice.classList.remove('recording'); };
                recognition.onend = function() { btnVoice.classList.remove('recording'); };
                recognition.start();
            } else {
                alert("瀏覽器尚未支援語音辨識功能。");
            }
        }
    </script>
</body>
</html>