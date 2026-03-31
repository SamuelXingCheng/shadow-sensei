<?php
require_once 'db.php';

$successMessage = null;
$errorMessage = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'pack') {
    $selectedIds = $_POST['waitlist_ids'] ?? [];
    $lessonId = $_POST['lesson_id'] ?? '';
    $newLessonName = trim($_POST['new_lesson_name'] ?? '');

    if (empty($selectedIds)) {
        $errorMessage = "請至少選擇一個要打包的句型。";
    } else {
        try {
            $pdo->beginTransaction();

            if ($lessonId === 'new' && $newLessonName !== '') {
                $stmt = $pdo->prepare("INSERT INTO lessons (title, description) VALUES (?, ?)");
                $stmt->execute([$newLessonName, '由候補清單自動建立的課程']);
                $lessonId = $pdo->lastInsertId();
            }

            if (!is_numeric($lessonId)) throw new Exception("無效的課程 ID。");

            $sortQuery = $pdo->prepare("SELECT MAX(sort_order) FROM sentences WHERE lesson_id = ?");
            $sortQuery->execute([$lessonId]);
            $currentMaxSort = (int)$sortQuery->fetchColumn();

            foreach ($selectedIds as $wid) {
                $stmt = $pdo->prepare("SELECT * FROM waitlist WHERE id = ? AND status = 0");
                $stmt->execute([$wid]);
                $waitlistItem = $stmt->fetch();

                if (!$waitlistItem) continue;

                $aiExplanation = "【公式】" . $waitlistItem['pattern_formula'] . "\n" . $waitlistItem['grammar_point'];

                $currentMaxSort += 10;
                $insertStmt = $pdo->prepare("INSERT INTO sentences (lesson_id, jp_plain, jp_html, tw_translation, ai_explanation, sort_order) VALUES (?, ?, ?, ?, ?, ?)");
                $insertStmt->execute([
                    $lessonId, $waitlistItem['translated_jp_plain'], $waitlistItem['translated_jp_html'],
                    $waitlistItem['translated_tw'], $aiExplanation, $currentMaxSort
                ]);

                $practiceSentences = json_decode($waitlistItem['practice_sentences'], true);
                if (is_array($practiceSentences)) {
                    foreach ($practiceSentences as $ps) {
                        $currentMaxSort += 10;
                        $insertStmt->execute([
                            $lessonId, $ps['jp_plain'], $ps['jp_html'],
                            $ps['tw'], $aiExplanation, $currentMaxSort
                        ]);
                    }
                }

                $updateWaitlist = $pdo->prepare("UPDATE waitlist SET status = 1 WHERE id = ?");
                $updateWaitlist->execute([$wid]);
            }

            $pdo->commit();
            $successMessage = "成功打包了 " . count($selectedIds) . " 個句型包進入課程！";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "打包失敗：" . $e->getMessage();
        }
    }
}

