<?php
require_once 'db.php';

$successMessage = '';
$errorMessage = '';

// 1. 處理新增單字 (加入強制去空白防護)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    // 強制去除首尾空白與全形空白，減少因為多打一個空白而產生的重複
    $word = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', $_POST['word'] ?? '');
    $reading = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', $_POST['reading'] ?? '');
    $meaning = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', $_POST['meaning'] ?? '');
    
    if (!empty($word)) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO vocabulary (target_lang, word, reading, meaning, sentence_count) 
                VALUES (?, ?, ?, ?, 0) 
                ON DUPLICATE KEY UPDATE 
                reading = VALUES(reading), meaning = VALUES(meaning)
            ");
            $stmt->execute([CURRENT_LANG, $word, $reading, $meaning]);
            
            $affectedRows = $stmt->rowCount();
            if ($affectedRows === 1) {
                $successMessage = "單字「{$word}」已成功新增。";
            } elseif ($affectedRows === 2) {
                $successMessage = "單字「{$word}」已存在，已更新其讀音與釋義。";
            }
        } catch (Exception $e) {
            $errorMessage = "新增失敗：" . $e->getMessage();
        }
    }
}

// 2. 處理單一刪除單字
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_vocab') {
    $id = intval($_POST['id']);
    if ($id > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM vocabulary WHERE id = ?");
            $stmt->execute([$id]);
            $successMessage = "單字已成功刪除。";
        } catch (Exception $e) {
            $errorMessage = "刪除失敗：" . $e->getMessage();
        }
    }
}

// 3. 處理批次刪除單字
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bulk_delete') {
    $ids = $_POST['vocab_ids'] ?? [];
    if (!empty($ids) && is_array($ids)) {
        try {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("DELETE FROM vocabulary WHERE id IN ($placeholders)");
            $stmt->execute($ids);
            $successMessage = "已成功批次刪除 " . count($ids) . " 個單字。";
        } catch (Exception $e) {
            $errorMessage = "批次刪除失敗：" . $e->getMessage();
        }
    } else {
        $errorMessage = "請至少勾選一個單字進行刪除。";
    }
}

// 4. 處理刪除關聯句子 (由 Modal 內觸發)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_sentence') {
    $deleteSentenceId = intval($_POST['sentence_id']);
    if ($deleteSentenceId > 0) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM user_progress WHERE sentence_id = ?")->execute([$deleteSentenceId]);
            $pdo->prepare("DELETE FROM sentences WHERE id = ?")->execute([$deleteSentenceId]);
            $pdo->commit();
            $successMessage = "句子已成功刪除。";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "句子刪除失敗：" . $e->getMessage();
        }
    }
}

// 🚀 5. 取得資料 (新增「找出重複單字」的 SQL 邏輯)
$showDuplicates = isset($_GET['show_duplicates']) && $_GET['show_duplicates'] == '1';

