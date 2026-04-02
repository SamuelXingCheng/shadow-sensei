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
            // 使用 ON DUPLICATE KEY UPDATE 防止重複新增，若存在則更新讀音與釋義
            $stmt = $pdo->prepare("
                INSERT INTO vocabulary (target_lang, word, reading, meaning, sentence_count) 
                VALUES (?, ?, ?, ?, 0) 
                ON DUPLICATE KEY UPDATE 
                reading = VALUES(reading), meaning = VALUES(meaning)
            ");
            $stmt->execute([CURRENT_LANG, $word, $reading, $meaning]);
            $successMessage = "單字「{$word}」已成功新增。";
        } catch (Exception $e) {
            $errorMessage = "新增失敗：" . $e->getMessage();
        }
    } else {
        $errorMessage = "單字內容不得為空。";
    }
}

// 2. 處理更新單字
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit') {
    $id = intval($_POST['id']);
    $word = trim($_POST['word'] ?? '');
    $reading = trim($_POST['reading'] ?? '');
    $meaning = trim($_POST['meaning'] ?? '');
    
    if ($id > 0 && !empty($word)) {
        try {
            $stmt = $pdo->prepare("UPDATE vocabulary SET word = ?, reading = ?, meaning = ? WHERE id = ?");
            $stmt->execute([$word, $reading, $meaning, $id]);
            $successMessage = "單字已成功更新。";
        } catch (Exception $e) {
            $errorMessage = "更新失敗：" . $e->getMessage();
        }
    }
}

// 3. 處理刪除單字
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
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

