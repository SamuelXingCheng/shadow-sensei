<?php
require_once 'db.php';

$successMessage = '';
$errorMessage = '';

// 1. 取得候補清單數量 (供導航列徽章使用)
$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

// 2. 判斷當前語言名稱
$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

// 3. 處理刪除請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    $deleteId = intval($_POST['delete_id']);
    if ($deleteId > 0) {
        try {
            $pdo->beginTransaction();
            // 先刪除該句子的學習進度，避免孤兒資料
            $pdo->prepare("DELETE FROM user_progress WHERE sentence_id = ?")->execute([$deleteId]);
            // 再刪除句子本身
            $pdo->prepare("DELETE FROM sentences WHERE id = ?")->execute([$deleteId]);
            $pdo->commit();
            $successMessage = "句子已成功刪除。";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "刪除失敗：" . $e->getMessage();
        }
    }
}

// 4. 取得資料 (🚀 加入 CURRENT_LANG 隔離)
try {
    $stmt = $pdo->prepare("SELECT * FROM sentences WHERE target_lang = ? ORDER BY id DESC");
    $stmt->execute([CURRENT_LANG]);
    $sentences = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $cachedRecords = $pdo->query("SELECT text_hash FROM audio_cache")->fetchAll(PDO::FETCH_COLUMN);
    $cachedHashes = array_flip($cachedRecords);
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

// 5. 動態切分演算法 (🚀 支援英文切分)
function getChunks($text, $lang) {
    if ($lang === 'en') {
        // 英文：以標點符號與空白切分
        $rawChunks = preg_split('/(?<=[.,?!]\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter(array_map('trim', $rawChunks), fn($c) => mb_strlen($c, 'UTF-8') > 0));
    } else {
        // 日文：以標點符號與常見助詞切分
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
$localCacheCount = 0; // 計算屬於目前語言的有效快取數量

foreach ($sentences as $s) {
    $text = trim($s['jp_plain']);
    if (empty($text)) continue;
    
    $isReady = true;
    $missingCount = 0;

    // 檢查整句 (🚀 動態帶入 TTS_LANG_CODE)
    $hash = md5($text . TTS_LANG_CODE);
    if (!isset($cachedHashes[$hash])) {
        $allUniqueTexts[$text] = true;
        $isReady = false;
        $missingCount++;
    } else {
        $localCacheCount++;
    }

    // 檢查分段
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
        'jp_html' => $s['jp_html'],
        'tw_translation' => $s['tw_translation'],
        'is_ready' => $isReady,
        'missing_count' => $missingCount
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
    <title><?= $langName ?>資產管理 - 知識孵化器</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3;
            --success-color: #00875a; --danger-color: #de350b; --bg-color: #f4f5f7;
            --card-bg: #ffffff; --text-main: #172b4d; 
            --text-muted: #5e6c84; --border-color: #dfe1e6;
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }
        
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); display: flex; align-items: center; }
        .navbar-nav { display: flex; gap: 20px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 900px; margin: 40px auto; padding: 0 20px; }
        
        .alert { padding: 12px 16px; border-radius: 4px; margin-bottom: 20px; font-size: 0.95rem; font-weight: 600; }
        .alert-success { background: #e3fcef; color: #006644; border-left: 4px solid var(--success-color); }
        .alert-error { background: #ffebe6; color: #de350b; border-left: 4px solid var(--danger-color); }

        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 32px; box-shadow: 0 1px 3px rgba(9,30,66,0.04); margin-bottom: 24px; }
        .card-header { font-size: 1.2rem; font-weight: 600; margin-top: 0; margin-bottom: 24px; border-bottom: 1px solid var(--border-color); padding-bottom: 12px; display: flex; justify-content: space-between; align-items: center; }

        .stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin-bottom: 24px; }
        .stat-box { background: #fafbfc; border: 1px solid var(--border-color); border-radius: 4px; padding: 16px; text-align: center; }
        .stat-val { font-size: 1.75rem; font-weight: 600; color: var(--primary-color); margin-bottom: 4px; }
        .stat-val.missing { color: var(--danger-color); }
        .stat-label { font-size: 0.8rem; color: var(--text-muted); font-weight: 600; }

        .btn { padding: 10px 20px; border-radius: 4px; font-weight: 600; cursor: pointer; border: none; font-size: 0.95rem; transition: 0.2s; display: inline-flex; justify-content: center; align-items: center; }
        .btn-primary { background: var(--primary-color); color: white; width: 100%; }
        .btn-primary:hover:not(:disabled) { background: var(--primary-hover); }
        .btn-primary:disabled { background: #a5adba; cursor: not-allowed; }
        .btn-danger { background: transparent; color: var(--danger-color); border: 1px solid var(--border-color); padding: 6px 12px; font-size: 0.85rem; }
        .btn-danger:hover { background: #ffebe6; border-color: var(--danger-color); }

        /* 進度條設計 */
        .progress-container { display: none; margin-top: 20px; }
        .progress-meta { display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 8px; }
        .progress-bar { width: 100%; height: 10px; background: #ebecf0; border-radius: 4px; overflow: hidden; }
        .progress-fill { height: 100%; background: var(--success-color); width: 0%; transition: width 0.3s ease; }
        .log-box { margin-top: 16px; background: #091e42; color: #36b37e; font-family: monospace; font-size: 0.85rem; padding: 12px; border-radius: 4px; height: 120px; overflow-y: auto; }

        /* 資料表設計 */
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 16px 12px; border-bottom: 1px solid var(--border-color); text-align: left; }
        th { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; background: #fafbfc; text-transform: uppercase; letter-spacing: 0.05em; }
        td { font-size: 1rem; color: var(--text-main); }
        
        .status-badge { display: inline-block; padding: 4px 8px; border-radius: 3px; font-size: 0.8rem; font-weight: 600; }
        .status-ready { background: #e3fcef; color: #006644; }
        .status-missing { background: #ffebe6; color: #de350b; }

        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.6em; font-weight: 500; color: var(--primary-color); }

        @media (max-width: 768px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .navbar { flex-direction: column; height: auto; padding: 15px; gap: 10px; }
            table, thead, tbody, th, td, tr { display: block; }
            th { display: none; }
            td { position: relative; padding-left: 50%; }
            td:before { position: absolute; left: 12px; font-weight: 600; font-size: 0.85rem; color: var(--text-muted); content: attr(data-label); }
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
            <a href="dashboard.php" class="nav-link">AI 查詢台</a>
            <a href="waitlist.php" class="nav-link">候補清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="audio_manager.php" class="nav-link active">語音管理</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($successMessage): ?><div class="alert alert-success"><?= $successMessage ?></div><?php endif; ?>
        <?php if ($errorMessage): ?><div class="alert alert-error"><?= $errorMessage ?></div><?php endif; ?>

        <div class="card">
            <h2 class="card-header"><?= $langName ?>資產盤點</h2>
            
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

        <div class="card" style="padding: 0;">
            <h2 class="card-header" style="margin: 32px 32px 16px 32px; border-bottom: none; padding-bottom: 0;"><?= $langName ?>句子明細</h2>
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th width="45%"><?= $langName ?>內容</th>
                            <th width="30%">中文翻譯</th>
                            <th width="15%">語音狀態</th>
                            <th width="10%">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tableData as $row): ?>
                            <tr>
                                <td data-label="<?= $langName ?>內容" style="font-size: 1.15rem; font-weight: 500;"><?= $row['jp_html'] ?></td>
                                <td data-label="中文翻譯" style="color: var(--text-muted); font-size: 0.95rem;"><?= htmlspecialchars($row['tw_translation']) ?></td>
                                <td data-label="語音狀態">
                                    <?php if ($row['is_ready']): ?>
                                        <span class="status-badge status-ready">完整就緒</span>
                                    <?php else: ?>
                                        <span class="status-badge status-missing">缺漏 <?= $row['missing_count'] ?> 段</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="操作">
                                    <form method="POST" style="margin: 0;" onsubmit="return confirm('確定要刪除這句話嗎？相關的複習進度也會一併清除，且無法復原。');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="delete_id" value="<?= $row['id'] ?>">
                                        <button type="submit" class="btn btn-danger">刪除</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        
                        <?php if (empty($tableData)): ?>
                            <tr>
                                <td colspan="4" style="text-align: center; color: var(--text-muted); padding: 32px;">目前沒有任何<?= $langName ?>句子。</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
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
                    // 🚀 動態傳遞 TTS_LANG_CODE，讓英文也能獲得標準發音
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