try {
    if ($showDuplicates) {
        // 抓出「讀音相同」或「釋義相同」的資料，方便使用者勾選刪除
        $stmt = $pdo->prepare("
            SELECT * FROM vocabulary 
            WHERE target_lang = ? 
            AND (
                (reading != '' AND reading IN (SELECT reading FROM vocabulary WHERE target_lang = ? AND reading != '' GROUP BY reading HAVING COUNT(*) > 1))
                OR 
                (meaning != '' AND meaning IN (SELECT meaning FROM vocabulary WHERE target_lang = ? AND meaning != '' GROUP BY meaning HAVING COUNT(*) > 1))
            )
            ORDER BY reading ASC, meaning ASC
        ");
        $stmt->execute([CURRENT_LANG, CURRENT_LANG, CURRENT_LANG]);
        $successMessage = "已為您篩選出「讀音」或「釋義」重複的單字，請勾選多餘的項目並刪除。";
    } else {
        // 預設列出全部
        $stmt = $pdo->prepare("SELECT * FROM vocabulary WHERE target_lang = ? ORDER BY id DESC");
        $stmt->execute([CURRENT_LANG]);
    }
    $vocabs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 預先抓取所有句子的學習狀態
    $stmtS = $pdo->prepare("
        SELECT s.id, s.jp_plain, s.jp_html, s.tw_translation, u.ease_factor 
        FROM sentences s 
        LEFT JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = 'listening'
        WHERE s.target_lang = ?
    ");
    $stmtS->execute([CURRENT_LANG]);
    $allSentences = $stmtS->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>單字管理 - 語言加強中心</title>
    <style>
        :root { 
            --primary-color: #0052cc; --primary-hover: #0047b3; 
            --success-color: #00875a; --danger-color: #de350b; 
            --bg-color: #f4f5f7; --card-bg: #ffffff; 
            --text-main: #172b4d; --text-muted: #5e6c84; --border-color: #dfe1e6; 
        }
        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 1000px; margin: 40px auto; padding: 0 20px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 32px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin-top: 0; margin-bottom: 20px; font-size: 1.15rem; font-weight: 600; color: var(--text-main); border-bottom: 1px solid var(--border-color); padding-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        
        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }

        .form-label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; }
        .input-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; box-sizing: border-box; outline: none; transition: border-color 0.2s; }
        .input-control:focus { border-color: var(--primary-color); }
        
        .btn { padding: 8px 16px; border-radius: 4px; font-weight: 600; cursor: pointer; border: none; font-size: 0.9rem; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-primary { background: var(--primary-color); color: white; }
        .btn-primary:hover:not(:disabled) { background: var(--primary-hover); }
        .btn-primary:disabled { background: #a5adba; cursor: not-allowed; }
        .btn-success { background: var(--success-color); color: white; }
        .btn-secondary { background: white; color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-secondary:hover { background: #fafbfc; border-color: #c1c7d0; }
        
        .btn-danger { background: transparent; color: var(--danger-color); border: 1px solid var(--border-color); }
        .btn-danger:hover { background: #ffebe6; border-color: var(--danger-color); }
        .btn-danger-solid { background: var(--danger-color); color: white; }
        .btn-danger-solid:disabled { background: #a5adba; cursor: not-allowed; }

        .action-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding: 12px 16px; background: #fafbfc; border: 1px solid var(--border-color); border-radius: 4px; flex-wrap: wrap; gap: 10px; }
        
        table { width: 100%; border-collapse: separate; border-spacing: 0 8px; margin-top: 10px; }
        th { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; padding: 8px 16px; text-transform: uppercase; letter-spacing: 0.05em; text-align: left; }
        
        tr.item-row { background: var(--card-bg); transition: 0.2s; box-shadow: 0 1px 2px rgba(9,30,66,0.06); }
        tr.item-row:hover { box-shadow: 0 3px 8px rgba(9,30,66,0.1); transform: translateY(-1px); }
        
        td { font-size: 0.95rem; color: var(--text-main); padding: 12px 16px; vertical-align: middle; border-top: 1px solid var(--border-color); border-bottom: 1px solid var(--border-color); }
        td:first-child { border-left: 1px solid var(--border-color); border-radius: 6px 0 0 6px; }
        td:last-child { border-right: 1px solid var(--border-color); border-radius: 0 6px 6px 0; }
        
        .td-word { font-size: 1.1rem; font-weight: 600; color: var(--primary-color); cursor: pointer; text-decoration: underline; text-underline-offset: 4px; }
        .td-word:hover { color: var(--primary-hover); }

        .status-badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; margin-left: 8px; white-space: nowrap; }
        .status-hard { background: #ffebe6; color: var(--danger-color); }
        .status-good { background: #e3fcef; color: var(--success-color); }
        .status-none { background: #ebecf0; color: var(--text-muted); }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(9, 30, 66, 0.54); z-index: 1000; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box; }
        .modal { background: #fff; width: 100%; max-width: 600px; border-radius: 6px; padding: 32px; box-shadow: 0 8px 16px rgba(9, 30, 66, 0.15); position: relative; max-height: 80vh; overflow-y: auto; }
        .modal-title { margin-top: 0; margin-bottom: 20px; font-size: 1.25rem; font-weight: 600; border-bottom: 2px solid var(--primary-color); padding-bottom: 10px; }

        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; }
            .action-bar { flex-direction: column; align-items: stretch; }
            .action-bar .input-control { margin: 10px 0; width: 100%; }
            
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
                <a href="?set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>;">日文</a>
                <a href="?set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">逐句特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="vocab_manager.php" class="nav-link active">單字管理</a>
            <a href="audio_manager.php" class="nav-link">句子管理</a>
            <a href="textbook.php" class="nav-link">課本資料庫</a>
            <a href="drill.php" class="nav-link">主題特訓</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($errorMessage) echo "<div class='alert alert-error'>{$errorMessage}</div>"; ?>
        <?php if ($successMessage) echo "<div class='alert alert-success'>{$successMessage}</div>"; ?>

        <div class="card" style="border-top: 4px solid var(--primary-color);">
            <h2 class="card-header">手動登錄新單字</h2>
            <form method="POST" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-end;">
                <input type="hidden" name="action" value="add">
                <div style="flex: 2; min-width: 150px;">
                    <label class="form-label">目標單字</label>
                    <input type="text" name="word" class="input-control" required placeholder="例如：飛行機">
                </div>
                <div style="flex: 3; min-width: 200px;">
                    <label class="form-label">讀音 / 平假名</label>
                    <input type="text" name="reading" class="input-control" placeholder="例如：ひこうき">
                </div>
                <div style="flex: 3; min-width: 200px;">
                    <label class="form-label">釋義</label>
                    <input type="text" name="meaning" class="input-control" placeholder="例如：飛機">
                </div>
                <button type="submit" class="btn btn-primary" style="height: 42px;">新增入庫</button>
            </form>
        </div>

        <div class="card" style="padding: 0;">
            <div class="card-header" style="margin: 32px 32px 16px 32px; border-bottom: none; padding-bottom: 0;">
                <div><?= $langName ?> 單字資產清單</div>
            </div>
            
            <form method="POST" id="bulkForm" style="margin: 0;">
                <input type="hidden" name="action" value="bulk_delete">
                <div style="padding: 0 16px;">
                    <div class="action-bar">
                        <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
                            <input type="checkbox" id="selectAll" onclick="toggleSelectAll(this)" style="width: 16px; height: 16px;"> 全選目前列表
                        </label>
                        
                        <div style="flex-grow: 1; max-width: 400px; margin: 0 15px; display: flex; gap: 8px;">
                            <input type="text" id="searchInput" class="input-control" placeholder="搜尋單字或釋義..." onkeyup="filterVocab()">
                            
                            <?php if ($showDuplicates): ?>
                                <a href="vocab_manager.php" class="btn btn-secondary" style="white-space: nowrap;">顯示全部</a>
                            <?php else: ?>
                                <a href="?show_duplicates=1" class="btn btn-secondary" style="white-space: nowrap;" title="自動篩選出讀音或釋義重複的項目">找出重複</a>
                            <?php endif; ?>
                        </div>

                        <div style="display: flex; gap: 12px;">
                            <button type="button" class="btn btn-primary" id="bulkMakeBtn" disabled onclick="bulkMakeSentences()">批次造句</button>
                            <button type="submit" class="btn btn-danger-solid" id="bulkDeleteBtn" disabled onclick="return confirm('確定要刪除選取的單字嗎？');">批次刪除</button>
                        </div>
                    </div>
                </div>

                <div style="padding: 0 16px 16px 16px; overflow-x: auto;">
                    <table id="vocabTable">
                        <thead>
                            <tr>
                                <th width="5%"></th>
                                <th width="20%">單字 (點擊檢視句子)</th>
                                <th width="20%">讀音</th>
                                <th width="20%">釋義</th>
                                <th width="15%">覆蓋句數</th>
                                <th width="20%" style="text-align: right;">操作</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($vocabs as $vocab): ?>
                                <?php
                                    // 動態精準計算這顆單字的實際覆蓋句數
                                    $actualCount = 0;
                                    foreach ($allSentences as $s) {
                                        if (mb_strpos($s['jp_plain'], $vocab['word']) !== false) {
                                            $actualCount++;
                                        }
                                    }
                                ?>
                                <tr class="item-row" data-word="<?= htmlspecialchars(strtolower($vocab['word'])) ?>" data-reading="<?= htmlspecialchars(strtolower($vocab['reading'])) ?>" data-meaning="<?= htmlspecialchars(strtolower($vocab['meaning'])) ?>">
                                    <td data-label="選取"><input type="checkbox" name="vocab_ids[]" value="<?= $vocab['id'] ?>" data-raw-word="<?= htmlspecialchars($vocab['word']) ?>" class="row-checkbox" onchange="updateSelectedCount()" style="width: 16px; height: 16px; cursor: pointer;"></td>
                                    <td data-label="單字" class="td-word" onclick="showRelatedSentences('<?= htmlspecialchars(addslashes($vocab['word'])) ?>')"><?= htmlspecialchars($vocab['word']) ?></td>
                                    <td data-label="讀音" style="color: var(--text-muted);"><?= htmlspecialchars($vocab['reading']) ?></td>
                                    <td data-label="釋義" style="color: var(--text-muted);"><?= htmlspecialchars($vocab['meaning']) ?></td>
                                    <td data-label="覆蓋句數"><?= $actualCount ?> 句</td>
                                    <td data-label="操作" style="display: flex; gap: 8px; justify-content: flex-end;">
                                        <button type="button" class="btn btn-success" style="padding: 6px 12px; font-size: 0.85rem;" onclick="sendToDashboard('<?= htmlspecialchars(addslashes($vocab['word'])) ?>')">造句</button>
                                        <button type="button" class="btn btn-danger" style="padding: 6px 12px; font-size: 0.85rem;" onclick="deleteSingleVocab(<?= $vocab['id'] ?>)">刪除</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            
                            <tr id="noResultsRow" style="display: none; background: transparent; box-shadow: none;">
                                <td colspan="6" style="text-align: center; color: var(--text-muted); padding: 32px; border: 1px dashed var(--border-color); border-radius: 6px;">找不到符合條件的單字。</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
    </div>

    <div class="modal-overlay" id="sentenceModal">
        <div class="modal">
            <h2 class="modal-title" id="modalWordTitle">關聯句子檢視</h2>
            <div id="sentenceListContainer" style="display: flex; flex-direction: column; gap: 15px;"></div>
            <div style="margin-top: 24px; text-align: right;">
                <button class="btn btn-primary" onclick="closeModal('sentenceModal')">關閉</button>
            </div>
        </div>
    </div>

    <form method="POST" action="dashboard.php" id="makeSentenceForm" style="display: none;">
        <input type="hidden" name="action" id="aiAction" value="search">
        <input type="hidden" name="sentence" id="makeSentenceInput" value="">
        <input type="hidden" name="vocab_list" id="compressInput" value="">
    </form>

    <form method="POST" id="singleDeleteForm" style="display: none;">
        <input type="hidden" name="action" value="delete_vocab">
        <input type="hidden" name="id" id="delete_id" value="">
    </form>

    <form method="POST" id="deleteSentenceForm" style="display: none;">
        <input type="hidden" name="action" value="delete_sentence">
        <input type="hidden" name="sentence_id" id="deleteSentenceId" value="">
    </form>

    <script>
        const allSentences = <?= json_encode($allSentences) ?>;

        // 搜尋過濾功能
        function filterVocab() {
            const keyword = document.getElementById('searchInput').value.toLowerCase();
            const rows = document.querySelectorAll('.item-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const word = row.getAttribute('data-word');
                const reading = row.getAttribute('data-reading');
                const meaning = row.getAttribute('data-meaning');
                
                if (word.includes(keyword) || meaning.includes(keyword) || reading.includes(keyword)) {
                    row.style.display = "";
                    visibleCount++;
                } else {
                    row.style.display = "none";
                    const cb = row.querySelector('.row-checkbox');
                    if (cb) cb.checked = false;
                }
            });
            
            const noResultsRow = document.getElementById('noResultsRow');
            if (noResultsRow) {
                noResultsRow.style.display = (visibleCount === 0 && rows.length > 0) ? "" : "none";
            }

            updateSelectedCount();
            document.getElementById('selectAll').checked = false;
        }

        // 開啟 Modal 並注入刪除按鈕
        function showRelatedSentences(word) {
            document.getElementById('modalWordTitle').innerText = `單字「${word}」的關聯句子`;
            const container = document.getElementById('sentenceListContainer');
            container.innerHTML = '';

            const related = allSentences.filter(s => s.jp_plain.includes(word));

            if (related.length === 0) {
                container.innerHTML = '<p style="color: var(--text-muted); text-align: center;">目前尚無關聯句子。</p>';
            } else {
                related.forEach(s => {
                    const factor = s.ease_factor ? parseFloat(s.ease_factor).toFixed(1) : null;
                    let statusHtml = '<span class="status-badge status-none">尚未學習</span>';
                    if (factor) {
                        if (factor < 2.0) statusHtml = `<span class="status-badge status-hard">困難 (${factor})</span>`;
                        else if (factor > 2.6) statusHtml = `<span class="status-badge status-good">熟練 (${factor})</span>`;
                        else statusHtml = `<span class="status-badge">練習中 (${factor})</span>`;
                    }

                    const div = document.createElement('div');
                    div.style.padding = '12px';
                    div.style.background = '#fafbfc';
                    div.style.border = '1px solid var(--border-color)';
                    div.style.borderRadius = '4px';
                    div.innerHTML = `
                        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px;">
                            <div>
                                <div style="font-weight: 600; font-size: 1rem;">${s.jp_html}</div>
                                <div style="color: var(--text-muted); font-size: 0.9rem; margin-top: 4px;">${s.tw_translation} ${statusHtml}</div>
                            </div>
                            <button type="button" class="btn btn-danger" style="padding: 4px 8px; font-size: 0.8rem; flex-shrink: 0;" onclick="deleteSentenceFromModal(${s.id})">刪除</button>
                        </div>
                    `;
                    container.appendChild(div);
                });
            }
            document.getElementById('sentenceModal').style.display = 'flex';
        }

        function closeModal(id) { document.getElementById(id).style.display = 'none'; }

        // Modal 內的刪除句子邏輯
        function deleteSentenceFromModal(id) {
            if(confirm('確定要徹底刪除這句話嗎？相關的複習進度也會一併清除，且無法復原。')) {
                document.getElementById('deleteSentenceId').value = id;
                document.getElementById('deleteSentenceForm').submit();
            }
        }

        function deleteSingleVocab(id) {
            if (confirm('確定要刪除這個單字嗎？')) {
                document.getElementById('delete_id').value = id;
                document.getElementById('singleDeleteForm').submit();
            }
        }

        function bulkMakeSentences() {
            const words = Array.from(document.querySelectorAll('.row-checkbox:checked')).map(cb => cb.getAttribute('data-raw-word'));
            if (words.length > 0) {
                document.getElementById('aiAction').value = 'vocab_compress';
                document.getElementById('compressInput').value = words.join(', ');
                document.getElementById('makeSentenceForm').submit();
            }
        }

        function sendToDashboard(word) {
            document.getElementById('aiAction').value = 'search';
            document.getElementById('makeSentenceInput').value = word;
            document.getElementById('makeSentenceForm').submit();
        }

        function toggleSelectAll(source) {
            document.querySelectorAll('.item-row').forEach(row => {
                if (row.style.display !== 'none') {
                    const cb = row.querySelector('.row-checkbox');
                    if (cb) cb.checked = source.checked;
                }
            });
            updateSelectedCount();
        }

        function updateSelectedCount() {
            const count = document.querySelectorAll('.row-checkbox:checked').length;
            document.getElementById('bulkMakeBtn').disabled = count === 0;
            document.getElementById('bulkDeleteBtn').disabled = count === 0;
        }
    </script>
</body>
</html>