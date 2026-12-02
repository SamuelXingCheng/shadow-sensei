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

// 4. 處理課程複選與排序條件 (PHP 後端處理)
$filterLessonIds = $_GET['lesson_ids'] ?? [];
if (!is_array($filterLessonIds)) {
    $filterLessonIds = array_filter(explode(',', $filterLessonIds));
}
$filterLessonIds = array_map('intval', $filterLessonIds);
$filterLessonIds = array_filter($filterLessonIds, fn($id) => $id > 0);

$lessonFilterSql = "";
if (!empty($filterLessonIds)) {
    $inClause = implode(',', $filterLessonIds);
    $lessonFilterSql = " AND s.lesson_id IN ($inClause) ";
}

// 新增：FSI 題型篩選邏輯
$fsiFilter = $_GET['fsi_filter'] ?? 'all';
$fsiFilterSql = "";
if ($fsiFilter === 'base') {
    $fsiFilterSql = " AND s.is_drill = 0 ";
} elseif ($fsiFilter === 'drill') {
    $fsiFilterSql = " AND s.is_drill = 1 ";
}

// 新增：封存狀態篩選 (封存是每個使用者各自的)
// 封存是分模式的：聽力封存了，口說還是會出現
$archiveModeNames = ['listening' => '聽力', 'speaking' => '口說', 'output' => '輸出', 'fsi' => 'FSI'];
$archiveFilter = $_GET['archive_filter'] ?? 'all';
if ($archiveFilter !== 'all' && $archiveFilter !== 'any' && !isset($archiveModeNames[$archiveFilter])) {
    $archiveFilter = 'all';
}
$archiveFilterSql = "";
$archiveUid = (int)CURRENT_USER_ID;
if ($archiveFilter === 'any') {
    $archiveFilterSql = " AND EXISTS (SELECT 1 FROM sentence_archives sa2 WHERE sa2.sentence_id = s.id AND sa2.user_id = {$archiveUid}) ";
} elseif ($archiveFilter !== 'all') {
    // $archiveFilter 已經過白名單檢查
    $archiveFilterSql = " AND EXISTS (SELECT 1 FROM sentence_archives sa2 WHERE sa2.sentence_id = s.id AND sa2.user_id = {$archiveUid} AND sa2.review_mode = '{$archiveFilter}') ";
}

$sortOption = $_GET['sort'] ?? 'id_desc';
$orderBySql = "ORDER BY s.id DESC";
if ($sortOption === 'score_desc') {
    $orderBySql = "ORDER BY speak_score DESC, s.id DESC"; 
} elseif ($sortOption === 'score_asc') {
    $orderBySql = "ORDER BY speak_score ASC, s.id DESC";  
}

