<?php
require_once 'db.php';

// 1. 取得當前語言名稱 (供畫面顯示)
$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

// 2. 取得候補清單數量 (加入語言隔離，供導覽列使用)
$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

// 3. 取得符合當前語言的所有課程列表
try {
    $stmtL = $pdo->prepare("SELECT * FROM lessons WHERE target_lang = ? ORDER BY id ASC");
    $stmtL->execute([CURRENT_LANG]);
    $lessons = $stmtL->fetchAll();
} catch (Exception $e) {
    die("課程讀取失敗：" . $e->getMessage());
}

// 4. 決定目前要顯示哪個課程與排序方式
$currentLessonId = isset($_GET['lesson_id']) ? (int)$_GET['lesson_id'] : ($lessons[0]['id'] ?? 0);

$validSorts = ['default', 'time_desc', 'time_asc', 'ease_asc', 'ease_desc'];
$sortOption = in_array($_GET['sort'] ?? '', $validSorts) ? $_GET['sort'] : 'default';

// 根據選項決定 SQL 的 ORDER BY 邏輯
$orderSql = "s.sort_order ASC"; // 預設排序
if ($sortOption === 'time_desc') {
    $orderSql = "s.id DESC";
} elseif ($sortOption === 'time_asc') {
    $orderSql = "s.id ASC";
} elseif ($sortOption === 'ease_asc') {
    $orderSql = "u.ease_factor ASC, s.id ASC"; // 最困難優先 (分數最低)
} elseif ($sortOption === 'ease_desc') {
    $orderSql = "u.ease_factor DESC, s.id ASC"; // 最簡單優先 (分數最高)
}

