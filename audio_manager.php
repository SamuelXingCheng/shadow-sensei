<?php
require_once 'db.php';

$successMessage = '';
$errorMessage = '';

// 1. 處理刪除請求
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

// 2. 取得資料
try {
    $sentences = $pdo->query("SELECT * FROM sentences ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $cachedRecords = $pdo->query("SELECT text_hash FROM audio_cache")->fetchAll(PDO::FETCH_COLUMN);
    $cachedHashes = array_flip($cachedRecords);
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

// 3. 切分演算法
function getChunks($text) {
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

// 4. 數據分析與狀態盤點
$allUniqueTexts = [];
$tableData = [];

foreach ($sentences as $s) {
    $text = trim($s['jp_plain']);
    if (empty($text)) continue;
    
    $isReady = true;
    $missingCount = 0;

    // 檢查整句
    $hash = md5($text . 'ja-JP');
    if (!isset($cachedHashes[$hash])) {
        $allUniqueTexts[$text] = true;
        $isReady = false;
        $missingCount++;
    }

    // 檢查分段
    $chunks = getChunks($text);
    if (count($chunks) > 1) {
        foreach ($chunks as $chunk) {
            $chunkHash = md5($chunk . 'ja-JP');
            if (!isset($cachedHashes[$chunkHash])) {
                $allUniqueTexts[$chunk] = true;
                $isReady = false;
                $missingCount++;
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
$totalNeeds = count($cachedHashes) + count($missingTasks);
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>知識孵化器 - 語音管理中心</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3;
            --success-color: #00875a; --danger-color: #de350b; --bg-color: #f4f5f7;
            --card-bg: #ffffff; --text-main: #172b4d; 
            --text-muted: #5e6c84; --border-color: #dfe1e6;
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }
        
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); }
        .navbar-nav { display: flex; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); }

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
        <div class="navbar-brand">知識孵化器</div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">AI 查詢台</a>
            <a href="waitlist.php" class="nav-link">候補清單</a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="audio_manager.php" class="nav-link active">語音管理</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($successMessage): ?><div class="alert alert-success"><?= $successMessage ?></div><?php endif; ?>
        <?php if ($errorMessage): ?><div class="alert alert-error"><?= $errorMessage ?></div><?php endif; ?>

        <div class="card">
            <h2 class="card-header">系統資產盤點</h2>
            
            <div class="stats-grid">
                <div class="stat-box">
                    <div class="stat-val"><?= count($sentences) ?></div>
                    <div class="stat-label">入庫總句數</div>
                </div>
                <div class="stat-box">
                    <div class="stat-val"><?= count($cachedHashes) ?></div>
                    <div class="stat-label">現有音檔數</div>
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
                <button class="btn btn-primary" disabled>所有語音皆已就緒</button>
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
            <h2 class="card-header" style="margin: 32px 32px 16px 32px; border-bottom: none; padding-bottom: 0;">句子資產明細</h2>
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th width="45%">日文內容</th>
                            <th width="30%">中文翻譯</th>
                            <th width="15%">語音狀態</th>
                            <th width="10%">操作</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tableData as $row): ?>
                            <tr>
                                <td data-label="日文內容" style="font-size: 1.15rem; font-weight: 500;"><?= $row['jp_html'] ?></td>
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
                                <td colspan="4" style="text-align: center; color: var(--text-muted); padding: 32px;">目前資料庫中沒有任何句子。</td>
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
                    formData.append('lang', 'ja-JP');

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
            
            // 完成後自動重整頁面，更新下方表格的狀態
            setTimeout(() => { window.location.reload(); }, 1500);
        }
    </script>
</body>
</html>