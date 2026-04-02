<?php
require_once 'db.php';

$successMessage = '';
$errorMessage = '';

// 1. 處理新增單字
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    $word = trim($_POST['word'] ?? '');
    $reading = trim($_POST['reading'] ?? '');
    $meaning = trim($_POST['meaning'] ?? '');
    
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

// 2. 處理更新與刪除 (省略重複邏輯以節省篇幅，保持與原版一致)
// ...

// 3. 取得所有單字資料與關聯句子的簡易統計 (用於點擊檢視)
try {
    $stmt = $pdo->prepare("SELECT * FROM vocabulary WHERE target_lang = ? ORDER BY id DESC");
    $stmt->execute([CURRENT_LANG]);
    $vocabs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 預先抓取所有句子的學習狀態，方便檢視視窗快速比對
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

        /* 導航列同步 (調整為 3x2 排版) */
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

        .form-label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; }
        .input-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; box-sizing: border-box; outline: none; transition: border-color 0.2s; }
        .input-control:focus { border-color: var(--primary-color); }
        
        .btn { padding: 8px 16px; border-radius: 4px; font-weight: 600; cursor: pointer; border: none; font-size: 0.9rem; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-primary { background: var(--primary-color); color: white; }
        .btn-success { background: var(--success-color); color: white; }
        .btn-danger-solid { background: var(--danger-color); color: white; }

        .action-bar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; padding: 12px 16px; background: #fafbfc; border: 1px solid var(--border-color); border-radius: 4px; flex-wrap: wrap; gap: 10px; }
        
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 14px 12px; border-bottom: 1px solid var(--border-color); text-align: left; vertical-align: middle; }
        th { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; background: #ebecf0; text-transform: uppercase; user-select: none; }
        
        .td-word { font-size: 1.1rem; font-weight: 600; color: var(--primary-color); cursor: pointer; text-decoration: underline; text-underline-offset: 4px; }
        .td-word:hover { color: var(--primary-hover); }

        /* 學習狀態標籤樣式 */
        .status-badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; margin-left: 8px; }
        .status-hard { background: #ffebe6; color: var(--danger-color); }
        .status-good { background: #e3fcef; color: var(--success-color); }
        .status-none { background: #ebecf0; color: var(--text-muted); }

        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(9, 30, 66, 0.54); z-index: 1000; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box; }
        .modal { background: #fff; width: 100%; max-width: 600px; border-radius: 6px; padding: 32px; box-shadow: 0 8px 16px rgba(9, 30, 66, 0.15); position: relative; max-height: 80vh; overflow-y: auto; }
        .modal-title { margin-top: 0; margin-bottom: 20px; font-size: 1.25rem; font-weight: 600; border-bottom: 2px solid var(--primary-color); padding-bottom: 10px; }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; }
            .action-bar { flex-direction: column; align-items: stretch; }
            table, thead, tbody, th, td, tr { display: block; }
            td { text-align: right; position: relative; padding-left: 40%; }
            td:before { content: attr(data-label); position: absolute; left: 12px; font-weight: 600; color: var(--text-muted); }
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
        </div>
    </nav>

    <div class="container">
        <div class="card" style="border-top: 4px solid var(--primary-color);">
            <h2 class="card-header">手動登錄新單字</h2>
            <form method="POST" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-end;">
                <input type="hidden" name="action" value="add">
                <div style="flex: 2; min-width: 150px;">
                    <label class="form-label">目標單字</label>
                    <input type="text" name="word" class="input-control" required placeholder="例如：飛行機">
                </div>
                <div style="flex: 3; min-width: 200px;">
                    <label class="form-label">釋義</label>
                    <input type="text" name="meaning" class="input-control" placeholder="例如：飛機">
                </div>
                <button type="submit" class="btn btn-primary" style="height: 42px;">新增入庫</button>
            </form>
        </div>

        <div class="card" style="padding: 0;">
            <div class="card-header" style="margin: 32px 32px 16px 32px; border-bottom: none;">
                <div><?= $langName ?> 單字資產清單</div>
            </div>
            
            <div style="padding: 0 16px;">
                <div class="action-bar">
                    <label style="display: flex; align-items: center; gap: 8px; font-weight: 600;">
                        <input type="checkbox" id="selectAll" onclick="toggleSelectAll(this)"> 全選本頁
                    </label>
                    <div style="display: flex; gap: 12px;">
                        <button type="button" class="btn btn-primary" id="bulkMakeBtn" disabled onclick="bulkMakeSentences()">批次造句</button>
                        <button type="button" class="btn btn-danger-solid" id="bulkDeleteBtn" disabled onclick="confirmBulkDelete()">批次刪除</button>
                    </div>
                </div>
            </div>

            <div style="padding: 0 16px 16px 16px;">
                <table id="vocabTable">
                    <thead>
                        <tr>
                            <th width="5%"></th>
                            <th width="25%">單字 (點擊檢視句子)</th>
                            <th width="30%">釋義</th>
                            <th width="15%">覆蓋句數</th>
                            <th width="25%" style="text-align: right;">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($vocabs as $vocab): ?>
                            <tr class="vocab-row">
                                <td data-label="勾選"><input type="checkbox" name="vocab_ids[]" value="<?= $vocab['id'] ?>" data-word="<?= htmlspecialchars($vocab['word']) ?>" class="row-checkbox" onchange="updateSelectedCount()"></td>
                                <td data-label="單字" class="td-word" onclick="showRelatedSentences('<?= htmlspecialchars(addslashes($vocab['word'])) ?>')"><?= htmlspecialchars($vocab['word']) ?></td>
                                <td data-label="釋義"><?= htmlspecialchars($vocab['meaning']) ?></td>
                                <td data-label="覆蓋句數"><?= $vocab['sentence_count'] ?> 句</td>
                                <td data-label="操作" style="text-align: right;">
                                    <button class="btn btn-success" style="padding: 4px 10px; font-size: 0.8rem;" onclick="sendToDashboard('<?= htmlspecialchars(addslashes($vocab['word'])) ?>')">造句</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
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

    <script>
        const allSentences = <?= json_encode($allSentences) ?>;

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
                        <div style="font-weight: 600; font-size: 1rem;">${s.jp_html}</div>
                        <div style="color: var(--text-muted); font-size: 0.9rem; margin-top: 4px;">${s.tw_translation} ${statusHtml}</div>
                    `;
                    container.appendChild(div);
                });
            }
            document.getElementById('sentenceModal').style.display = 'flex';
        }

        function closeModal(id) { document.getElementById(id).style.display = 'none'; }

        function bulkMakeSentences() {
            const words = Array.from(document.querySelectorAll('.row-checkbox:checked')).map(cb => cb.getAttribute('data-word'));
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
            document.querySelectorAll('.row-checkbox').forEach(cb => cb.checked = source.checked);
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