// 5. 撈取該課程下「且符合當前語言」的所有句子，並關聯學習進度
$sentences = [];
if ($currentLessonId > 0) {
    try {
        // 使用 LEFT JOIN 取得 user_progress 中的 ease_factor
        $stmt = $pdo->prepare("
            SELECT s.*, u.ease_factor 
            FROM sentences s 
            LEFT JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = 'speaking' AND u.user_id = ?
            WHERE s.lesson_id = ? AND s.target_lang = ?
            -- 逐句特訓以口說練習為主 (熟練度也看口說)，所以排除在「口說」模式封存的句子
            AND NOT EXISTS (SELECT 1 FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = ? AND sa.review_mode = 'speaking')
            ORDER BY {$orderSql}
        ");
        $stmt->execute([CURRENT_USER_ID, $currentLessonId, CURRENT_LANG, CURRENT_USER_ID]);
        $sentences = $stmt->fetchAll();
    } catch (Exception $e) {
        die("資料庫讀取失敗：" . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>逐句特訓 - 語言加強中心</title>
    <style>
        :root { 
            --primary-color: #0052cc; 
            --primary-hover: #0047b3; 
            --success-color: #00875a;
            --danger-color: #de350b;
            --bg-color: #f4f5f7; 
            --card-bg: #ffffff; 
            --text-main: #172b4d; 
            --text-muted: #5e6c84;
            --border-color: #dfe1e6; 
        }
        
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        /* 導航列同步 (調整為 3x2 排版) */
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
        
        /* 控制面板 */
        .dashboard { background: var(--card-bg); padding: 24px; border: 1px solid var(--border-color); border-radius: 6px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .dashboard-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 16px; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 15px; }
        .dashboard-header h1 { margin: 0; font-size: 1.2rem; font-weight: 600; }
        
        .filters-group { display: flex; gap: 12px; flex-wrap: wrap; }
        .custom-selector { padding: 8px 12px; border: 2px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; font-weight: 600; color: var(--text-main); outline: none; cursor: pointer; }
        .custom-selector:focus { border-color: var(--primary-color); }

        .options-grid { display: flex; flex-wrap: wrap; gap: 16px; margin-bottom: 24px; background: #fafbfc; padding: 16px; border-radius: 4px; border: 1px solid #ebecf0; }
        .option-item { display: flex; align-items: center; font-size: 0.95rem; font-weight: 500; cursor: pointer; }
        .option-item input { margin-right: 8px; cursor: pointer; width: 16px; height: 16px; }

        .global-actions { display: flex; gap: 10px; }
        .btn { padding: 10px 24px; border-radius: 4px; font-size: 0.95rem; font-weight: 600; cursor: pointer; border: none; transition: all 0.2s; display: inline-flex; align-items: center; justify-content: center; gap: 8px; }
        .btn-primary { background-color: var(--primary-color); color: white; }
        .btn-primary:hover { background-color: var(--primary-hover); }
        .btn-danger { background-color: var(--danger-color); color: white; display: none; }
        .btn-success { background-color: var(--success-color); color: white; display: none; }
        
        /* 句子卡片清單 */
        .list-container { display: flex; flex-direction: column; gap: 12px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 20px; display: flex; justify-content: space-between; align-items: center; border-left: 4px solid transparent; transition: all 0.2s; }
        .card.active-row { border-left-color: var(--primary-color); background-color: #ebecf0; box-shadow: 0 4px 12px rgba(9,30,66,0.08); transform: translateY(-2px); }

        .text-group { flex-grow: 1; padding-right: 20px; }
        .text-jp { font-size: 1.4rem; font-weight: 600; margin-bottom: 8px; letter-spacing: 0.02em; }
        .text-tw { font-size: 0.95rem; color: var(--text-muted); display: flex; align-items: center; flex-wrap: wrap; gap: 8px; }
        
        .status-badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; }
        .status-hard { background: #ffebe6; color: var(--danger-color); }
        .status-good { background: #e3fcef; color: var(--success-color); }
        .status-normal { background: #fff0b3; color: #ff991f; }
        .status-none { background: #ebecf0; color: var(--text-muted); }

        .ai-hint { display: inline-flex; align-items: center; background: #fafbfc; border: 1px solid var(--border-color); color: var(--text-main); font-size: 0.85rem; padding: 4px 10px; border-radius: 4px; margin-top: 10px; font-weight: 500; }
        .ai-hint-label { color: var(--primary-color); font-weight: 600; margin-right: 6px; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em; }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); letter-spacing: 0; }

        .action-group { display: flex; flex-direction: column; gap: 8px; flex-shrink: 0; width: 100px; }
        .btn-sm { padding: 8px 0; font-size: 0.85rem; border: 1px solid var(--border-color); background: white; color: var(--text-main); border-radius: 4px; cursor: pointer; font-weight: 600; width: 100%; transition: background 0.2s; }
        .btn-sm:hover:not(:disabled) { background: #fafbfc; border-color: #c1c7d0; }
        .btn-sm:disabled { color: #a5adba; cursor: not-allowed; background: #fafbfc; border-color: #dfe1e6; }
        
        .btn-record.has-audio { border-color: var(--primary-color); color: var(--primary-color); background: #e9f2ff; }
        .recording-active { background-color: var(--danger-color) !important; color: white !important; border-color: var(--danger-color) !important; animation: pulse 1.5s infinite; }

        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.7; } 100% { opacity: 1; } }
        .icon { width: 16px; height: 16px; stroke-width: 2.5; stroke: currentColor; fill: none; stroke-linecap: round; stroke-linejoin: round; }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            /* 修正手機版導航列：強制 3 欄等寬，字體稍微調小 */
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; padding: 4px 0; }
            .dashboard-header { flex-direction: column; align-items: flex-start; }
            .filters-group { width: 100%; flex-direction: column; }
            .custom-selector { width: 100%; }
            .card { flex-direction: column; align-items: flex-start; gap: 15px; }
            .action-group { width: 100%; flex-direction: row; }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            語言加強中心
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?set_lang=ja&lesson_id=<?= $currentLessonId ?>&sort=<?= $sortOption ?>" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?set_lang=en&lesson_id=<?= $currentLessonId ?>&sort=<?= $sortOption ?>" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="mock_test.php" class="nav-link">模擬考測驗</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="reading.php" class="nav-link">書籍閱讀</a>
            <a href="audio_manager.php" class="nav-link">句子管理</a>
            <a href="textbook.php" class="nav-link">課本資料庫</a>
            <a href="drill.php" class="nav-link">主題特訓</a>
        </div>
    </nav>

    <div class="container">
        <div class="dashboard">
            <div class="dashboard-header">
                <h1><?= $langName ?>特訓控制</h1>
                
                <div class="filters-group">
                    <?php if (count($lessons) > 0): ?>
                        <select class="custom-selector" onchange="window.location.href='index.php?sort=<?= $sortOption ?>&lesson_id='+this.value">
                            <?php foreach ($lessons as $lesson): ?>
                                <option value="<?= $lesson['id'] ?>" <?= $lesson['id'] == $currentLessonId ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($lesson['title']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <div style="font-size: 0.9rem; color: var(--danger-color); font-weight: 600;">尚未建立任何<?= $langName ?>課程</div>
                    <?php endif; ?>

                    <select class="custom-selector" onchange="window.location.href='index.php?lesson_id=<?= $currentLessonId ?>&sort='+this.value">
                        <option value="default" <?= $sortOption == 'default' ? 'selected' : '' ?>>自訂排序 (預設)</option>
                        <option value="time_desc" <?= $sortOption == 'time_desc' ? 'selected' : '' ?>>加入時間 (由新到舊)</option>
                        <option value="time_asc" <?= $sortOption == 'time_asc' ? 'selected' : '' ?>>加入時間 (由舊到新)</option>
                        <option value="ease_asc" <?= $sortOption == 'ease_asc' ? 'selected' : '' ?>>學習狀態 (最困難優先)</option>
                        <option value="ease_desc" <?= $sortOption == 'ease_desc' ? 'selected' : '' ?>>學習狀態 (最簡單優先)</option>
                    </select>
                </div>
            </div>

            <div class="options-grid">
                <label class="option-item"><input type="checkbox" checked disabled> 全課朗讀 (預設)</label>
                <label class="option-item"><input type="checkbox" id="chk-sentence-rec"> 逐句錄音</label>
                <label class="option-item"><input type="checkbox" id="chk-full-rec"> 全課錄音</label>
                <label class="option-item"><input type="checkbox" id="chk-tw-audio"> 播放中文翻譯</label>
                <label class="option-item"><input type="checkbox" id="chk-loop-play"> 循環播放</label>
            </div>

            <div class="global-actions">
                <?php if (count($sentences) > 0): ?>
                    <button id="btn-start" class="btn btn-primary" onclick="startTraining()">
                        <svg class="icon" viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3" fill="currentColor"></polygon></svg>
                        開始特訓
                    </button>
                    <button id="btn-resume" class="btn btn-success" onclick="resumeTraining()">
                        繼續執行
                        <svg class="icon" viewBox="0 0 24 24"><line x1="5" y1="12" x2="19" y2="12"></line><polyline points="12 5 19 12 12 19"></polyline></svg>
                    </button>
                    <button id="btn-stop" class="btn btn-danger" onclick="stopTraining()">
                        <svg class="icon" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" fill="currentColor"></rect></svg>
                        停止特訓
                    </button>
                <?php else: ?>
                    <button class="btn btn-primary" disabled>暫無語料可供特訓</button>
                <?php endif; ?>
            </div>
        </div>

        <div class="list-container" id="lesson-container">
            <?php if (count($sentences) === 0): ?>
                <div style="text-align: center; padding: 40px; color: var(--text-muted); background: white; border-radius: 6px; border: 1px dashed var(--border-color);">
                    此課程目前沒有符合條件的<?= $langName ?>語料，請前往「待歸檔清單」匯入，或切換至其他課程。
                </div>
            <?php endif; ?>

            <?php foreach ($sentences as $s): ?>
            <div class="card" id="card-<?= $s['id'] ?>">
                <div class="text-group">
                    <div class="text-jp"><?= $s['jp_html'] ?></div>
                    <div class="text-tw">
                        <span><?= htmlspecialchars($s['tw_translation']) ?></span>
                        <?php 
                            if (isset($s['ease_factor'])) {
                                $factor = round($s['ease_factor'], 1);
                                if ($factor < 2.0) {
                                    echo "<span class='status-badge status-hard'>困難 ($factor)</span>";
                                } elseif ($factor > 2.6) {
                                    echo "<span class='status-badge status-good'>熟練 ($factor)</span>";
                                } else {
                                    echo "<span class='status-badge status-normal'>練習中 ($factor)</span>";
                                }
                            } else {
                                echo "<span class='status-badge status-none'>尚未學習</span>";
                            }
                        ?>
                    </div>
                    
                    <?php if (!empty($s['ai_explanation'])): ?>
                        <?php 
                            $lines = explode("\n", $s['ai_explanation']);
                            $formulaLine = str_replace('【公式】', '', $lines[0]); 
                        ?>
                        <div class="ai-hint">
                            <span class="ai-hint-label">解析</span>
                            <?= htmlspecialchars(trim($formulaLine)) ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="action-group">
                    <button class="btn-sm" onclick="playSingleAudio('<?= addslashes($s['jp_plain']) ?>', '<?= TTS_LANG_CODE ?>')">發音</button>
                    <button class="btn-sm btn-record" id="btn-rec-<?= $s['id'] ?>" onclick="handleManualRecord(<?= $s['id'] ?>, this)">單句錄音</button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <script>
        let isTraining = false;
        let globalSentences = <?= json_encode($sentences) ?>;
        let userRecordings = {}; 
        let resumePromiseResolve = null;

        const globalAudioPlayer = new Audio();

        document.getElementById('chk-sentence-rec')?.addEventListener('change', function() {
            if(this.checked) document.getElementById('chk-full-rec').checked = false;
        });
        document.getElementById('chk-full-rec')?.addEventListener('change', function() {
            if(this.checked) document.getElementById('chk-sentence-rec').checked = false;
        });

        const wait = (ms) => new Promise(resolve => setTimeout(resolve, ms));

        async function playSingleAudio(text, lang, speed = 1.0) {
            const formData = new FormData();
            formData.append('text', text);
            formData.append('lang', lang);
            try {
                const res = await fetch('api.php', { method: 'POST', body: formData });
                const data = await res.json();
                if(data.error) throw new Error(data.error);
                
                return new Promise((resolve) => {
                    globalAudioPlayer.src = data.audioUrl;
                    globalAudioPlayer.playbackRate = speed;
                    globalAudioPlayer.onended = resolve;
                    globalAudioPlayer.onerror = resolve; 
                    globalAudioPlayer.play().catch(e => {
                        console.warn("需使用者互動:", e);
                        resolve(); 
                    });
                });
            } catch(e) {
                console.error("API 連線錯誤:", e);
            }
        }

        async function startTraining() {
            if (isTraining || globalSentences.length === 0) return;
            isTraining = true;
            
            document.getElementById('btn-start').style.display = 'none';
            document.getElementById('btn-stop').style.display = 'inline-flex';

            const targetLangCode = '<?= TTS_LANG_CODE ?>';

            // 利用 do...while 實作循環播放機制
            do {
                const optSentenceRec = document.getElementById('chk-sentence-rec').checked;
                const optFullRec = document.getElementById('chk-full-rec').checked;
                const optTwAudio = document.getElementById('chk-tw-audio').checked;

                for (let i = 0; i < globalSentences.length; i++) {
                    if (!isTraining) break;
                    
                    const s = globalSentences[i];
                    const card = document.getElementById('card-' + s.id);
                    const recBtn = document.getElementById('btn-rec-' + s.id);
                    
                    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    card.classList.add('active-row');

                    await playSingleAudio(s.jp_plain, targetLangCode, 0.8);
                    await wait(600);
                    if (!isTraining) break;
                    await playSingleAudio(s.jp_plain, targetLangCode, 1.0);

                    if (optSentenceRec || optFullRec) {
                        await handleRecording(s.id, recBtn, true);
                        if (!isTraining) break;
                    }

                    if (optTwAudio) {
                        await playSingleAudio(s.tw_translation, 'cmn-TW');
                    }

                    card.classList.remove('active-row');
                    
                    // 為了在循環與非循環的最後一句都能有一致的節奏
                    if (optSentenceRec) {
                        await waitForResume();
                    } else {
                        await wait(1200); 
                    }
                }

                if (!isTraining) break;

                const optLoopPlay = document.getElementById('chk-loop-play').checked;
                if (optLoopPlay) {
                    await wait(2000); // 如果開啟循環播放，停頓2秒後再次開始
                } else {
                    break; // 未開啟則跳出迴圈，結束特訓
                }

            } while (isTraining);

            stopTraining();
        }

        async function handleManualRecord(id, btnElement) {
            if (userRecordings[id]) {
                playUserRecord(id);
                return;
            }
            await handleRecording(id, btnElement, false);
        }

        async function handleRecording(id, btnElement, fromTraining = false) {
            let audioStream = null;
            let mediaRecorder = null;
            let recordedChunks = [];

            try {
                audioStream = await navigator.mediaDevices.getUserMedia({ 
                    audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false } 
                });
                
                mediaRecorder = new MediaRecorder(audioStream);
                mediaRecorder.ondataavailable = e => { if (e.data.size > 0) recordedChunks.push(e.data); };
                mediaRecorder.start();
                
                btnElement.disabled = true;
                btnElement.classList.add('recording-active');
                
                for (let i = 5; i > 0; i--) {
                    btnElement.innerText = `錄音中(${i})`;
                    await wait(1000);
                    if(fromTraining && !isTraining) {
                        mediaRecorder.stop();
                        audioStream.getTracks().forEach(t => t.stop());
                        btnElement.classList.remove('recording-active');
                        btnElement.innerText = "單句錄音";
                        btnElement.disabled = false;
                        return;
                    }
                }
                
                await new Promise(resolve => {
                    mediaRecorder.onstop = () => resolve();
                    mediaRecorder.stop();
                    audioStream.getTracks().forEach(t => t.stop());
                });

                btnElement.classList.remove('recording-active');
                btnElement.disabled = false;
                
                if (recordedChunks.length > 0) {
                    const blob = new Blob(recordedChunks, { type: mediaRecorder.mimeType });
                    if (userRecordings[id]) URL.revokeObjectURL(userRecordings[id]); 
                    userRecordings[id] = URL.createObjectURL(blob);
                    
                    btnElement.innerText = "播放錄音";
                    btnElement.classList.add('has-audio');
                }
                await wait(500);

            } catch (e) {
                alert("麥克風存取失敗。");
                btnElement.classList.remove('recording-active');
                btnElement.innerText = "單句錄音";
                btnElement.disabled = false;
            } finally {
                if (audioStream) audioStream.getTracks().forEach(t => t.stop());
            }
        }

        function playUserRecord(id) {
            const url = userRecordings[id];
            if (!url) return;
            
            const btn = document.getElementById('btn-rec-' + id);
            const originalText = btn.innerText;
            btn.innerText = "播放中...";
            btn.disabled = true;
            
            const audio = new Audio(url);
            audio.onended = () => {
                btn.innerText = originalText;
                btn.disabled = false;
            };
            audio.play().catch(e => {
                console.error("播放失敗:", e);
                btn.innerText = originalText;
                btn.disabled = false;
            });
        }

        async function waitForResume() {
            document.getElementById('btn-stop').style.display = 'none';
            document.getElementById('btn-resume').style.display = 'inline-flex';
            return new Promise(resolve => {
                resumePromiseResolve = resolve;
            });
        }

        function resumeTraining() {
            if (resumePromiseResolve) {
                resumePromiseResolve();
                resumePromiseResolve = null;
                document.getElementById('btn-resume').style.display = 'none';
                document.getElementById('btn-stop').style.display = 'inline-flex';
            }
        }

        function stopTraining() {
            isTraining = false;
            if (resumePromiseResolve) resumePromiseResolve(); 
            
            document.getElementById('btn-start').style.display = 'inline-flex';
            document.getElementById('btn-stop').style.display = 'none';
            document.getElementById('btn-resume').style.display = 'none';
            
            document.querySelectorAll('.card').forEach(c => c.classList.remove('active-row'));
        }
    </script>
</body>
</html>