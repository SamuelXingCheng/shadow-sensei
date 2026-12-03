<?php require_once 'dashboard_data.php'; ?>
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
            --text-muted: #5e6c84; --border-color: var(--border-color); 
        }
        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: var(--badge-bg); color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 4px; padding: 32px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin-top: 0; margin-bottom: 16px; font-size: 1.1rem; font-weight: 600; color: var(--text-main); text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px solid var(--border-color); padding-bottom: 12px;}
        
        .form-group { margin-bottom: 16px; }
        .form-label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.02em; }
        
        .input-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; box-sizing: border-box; outline: none; background: var(--card-bg); transition: border-color 0.2s; }
        .input-control:focus { border-color: var(--primary-color); }
        textarea.input-control { resize: vertical; min-height: 80px; }

        .flex-row { display: flex; gap: 12px; align-items: flex-start; }
        
        .btn { padding: 10px 20px; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: 600; font-size: 0.95rem; transition: background-color 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-primary { background: var(--primary-color); }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-secondary { background: var(--card-bg); color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-secondary:hover { background: var(--light-bg-2); border-color: var(--border-color); }
        .btn-success { background: var(--success-color); }
        .btn-success:hover { background: var(--success-hover); }
        .btn-block { width: 100%; margin-top: 16px; }

        .quick-btn { background: var(--card-bg); border: 1px solid var(--border-color); color: var(--text-muted); padding: 6px 12px; border-radius: 16px; font-size: 0.85rem; cursor: pointer; transition: 0.2s; white-space: nowrap; margin-bottom: 6px; }
        .quick-btn:hover { border-color: var(--primary-color); color: var(--primary-color); background: var(--badge-bg); }

        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: rgba(54, 179, 126, 0.15); color: #57d9a3; border-left-color: var(--success-color); }
        .alert-error { background: rgba(255, 86, 48, 0.15); color: #ff8f73; border-left-color: var(--danger-color); }
        .alert-info { background: var(--badge-bg); color: var(--text-main); border-color: var(--primary-color); border-left-color: var(--primary-color); display: flex; justify-content: space-between; align-items: center; }
        
        .history-pill { display: inline-block; background: var(--light-bg-1); color: var(--text-muted); padding: 4px 12px; border-radius: 4px; font-size: 0.8rem; cursor: pointer; transition: 0.2s; font-weight: 500; margin-right: 6px; margin-bottom: 6px; }
        .history-pill:hover { background: var(--primary-color); color: white; }

        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); }
        
        .result-section { margin-bottom: 24px; }
        .jp-main-text { font-size: 1.5rem; font-weight: 600; margin-bottom: 8px; }
        .tw-sub-text { color: var(--text-muted); font-size: 1rem; }

        .formula-box { background: var(--light-bg-2); border: 1px solid var(--border-color); padding: 16px 20px; border-radius: 4px; }
        .formula-label { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; margin-bottom: 4px; }
        .formula-content { font-weight: 600; color: var(--text-main); font-size: 1.05rem; margin-bottom: 12px; }
        
        .section-title { font-size: 1rem; font-weight: 600; color: var(--text-main); margin-bottom: 16px; border-bottom: 1px solid var(--border-color); padding-bottom: 8px; }

        .file-upload-wrapper { position: relative; overflow: hidden; display: inline-block; }
        .file-upload-wrapper input[type=file] { font-size: 100px; position: absolute; left: 0; top: 0; opacity: 0; cursor: pointer; height: 100%; }

        #loadingOverlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(30, 30, 30, 0.9); z-index: 9999; flex-direction: column; justify-content: center; align-items: center; }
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
    <link rel="stylesheet" href="theme.css">
</head>
<body>

    <div id="loadingOverlay">
        <div class="spinner"></div>
        <div style="font-size: 1rem; font-weight: 600; color: var(--text-main);">系統處理中，請稍候...</div>
    </div>

    <?php include 'nav.php'; ?>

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

        <div class="card" style="border-left: 4px solid var(--success-color);">
            <h2 class="card-header">課本一鍵生成</h2>
            <div style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 14px;">步驟一：選句型頁和單字頁的照片 (各可多張，最多 6 張) 並掃描。步驟二：確認讀到的句型和單字，調整每個句型要幾句，再生成句子。</div>
            <input type="hidden" id="tbGrammarData">
            <input type="hidden" id="tbVocabData">
            <div class="flex-row" style="margin-bottom: 12px;">
                <div class="form-group" style="flex: 1;">
                    <label class="form-label">句型頁照片 (可多張)</label>
                    <input type="file" accept="image/*" multiple id="tbGrammarFile" class="input-control" style="background: var(--card-bg);" onchange="loadTextbookImage(this, 'tbGrammarData', 'tbGrammarStatus')">
                    <div id="tbGrammarStatus" style="font-size: 0.8rem; color: var(--text-muted); margin-top: 4px;"></div>
                </div>
                <div class="form-group" style="flex: 1;">
                    <label class="form-label">單字頁照片 (可多張)</label>
                    <input type="file" accept="image/*" multiple id="tbVocabFile" class="input-control" style="background: var(--card-bg);" onchange="loadTextbookImage(this, 'tbVocabData', 'tbVocabStatus')">
                    <div id="tbVocabStatus" style="font-size: 0.8rem; color: var(--text-muted); margin-top: 4px;"></div>
                </div>
            </div>
            <button type="button" class="btn btn-primary btn-block" onclick="scanTextbookPages()">步驟一：掃描照片</button>

            <form method="POST" id="textbookForm" onsubmit="return submitTextbookCombo()" style="display: none; margin-top: 20px; border-top: 1px solid var(--border-color); padding-top: 16px;">
                <input type="hidden" name="action" value="textbook_combo">
                <div id="tbSummary" style="font-weight: 600; margin-bottom: 12px;"></div>

                <div class="form-group">
                    <label class="form-label">句型與句數 (句數填 0 代表這次不練；句型文字可修改)</label>
                    <div style="display: flex; gap: 8px; align-items: center; margin-bottom: 8px; font-size: 0.85rem;">
                        每個句型都設成
                        <input type="number" id="tbDefaultCount" class="input-control" value="3" min="0" max="10" style="width: 70px;">
                        句 <button type="button" class="quick-btn" onclick="applyDefaultPatternCount()">套用</button>
                    </div>
                    <div id="tbPatternRows"></div>
                    <button type="button" class="quick-btn" style="margin-top: 6px;" onclick="addPatternRow('', '', 3)">+ 新增句型</button>
                </div>

                <div class="form-group">
                    <label class="form-label">要放進句子的單字 (取消勾選就不會用到)</label>
                    <div style="margin-bottom: 6px;">
                        <button type="button" class="quick-btn" onclick="toggleAllVocab(true)">全選</button>
                        <button type="button" class="quick-btn" onclick="toggleAllVocab(false)">全不選</button>
                    </div>
                    <div id="tbVocabList" style="display: flex; flex-wrap: wrap; gap: 6px;"></div>
                </div>

                <div class="flex-row">
                    <div class="form-group" style="flex: 2;">
                        <label class="form-label">課程名稱 (選填)</label>
                        <input type="text" name="lesson_context" class="input-control" placeholder="例如：大學的日本語 第 8 課">
                    </div>
                    <div class="form-group" style="flex: 1;" id="tbCountGroup">
                        <label class="form-label">句數 (沒有句型時使用)</label>
                        <input type="number" name="generate_count" class="input-control" value="10" min="1" max="30">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">額外指示 (選填)</label>
                    <input type="text" name="custom_prompt" class="input-control" placeholder="例如：每個動詞都出一句〜てください和一句〜ないでください">
                </div>
                <div id="tbTotal" style="font-size: 0.9rem; margin-bottom: 10px;"></div>
                <button type="submit" class="btn btn-success btn-block">步驟二：生成句子</button>
            </form>
        </div>

        <div class="card" style="border-left: 4px solid var(--primary-color);">
            <h2 class="card-header">OCR 影像解析模組</h2>
            
            <div class="form-group">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <span class="form-label" style="margin-bottom: 0;">步驟一：影像輸入</span>
                    <!-- 💡 新增：切換批次模式按鈕 -->
                    <button type="button" class="quick-btn" onclick="toggleBatchMode()">🔄 切換「批次書籍生成」模式</button>
                </div>
                
                <!-- 💡 原本的單圖上傳區 (保留為預設顯示) -->
                <div id="singleModeUI" class="file-upload-wrapper">
                    <button class="btn btn-secondary" type="button" onclick="document.getElementById('cameraInput').click()">開啟相機或上傳圖片</button>
                    <input type="file" accept="image/*" id="cameraInput" onchange="previewAndProcessImage(this)">
                </div>
                
                <!-- 💡 新增的批次多圖上傳區 (預設隱藏) -->
                <div id="batchModeUI" style="display:none; background: var(--badge-bg); padding: 15px; border-radius: 4px; border: 1px dashed var(--primary-color);">
                    <div style="font-size: 0.9rem; font-weight: 600; margin-bottom: 10px; color: var(--primary-color);">📚 批次書籍生成 (請按住 Ctrl / Command 選擇多張圖片)</div>
                    <input type="file" accept="image/*" multiple id="batchCameraInput" onchange="processMultipleImages(this)" class="input-control" style="background: var(--card-bg);">
                    <div id="batchProgress" style="margin-top: 10px; font-size: 0.85rem; color: var(--text-main); font-weight: 600;"></div>
                </div>
                
                <div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 6px;">支援實體教材拍攝或截圖上傳。</div>
            </div>

            <div id="editorArea" style="<?= $fromOcr ? 'display:block;' : 'display:none;' ?> margin-top: 24px; border-top: 1px solid var(--border-color); padding-top: 20px;">
                <div class="form-group">
                    <label class="form-label">步驟二：資料核對與編輯</label>
                    <textarea id="extractedText" class="input-control" rows="5"><?= htmlspecialchars($preservedExtractedText, ENT_QUOTES, 'UTF-8') ?></textarea>
                    <div style="font-size: 0.8rem; color: var(--text-muted); margin-top: 6px;">可手動修正辨識錯誤，或刪除已熟悉的內容。</div>
                </div>

                <?php
                    // 取得現有的閱讀包清單
                    $stmtArt = $pdo->prepare("SELECT id, title FROM articles WHERE target_lang = ? AND is_archived = 0 ORDER BY id DESC");
                    $stmtArt->execute([CURRENT_LANG]);
                    $existingArticles = $stmtArt->fetchAll(PDO::FETCH_ASSOC);
                ?>
                <div class="form-group" style="padding:15px; background: var(--badge-bg); border-radius:4px; margin-bottom:15px;">
                    <label class="form-label">擴充 / 建立主恢復閱讀包 (長文解析)</label>
                    <div class="flex-row" style="margin-bottom: 8px;">
                        <select id="articleSelect" class="input-control" style="flex: 1;" onchange="document.getElementById('articleTitle').style.display = (this.value === 'new') ? 'block' : 'none';">
                            <option value="new">+ 建立新閱讀包</option>
                            <?php foreach($existingArticles as $art): ?>
                                <option value="<?= $art['id'] ?>">接續放入：<?= htmlspecialchars($art['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" id="articleTitle" class="input-control" placeholder="為這篇新內容命名" style="flex: 1;">
                    </div>
                    <button type="button" class="btn btn-success" style="width: 100%;" onclick="processArticle()">開始解析並寫入</button>
                </div>
                
                <div class="form-group">
                    <label class="form-label">選擇處理引擎參數</label>
                    <div class="flex-row" style="margin-bottom: 12px;">
                        <div style="flex: 1;">
                            <input type="text" id="commonContext" class="input-control" value="<?= htmlspecialchars($preservedCommonContext, ENT_QUOTES, 'UTF-8') ?>" placeholder="情境/文法條件設定 (例如: 商務情境)">
                        </div>
                        <div style="width: 150px;">
                            <input type="number" id="commonCount" class="input-control" value="<?= $preservedCommonCount ?>" min="1" max="10" placeholder="生成數量">
                        </div>
                    </div>
                    <div id="vocab-history-container" style="margin-bottom: 12px;"></div>
                </div>

                <div class="flex-row">
                    <button type="button" class="btn btn-primary" style="flex: 1;" onclick="saveVocabHistory(); routeToAction('vocab_compress')">送入單字壓縮引擎</button>
                    <button type="button" class="btn btn-secondary" style="flex: 1;" onclick="routeToAction('search')">送入句型解構引擎</button>
                </div>
                
                <div style="margin-top: 12px; padding-top: 12px; border-top: 1px dashed var(--border-color);">
                    <button type="button" class="btn btn-success" style="width: 100%;" onclick="routeToAction('save_vocab_direct')">僅直接存入單字庫 (不生成句子)</button>
                </div>
            </div>
        </div>

        <form id="routingForm" method="POST" style="display: none;">
            <input type="hidden" name="from_ocr" value="1"> 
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
            <?php
                $isTextbookResult = (($resultData['source_mode'] ?? '') === 'textbook');
                // 單字壓縮與課本一鍵生成的「主句」都是標題，不存成句子
                $isCompressResult = !empty($resultData['source_vocab_list']) || $isTextbookResult;
            ?>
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

                <?php if (!empty($resultData['pattern_coverage'])): ?>
                    <div style="margin-bottom: 16px; padding: 16px 20px; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 4px;">
                        <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 12px;">句型涵蓋檢查 (實際句數 / 設定句數)</div>
                        <?php foreach ($resultData['pattern_coverage'] as $pc): $ok = ($pc['actual'] == $pc['planned']); ?>
                            <span style="display: inline-block; background: <?= $ok ? '#e3fcef' : '#ffebe6' ?>; color: <?= $ok ? '#006644' : '#de350b' ?>; padding: 4px 10px; border-radius: 4px; font-size: 0.85rem; margin-right: 6px; margin-bottom: 6px; font-weight: 500;"><?= htmlspecialchars($pc['pattern'], ENT_QUOTES, 'UTF-8') ?>：<?= (int)$pc['actual'] ?> / <?= (int)$pc['planned'] ?></span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($resultData['usage_analysis'])): ?>
                    <div style="margin-bottom: 24px; padding: 16px 20px; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 4px; box-shadow: 0 1px 2px rgba(9,30,66,0.03);">
                        <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 12px; text-transform: uppercase; letter-spacing: 0.02em;">單字涵蓋率檢查</div>
                        
                        <?php if (!empty($resultData['usage_analysis']['used_words'])): ?>
                            <div style="margin-bottom: 10px;">
                                <span style="font-size: 0.85rem; color: var(--success-color); font-weight: 600; margin-right: 8px;">已涵蓋單字：</span>
                                <?php foreach ($resultData['usage_analysis']['used_words'] as $w): ?>
                                    <span style="display: inline-block; background: rgba(54, 179, 126, 0.15); color: #57d9a3; padding: 4px 10px; border-radius: 4px; font-size: 0.85rem; margin-right: 6px; margin-bottom: 6px; font-weight: 500;"><?= htmlspecialchars(safeString($w), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        
                        <?php if (!empty($resultData['usage_analysis']['missed_words'])): ?>
                            <div>
                                <span style="font-size: 0.85rem; color: var(--danger-color); font-weight: 600; margin-right: 8px;">未涵蓋單字：</span>
                                <?php foreach ($resultData['usage_analysis']['missed_words'] as $w): ?>
                                    <span style="display: inline-block; background: rgba(255, 86, 48, 0.15); color: #ff8f73; padding: 4px 10px; border-radius: 4px; font-size: 0.85rem; margin-right: 6px; margin-bottom: 6px; font-weight: 500;"><?= htmlspecialchars(safeString($w), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div style="margin-bottom: 24px; padding: 20px; background: var(--light-bg-2); border-radius: 4px; border: 1px dashed var(--border-color);">
                    <div class="section-title" style="border:none; margin-bottom: 8px;">參數調整與重試</div>
                    <form method="POST" id="regenerateForm" onsubmit="saveRegenHistory()">
                        <?php if ($isTextbookResult): ?>
                            <!-- 課本一鍵生成：重試時沿用這次的句型句數與單字，可直接微調，不用再傳圖片 -->
                            <input type="hidden" name="action" value="textbook_combo">
                            <input type="hidden" name="lesson_context" value="<?= htmlspecialchars($resultData['source_context'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="return_lesson" value="<?= (int)($resultData['return_lesson'] ?? 0) ?>"><input type="hidden" name="return_to" value="<?= htmlspecialchars($resultData['return_to'] ?? '', ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="return_task" value="<?= htmlspecialchars($resultData['return_task'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <?php if (!empty($resultData['source_plan'])): ?>
                                <div style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 4px;">句型與句數 (可修改，0 代表不練)</div>
                                <?php foreach ($resultData['source_plan'] as $row): ?>
                                    <div class="flex-row" style="margin-bottom: 6px;">
                                        <input type="text" name="plan_pattern[]" class="input-control" style="flex: 3;" value="<?= htmlspecialchars($row['pattern'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="number" name="plan_count[]" class="input-control" style="flex: 1;" min="0" max="10" value="<?= (int)$row['count'] ?>">
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <div style="font-size: 0.8rem; color: var(--text-muted); margin: 8px 0 4px;">單字 (可修改，用「、」分隔)</div>
                            <textarea name="vocab_text_src" class="input-control" rows="3" style="margin-bottom: 12px;"><?= htmlspecialchars($resultData['source_vocab_text'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                        <?php elseif ($isCompressResult): ?>
                            <!-- 單字壓縮結果：重試時重新送出原本的單字清單，而不是把標題當句子解構 -->
                            <input type="hidden" name="action" value="vocab_compress">
                            <input type="hidden" name="vocab_list" value="<?= htmlspecialchars($resultData['source_vocab_list'], ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="lesson_context" value="<?= htmlspecialchars($resultData['source_context'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                        <?php else: ?>
                            <input type="hidden" name="action" value="search">
                            <input type="hidden" name="sentence" value="<?= htmlspecialchars(safeString($resultData['original_input']), ENT_QUOTES, 'UTF-8') ?>">
                        <?php endif; ?>
                        
                        <div style="display: flex; gap: 8px; margin-bottom: 12px; flex-wrap: wrap;">
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen1Text ?>')">基礎單字</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen2Text ?>')">進階單字</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('請換一批完全不同的替換單字')">更換字彙</button>
                            <button type="button" class="quick-btn" onclick="quickRegen('<?= $quickRegen3Text ?>')">正式商務</button>
                        </div>
                        
                        <div class="flex-row">
                            <input type="text" name="custom_prompt" id="regenPromptInput" placeholder="輸入其他調整條件..." class="input-control" style="flex: 2;">
                            <input type="number" name="generate_count" class="input-control" value="<?= $isCompressResult ? (int)($resultData['source_count'] ?? 5) : 3 ?>" min="1" max="<?= $isTextbookResult ? 30 : 10 ?>" style="flex: 1;<?= ($isTextbookResult && !empty($resultData['source_plan'])) ? ' display: none;' : '' ?>">
                            <button type="submit" class="btn btn-primary" onclick="showLoading()">重新執行</button>
                        </div>
                    </form>
                </div>

                <form method="POST">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="return_lesson" value="<?= (int)($resultData['return_lesson'] ?? 0) ?>"><input type="hidden" name="return_to" value="<?= htmlspecialchars($resultData['return_to'] ?? '', ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="return_task" value="<?= htmlspecialchars($resultData['return_task'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    
                    <?php if ($isCompressResult): ?>
                        <!-- 單字壓縮的「主句」其實是標題，不存成句子；存入時由第一句例句遞補 -->
                        <input type="hidden" name="original_input" value="<?= htmlspecialchars(safeString($resultData['original_input']), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="translated_jp_html" value="">
                        <input type="hidden" name="translated_jp_plain" value="">
                        <input type="hidden" name="translated_tw" value="">
                        <input type="hidden" name="pattern_formula" value="<?= htmlspecialchars(safeString($resultData['pattern_formula']), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="grammar_point" value="<?= htmlspecialchars(safeString($resultData['grammar_point']), ENT_QUOTES, 'UTF-8') ?>">
                    <?php else: ?>
                    <input type="hidden" class="main-hidden-input" name="original_input" data-val="<?= htmlspecialchars(safeString($resultData['original_input']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars(safeString($resultData['original_input']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" class="main-hidden-input" name="translated_jp_html" data-val="<?= htmlspecialchars(safeString($resultData['translated_jp_html']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars(safeString($resultData['translated_jp_html']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" class="main-hidden-input" name="translated_jp_plain" data-val="<?= htmlspecialchars(safeString($resultData['translated_jp_plain']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars(safeString($resultData['translated_jp_plain']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" class="main-hidden-input" name="translated_tw" data-val="<?= htmlspecialchars(safeString($resultData['translated_tw']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars(safeString($resultData['translated_tw']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" class="main-hidden-input" name="pattern_formula" data-val="<?= htmlspecialchars(safeString($resultData['pattern_formula']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars(safeString($resultData['pattern_formula']), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" class="main-hidden-input" name="grammar_point" data-val="<?= htmlspecialchars(safeString($resultData['grammar_point']), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars(safeString($resultData['grammar_point']), ENT_QUOTES, 'UTF-8') ?>">
                    
                    <?php endif; ?>
                    <input type="hidden" name="used_words_json" value="<?= htmlspecialchars(json_encode($resultData['usage_analysis']['used_words'] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="missed_words_json" value="<?= htmlspecialchars(json_encode($resultData['usage_analysis']['missed_words'] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>">

                    <div class="result-section">
                        <div class="section-title">生成資料庫明細</div>
                        <div style="display: flex; flex-direction: column; gap: 10px;">
                            
                            <?php if ($isCompressResult): ?>
                                <div style="padding: 12px 16px; border: 1px dashed var(--border-color); border-radius: 4px; background: var(--light-bg-2);">
                                    <span style="font-size: 0.75rem; color: var(--text-muted);">本組標題（僅供參考，不會存成句子）</span>
                                    <div style="font-size: 1rem; font-weight: 600;"><?= safeString($resultData['translated_jp_html'] ?? '') ?></div>
                                </div>
                            <?php else: ?>
                            <label style="display: flex; align-items: flex-start; gap: 12px; padding: 16px; border: 2px solid var(--primary-color); border-radius: 4px; cursor: pointer; background: var(--badge-bg);">
                                <div style="padding-top: 2px;">
                                    <input type="checkbox" checked style="width: 16px; height: 16px; cursor: pointer;" onchange="
                                        const inputs = document.querySelectorAll('.main-hidden-input');
                                        inputs.forEach(input => {
                                            input.value = this.checked ? input.getAttribute('data-val') : '';
                                        });
                                    ">
                                </div>
                                <div style="flex-grow: 1;">
                                    <span style="font-size: 0.75rem; background: var(--primary-color); color: white; padding: 2px 6px; border-radius: 4px; margin-bottom: 6px; display: inline-block;">主要解析句</span>
                                    <div style="font-size: 1.15rem; font-weight: 600; margin-bottom: 4px;"><?= safeString($resultData['translated_jp_html'] ?? '') ?></div>
                                    <div style="font-size: 0.95rem; color: var(--text-muted);"><?= htmlspecialchars(safeString($resultData['translated_tw'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                </div>
                            </label>
                            <?php endif; ?>

                            <?php foreach ($resultData['practice_sentences'] ?? [] as $ps): ?>
                                <label style="display: flex; align-items: flex-start; gap: 12px; padding: 16px; border: 1px solid var(--border-color); border-radius: 4px; cursor: pointer; background: var(--light-bg-2);">
                                    <div style="padding-top: 2px;">
                                        <input type="checkbox" name="selected_practice[]" value="<?= htmlspecialchars(json_encode($ps, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" checked style="width: 16px; height: 16px; cursor: pointer;">
                                    </div>
                                    <div style="flex-grow: 1;">
                                        <?php if (!empty($ps['pattern'])): ?>
                                            <span style="font-size: 0.75rem; background: rgba(54, 179, 126, 0.15); color: #57d9a3; padding: 2px 6px; border-radius: 4px; margin-bottom: 6px; display: inline-block;"><?= htmlspecialchars(safeString($ps['pattern']), ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                        <div style="font-size: 1.15rem; font-weight: 600; margin-bottom: 4px;"><?= safeString($ps['jp_html'] ?? '') ?></div>
                                        <div style="font-size: 0.95rem; color: var(--text-muted);"><?= htmlspecialchars(safeString($ps['tw'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    </div>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php if (!empty($resultData['return_lesson'])): ?>
                        <button type="submit" class="btn btn-success btn-block"><?= ['manager' => '確認存入這一課，回到 AI 報告', 'analysis' => '確認存入這一課，回到弱點分析'][$resultData['return_to'] ?? ''] ?? '確認存入這一課，回句庫健檢補下一批' ?></button>
                    <?php else: ?>
                        <button type="submit" class="btn btn-success btn-block">確認存入資料庫</button>
                    <?php endif; ?>
                </form>
            </div>
            
            <script>
                document.getElementById('resultCard').scrollIntoView({ behavior: 'smooth' });
            </script>
        <?php endif; ?>
    </div>

    <script>
        const DashboardConfig = {
            currentLang: "<?= CURRENT_LANG ?>"
        };
    </script>
    <script src="dashboard.js?v=<?= time() ?>"></script>

    <script>
        // 儲存輸入的情境紀錄到 LocalStorage
        function saveVocabHistory() {
            const val = document.getElementById('commonContext').value.trim();
            if (!val) return;
            
            // 區分日文跟英文的記憶庫
            const lang = typeof DashboardConfig !== 'undefined' ? DashboardConfig.currentLang : 'ja';
            const key = 'vocabContextHistory_' + lang;
            
            let history = JSON.parse(localStorage.getItem(key) || '[]');
            // 避免重複，先過濾掉一樣的，再加到最前面
            history = history.filter(item => item !== val);
            history.unshift(val);
            
            // 最多記憶 5 組
            if (history.length > 5) history.pop();
            localStorage.setItem(key, JSON.stringify(history));
            
            renderVocabHistory();
        }

        // 把紀錄渲染成畫面上可以點擊的小標籤
        function renderVocabHistory() {
            const lang = typeof DashboardConfig !== 'undefined' ? DashboardConfig.currentLang : 'ja';
            const key = 'vocabContextHistory_' + lang;
            const history = JSON.parse(localStorage.getItem(key) || '[]');
            const container = document.getElementById('vocab-history-container');
            
            if (!container) return;
            container.innerHTML = '';
            
            if (history.length > 0) {
                const label = document.createElement('span');
                label.style.fontSize = '0.8rem';
                label.style.color = 'var(--text-muted)';
                label.style.marginRight = '8px';
                label.innerText = '近期設定:';
                container.appendChild(label);
            }
            
            history.forEach(item => {
                const span = document.createElement('span');
                span.className = 'history-pill'; // 套用你原本設計好的 CSS 樣式
                span.innerText = item;
                span.onclick = () => { 
                    document.getElementById('commonContext').value = item; 
                };
                container.appendChild(span);
            });
        }
        
        // 網頁載入完成時，自動把歷史標籤畫出來
        document.addEventListener('DOMContentLoaded', renderVocabHistory);
    </script>
</body>
</html>