<?php
require_once 'db.php';
$config = require 'config.php';
require_once 'AiService.php'; 

$resultData = null;
$errorMessage = null;
$successMessage = null;

$aiService = new AiService($config);

// 處理「儲存至候補清單」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save') {
    try {
        // 處理使用者勾選的衍生句
        $selectedPractice = $_POST['selected_practice'] ?? [];
        $finalPracticeArray = [];
        
        foreach ($selectedPractice as $jsonStr) {
            $decoded = json_decode($jsonStr, true);
            if ($decoded) {
                $finalPracticeArray[] = $decoded;
            }
        }
        
        // 重新打包成 JSON 字串
        $practiceSentencesJsonToSave = json_encode($finalPracticeArray, JSON_UNESCAPED_UNICODE);

        $stmt = $pdo->prepare("INSERT INTO waitlist (original_input, translated_jp_html, translated_jp_plain, translated_tw, pattern_formula, grammar_point, practice_sentences) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $_POST['original_input'],
            $_POST['translated_jp_html'],
            $_POST['translated_jp_plain'],
            $_POST['translated_tw'],
            $_POST['pattern_formula'],
            $_POST['grammar_point'],
            $practiceSentencesJsonToSave // 存入過濾後的結果
        ]);
        $successMessage = "已成功加入候補清單。";
    } catch (Exception $e) {
        $errorMessage = "儲存失敗：" . $e->getMessage();
    }
}

// 處理「AI 查詢」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'search' && !empty($_POST['sentence'])) {
    $inputSentence = trim($_POST['sentence']);
    $customPrompt = trim($_POST['custom_prompt'] ?? ''); // 接收客製化條件
    
    try {
        // 將客製化條件傳遞給 AiService
        $resultData = $aiService->analyzeSentence($inputSentence, $customPrompt);
    } catch (Exception $e) {
        $errorMessage = $e->getMessage();
    }
}

// 處理「AI 靈感推薦」的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'recommend') {
    try {
        // 直接呼叫我們剛寫好的推薦函數，不需要傳入句子
        $resultData = $aiService->generateRecommendation();
    } catch (Exception $e) {
        $errorMessage = "靈感生成失敗：" . $e->getMessage();
    }
}