// 5. 取得資料 (加入口說評分子查詢與 FSI 篩選)
try {
    $sql = "
        SELECT s.*, 
        (SELECT MAX(ease_factor) FROM user_progress WHERE sentence_id = s.id AND review_mode = 'speaking') as speak_score,
        -- 新增：檢查是否有其他卡片的 base_sentence 是這句話的純文字，回傳 1 或 0
        (SELECT COUNT(*) FROM sentences WHERE base_sentence = s.jp_plain AND target_lang = ?) as has_fsi_drills,
        (SELECT GROUP_CONCAT(sa.review_mode) FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = ?) as archived_modes
        FROM sentences s 
        WHERE s.target_lang = ? 
        {$lessonFilterSql} 
        {$fsiFilterSql} 
        {$archiveFilterSql} 
        {$orderBySql}
    ";
    $stmt = $pdo->prepare($sql);
    // 關鍵修正：因為 SQL 裡面多了一個問號，這裡 execute 陣列最前面要多塞一個 CURRENT_LANG
    $stmt->execute([CURRENT_LANG, CURRENT_USER_ID, CURRENT_LANG]);
    $sentences = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $cachedRecords = $pdo->query("SELECT text_hash FROM audio_cache")->fetchAll(PDO::FETCH_COLUMN);
    $cachedHashes = array_flip($cachedRecords);

    // 撈取實際綁定的切割段落 (如果有)
    $sentenceIds = array_column($sentences, 'id');
    $segmentsGrouped = [];
    if (!empty($sentenceIds)) {
        $inIds = implode(',', $sentenceIds);
        $stmtSeg = $pdo->query("SELECT * FROM sentence_segments WHERE sentence_id IN ($inIds) ORDER BY sentence_id, segment_order ASC");
        while ($seg = $stmtSeg->fetch(PDO::FETCH_ASSOC)) {
            $segmentsGrouped[$seg['sentence_id']][] = $seg;
        }
    }
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

// 6. 動態切分演算法 (用來檢測未綁定音檔的預設狀態)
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

// 7. 數據分析與狀態盤點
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
        // 新增：將 FSI 提示詞也納入搜尋範圍
        'search_text' => strtolower(strip_tags($s['jp_html']) . ' ' . $s['tw_translation'] . ' ' . ($s['drill_cue'] ?? '')),
        'speak_score' => $s['speak_score'], 
        'segments' => $segmentsGrouped[$s['id']] ?? [],
        'is_drill' => $s['is_drill'],
        'drill_cue' => $s['drill_cue'],
        'has_fsi_drills' => $s['has_fsi_drills'],
        'archived_modes' => array_values(array_intersect(array_keys($archiveModeNames), explode(',', (string)$s['archived_modes'])))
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
            --btn-hard: #ff991f; --light-bg-1: #ebecf0; --light-bg-2: #fafbfc;
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; padding-bottom: 80px; }
        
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

        .controls-bar { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 16px 20px; margin-bottom: 20px; }
        .input-control { padding: 8px 12px; border: 1px solid var(--border-color); border-radius: 4px; outline: none; font-size: 0.9rem; transition: border-color 0.2s; background: #fff; width: 100%; box-sizing: border-box;}
        .input-control:focus { border-color: var(--primary-color); }
        
        .bulk-action-bar { background: #fafbfc; border: 1px solid var(--border-color); border-radius: 6px; padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 10px;}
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

        .archived-badge { display: inline-block; padding: 4px 8px; border-radius: 4px; font-size: 0.8rem; font-weight: 700; color: var(--text-muted); background: var(--light-bg-1); border: 1px dashed var(--text-muted); margin: 0 0 8px 6px; cursor: pointer; font-family: inherit; }
        .archived-badge:hover { color: var(--danger-color); border-color: var(--danger-color); }
        .score-badge { display: inline-block; padding: 4px 8px; border-radius: 4px; font-size: 0.8rem; font-weight: 700; color: white; margin-bottom: 8px; }
        .score-high { background: var(--success-color); }
        .score-mid { background: var(--btn-hard); }
        .score-low { background: var(--danger-color); }
        .score-none { background: var(--text-muted); }

        .segment-list { display: flex; flex-direction: column; gap: 6px; margin-top: 12px; background: var(--light-bg-2); padding: 10px; border-radius: 4px; border: 1px dashed var(--border-color); }
        .segment-item { display: flex; justify-content: space-between; align-items: center; background: white; border: 1px solid var(--border-color); padding: 6px 10px; border-radius: 4px; font-size: 0.85rem; }
        .audio-status { font-size: 0.75rem; font-weight: 600; padding: 2px 6px; border-radius: 12px; }
        .audio-yes { background: #e3fcef; color: #006644; }
        .audio-no { background: #ffebe6; color: #de350b; }

        .fsi-batch-bar { position: fixed; bottom: 0; left: 0; width: 100%; background: var(--card-bg); border-top: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 -2px 10px rgba(0,0,0,0.05); z-index: 100; box-sizing: border-box; }

        table { width: 100%; border-collapse: separate; border-spacing: 0 8px; margin-top: 10px; }
        th { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; padding: 8px 16px; text-transform: uppercase; letter-spacing: 0.05em; text-align: left; }
        
        tr.item-row { background: var(--card-bg); transition: 0.2s; box-shadow: 0 1px 2px rgba(9,30,66,0.06); }
        tr.item-row:hover { box-shadow: 0 3px 8px rgba(9,30,66,0.1); transform: translateY(-1px); }
        
        td { font-size: 0.95rem; color: var(--text-main); padding: 16px; vertical-align: top; border-top: 1px solid var(--border-color); border-bottom: 1px solid var(--border-color); }
        td:first-child { border-left: 1px solid var(--border-color); border-radius: 6px 0 0 6px; vertical-align: middle;}
        td:last-child { border-right: 1px solid var(--border-color); border-radius: 0 6px 6px 0; vertical-align: middle;}
        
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
            .bulk-action-bar { flex-direction: column; align-items: stretch; }
            .bulk-controls { width: 100%; flex-wrap: wrap; }
            .bulk-controls select { flex-grow: 1; }
            
            table, thead, tbody, th, td, tr { display: block; }
            th { display: none; }
            tr.item-row { margin-bottom: 12px; border: 1px solid var(--border-color); border-radius: 6px; box-shadow: 0 1px 3px rgba(9,30,66,0.06); }
            td { border: none !important; position: relative; padding: 10px 16px; border-bottom: 1px dashed var(--border-color) !important; }
            td:last-child { border-bottom: none !important; }
            td:nth-child(2) { padding-left: 35%; }
            td:nth-child(2):before { position: absolute; left: 16px; top: 12px; font-weight: 600; font-size: 0.85rem; color: var(--text-muted); content: attr(data-label); }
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
            <a href="textbook.php" class="nav-link">課本資料庫</a>
            <a href="drill.php" class="nav-link">主題特訓</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($successMessage): ?><div class="alert alert-success"><?= $successMessage ?></div><?php endif; ?>
        <?php if ($errorMessage): ?><div class="alert alert-error"><?= $errorMessage ?></div><?php endif; ?>

        <div class="card" style="padding-bottom: 24px;">
            <h2 class="card-header"><?= $langName ?>語音與資產盤點</h2>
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

        <h2 style="font-size: 1.15rem; font-weight: 600; margin-bottom: 16px;">句子庫管理 (進階篩選與段落)</h2>
            
        <div class="controls-bar">
            <form method="GET">
                <div style="display: flex; gap: 16px; margin-bottom: 16px; flex-wrap: wrap;">
                    <div style="flex: 1; min-width: 160px;">
                        <label style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); display: block; margin-bottom: 6px;">評分排序</label>
                        <select name="sort" class="input-control">
                            <option value="id_desc" <?= $sortOption === 'id_desc' ? 'selected' : '' ?>>最新加入</option>
                            <option value="score_desc" <?= $sortOption === 'score_desc' ? 'selected' : '' ?>>口說熟練度 (高 ➡️ 低)</option>
                            <option value="score_asc" <?= $sortOption === 'score_asc' ? 'selected' : '' ?>>口說熟練度 (低 ➡️ 高) - 找弱點</option>
                        </select>
                    </div>
                    
                    <div style="flex: 1; min-width: 160px;">
                        <label style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); display: block; margin-bottom: 6px;">句子類型</label>
                        <select name="fsi_filter" class="input-control">
                            <option value="all" <?= $fsiFilter === 'all' ? 'selected' : '' ?>>全部顯示 (母句 + FSI)</option>
                            <option value="base" <?= $fsiFilter === 'base' ? 'selected' : '' ?>>僅顯示一般母句</option>
                            <option value="drill" <?= $fsiFilter === 'drill' ? 'selected' : '' ?>>僅顯示 FSI 變形題</option>
                        </select>
                    </div>

                    <div style="flex: 1; min-width: 160px;">
                        <label style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); display: block; margin-bottom: 6px;">封存狀態</label>
                        <select name="archive_filter" class="input-control">
                            <option value="all" <?= $archiveFilter === 'all' ? 'selected' : '' ?>>全部顯示</option>
                            <option value="any" <?= $archiveFilter === 'any' ? 'selected' : '' ?>>任一模式已封存</option>
                            <?php foreach ($archiveModeNames as $modeKey => $modeLabel): ?>
                                <option value="<?= $modeKey ?>" <?= $archiveFilter === $modeKey ? 'selected' : '' ?>>在<?= $modeLabel ?>模式封存</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div style="flex: 2; min-width: 200px;">
                        <label style="font-size: 0.85rem; font-weight: 600; color: var(--text-muted); display: block; margin-bottom: 6px;">即時關鍵字搜尋 (不需送出)</label>
                        <input type="text" id="searchInput" class="input-control" placeholder="輸入日文、中文或變形提示詞..." onkeyup="filterSentences()">
                    </div>
                </div>

                <details style="background: var(--light-bg-2); border: 1px solid var(--border-color); border-radius: 4px; overflow: hidden; margin-bottom: 12px;">
                    <summary style="padding: 10px 16px; font-size: 0.9rem; font-weight: 600; cursor: pointer; outline: none;">
                        課程範圍過濾 (已選定 <?= count($filterLessonIds) ?> 課) ▾
                    </summary>
                    <div style="padding: 16px; border-top: 1px solid var(--border-color); display: flex; flex-wrap: wrap; gap: 10px; max-height: 150px; overflow-y: auto;">
                        <label style="display: inline-flex; align-items: center; font-size: 0.85rem; cursor: pointer;">
                            <input type="checkbox" name="lesson_ids[]" value="0" <?= empty($filterLessonIds) ? 'checked' : '' ?> onchange="if(this.checked) document.querySelectorAll('.lesson-chk').forEach(c => c.checked = false);" style="margin-right: 6px;"> 全部混合
                        </label>
                        <?php foreach ($lessons as $lesson): ?>
                            <label style="display: inline-flex; align-items: center; font-size: 0.85rem; cursor: pointer;">
                                <input type="checkbox" class="lesson-chk" name="lesson_ids[]" value="<?= $lesson['id'] ?>" <?= in_array($lesson['id'], $filterLessonIds) ? 'checked' : '' ?> onchange="if(this.checked) document.querySelector('input[value=\'0\']').checked = false;" style="margin-right: 6px;">
                                <?= htmlspecialchars($lesson['title']) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </details>
                <button type="submit" class="btn btn-primary" style="width: auto; padding: 6px 16px; font-size: 0.9rem;">套用排序與篩選</button>
            </form>
        </div>

        <div id="fsi-progress-area" class="progress-container" style="background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 24px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9,30,66,0.04);">
            <div class="progress-meta">
                <span id="fsi-progress-text" style="color: var(--btn-hard); font-weight: 700;">FSI 變形題淬鍊中...</span>
                <span id="fsi-progress-percent" style="font-weight: 700;">0%</span>
            </div>
            <div class="progress-bar">
                <div id="fsi-progress-fill" class="progress-fill" style="background: var(--btn-hard); width: 0%;"></div>
            </div>
            <div id="fsi-log-box" class="log-box"></div>
        </div>

        <form method="POST" id="mainTableForm">
            <div class="bulk-action-bar">
                <label style="cursor: pointer; font-weight: 600; font-size: 0.9rem; color: var(--text-main); display: flex; align-items: center; gap: 8px;">
                    <input type="checkbox" id="selectAll" style="width: 16px; height: 16px;"> 全選畫面列表
                </label>
                <div class="bulk-controls">
                    <input type="hidden" name="action" id="bulkActionInput" value="move_lessons">
                    <select name="target_lesson_id" id="targetLessonSelect" class="input-control" style="width: auto;">
                        <option value="">-- 將勾選句移至 --</option>
                        <?php foreach ($lessons as $lesson): ?>
                            <option value="<?= $lesson['id'] ?>"><?= htmlspecialchars($lesson['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn btn-primary btn-sm" onclick="submitBulkMove()">執行移動</button>
                </div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th width="5%"></th>
                        <th width="12%">課程</th>
                        <th width="45%">內容與切割段落狀態</th>
                        <th width="18%">中文翻譯</th>
                        <th width="10%">語音狀態</th>
                        <th width="10%">操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tableData as $row): ?>
                        <?php 
                            $score = $row['speak_score'] ? (float)$row['speak_score'] : null;
                            if ($score === null) { $badgeClass = 'score-none'; $scoreText = '尚未練習'; }
                            elseif ($score >= 2.5) { $badgeClass = 'score-high'; $scoreText = '熟練 (' . number_format($score, 1) . ')'; }
                            elseif ($score >= 1.5) { $badgeClass = 'score-mid'; $scoreText = '普通 (' . number_format($score, 1) . ')'; }
                            else { $badgeClass = 'score-low'; $scoreText = '困難 (' . number_format($score, 1) . ')'; }
                        ?>
                        <tr class="item-row" data-search="<?= htmlspecialchars($row['search_text']) ?>">
                            <td data-label="選取">
                                <?php 
                                    $hasFsi = (isset($row['has_fsi_drills']) && $row['has_fsi_drills'] > 0);
                                    $isFsiDrill = (isset($row['is_drill']) && $row['is_drill'] == 1);
                                    
                                    // 條件：必須是 >= 2.5 的高分句，且「未生成過 FSI」，且「本身不是變形題」才會預設打勾
                                    $shouldAutoCheck = ($score >= 2.5 && !$hasFsi && !$isFsiDrill);
                                ?>
                                <input type="checkbox" name="sentence_ids[]" value="<?= $row['id'] ?>" class="item-checkbox" data-has-fsi="<?= $hasFsi || $isFsiDrill ? '1' : '0' ?>" style="width:16px; height:16px; cursor:pointer;" <?= $shouldAutoCheck ? 'checked' : '' ?>>
                            </td>
                            <td data-label="課程">
                                <span class="lesson-badge" title="<?= htmlspecialchars($lessonMap[$row['lesson_id']] ?? '未知課程') ?>">
                                    <?= htmlspecialchars($lessonMap[$row['lesson_id']] ?? '未知課程') ?>
                                </span>
                            </td>
                            <td data-label="內容">
                                <div class="score-badge <?= $badgeClass ?>"><?= $scoreText ?></div>
                                <?php foreach ($row['archived_modes'] as $am): ?>
                                    <button type="button" class="archived-badge" title="點一下取消這個模式的封存" onclick="unarchiveMode(<?= $row['id'] ?>, '<?= $am ?>', this)">已封存：<?= $archiveModeNames[$am] ?> ✕</button>
                                <?php endforeach; ?>
                                
                                <?php if (isset($row['is_drill']) && $row['is_drill'] == 1): ?>
                                    <div style="background: #e9f2ff; color: #0052cc; padding: 2px 6px; border-radius: 4px; font-size: 0.75rem; font-weight: 600; margin-bottom: 8px; display: inline-block;">
                                        FSI 變形題 (提示：<?= htmlspecialchars($row['drill_cue'] ?? '') ?>)
                                    </div>
                                <?php endif; ?>

                                <div style="font-size: 1.15rem; font-weight: 500; margin-bottom: 8px;"><?= $row['jp_html'] ?></div>
                                
                                <div class="segment-list">
                                    <div style="font-size: 0.75rem; font-weight: 600; color: var(--text-muted); display: flex; justify-content: space-between;">
                                        <span>切割段落 (未來可編輯)</span>
                                    </div>
                                    <?php if (empty($row['segments'])): ?>
                                        <div style="font-size: 0.85rem; color: var(--btn-hard);">※ 尚未手動切割 (目前由系統動態分段)</div>
                                    <?php else: ?>
                                        <?php foreach ($row['segments'] as $idx => $seg): ?>
                                            <div class="segment-item">
                                                <span><?= ($idx+1) ?>. <?= htmlspecialchars($seg['jp_text']) ?></span>
                                                <span class="audio-status <?= !empty($seg['audio_path']) ? 'audio-yes' : 'audio-no' ?>">
                                                    <?= !empty($seg['audio_path']) ? '✓ 獨立音檔' : '✗ 無音檔' ?>
                                                </span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td data-label="中文翻譯" style="color: var(--text-muted); font-size: 0.9rem;">
                                <?= htmlspecialchars($row['tw_translation']) ?>
                            </td>
                            <td data-label="語音狀態">
                                <?php if ($row['is_ready']): ?>
                                    <span class="status-badge status-ready">就緒</span>
                                <?php else: ?>
                                    <span class="status-badge status-missing">缺 <?= $row['missing_count'] ?> 段</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="操作" style="vertical-align: middle;">
                                <div style="display: flex; flex-direction: column; gap: 6px;">
                                    
                                    <?php if (!isset($row['is_drill']) || $row['is_drill'] != 1): ?>
                                        <?php if (isset($row['has_fsi_drills']) && $row['has_fsi_drills'] > 0): ?>
                                            <span style="background: var(--light-bg-1); color: var(--text-muted); padding: 6px 12px; border-radius: 4px; font-size: 0.85rem; font-weight: 600; text-align: center; border: 1px solid var(--border-color); cursor: not-allowed;">
                                                已生成 FSI
                                            </span>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-sm" style="background: var(--btn-hard); color: white;" onclick="generateSingleFSI(<?= $row['id'] ?>, this)">生成 FSI</button>
                                        <?php endif; ?>

                                    <?php endif; ?>
                                    
                                    <button type="button" class="btn btn-danger btn-sm" onclick="deleteSentence(<?= $row['id'] ?>)">刪除</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    
                    <tr id="noResultsRow" style="display: none; background: transparent; box-shadow: none;">
                        <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 32px; border: 1px dashed var(--border-color); border-radius: 6px;">找不到符合條件的句子。</td>
                    </tr>
                </tbody>
            </table>
        </form>

        <form method="POST" id="singleDeleteForm" style="display: none;">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="delete_id" id="singleDeleteId" value="">
        </form>
    </div>

    <div class="fsi-batch-bar">
        <div>
            <div style="font-weight: 600; color: var(--text-main); font-size: 1.1rem;">FSI 題庫淬鍊引擎</div>
            <div style="font-size: 0.85rem; color: var(--text-muted);">系統預設已自動勾選分數 >= 2.5 的高分句</div>
        </div>
        <button type="button" class="btn btn-primary" style="width: auto; background: var(--btn-hard);" onclick="submitFSIBatch()">將勾選句送入 FSI 引擎</button>
    </div>

    <script>
        // JS 即時搜尋邏輯
        function filterSentences() {
            const keyword = document.getElementById('searchInput').value.toLowerCase();
            const rows = document.querySelectorAll('.item-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const searchText = row.getAttribute('data-search');
                if (searchText.includes(keyword)) {
                    row.style.display = "";
                    visibleCount++;
                } else {
                    row.style.display = "none";
                    const cb = row.querySelector('.item-checkbox');
                    if (cb) cb.checked = false;
                }
            });

            const noResultsRow = document.getElementById('noResultsRow');
            if (noResultsRow) {
                noResultsRow.style.display = (visibleCount === 0 && rows.length > 0) ? "" : "none";
            }
        }

        // 全選功能邏輯 (排除已生成 FSI 或是變形題的選項)
        document.getElementById('selectAll')?.addEventListener('change', function(e) {
            document.querySelectorAll('.item-row').forEach(row => {
                if (row.style.display !== 'none') {
                    const cb = row.querySelector('.item-checkbox');
                    if (cb) {
                        if (e.target.checked && cb.getAttribute('data-has-fsi') === '1') {
                            cb.checked = false; 
                        } else {
                            cb.checked = e.target.checked;
                        }
                    }
                }
            });
        });

        // 提交批次移動
        function submitBulkMove() {
            const target = document.getElementById('targetLessonSelect').value;
            if (!target) {
                alert('請選擇目標課程！');
                return;
            }
            if (confirm('確定要移動選取的句子嗎？')) {
                document.getElementById('bulkActionInput').value = 'move_lessons';
                document.getElementById('mainTableForm').action = ''; 
                document.getElementById('mainTableForm').submit();
            }
        }

        // 1. 單句閃電 FSI 生成按鈕邏輯 (無表情符號純淨版)
        // 單句閃電 FSI 生成按鈕邏輯
        async function generateSingleFSI(sentenceId, btn) {
            const originalText = btn.innerText;
            btn.disabled = true;
            btn.innerText = "生成中...";

            try {
                const formData = new FormData();
                formData.append('sentence_id', sentenceId);

                const response = await fetch('api_fsi_generate.php', { method: 'POST', body: formData });
                const rawText = await response.text(); 

                try {
                    const result = JSON.parse(rawText); 
                    if (result.status === 'success') {
                        // 組裝 HTML 塞入彈出視窗
                        let resultHtml = '';
                        if (result.items && result.items.length > 0) {
                            result.items.forEach(item => {
                                resultHtml += `
                                    <div style="background: var(--light-bg-2); padding: 12px; border-radius: 6px; border: 1px dashed var(--border-color);">
                                        <div style="font-size: 0.8rem; font-weight: 600; color: var(--primary-color); margin-bottom: 4px;">[變形提示] ${item.drill_cue}</div>
                                        <div style="font-size: 1.1rem; font-weight: 600; color: var(--text-main); margin-bottom: 4px;">${item.jp_html}</div>
                                        <div style="font-size: 0.9rem; color: var(--text-muted);">${item.tw}</div>
                                    </div>
                                `;
                            });
                        }
                        
                        document.getElementById('fsiResultContent').innerHTML = resultHtml;
                        document.getElementById('fsiResultModal').style.display = 'flex';
                    } else {
                        alert(`失敗：${result.message}`);
                        btn.disabled = false;
                        btn.innerText = originalText;
                    }
                } catch (parseError) {
                    console.error("後端原始錯誤內容:", rawText);
                    alert(`PHP 後端發生錯誤！\n\n系統回傳了以下訊息：\n${rawText.substring(0, 150)}...`);
                    btn.disabled = false;
                    btn.innerText = originalText;
                }
            } catch (error) {
                alert('網路連線完全中斷，請檢查網路或伺服器狀態。');
                btn.disabled = false;
                btn.innerText = originalText;
            }
        }

        // 關閉 Modal 並重整畫面
        function closeFsiResultModal() {
            document.getElementById('fsiResultModal').style.display = 'none';
            window.location.reload();
        }

        // 2. 勾選多句的 JS 佇列排隊異步生成邏輯 (無表情符號純淨版)
        async function submitFSIBatch() {
            // 抓取所有打勾的選項，過濾掉 data-has-fsi="1" 的元素，進行雙重防護
            const allChecked = Array.from(document.querySelectorAll('.item-checkbox:checked'));
            const checkboxes = allChecked.filter(cb => cb.getAttribute('data-has-fsi') !== '1');
            
            if (checkboxes.length === 0) {
                alert('您目前的勾選項中，沒有任何「尚未生成過 FSI」的母句。');
                return;
            }

            if (!confirm(`過濾已生成的句子後，確定要將 ${checkboxes.length} 個句子送入 FSI 引擎排隊生成嗎？\n(這可能需要一點時間，請勿關閉網頁)`)) {
                return;
            }

            const progressArea = document.getElementById('fsi-progress-area');
            const progressFill = document.getElementById('fsi-progress-fill');
            const progressText = document.getElementById('fsi-progress-text');
            const progressPercent = document.getElementById('fsi-progress-percent');
            const logBox = document.getElementById('fsi-log-box');

            logBox.innerHTML = '';
            progressArea.style.display = 'block';
            
            function addFsiLog(msg) {
                const line = document.createElement('div');
                line.innerText = `[${new Date().toLocaleTimeString()}] ${msg}`;
                logBox.appendChild(line);
                logBox.scrollTop = logBox.scrollHeight;
            }

            addFsiLog(`啟動 FSI 批次佇列，總計有 ${checkboxes.length} 個句子等待排隊。`);

            for (let i = 0; i < checkboxes.length; i++) {
                const id = checkboxes[i].value;
                const percent = Math.round((i / checkboxes.length) * 100);

                progressFill.style.width = percent + '%';
                progressPercent.innerText = percent + '%';
                progressText.innerText = `正在進行第 (${i + 1}/${checkboxes.length}) 句的變形設計...`;

                try {
                    const formData = new FormData();
                    formData.append('sentence_id', id);

                    const response = await fetch('api_fsi_generate.php', { method: 'POST', body: formData });
                    const result = await response.json();

                    if (result.status === 'success') {
                        addFsiLog(`成功 (ID: ${id}) -> ${result.message}`);
                    } else {
                        addFsiLog(`錯誤 (ID: ${id}) -> ${result.message}`);
                    }
                } catch (error) {
                    addFsiLog(`網路中斷或連線超時 (ID: ${id})`);
                }

                await new Promise(resolve => setTimeout(resolve, 500));
            }

            progressFill.style.width = '100%';
            progressPercent.innerText = '100%';
            progressText.innerText = "FSI 題庫批量淬鍊完成！";
            addFsiLog("批次排隊作業已全部安全結束。即將刷新頁面更新資料...");

            setTimeout(() => { window.location.reload(); }, 2000);
        }

        // 取消某個模式的封存 (點「已封存：聽力 ✕」標籤，不重新整理頁面)
        async function unarchiveMode(id, mode, badge) {
            const formData = new FormData();
            formData.append('action', 'unarchive');
            formData.append('sentence_id', id);
            formData.append('mode', mode);
            badge.disabled = true;
            try {
                const res = await fetch('archive_api.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                badge.remove();
            } catch (err) {
                alert('操作失敗：' + err.message);
                badge.disabled = false;
            }
        }

        function deleteSentence(id) {
            if (confirm('確定要刪除這句話嗎？相關進度與段落也會一併清除，且無法復原。')) {
                document.getElementById('singleDeleteId').value = id;
                document.getElementById('singleDeleteForm').submit();
            }
        }

        // 語音批次生成邏輯 (保留原功能)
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
            btnStart.innerText = "生成作業進行中...";
            progressArea.style.display = 'block';
            addLog(`啟動批次作業，共計 ${tasks.length} 項缺漏任務。`);

            for (let i = 0; i < tasks.length; i++) {
                const text = tasks[i];
                const percent = Math.round(((i) / tasks.length) * 100);
                
                progressFill.style.width = percent + '%';
                progressPercent.innerText = percent + '%';
                progressText.innerText = `處理中 (${i + 1}/${tasks.length})...`;

                try {
                    const formData = new FormData();
                    formData.append('text', text);
                    formData.append('lang', '<?= TTS_LANG_CODE ?>');

                    const response = await fetch('api.php', { method: 'POST', body: formData });
                    const result = await response.json();

                    if (result.error) addLog(`錯誤: ${text.substring(0, 10)}... -> ${result.error}`);
                    else addLog(`成功: ${text.substring(0, 15)}${text.length > 15 ? '...' : ''}`);
                } catch (error) {
                    addLog(`連線異常: ${text.substring(0, 10)}...`);
                }

                await new Promise(resolve => setTimeout(resolve, 800));
            }

            progressFill.style.width = '100%';
            progressPercent.innerText = '100%';
            progressText.innerText = "生成完畢！";
            btnStart.innerText = "作業完成，即將重新整理...";
            addLog("批次生成作業已全部完成！");
            
            setTimeout(() => { window.location.reload(); }, 1500);
        }
    </script>

    <div id="fsiResultModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
        <div style="background:var(--card-bg); padding:24px; border-radius:8px; max-width:550px; width:90%; box-shadow:0 4px 12px rgba(0,0,0,0.15);">
            <h3 style="margin-top:0; color:var(--text-main);">生成成功！</h3>
            <div style="font-size:0.9rem; color:var(--text-muted); margin-bottom:16px;">系統已為您產生以下 FSI 變形題並存入資料庫：</div>
            
            <div id="fsiResultContent" style="margin-bottom:24px; max-height:50vh; overflow-y:auto; display:flex; flex-direction:column; gap:12px; border-top: 1px solid var(--border-color); padding-top: 12px;">
                </div>
            
            <button type="button" class="btn btn-primary" onclick="closeFsiResultModal()">確認並重新整理列表</button>
        </div>
    </div>

</body>
</html>