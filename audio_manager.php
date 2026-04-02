<?php
require_once 'db.php';

$successMessage = '';
$errorMessage = '';

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

// 1. 處理刪除請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    $deleteId = intval($_POST['delete_id']);
    if ($deleteId > 0) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM user_progress WHERE sentence_id = ?")->execute([$deleteId]);
            $pdo->prepare("DELETE FROM sentences WHERE id = ?")->execute([$deleteId]);
            $pdo->commit();
            $successMessage = "句子已成功刪除。";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "刪除失敗：" . $e->getMessage();
        }
    }
}

// 2. 處理批次移動課程請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'move_lessons') {
    $moveIds = $_POST['sentence_ids'] ?? [];
    $targetLessonId = intval($_POST['target_lesson_id'] ?? 0);

    if (!empty($moveIds) && $targetLessonId > 0) {
        try {
            $pdo->beginTransaction();
            $placeholders = implode(',', array_fill(0, count($moveIds), '?'));
            $params = array_merge([$targetLessonId], $moveIds);
            
            $stmt = $pdo->prepare("UPDATE sentences SET lesson_id = ? WHERE id IN ($placeholders)");
            $stmt->execute($params);
            
            $pdo->commit();
            $successMessage = "成功將 " . count($moveIds) . " 個句子移動至新課程。";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "移動失敗：" . $e->getMessage();
        }
    } else {
        $errorMessage = "請選擇要移動的句子與目標課程。";
    }
}

// 3. 取得目前語言的所有課程 (供下拉選單與標籤對應使用)
try {
    $stmtL = $pdo->prepare("SELECT * FROM lessons WHERE target_lang = ? ORDER BY id ASC");
    $stmtL->execute([CURRENT_LANG]);
    $lessons = $stmtL->fetchAll(PDO::FETCH_ASSOC);
    
    $lessonMap = [];
    foreach ($lessons as $l) {
        $lessonMap[$l['id']] = $l['title'];
    }
} catch (Exception $e) {
    die("課程讀取失敗：" . $e->getMessage());
}