// 取得所有單字資料
try {
    $stmt = $pdo->prepare("SELECT * FROM vocabulary WHERE target_lang = ? ORDER BY id DESC");
    $stmt->execute([CURRENT_LANG]);
    $vocabs = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

// 取得候補清單數量 (導覽列使用)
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
    <title><?= $langName ?> 單字金庫 - 知識孵化器</title>
    <style>
        :root { 
            --primary-color: #0052cc; --primary-hover: #0047b3; 
            --success-color: #00875a; --danger-color: #de350b; 
            --bg-color: #f4f5f7; --card-bg: #ffffff; 
            --text-main: #172b4d; --text-muted: #5e6c84; --border-color: #dfe1e6; 
        }
        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); display: flex; align-items: center; }
        .navbar-nav { display: flex; align-items: center; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 1000px; margin: 40px auto; padding: 0 20px; }
        
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 32px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin-top: 0; margin-bottom: 20px; font-size: 1.15rem; font-weight: 600; color: var(--text-main); border-bottom: 1px solid var(--border-color); padding-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        
        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }

        .form-group { margin-bottom: 16px; }
        .form-label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; }
        .input-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; box-sizing: border-box; outline: none; transition: border-color 0.2s; }
        .input-control:focus { border-color: var(--primary-color); }
        
        /* 🚀 搜尋框專用樣式 */
        .search-box { display: flex; align-items: center; background: #fff; border: 1px solid var(--border-color); border-radius: 20px; padding: 4px 12px; width: 100%; max-width: 300px; }
        .search-box input { border: none; outline: none; width: 100%; font-size: 0.9rem; padding: 4px; }

        .btn { padding: 8px 16px; border-radius: 4px; font-weight: 600; cursor: pointer; border: none; font-size: 0.9rem; transition: 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn-primary { background: var(--primary-color); color: white; }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-success { background: var(--success-color); color: white; }
        .btn-danger { background: transparent; color: var(--danger-color); border: 1px solid var(--border-color); }
        .btn-danger:hover { background: #ffebe6; border-color: var(--danger-color); }

        /* 表格樣式 */
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 14px 12px; border-bottom: 1px solid var(--border-color); text-align: left; vertical-align: middle; }
        th { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; background: #fafbfc; text-transform: uppercase; letter-spacing: 0.05em; }
        td { font-size: 0.95rem; color: var(--text-main); }
        .td-word { font-size: 1.1rem; font-weight: 600; color: var(--primary-color); }
        
        .badge-count { display: inline-block; background: #ebecf0; color: var(--text-muted); padding: 4px 10px; border-radius: 12px; font-size: 0.85rem; font-weight: 600; }
        .badge-count.active { background: #e9f2ff; color: var(--primary-color); }

        /* 模態框 (Modal) 樣式 */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(9, 30, 66, 0.54); z-index: 1000; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box; }
        .modal { background: #fff; width: 100%; max-width: 500px; border-radius: 6px; padding: 32px; box-shadow: 0 8px 16px rgba(9, 30, 66, 0.15); position: relative; box-sizing: border-box; }
        .modal-title { margin-top: 0; margin-bottom: 24px; font-size: 1.25rem; font-weight: 600; }
        .modal-close { position: absolute; top: 24px; right: 24px; font-size: 1.5rem; cursor: pointer; color: var(--text-muted); border: none; background: transparent; padding: 0; line-height: 1; }
        .modal-close:hover { color: var(--danger-color); }

        /* 🚀 手機版 RWD 樣式優化 */
        @media (max-width: 768px) {
            .navbar { flex-direction: column; height: auto; padding: 15px; gap: 10px; }
            .navbar-nav { width: 100%; justify-content: space-between; flex-wrap: wrap; }
            
            /* 表格轉卡片式排列 */
            table, thead, tbody, th, td, tr { display: block; }
            thead tr { position: absolute; top: -9999px; left: -9999px; } /* 隱藏表頭，但不破壞語意 */
            tr { border: 1px solid var(--border-color); border-radius: 8px; margin-bottom: 16px; background: #fff; padding: 12px; }
            td { border: none; position: relative; padding: 8px 0; text-align: right; }
            td:before { 
                position: absolute; left: 0; top: 8px; font-weight: 600; font-size: 0.85rem; 
                color: var(--text-muted); content: attr(data-label); 
            }
            .td-word { text-align: right; border-bottom: 1px dashed var(--border-color); padding-bottom: 12px; margin-bottom: 4px; }
            
            td[data-label="操作"] { display: flex !important; justify-content: flex-end; gap: 8px; margin-top: 12px; padding-top: 12px; border-top: 1px dashed var(--border-color); }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            知識孵化器
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">處理中樞</a>
            <a href="waitlist.php" class="nav-link">資料歸檔<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">系統特訓</a>
            <a href="review.php" class="nav-link">排程複習</a>
            <a href="vocab_manager.php" class="nav-link active">單字金庫</a>
            <a href="audio_manager.php" class="nav-link">資產管理</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($successMessage): ?><div class="alert alert-success"><?= $successMessage ?></div><?php endif; ?>
        <?php if ($errorMessage): ?><div class="alert alert-error"><?= $errorMessage ?></div><?php endif; ?>

        <div class="card" style="border-top: 4px solid var(--primary-color);">
            <h2 class="card-header">手動登錄新單字</h2>
            <form method="POST" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-end;">
                <input type="hidden" name="action" value="add">
                
                <div style="flex: 2; min-width: 150px;">
                    <label class="form-label">目標單字 (必填)</label>
                    <input type="text" name="word" class="input-control" required placeholder="例如：飛行機">
                </div>
                <div style="flex: 2; min-width: 150px;">
                    <label class="form-label">讀音 / 平假名</label>
                    <input type="text" name="reading" class="input-control" placeholder="例如：ひこうき">
                </div>
                <div style="flex: 3; min-width: 200px;">
                    <label class="form-label">釋義</label>
                    <input type="text" name="meaning" class="input-control" placeholder="例如：飛機">
                </div>
                <div style="flex: 1; min-width: 100px;">
                    <button type="submit" class="btn btn-primary" style="width: 100%; height: 42px;">新增入庫</button>
                </div>
            </form>
        </div>

        <div class="card" style="padding: 0;">
            <div class="card-header" style="margin: 32px 32px 16px 32px; border-bottom: none; padding-bottom: 0;">
                <div>
                    <?= $langName ?> 單字資產清單
                    <span style="font-size: 0.85rem; color: var(--text-muted); font-weight: normal; margin-left: 8px;">共收錄 <?= count($vocabs) ?> 個</span>
                </div>
                <div class="search-box">
                    <span style="color: var(--text-muted); margin-right: 4px;">🔍</span>
                    <input type="text" id="searchInput" onkeyup="filterVocabs()" placeholder="搜尋單字、讀音或釋義...">
                </div>
            </div>
            
            <div style="padding: 0 16px 16px 16px; overflow-x: hidden;">
                <table id="vocabTable">
                    <thead>
                        <tr>
                            <th width="20%">單字</th>
                            <th width="20%">讀音</th>
                            <th width="30%">釋義</th>
                            <th width="15%">覆蓋句數</th>
                            <th width="15%" style="text-align: right;">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($vocabs as $vocab): ?>
                            <tr class="vocab-row">
                                <td data-label="單字" class="td-word search-target"><?= htmlspecialchars($vocab['word']) ?></td>
                                <td data-label="讀音" style="color: var(--text-muted);" class="search-target"><?= htmlspecialchars($vocab['reading']) ?></td>
                                <td data-label="釋義" class="search-target"><?= htmlspecialchars($vocab['meaning']) ?></td>
                                <td data-label="覆蓋句數">
                                    <span class="badge-count <?= $vocab['sentence_count'] > 0 ? 'active' : '' ?>">
                                        <?= $vocab['sentence_count'] ?> 句
                                    </span>
                                </td>
                                <td data-label="操作" style="display: flex; gap: 8px;">
                                    <button type="button" class="btn" style="background: #ebecf0; color: var(--text-main);" 
                                            onclick="openEditModal(<?= $vocab['id'] ?>, '<?= htmlspecialchars(addslashes($vocab['word'])) ?>', '<?= htmlspecialchars(addslashes($vocab['reading'])) ?>', '<?= htmlspecialchars(addslashes($vocab['meaning'])) ?>')">
                                        編輯
                                    </button>
                                    <form method="POST" style="margin: 0;" onsubmit="return confirm('確定要刪除這個單字嗎？');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $vocab['id'] ?>">
                                        <button type="submit" class="btn btn-danger">刪除</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (empty($vocabs)): ?>
                            <tr id="emptyRow">
                                <td colspan="5" style="text-align: center; color: var(--text-muted); padding: 32px; border: none;">目前金庫中沒有任何 <?= $langName ?> 單字。</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="modal-overlay" id="editModal">
        <div class="modal">
            <button type="button" class="modal-close" onclick="closeEditModal()">&times;</button>
            <h2 class="modal-title">編輯單字資料</h2>
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_id">
                
                <div class="form-group">
                    <label class="form-label">目標單字</label>
                    <input type="text" name="word" id="edit_word" class="input-control" required>
                </div>
                <div class="form-group">
                    <label class="form-label">讀音 / 平假名</label>
                    <input type="text" name="reading" id="edit_reading" class="input-control">
                </div>
                <div class="form-group">
                    <label class="form-label">釋義</label>
                    <textarea name="meaning" id="edit_meaning" class="input-control" rows="3"></textarea>
                </div>
                <div style="margin-top: 24px; display: flex; justify-content: flex-end; gap: 12px;">
                    <button type="button" class="btn" style="background: #ebecf0; color: var(--text-main);" onclick="closeEditModal()">取消</button>
                    <button type="submit" class="btn btn-primary">儲存變更</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openEditModal(id, word, reading, meaning) {
            document.getElementById('edit_id').value = id;
            document.getElementById('edit_word').value = word;
            document.getElementById('edit_reading').value = reading;
            document.getElementById('edit_meaning').value = meaning;
            document.getElementById('editModal').style.display = 'flex';
        }

        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
        }

        // 點擊背景關閉 Modal
        document.getElementById('editModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeEditModal();
            }
        });

        // 🚀 即時搜尋過濾功能
        function filterVocabs() {
            const input = document.getElementById("searchInput");
            const filter = input.value.toLowerCase();
            const rows = document.querySelectorAll(".vocab-row");
            
            rows.forEach(row => {
                // 抓取每一列裡面的所有 search-target 文字內容進行比對
                const targets = row.querySelectorAll(".search-target");
                let match = false;
                
                targets.forEach(target => {
                    if (target.innerText.toLowerCase().indexOf(filter) > -1) {
                        match = true;
                    }
                });
                
                if (match) {
                    row.style.display = ""; // 恢復顯示
                } else {
                    row.style.display = "none"; // 隱藏
                }
            });
        }
    </script>
</body>
</html>