$waitlistItems = $pdo->query("SELECT * FROM waitlist WHERE status = 0 ORDER BY created_at DESC")->fetchAll();
$lessons = $pdo->query("SELECT * FROM lessons WHERE status = 1 ORDER BY id ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>知識孵化器 - 候補清單管理</title>
    <style>
        :root { 
            --primary-color: #0052cc; --primary-hover: #0047b3; --success-color: #00875a; --danger-color: #de350b;
            --bg-color: #f4f5f7; --card-bg: #ffffff; --text-main: #172b4d; --text-muted: #5e6c84; --border-color: #dfe1e6; 
        }
        
        body { font-family: 'Segoe UI', sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); }
        .navbar-nav { display: flex; align-items: center; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }

        .container { max-width: 900px; margin: 40px auto; padding: 0 20px; }
        
        .alert { padding: 16px; border-radius: 4px; margin-bottom: 24px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-success { background: #e3fcef; color: #006644; border-left-color: var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left-color: var(--danger-color); }

        .bulk-action-bar { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 16px 24px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; position: sticky; top: 20px; z-index: 100; box-shadow: 0 4px 12px rgba(9,30,66,0.08); }
        .bulk-controls { display: flex; align-items: center; gap: 15px; }
        
        select, input[type="text"] { padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; outline: none; }
        select:focus, input[type="text"]:focus { border-color: var(--primary-color); }
        
        .btn { padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: 600; transition: background 0.2s; display: inline-flex; align-items: center; justify-content: center; }
        .btn:hover { background: var(--primary-hover); }
        .btn-success { background: var(--success-color); }
        
        .waitlist-card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 20px; margin-bottom: 16px; display: flex; gap: 16px; transition: border-color 0.2s; }
        .waitlist-card:hover { border-color: var(--primary-color); }
        
        .checkbox-wrapper { padding-top: 4px; }
        .checkbox-wrapper input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; }
        
        .content-wrapper { flex-grow: 1; }
        .meta-info { font-size: 0.8rem; color: var(--text-muted); margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.05em; }
        .main-sentence { font-size: 1.4rem; font-weight: 600; margin-bottom: 4px; }
        .main-tw { color: var(--text-muted); font-size: 0.95rem; margin-bottom: 12px; }
        
        .formula-tag { display: inline-block; background: #e9f2ff; color: var(--primary-color); padding: 4px 10px; border-radius: 4px; font-size: 0.85rem; font-weight: 600; margin-bottom: 12px; }
        
        .practice-sentences { background: #fafbfc; border: 1px solid #ebecf0; border-radius: 4px; padding: 12px 16px; }
        .practice-title { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; margin-bottom: 8px; }
        .ps-item { display: flex; justify-content: space-between; font-size: 0.95rem; padding: 6px 0; border-bottom: 1px dashed #ebecf0; }
        .ps-item:last-child { border-bottom: none; padding-bottom: 0; }
        .ps-jp { font-weight: 500; color: var(--text-main); }
        .ps-tw { color: var(--text-muted); font-size: 0.85rem; text-align: right; margin-left: 15px; }

        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; color: var(--primary-color); }
        
        .empty-state { text-align: center; padding: 60px 20px; color: var(--text-muted); }

        /* ==========================================
           手機版響應式設計 (RWD) 深度優化
           ========================================== */
        @media (max-width: 600px) {
            .navbar { flex-direction: column; height: auto; padding: 15px 20px; gap: 15px; }
            .navbar-nav { width: 100%; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
            .container { margin: 20px auto; }
            
            /* 控制列變成上下堆疊，輸入框撐滿 */
            .bulk-action-bar { flex-direction: column; align-items: flex-start; gap: 15px; padding: 16px; top: 10px; }
            .bulk-controls { width: 100%; flex-direction: column; align-items: stretch; gap: 12px; }
            .bulk-controls select, .bulk-controls input, .bulk-controls button { width: 100%; box-sizing: border-box; }
            
            /* 卡片佈局重構 */
            .waitlist-card { flex-direction: column; gap: 12px; padding: 16px; }
            .checkbox-wrapper { display: flex; align-items: center; gap: 8px; border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 4px; }
            .checkbox-wrapper::after { content: "勾選此句型包"; font-size: 0.9rem; font-weight: 600; color: var(--text-main); }
            
            /* 衍生句文字太長時允許換行 */
            .ps-item { flex-direction: column; gap: 4px; padding: 10px 0; }
            .ps-tw { text-align: left; margin-left: 0; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">知識孵化器</div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">AI 查詢台</a>
            <a href="waitlist.php" class="nav-link active">候補清單 (<?= count($waitlistItems) ?>)</a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($successMessage) echo "<div class='alert alert-success'>{$successMessage}</div>"; ?>
        <?php if ($errorMessage) echo "<div class='alert alert-error'>{$errorMessage}</div>"; ?>

        <?php if (count($waitlistItems) > 0): ?>
            <form method="POST" id="packForm">
                <input type="hidden" name="action" value="pack">
                
                <div class="bulk-action-bar">
                    <div>
                        <label style="cursor: pointer; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                            <input type="checkbox" id="selectAll" style="width: 18px; height: 18px;">全選清單
                        </label>
                    </div>
                    <div class="bulk-controls">
                        <select name="lesson_id" id="lessonSelect" required onchange="toggleNewLessonInput()">
                            <option value="">-- 選擇目標課程 --</option>
                            <?php foreach ($lessons as $lesson): ?>
                                <option value="<?= $lesson['id'] ?>"><?= htmlspecialchars($lesson['title']) ?></option>
                            <?php endforeach; ?>
                            <option value="new">+ 建立新課程</option>
                        </select>
                        
                        <input type="text" name="new_lesson_name" id="newLessonInput" placeholder="輸入新課程名稱" style="display: none;">
                        
                        <button type="submit" class="btn btn-success" onclick="return confirm('確定要將選取的句型打包進課程嗎？');">打包歸檔</button>
                    </div>
                </div>

                <?php foreach ($waitlistItems as $item): ?>
                    <?php $psArray = json_decode($item['practice_sentences'], true); ?>
                    <div class="waitlist-card">
                        <div class="checkbox-wrapper">
                            <input type="checkbox" name="waitlist_ids[]" value="<?= $item['id'] ?>" class="item-checkbox">
                        </div>
                        <div class="content-wrapper">
                            <div class="meta-info">原始查詢：<?= htmlspecialchars($item['original_input']) ?></div>
                            <div class="main-sentence"><?= $item['translated_jp_html'] ?></div>
                            <div class="main-tw"><?= htmlspecialchars($item['translated_tw']) ?></div>
                            
                            <div class="formula-tag"><?= htmlspecialchars($item['pattern_formula']) ?></div>
                            
                            <?php if (is_array($psArray) && count($psArray) > 0): ?>
                                <div class="practice-sentences">
                                    <div class="practice-title">包含 <?= count($psArray) ?> 句衍生練習：</div>
                                    <?php foreach ($psArray as $ps): ?>
                                        <div class="ps-item">
                                            <span class="ps-jp"><?= $ps['jp_html'] ?></span>
                                            <span class="ps-tw"><?= htmlspecialchars($ps['tw']) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </form>
        <?php else: ?>
            <div class="empty-state">
                <h3 style="margin-top: 0; color: var(--text-main);">目前沒有候補句型</h3>
                <p>請前往「AI 查詢台」搜尋並收集您感興趣的語境。</p>
                <a href="dashboard.php" class="btn">前往 AI 查詢台</a>
            </div>
        <?php endif; ?>
    </div>

    <script>
        document.getElementById('selectAll')?.addEventListener('change', function(e) {
            document.querySelectorAll('.item-checkbox').forEach(cb => {
                cb.checked = e.target.checked;
            });
        });

        function toggleNewLessonInput() {
            const select = document.getElementById('lessonSelect');
            const input = document.getElementById('newLessonInput');
            if (select.value === 'new') {
                input.style.display = 'block';
                input.required = true;
            } else {
                input.style.display = 'none';
                input.required = false;
            }
        }
    </script>
</body>
</html>