// 4. 取得資料
try {
    $stmt = $pdo->prepare("SELECT * FROM sentences WHERE target_lang = ? ORDER BY lesson_id ASC, sort_order ASC, id DESC");
    $stmt->execute([CURRENT_LANG]);
    $sentences = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $cachedRecords = $pdo->query("SELECT text_hash FROM audio_cache")->fetchAll(PDO::FETCH_COLUMN);
    $cachedHashes = array_flip($cachedRecords);
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

// 5. 動態切分演算法
function getChunks($text, $lang) {
    if ($lang === 'en') {
        $rawChunks = preg_split('/(?<=[.,?!;:]\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $rawChunks = array_values(array_filter(array_map('trim', $rawChunks), fn($c) => mb_strlen($c, 'UTF-8') > 0));

        $chunks = [];
        foreach ($rawChunks as $rawChunk) {
            $wordCount = str_word_count($rawChunk);
            
            if ($wordCount > 4) {
                $subChunks = preg_split('/(?=\b(?:and|but|or|because|so|that|which|who|where|when|if|although|while|to|for|with|in|on|at|about|as)\b)/ui', $rawChunk, -1, PREG_SPLIT_NO_EMPTY);
                $currentStr = "";

                foreach ($subChunks as $i => $piece) {
                    $piece = trim($piece);
                    $currentStr .= ($currentStr === "" ? "" : " ") . $piece;
                    $currentWordCount = str_word_count($currentStr);

                    if ($i === count($subChunks) - 1 || $currentWordCount >= 3) {
                        $chunks[] = trim($currentStr);
                        $currentStr = "";
                    }
                }
            } else {
                $chunks[] = $rawChunk;
            }
        }
        return array_values(array_filter($chunks, fn($c) => mb_strlen($c, 'UTF-8') > 0));
        
    } else {
        $rawChunks = preg_split('/(?<=[、。？！\s　])/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $rawChunks = array_values(array_filter(array_map('trim', $rawChunks), fn($c) => mb_strlen($c, 'UTF-8') > 0));

        if (count($rawChunks) === 1 && mb_strlen($text, 'UTF-8') > 10) {
            $subChunks = preg_split('/(?<=[はがをにでて])/u', $text, -1, PREG_SPLIT_NO_EMPTY);
            $chunks = [];
            $currentStr = "";
            $subCount = count($subChunks);
            for ($i = 0; $i < $subCount; $i++) {
                $currentStr .= $subChunks[$i];
                if ($i === $subCount - 1 || mb_strlen($currentStr, 'UTF-8') >= 3) {
                    $chunks[] = trim($currentStr);
                    $currentStr = "";
                }
            }
            return array_values(array_filter($chunks, fn($c) => mb_strlen($c, 'UTF-8') > 0));
        }
        return $rawChunks;
    }
}

// 6. 數據分析與狀態盤點
$allUniqueTexts = [];
$tableData = [];
$localCacheCount = 0;

foreach ($sentences as $s) {
    $text = trim($s['jp_plain']);
    if (empty($text)) continue;
    
    $isReady = true;
    $missingCount = 0;

    $hash = md5($text . TTS_LANG_CODE);
    if (!isset($cachedHashes[$hash])) {
        $allUniqueTexts[$text] = true;
        $isReady = false;
        $missingCount++;
    } else {
        $localCacheCount++;
    }

    $chunks = getChunks($text, CURRENT_LANG);
    if (count($chunks) > 1) {
        foreach ($chunks as $chunk) {
            $chunkHash = md5($chunk . TTS_LANG_CODE);
            if (!isset($cachedHashes[$chunkHash])) {
                $allUniqueTexts[$chunk] = true;
                $isReady = false;
                $missingCount++;
            } else {
                $localCacheCount++;
            }
        }
    }

    $tableData[] = [
        'id' => $s['id'],
        'lesson_id' => $s['lesson_id'],
        'jp_html' => $s['jp_html'],
        'tw_translation' => $s['tw_translation'],
        'is_ready' => $isReady,
        'missing_count' => $missingCount,
        // 提取純文字供搜尋用
        'search_text' => strtolower(strip_tags($s['jp_html']) . ' ' . $s['tw_translation'])
    ];
}

$missingTasks = array_keys($allUniqueTexts);
$totalNeeds = $localCacheCount + count($missingTasks);
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $langName ?>句子管理 - 語言加強中心</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3;
            --success-color: #00875a; --danger-color: #de350b; --bg-color: #f4f5f7;
            --card-bg: #ffffff; --text-main: #172b4d; 
            --text-muted: #5e6c84; --border-color: #dfe1e6;
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }
        
        /* 導航列同步 (調整為 3x2 排版) */
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 1000px; margin: 40px auto; padding: 0 20px; }
        
        .alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 0.95rem; font-weight: 600; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }

        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 32px; box-shadow: 0 1px 3px rgba(9,30,66,0.04); margin-bottom: 24px; }
        .card-header { font-size: 1.2rem; font-weight: 600; margin-top: 0; margin-bottom: 24px; border-bottom: 1px solid var(--border-color); padding-bottom: 12px; display: flex; justify-content: space-between; align-items: center; }

        .stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-bottom: 24px; }
        .stat-box { background: #fafbfc; border: 1px solid var(--border-color); border-radius: 4px; padding: 16px; text-align: center; }
        .stat-val { font-size: 1.75rem; font-weight: 600; color: var(--primary-color); margin-bottom: 4px; }
        .stat-val.missing { color: var(--danger-color); }
        .stat-label { font-size: 0.8rem; color: var(--text-muted); font-weight: 600; }

        /* 工具列與篩選列 */
        .controls-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px; }
        .filter-group { display: flex; gap: 10px; align-items: center; flex: 1; min-width: 300px; }
        .input-control { padding: 8px 12px; border: 1px solid var(--border-color); border-radius: 4px; outline: none; font-size: 0.9rem; transition: border-color 0.2s; background: #fff; }
        .input-control:focus { border-color: var(--primary-color); }
        .search-box { flex-grow: 1; min-width: 150px; }

        .bulk-action-bar { background: #fafbfc; border: 1px solid var(--border-color); border-radius: 6px; padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .bulk-controls { display: flex; align-items: center; gap: 10px; }

        .btn { padding: 10px 20px; border-radius: 4px; font-weight: 600; cursor: pointer; border: none; font-size: 0.95rem; transition: 0.2s; display: inline-flex; justify-content: center; align-items: center; }
        .btn-primary { background: var(--primary-color); color: white; width: 100%; }
        .btn-primary:hover:not(:disabled) { background: var(--primary-hover); }
        .btn-primary:disabled { background: #a5adba; cursor: not-allowed; }
        
        .btn-sm { padding: 6px 12px; font-size: 0.85rem; width: auto; }
        .btn-danger { background: transparent; color: var(--danger-color); border: 1px solid var(--border-color); padding: 6px 12px; font-size: 0.85rem; }
        .btn-danger:hover { background: #ffebe6; border-color: var(--danger-color); }

        .progress-container { display: none; margin-top: 20px; }
        .progress-meta { display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 8px; }
        .progress-bar { width: 100%; height: 10px; background: #ebecf0; border-radius: 4px; overflow: hidden; }
        .progress-fill { height: 100%; background: var(--success-color); width: 0%; transition: width 0.3s ease; }
        .log-box { margin-top: 16px; background: #091e42; color: #36b37e; font-family: monospace; font-size: 0.85rem; padding: 12px; border-radius: 4px; height: 120px; overflow-y: auto; }

        /* 緊緻卡片式表格設計 */
        table { width: 100%; border-collapse: separate; border-spacing: 0 8px; margin-top: 10px; }
        th { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; padding: 8px 16px; text-transform: uppercase; letter-spacing: 0.05em; text-align: left; }
        
        tr.item-row { background: var(--card-bg); transition: 0.2s; box-shadow: 0 1px 2px rgba(9,30,66,0.06); }
        tr.item-row:hover { box-shadow: 0 3px 8px rgba(9,30,66,0.1); transform: translateY(-1px); }
        
        td { font-size: 0.95rem; color: var(--text-main); padding: 12px 16px; vertical-align: middle; border-top: 1px solid var(--border-color); border-bottom: 1px solid var(--border-color); }
        td:first-child { border-left: 1px solid var(--border-color); border-radius: 6px 0 0 6px; }
        td:last-child { border-right: 1px solid var(--border-color); border-radius: 0 6px 6px 0; }
        
        .lesson-badge { display: inline-block; background: #e9f2ff; color: var(--primary-color); font-size: 0.8rem; padding: 4px 8px; border-radius: 4px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 120px; vertical-align: bottom; }
        
        .status-badge { display: inline-block; padding: 4px 8px; border-radius: 3px; font-size: 0.75rem; font-weight: 600; white-space: nowrap; }
        .status-ready { background: #e3fcef; color: #006644; }
        .status-missing { background: #ffebe6; color: #de350b; }

        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.6em; font-weight: 500; color: var(--primary-color); }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; padding: 4px 0; }
            
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .controls-bar, .bulk-action-bar { flex-direction: column; align-items: stretch; }
            .filter-group { flex-direction: column; min-width: 100%; }
            .filter-group select, .filter-group input { width: 100%; box-sizing: border-box; }
            .bulk-controls { width: 100%; flex-wrap: wrap; }
            .bulk-controls select { flex-grow: 1; }
            
            table, thead, tbody, th, td, tr { display: block; }
            th { display: none; }
            tr.item-row { margin-bottom: 12px; border: 1px solid var(--border-color); border-radius: 6px; box-shadow: 0 1px 3px rgba(9,30,66,0.06); }
            td { border: none !important; position: relative; padding: 10px 16px 10px 35%; border-bottom: 1px dashed var(--border-color) !important; }
            td:last-child { border-bottom: none !important; }
            td:before { position: absolute; left: 16px; top: 12px; font-weight: 600; font-size: 0.85rem; color: var(--text-muted); content: attr(data-label); }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            語言加強中心
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">逐句特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="vocab_manager.php" class="nav-link">單字管理</a>
            <a href="audio_manager.php" class="nav-link active">句子管理</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($successMessage): ?><div class="alert alert-success"><?= $successMessage ?></div><?php endif; ?>
        <?php if ($errorMessage): ?><div class="alert alert-error"><?= $errorMessage ?></div><?php endif; ?>

        <div class="card" style="padding-bottom: 24px;">
            <h2 class="card-header"><?= $langName ?>語音與句子資產盤點</h2>
            
            <div class="stats-grid">
                <div class="stat-box">
                    <div class="stat-val"><?= count($sentences) ?></div>
                    <div class="stat-label">入庫總句數</div>
                </div>
                <div class="stat-box">
                    <div class="stat-val"><?= $localCacheCount ?></div>
                    <div class="stat-label">現有音檔段落</div>
                </div>
                <div class="stat-box">
                    <div class="stat-val" style="color: var(--success-color);"><?= count($tableData) - count(array_filter($tableData, fn($t) => !$t['is_ready'])) ?></div>
                    <div class="stat-label">語音完整句子</div>
                </div>
                <div class="stat-box">
                    <div class="stat-val <?= count($missingTasks) > 0 ? 'missing' : '' ?>"><?= count($missingTasks) ?></div>
                    <div class="stat-label">待補齊段落</div>
                </div>
            </div>

            <?php if (count($missingTasks) > 0): ?>
                <button id="btn-start" class="btn btn-primary" onclick="startBatchProcessing()">執行批次生成 (缺漏 <?= count($missingTasks) ?> 段)</button>
            <?php else: ?>
                <button class="btn btn-primary" disabled>目前 <?= $langName ?> 所有語音皆已就緒</button>
            <?php endif; ?>

            <div id="progress-area" class="progress-container">
                <div class="progress-meta">
                    <span id="progress-text">準備啟動中...</span>
                    <span id="progress-percent">0%</span>
                </div>
                <div class="progress-bar">
                    <div id="progress-fill" class="progress-fill"></div>
                </div>
                <div id="log-box" class="log-box"></div>
            </div>
        </div>

        <div style="margin-bottom: 24px;">
            <h2 style="font-size: 1.15rem; font-weight: 600; margin-bottom: 16px;">句子庫管理</h2>
            
            <div class="controls-bar">
                <div class="filter-group">
                    <select id="lessonFilter" class="input-control" onchange="filterSentences()" style="max-width: 250px;">
                        <option value="all">顯示全部課程</option>
                        <?php foreach ($lessons as $lesson): ?>
                            <option value="<?= $lesson['id'] ?>"><?= htmlspecialchars($lesson['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" id="searchInput" class="input-control search-box" placeholder="輸入關鍵字搜尋句子或翻譯..." onkeyup="filterSentences()">
                </div>
            </div>

            <form method="POST" id="batchMoveForm">
                <div class="bulk-action-bar">
                    <label style="cursor: pointer; font-weight: 600; font-size: 0.9rem; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                        <input type="checkbox" id="selectAll" style="width: 16px; height: 16px;"> 全選目前列表
                    </label>
                    <div class="bulk-controls">
                        <input type="hidden" name="action" value="move_lessons">
                        <select name="target_lesson_id" class="input-control" required>
                            <option value="">-- 將勾選句子移至課程 --</option>
                            <?php foreach ($lessons as $lesson): ?>
                                <option value="<?= $lesson['id'] ?>"><?= htmlspecialchars($lesson['title']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn btn-primary btn-sm" onclick="return confirm('確定要移動選取的句子嗎？');">批次轉移</button>
                    </div>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th width="5%"></th>
                            <th width="15%">課程</th>
                            <th width="35%"><?= $langName ?>內容</th>
                            <th width="20%">中文翻譯</th>
                            <th width="15%">語音狀態</th>
                            <th width="10%">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tableData as $row): ?>
                            <tr class="item-row" data-lesson-id="<?= $row['lesson_id'] ?>" data-search="<?= htmlspecialchars($row['search_text']) ?>">
                                <td data-label="選取">
                                    <input type="checkbox" name="sentence_ids[]" value="<?= $row['id'] ?>" class="item-checkbox" style="width:16px; height:16px; cursor:pointer;">
                                </td>
                                <td data-label="課程">
                                    <span class="lesson-badge" title="<?= htmlspecialchars($lessonMap[$row['lesson_id']] ?? '未知課程') ?>">
                                        <?= htmlspecialchars($lessonMap[$row['lesson_id']] ?? '未知課程') ?>
                                    </span>
                                </td>
                                <td data-label="<?= $langName ?>內容" style="font-size: 1.05rem; font-weight: 500;"><?= $row['jp_html'] ?></td>
                                <td data-label="中文翻譯" style="color: var(--text-muted); font-size: 0.9rem;"><?= htmlspecialchars($row['tw_translation']) ?></td>
                                <td data-label="語音狀態">
                                    <?php if ($row['is_ready']): ?>
                                        <span class="status-badge status-ready">就緒</span>
                                    <?php else: ?>
                                        <span class="status-badge status-missing">缺 <?= $row['missing_count'] ?> 段</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="操作">
                                    <button type="button" class="btn btn-danger" onclick="deleteSentence(<?= $row['id'] ?>)">刪除</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        
                        <tr id="noResultsRow" style="display: none; background: transparent; box-shadow: none;">
                            <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 32px; border: 1px dashed var(--border-color); border-radius: 6px;">找不到符合條件的句子。</td>
                        </tr>
                        
                        <?php if (empty($tableData)): ?>
                            <tr style="background: transparent; box-shadow: none;">
                                <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 32px; border: 1px dashed var(--border-color); border-radius: 6px;">目前資料庫中沒有任何 <?= $langName ?> 句子。</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </form>
        </div>
        
        <form method="POST" id="singleDeleteForm" style="display: none;">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="delete_id" id="singleDeleteId" value="">
        </form>

    </div>

    <script>
        // JS 即時搜尋與課程篩選邏輯
        function filterSentences() {
            const keyword = document.getElementById('searchInput').value.toLowerCase();
            const lessonId = document.getElementById('lessonFilter').value;
            const rows = document.querySelectorAll('.item-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const searchText = row.getAttribute('data-search');
                const rowLesson = row.getAttribute('data-lesson-id');

                const matchText = searchText.includes(keyword);
                const matchLesson = (lessonId === 'all' || rowLesson === lessonId);

                if (matchText && matchLesson) {
                    row.style.display = "";
                    visibleCount++;
                } else {
                    row.style.display = "none";
                    // 隱藏時自動取消勾選，防止誤操
                    const cb = row.querySelector('.item-checkbox');
                    if (cb) cb.checked = false;
                }
            });

            // 顯示或隱藏「無結果」提示
            const noResultsRow = document.getElementById('noResultsRow');
            if (noResultsRow) {
                noResultsRow.style.display = (visibleCount === 0 && rows.length > 0) ? "" : "none";
            }
            
            // 取消全選狀態
            const selectAllBtn = document.getElementById('selectAll');
            if(selectAllBtn) selectAllBtn.checked = false;
        }

        // 全選功能邏輯 (只全選目前畫面顯示出來的句子)
        document.getElementById('selectAll')?.addEventListener('change', function(e) {
            document.querySelectorAll('.item-row').forEach(row => {
                if (row.style.display !== 'none') {
                    const cb = row.querySelector('.item-checkbox');
                    if (cb) cb.checked = e.target.checked;
                }
            });
        });

        // 單一刪除觸發器
        function deleteSentence(id) {
            if (confirm('確定要刪除這句話嗎？相關的複習進度也會一併清除，且無法復原。')) {
                document.getElementById('singleDeleteId').value = id;
                document.getElementById('singleDeleteForm').submit();
            }
        }

        // 語音批次生成邏輯
        const tasks = <?= json_encode($missingTasks) ?>;
        const btnStart = document.getElementById('btn-start');
        const progressArea = document.getElementById('progress-area');
        const progressFill = document.getElementById('progress-fill');
        const progressText = document.getElementById('progress-text');
        const progressPercent = document.getElementById('progress-percent');
        const logBox = document.getElementById('log-box');

        function addLog(msg) {
            const line = document.createElement('div');
            line.innerText = `[${new Date().toLocaleTimeString()}] ${msg}`;
            logBox.appendChild(line);
            logBox.scrollTop = logBox.scrollHeight;
        }

        async function startBatchProcessing() {
            if (tasks.length === 0) return;
            
            btnStart.disabled = true;
            btnStart.innerText = "生成作業進行中，請勿關閉網頁...";
            progressArea.style.display = 'block';
            addLog(`啟動批次作業，共計 ${tasks.length} 項缺漏任務。`);

            for (let i = 0; i < tasks.length; i++) {
                const text = tasks[i];
                const percent = Math.round(((i) / tasks.length) * 100);
                
                progressFill.style.width = percent + '%';
                progressPercent.innerText = percent + '%';
                progressText.innerText = `正在處理 (${i + 1}/${tasks.length}): 準備生成中...`;

                try {
                    const formData = new FormData();
                    formData.append('text', text);
                    formData.append('lang', '<?= TTS_LANG_CODE ?>');

                    const response = await fetch('api.php', { method: 'POST', body: formData });
                    const result = await response.json();

                    if (result.error) {
                        addLog(`錯誤: ${text.substring(0, 10)}... -> ${result.error}`);
                    } else {
                        addLog(`成功: ${text.substring(0, 15)}${text.length > 15 ? '...' : ''}`);
                    }
                } catch (error) {
                    addLog(`連線異常: ${text.substring(0, 10)}...`);
                }

                await new Promise(resolve => setTimeout(resolve, 800)); // 避免 API 封鎖
            }

            progressFill.style.width = '100%';
            progressPercent.innerText = '100%';
            progressText.innerText = "所有語音生成完畢！";
            btnStart.innerText = "作業完成，即將重新整理...";
            addLog("批次生成作業已全部完成！");
            
            setTimeout(() => { window.location.reload(); }, 1500);
        }
    </script>
</body>
</html>