// 撈取目前的候補清單數量
$waitlistCount = $pdo->query("SELECT COUNT(*) FROM waitlist WHERE status = 0")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>語言特訓系統 - 知識孵化器</title>
    <style>
        :root { 
            --primary-color: #0052cc; 
            --primary-hover: #0047b3; 
            --success-color: #00875a;
            --success-hover: #006644;
            --danger-color: #de350b;
            --bg-color: #f4f5f7; 
            --card-bg: #ffffff; 
            --text-main: #172b4d; 
            --text-muted: #5e6c84;
            --border-color: #dfe1e6; 
        }
        
        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background: var(--bg-color); 
            color: var(--text-main); 
            margin: 0; 
            padding: 0; 
            line-height: 1.5; 
        }

        /* 頂部導航列 */
        .navbar {
            background-color: var(--card-bg);
            border-bottom: 1px solid var(--border-color);
            padding: 0 24px;
            height: 64px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03);
        }

        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; }
        .navbar-nav { display: flex; align-items: center; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 32px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin-top: 0; margin-bottom: 16px; font-size: 1.1rem; font-weight: 600; color: var(--text-main); }
        
        .form-flex-container { display: flex; gap: 12px; }
        .search-group { display: flex; align-items: center; border: 2px solid var(--border-color); border-radius: 4px; transition: border-color 0.2s; background: #fff; overflow: hidden; flex-grow: 1; }
        .search-group:focus-within { border-color: var(--primary-color); }

        .btn-voice { background: transparent; border: none; color: var(--text-muted); padding: 12px 16px; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: color 0.2s, background-color 0.2s; }
        .btn-voice:hover { color: var(--primary-color); background-color: #fafbfc; }
        .btn-voice.recording { color: var(--danger-color); animation: pulse 1.5s infinite; }
        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.5; } 100% { opacity: 1; } }

        .search-input { flex-grow: 1; padding: 14px 12px 14px 0; border: none; font-size: 1rem; outline: none; color: var(--text-main); }
        .search-input::placeholder { color: #a5adba; }

        .btn { padding: 12px 24px; background: var(--primary-color); color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: 600; font-size: 0.95rem; transition: background-color 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-success { background: var(--success-color); width: 100%; margin-top: 24px; }
        .btn-success:hover { background: var(--success-hover); }
        
        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }
        .alert-info { background: #e9f2ff; color: #172b4d; border-color: #b3d4ff; border-left-color: var(--primary-color); }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); letter-spacing: 0; }
        
        .result-section { margin-bottom: 24px; }
        .result-section:last-child { margin-bottom: 0; }
        .jp-main-text { font-size: 1.75rem; font-weight: 600; margin-bottom: 8px; letter-spacing: 0.02em; }
        .tw-sub-text { color: var(--text-muted); font-size: 1.05rem; }

        .formula-box { background: #fafbfc; border: 1px solid var(--border-color); padding: 16px 20px; border-radius: 6px; }
        .formula-label { font-size: 0.85rem; text-transform: uppercase; color: var(--text-muted); font-weight: 600; margin-bottom: 4px; }
        .formula-content { font-weight: 600; color: var(--text-main); font-size: 1.1rem; margin-bottom: 12px; }
        .formula-desc { font-size: 0.95rem; color: var(--text-muted); margin: 0; line-height: 1.6; }

        .section-title { font-size: 1rem; font-weight: 600; color: var(--text-main); margin-bottom: 16px; border-bottom: 1px solid var(--border-color); padding-bottom: 8px; }

        .icon { width: 20px; height: 20px; stroke-width: 2; stroke: currentColor; fill: none; stroke-linecap: round; stroke-linejoin: round; }

        /* ==========================================
           🌟 新增：全螢幕載入遮罩動畫 (Loading Overlay)
           ========================================== */
        #loadingOverlay {
            display: none; /* 預設隱藏 */
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(255, 255, 255, 0.85); /* 半透明白色背景 */
            backdrop-filter: blur(3px); /* 讓背景毛玻璃模糊效果 */
            z-index: 9999;
            flex-direction: column;
            justify-content: center;
            align-items: center;
        }

        .spinner {
            width: 48px;
            height: 48px;
            border: 5px solid #e9f2ff;
            border-top: 5px solid var(--primary-color);
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin-bottom: 16px;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .loading-text {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--text-main);
            letter-spacing: 0.05em;
        }

        /* 進階條件框樣式 */
        .advanced-options {
            background: #fafbfc; border: 1px dashed var(--border-color); border-radius: 4px; padding: 10px 16px; display: flex; align-items: center; gap: 12px;
        }
        .advanced-options input {
            flex-grow: 1; border: none; background: transparent; outline: none; font-size: 0.9rem; color: var(--text-main); width: 100%;
        }

        /* ==========================================
           手機版響應式設計 (RWD)
           ========================================== */
        @media (max-width: 600px) {
            .navbar { flex-direction: column; height: auto; padding: 15px 20px; gap: 15px; }
            .navbar-nav { width: 100%; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
            .container { margin: 20px auto; padding: 0 15px; }
            .card { padding: 20px; }
            .form-flex-container { flex-direction: column; }
            .btn { width: 100%; }
            .jp-main-text { font-size: 1.4rem; }
            .alert { flex-direction: column; align-items: flex-start !important; gap: 12px; }
            .alert .btn { width: 100%; text-align: center; }
            
            /* 讓進階條件在手機上變成上下排列 */
            .advanced-options { flex-direction: column; align-items: flex-start; gap: 8px; padding: 12px; }
            .advanced-options input { padding: 4px 0; }
        }
    </style>
</head>
<body>

    <div id="loadingOverlay">
        <div class="spinner"></div>
        <div class="loading-text">AI 語意解構中，請稍候...</div>
    </div>

    <nav class="navbar">
        <div class="navbar-brand">知識孵化器</div>
        <div class="navbar-nav">
            <a href="waitlist.php" class="nav-link">
                候補清單<span class="badge"><?= $waitlistCount ?></span>
            </a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
        </div>
    </nav>

    <div class="container">
        
        <?php if ($successMessage): ?>
            <div class='alert alert-success' style="display: flex; justify-content: space-between; align-items: center;">
                <span><?= $successMessage ?></span>
                <a href="waitlist.php" class="btn" style="background: var(--success-color); padding: 8px 16px; font-size: 0.9rem;">前往打包 ➔</a>
            </div>
        <?php endif; ?>
        
        <?php if ($errorMessage) echo "<div class='alert alert-error'>{$errorMessage}</div>"; ?>

        <?php if ($waitlistCount > 0 && !$successMessage): ?>
            <div class="alert alert-info" style="display: flex; justify-content: space-between; align-items: center; padding: 16px 24px;">
                <div>
                    <strong style="color: var(--primary-color);">💡 整理提醒：</strong><br>
                    您的清單目前有 <strong style="color: var(--danger-color); font-size: 1.1em;"><?= $waitlistCount ?></strong> 個句型包尚未歸檔。
                </div>
                <a href="waitlist.php" class="btn btn-primary" style="padding: 8px 16px; font-size: 0.9rem;">檢視與打包</a>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 class="card-header">語境查詢與解構</h2>
            <form method="POST" id="searchForm">
                <input type="hidden" name="action" value="search">
                
                <div class="form-flex-container" style="margin-bottom: 12px;">
                    <div class="search-group">
                        <button type="button" class="btn-voice" id="btn-voice" onclick="startDictation()" title="啟用語音輸入">
                            <svg class="icon" viewBox="0 0 24 24">
                                <path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"></path>
                                <path d="M19 10v2a7 7 0 0 1-14 0v-2"></path>
                                <line x1="12" y1="19" x2="12" y2="22"></line>
                            </svg>
                        </button>
                        <input type="text" name="sentence" id="searchInput" class="search-input" placeholder="輸入情境句，例如：晚上要不要去打球？" required>
                    </div>
                    <button type="submit" class="btn btn-primary">查詢</button>
                </div>

                <div class="advanced-options" style="margin-top: 12px;">
                    <span style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); white-space: nowrap;">進階生成條件 (選填)</span>
                    <input type="text" name="custom_prompt" placeholder="例如：限用 N5 單字、加入「咖啡廳」場景...">
                </div>
                <div style="margin-top: 16px; display: flex; justify-content: flex-end;">
                    <button type="button" class="btn" style="background: transparent; color: var(--primary-color); border: 1px solid var(--primary-color); padding: 8px 16px; font-size: 0.9rem;" onclick="triggerRecommendation()">
                        <svg class="icon" viewBox="0 0 24 24" style="margin-right: 6px;">
                            <path d="M9 21h6"></path>
                            <path d="M10 21v-2c0-1.1.9-2 2-2h0c1.1 0 2 .9 2 2v2"></path>
                            <path d="M12 17c-2.76 0-5-2.24-5-5 0-1.42.59-2.7 1.54-3.61C9.47 7.49 10 6.27 10 5c0-1.1.9-2 2-2h0c1.1 0 2 .9 2 2 0 1.27.53 2.49 1.46 3.39C16.41 9.3 17 10.58 17 12c0 2.76-2.24 5-5 5z"></path>
                        </svg>
                        不知道查什麼？給點靈感
                    </button>
                </div>
            </form>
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
                    <p class="formula-desc"><?= htmlspecialchars($resultData['grammar_point']) ?></p>
                </div>

                <form method="POST" style="margin-top: 24px;">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="original_input" value="<?= htmlspecialchars($resultData['original_input']) ?>">
                    <input type="hidden" name="translated_jp_html" value="<?= htmlspecialchars($resultData['translated_jp_html']) ?>">
                    <input type="hidden" name="translated_jp_plain" value="<?= htmlspecialchars($resultData['translated_jp_plain']) ?>">
                    <input type="hidden" name="translated_tw" value="<?= htmlspecialchars($resultData['translated_tw']) ?>">
                    <input type="hidden" name="pattern_formula" value="<?= htmlspecialchars($resultData['pattern_formula']) ?>">
                    <input type="hidden" name="grammar_point" value="<?= htmlspecialchars($resultData['grammar_point']) ?>">

                    <div class="result-section">
                        <div class="section-title">衍生情境練習 <span style="font-size: 0.85rem; color: var(--text-muted); font-weight: normal;">(請勾選您覺得實用、想保留的句子)</span></div>
                        
                        <div style="display: flex; flex-direction: column; gap: 10px;">
                            <?php foreach ($resultData['practice_sentences'] as $ps): ?>
                                <label style="display: flex; align-items: flex-start; gap: 12px; padding: 16px; border: 1px solid var(--border-color); border-radius: 6px; cursor: pointer; transition: background-color 0.2s, border-color 0.2s; background: #fafbfc;" onmouseover="this.style.borderColor='var(--primary-color)'" onmouseout="this.style.borderColor='var(--border-color)'">
                                    <div style="padding-top: 2px;">
                                        <input type="checkbox" name="selected_practice[]" value="<?= htmlspecialchars(json_encode($ps, JSON_UNESCAPED_UNICODE)) ?>" checked style="width: 18px; height: 18px; cursor: pointer;">
                                    </div>
                                    <div style="flex-grow: 1;">
                                        <div class="practice-jp" style="margin-bottom: 4px;"><?= $ps['jp_html'] ?></div>
                                        <div class="practice-tw" style="font-size: 0.95rem; color: var(--text-muted);"><?= htmlspecialchars($ps['tw']) ?></div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-success">將主句與勾選的練習句存入候補清單</button>
                </form>

            </div>
        <?php endif; ?>
    </div>

    <script>
        // 🌟 顯示載入動畫的函數
        function showLoading() {
            document.getElementById('loadingOverlay').style.display = 'flex';
        }

        // 🌟 攔截一般查詢表單送出
        document.getElementById('searchForm').addEventListener('submit', function() {
            showLoading();
        });

        function startDictation() {
            if (window.SpeechRecognition || window.webkitSpeechRecognition) {
                const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
                const recognition = new SpeechRecognition();
                const btnVoice = document.getElementById('btn-voice');
                const searchInput = document.getElementById('searchInput');
                const originalPlaceholder = searchInput.placeholder;
                
                recognition.lang = 'zh-TW';
                recognition.interimResults = false;
                recognition.maxAlternatives = 1;

                recognition.onstart = function() {
                    btnVoice.classList.add('recording');
                    searchInput.placeholder = "聆聽中...";
                };

                recognition.onresult = function(e) {
                    searchInput.value = e.results[0][0].transcript;
                    
                    // 🌟 語音辨識完成後，呼叫動畫並自動送出表單
                    showLoading();
                    document.getElementById('searchForm').submit();
                };

                recognition.onerror = function(e) {
                    btnVoice.classList.remove('recording');
                    searchInput.placeholder = originalPlaceholder;
                };

                recognition.onend = function() {
                    btnVoice.classList.remove('recording');
                    if(searchInput.value === "") {
                        searchInput.placeholder = originalPlaceholder;
                    }
                };

                recognition.start();
            } else {
                alert("您的瀏覽器尚未支援語音辨識功能，請使用文字輸入。");
            }
        }

        // 🌟 觸發 AI 靈感推薦
        function triggerRecommendation() {
            showLoading(); // 顯示轉轉圈
            
            // 動態建立一個隱藏表單送出請求
            const form = document.createElement('form');
            form.method = 'POST';
            
            const actionInput = document.createElement('input');
            actionInput.type = 'hidden';
            actionInput.name = 'action';
            actionInput.value = 'recommend';
            
            form.appendChild(actionInput);
            document.body.appendChild(form);
            form.submit();
        }
    </script>
</body>
</html>