<?php
require_once 'db.php';

// 1. 取得當前語言名稱 (供畫面顯示)
$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

// 2. 取得候補清單數量 (加入語言隔離)
$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

// 3. 處理當前複習模式 (聽力/口說)
$currentMode = $_GET['mode'] ?? 'speaking';
if (!in_array($currentMode, ['speaking', 'listening'])) {
    $currentMode = 'speaking';
}

// 4. SRS 智能撈題引擎 (加入語言隔離與雙軌模式隔離)
try {
    $sql = "
        SELECT s.*, u.next_review_time, u.ease_factor, u.interval_days 
        FROM sentences s 
        LEFT JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = ?
        WHERE (u.next_review_time <= NOW() OR u.next_review_time IS NULL) 
          AND s.target_lang = ?
        ORDER BY u.next_review_time ASC, s.sort_order ASC 
        LIMIT 20
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$currentMode, CURRENT_LANG]);
    $sentences = $stmt->fetchAll();
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>知識孵化器 - 智能複習</title>
    <style>
        :root {
            --primary-color: #0052cc;
            --primary-hover: #0047b3;
            --bg-color: #f4f5f7;
            --card-bg: #ffffff;
            --text-main: #172b4d;
            --text-muted: #5e6c84;
            --border-color: #dfe1e6;
            
            --btn-again: #de350b;  /* 困難 */
            --btn-hard: #ff991f;   /* 勉強 */
            --btn-good: #00875a;   /* 流利 */
            --btn-easy: #00b8d9;   /* 太簡單 */
        }

        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background-color: var(--bg-color); color: var(--text-main);
            margin: 0; padding: 0; display: flex; flex-direction: column; min-height: 100vh;
        }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; }
        .navbar-nav { display: flex; align-items: center; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 650px; margin: 0 auto; padding: 24px 20px; flex-grow: 1; display: flex; flex-direction: column; width: 100%; box-sizing: border-box; }

        .header { margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-end; }
        .header h2 { margin: 0; font-size: 1.25rem; }
        .progress-text { font-size: 0.9rem; color: var(--text-muted); font-weight: 500; }
        
        /* 模式切換開關 */
        .mode-switch { display: flex; background: #ebecf0; border-radius: 6px; padding: 4px; margin-bottom: 20px; }
        .mode-btn { flex: 1; text-align: center; padding: 8px 0; font-size: 0.95rem; font-weight: 600; color: var(--text-muted); text-decoration: none; border-radius: 4px; transition: 0.2s; user-select: none; }
        .mode-btn.active { background: white; color: var(--primary-color); box-shadow: 0 1px 2px rgba(9,30,66,0.08); pointer-events: none; }
        .mode-btn:hover:not(.active) { background: #dfe1e6; }

        /* 卡片主體 */
        .flashcard {
            background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; flex-grow: 1;
            display: flex; flex-direction: column; justify-content: center; align-items: center;
            cursor: pointer; box-shadow: 0 4px 12px rgba(9, 30, 66, 0.04); padding: 40px 30px;
            text-align: center; position: relative; transition: all 0.2s ease; -webkit-tap-highlight-color: transparent; min-height: 280px;
        }
        .flashcard:hover { border-color: var(--primary-color); }
        .instruction { position: absolute; top: 15px; font-size: 0.85rem; color: #a5adba; font-weight: 600; letter-spacing: 0.05em; pointer-events: none; }

        /* 內容顯示區 */
        .content-jp-plain { font-size: 2rem; font-weight: 600; margin-bottom: 15px; color: var(--text-main); display: none; }
        .content-jp-html { font-size: 2rem; font-weight: 600; margin-bottom: 15px; display: none; }
        .content-tw { font-size: 1.1rem; color: var(--text-muted); margin-top: 20px; display: none; border-top: 1px dashed var(--border-color); padding-top: 20px; width: 100%; }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.5em; font-weight: 500; color: var(--primary-color); letter-spacing: 0; }

        /* 聽寫框 */
        .dictation-box {
            width: 100%; max-width: 400px; padding: 12px; margin-top: 20px; font-size: 1.1rem; border: 1px dashed var(--border-color);
            border-radius: 4px; resize: none; text-align: center; display: none; outline: none; transition: 0.2s; background: #fafbfc;
        }
        .dictation-box:focus { border-color: var(--primary-color); background: white; }

        /* 全時段工具列 */
        .tool-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 30px; justify-content: center; width: 100%; z-index: 10; }
        .btn-tool {
            background: white; border: 1px solid var(--border-color); padding: 8px 16px; border-radius: 4px; color: var(--text-main);
            cursor: pointer; font-size: 0.9rem; font-weight: 600; transition: all 0.2s;
        }
        .btn-tool:hover { background: #fafbfc; border-color: #c1c7d0; }
        
        .btn-record { border-color: var(--primary-color); color: var(--primary-color); background: #e9f2ff; }
        .btn-record.recording { background: var(--danger-color); color: white; border-color: var(--danger-color); animation: pulse 1.5s infinite; }
        
        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.7; } 100% { opacity: 1; } }

        /* 分段按鈕專屬容器 */
        .segment-container { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; justify-content: center; width: 100%; display: none; z-index: 10; }
        .btn-segment { background: #fafbfc; border: 1px dashed var(--border-color); padding: 6px 14px; border-radius: 4px; color: var(--text-muted); font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: 0.2s; }
        .btn-segment:hover { border-color: var(--primary-color); color: var(--primary-color); background: white; }

        /* SRS 評分面板 */
        .srs-panel { margin-top: 20px; display: flex; gap: 10px; justify-content: space-between; display: none; }
        .srs-btn { flex: 1; padding: 14px 0; border: none; border-radius: 4px; color: white; font-weight: 600; font-size: 0.95rem; cursor: pointer; transition: 0.2s; }
        .srs-btn:hover { filter: brightness(0.9); }
        .btn-again { background-color: var(--btn-again); }
        .btn-hard { background-color: var(--btn-hard); }
        .btn-good { background-color: var(--btn-good); }
        .btn-easy { background-color: var(--btn-easy); }

        @media (max-width: 600px) {
            .navbar { flex-direction: column; height: auto; padding: 15px 20px; gap: 15px; }
            .navbar-nav { width: 100%; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
            .srs-panel { flex-wrap: wrap; }
            .srs-btn { flex: 1 1 calc(50% - 10px); }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">
            知識孵化器
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?mode=<?= $currentMode ?>&set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?mode=<?= $currentMode ?>&set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">AI 查詢台</a>
            <a href="waitlist.php" class="nav-link">候補清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link active">智能複習</a>
            <a href="audio_manager.php" class="nav-link">語音管理</a>
        </div>
    </nav>

    <div class="container">
        <div class="header">
            <h2>特訓場</h2>
            <div class="progress-text" id="progress-indicator">進度: 0 / 0</div>
        </div>

        <div class="mode-switch">
            <a href="?mode=speaking" class="mode-btn <?= $currentMode === 'speaking' ? 'active' : '' ?>">口說模式</a>
            <a href="?mode=listening" class="mode-btn <?= $currentMode === 'listening' ? 'active' : '' ?>">聽力模式</a>
        </div>

        <div class="flashcard" id="card-area" onclick="advanceCardState(event)">
            <div class="instruction" id="instruction-text">系統載入中...</div>
            
            <div class="content-jp-plain" id="ui-jp-plain"></div>
            <div class="content-jp-html" id="ui-jp-html"></div>
            <textarea id="dictation-box" class="dictation-box" placeholder="請輸入您聽到的<?= $langName ?>..." onclick="event.stopPropagation()"></textarea>
            <div class="content-tw" id="ui-tw"></div>
            
            <div class="tool-bar" onclick="event.stopPropagation()">
                <button class="btn-tool" onclick="playAudio(1.0)">原音播放</button>
                <button class="btn-tool" onclick="playAudio(0.75)">慢速播放</button>
                <button class="btn-tool btn-record" id="btn-record" onclick="toggleRecord()">開始錄音</button>
            </div>

            <div id="segment-container" class="segment-container" onclick="event.stopPropagation()"></div>
        </div>

        <div class="srs-panel" id="srs-panel">
            <button class="srs-btn btn-again" onclick="submitRating(1)">困難</button>
            <button class="srs-btn btn-hard"  onclick="submitRating(2)">勉強</button>
            <button class="srs-btn btn-good"  onclick="submitRating(3)">流利</button>
            <button class="srs-btn btn-easy"  onclick="submitRating(4)">太簡單</button>
        </div>
    </div>

    <script>
        const sentences = <?= json_encode($sentences) ?>;
        const currentMode = "<?= $currentMode ?>";
        const currentLang = "<?= CURRENT_LANG ?>";
        
        let currentIndex = 0;
        let cardState = 0; 
        
        const globalAudioPlayer = new Audio();
        let isRecording = false;
        let mediaRecorder = null;
        let audioChunks = [];
        let userAudioUrl = null;

        window.onload = () => {
            if (sentences.length > 0) {
                loadCard(currentIndex);
            } else {
                document.getElementById('instruction-text').innerText = "今日無特訓任務";
                document.querySelector('.tool-bar').style.display = 'none';
            }
        };

        // 智慧分段處理 (根據當前語言切換邏輯)
        function setupChunks(text) {
            let chunks = [];
            
            if (currentLang === 'en') {
                // 英文切分邏輯：利用句號、逗號、問號、驚嘆號
                let rawChunks = text.split(/(?<=[.,?!]\s)/g).map(c => c.trim()).filter(c => c.length > 0);
                chunks = rawChunks;
            } else {
                // 日文切分邏輯：標點與常見助詞
                let rawChunks = text.split(/(?<=[、。？！\s　])/g).map(c => c.trim()).filter(c => c.length > 0);
                if (rawChunks.length === 1 && text.length > 10) {
                    let subChunks = text.split(/(?<=[はがをにでて])/g);
                    let currentStr = "";
                    for (let i = 0; i < subChunks.length; i++) {
                        currentStr += subChunks[i];
                        if (i === subChunks.length - 1 || currentStr.length >= 3) {
                            chunks.push(currentStr.trim());
                            currentStr = "";
                        }
                    }
                    chunks = chunks.filter(c => c.length > 0);
                } else {
                    chunks = rawChunks;
                }
            }

            // 生成按鈕 UI
            const container = document.getElementById('segment-container');
            container.innerHTML = '';
            
            if (chunks.length > 1) {
                chunks.forEach((chunk, idx) => {
                    const btn = document.createElement('button');
                    btn.className = 'btn-segment';
                    btn.innerText = `段落 ${idx + 1}`;
                    btn.title = chunk; // 滑鼠懸停可預覽文字
                    btn.onclick = (e) => {
                        e.stopPropagation();
                        playAudio(1.0, chunk);
                    };
                    container.appendChild(btn);
                });
                container.style.display = 'flex';
            } else {
                container.style.display = 'none';
            }
        }

        function loadCard(index) {
            document.getElementById('progress-indicator').innerText = `進度: ${index + 1} / ${sentences.length}`;
            cardState = 0;
            
            resetRecordState();
            setupChunks(sentences[index].jp_plain);
            updateUIState();
            
            // 載入時自動原速播放一次
            playAudio(1.0);
        }

        function advanceCardState(e) {
            if (e.target.closest('.tool-bar') || e.target.closest('.segment-container') || e.target.closest('#dictation-box')) return;

            if (currentMode === 'speaking') {
                if (cardState === 0) cardState = 1; 
                else if (cardState === 1) cardState = 2; 
            } else if (currentMode === 'listening') {
                if (cardState === 0) cardState = 1; 
            }
            updateUIState();
        }

        function updateUIState() {
            const s = sentences[currentIndex];
            const uiPlain = document.getElementById('ui-jp-plain');
            const uiHtml = document.getElementById('ui-jp-html');
            const uiTw = document.getElementById('ui-tw');
            const dictation = document.getElementById('dictation-box');
            const inst = document.getElementById('instruction-text');
            const srsPanel = document.getElementById('srs-panel');
            
            uiPlain.style.display = 'none'; uiHtml.style.display = 'none'; uiTw.style.display = 'none'; 
            dictation.style.display = 'none'; srsPanel.style.display = 'none';

            if (currentMode === 'speaking') {
                if (cardState === 0) {
                    inst.innerText = `【盲說階段】請聽音跟讀 (點擊畫面顯示${currentLang === 'ja' ? '漢字' : '文字'})`;
                } else if (cardState === 1) {
                    inst.innerText = `【${currentLang === 'ja' ? '漢字' : '文字'}提示】(點擊畫面顯示完整解析)`;
                    uiPlain.innerText = s.jp_plain;
                    uiPlain.style.display = 'block';
                } else if (cardState === 2) {
                    inst.innerText = "【核對與評分】請依據您的順暢度進行評估";
                    uiHtml.innerHTML = s.jp_html; uiTw.innerText = s.tw_translation;
                    uiHtml.style.display = 'block'; uiTw.style.display = 'block'; srsPanel.style.display = 'flex';
                }
            } else if (currentMode === 'listening') {
                if (cardState === 0) {
                    inst.innerText = "【聽寫階段】請聽音並輸入內容 (點擊空白處看解答)";
                    dictation.value = "";
                    dictation.style.display = 'block';
                    dictation.focus();
                } else if (cardState === 1) {
                    inst.innerText = "【核對與評分】請核對聽寫結果並評估難度";
                    uiHtml.innerHTML = s.jp_html; uiTw.innerText = s.tw_translation;
                    dictation.style.display = 'block'; 
                    uiHtml.style.display = 'block'; uiTw.style.display = 'block'; srsPanel.style.display = 'flex';
                }
            }
        }

        async function playAudio(speed = 1.0, customText = null) {
            const textToPlay = customText || sentences[currentIndex].jp_plain;
            const formData = new FormData();
            formData.append('text', textToPlay);
            // 🚀 動態使用 PHP 定義好的語系代碼
            formData.append('lang', '<?= TTS_LANG_CODE ?>');
            
            try {
                const res = await fetch('api.php', { method: 'POST', body: formData });
                const data = await res.json();
                globalAudioPlayer.src = data.audioUrl;
                globalAudioPlayer.playbackRate = speed;
                globalAudioPlayer.play().catch(e => console.log("播放需使用者互動:", e));
            } catch (err) { console.error("語音載入失敗", err); }
        }

        async function toggleRecord() {
            const btn = document.getElementById('btn-record');
            
            if (userAudioUrl && !isRecording) {
                const originalText = btn.innerText;
                btn.innerText = "播放中...";
                const audio = new Audio(userAudioUrl);
                audio.onended = () => { btn.innerText = "播放錄音"; };
                audio.play();
                return;
            }

            if (isRecording) {
                mediaRecorder.stop();
                isRecording = false;
                btn.classList.remove('recording');
                return;
            }

            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                audioChunks = [];
                mediaRecorder = new MediaRecorder(stream);
                mediaRecorder.ondataavailable = e => { if (e.data.size > 0) audioChunks.push(e.data); };
                mediaRecorder.onstop = () => {
                    const blob = new Blob(audioChunks, { type: 'audio/webm' });
                    if (userAudioUrl) URL.revokeObjectURL(userAudioUrl);
                    userAudioUrl = URL.createObjectURL(blob);
                    btn.innerText = "播放錄音";
                    stream.getTracks().forEach(t => t.stop());
                };
                mediaRecorder.start();
                isRecording = true;
                btn.innerText = "結束錄音";
                btn.classList.add('recording');
            } catch (e) {
                alert("麥克風存取失敗，請確認瀏覽器權限。");
            }
        }

        function resetRecordState() {
            const btn = document.getElementById('btn-record');
            if (isRecording && mediaRecorder) mediaRecorder.stop();
            isRecording = false;
            if (userAudioUrl) URL.revokeObjectURL(userAudioUrl);
            userAudioUrl = null;
            btn.innerText = "開始錄音";
            btn.classList.remove('recording');
        }

        async function submitRating(score) {
            const s = sentences[currentIndex];
            globalAudioPlayer.pause();
            
            const formData = new FormData();
            formData.append('sentence_id', s.id);
            formData.append('score', score);
            // 🚀 傳遞模式給後端，確保聽力與口說進度獨立
            formData.append('mode', currentMode);

            try {
                await fetch('srs_api.php', { method: 'POST', body: formData });
            } catch (err) { console.error("評分上傳失敗:", err); }
            
            currentIndex++;
            if (currentIndex < sentences.length) {
                loadCard(currentIndex);
            } else {
                document.getElementById('card-area').innerHTML = "<div class='content-jp-plain' style='display:block;'>今日複習完成</div>";
                document.getElementById('instruction-text').innerText = "";
                document.querySelector('.tool-bar').style.display = 'none';
                document.getElementById('segment-container').style.display = 'none';
                document.getElementById('srs-panel').style.display = 'none';
            }
        }
    </script>
</body>
</html>