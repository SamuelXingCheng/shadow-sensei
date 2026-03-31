<?php
require_once 'db.php';

// 1. 取得候補清單數量 (供導航列徽章使用)
$waitlistCount = $pdo->query("SELECT COUNT(*) FROM waitlist WHERE status = 0")->fetchColumn();

// 2. SRS 智能撈題引擎
try {
    // 條件：(1) 從未複習過 (next_review_time IS NULL) 或者 (2) 複習時間已經到了 (<= NOW())
    // 排序：最急迫需要複習的排前面，沒複習過的新卡片排後面
    $sql = "
        SELECT s.*, u.next_review_time, u.ease_factor, u.interval_days 
        FROM sentences s 
        LEFT JOIN user_progress u ON s.id = u.sentence_id 
        WHERE u.next_review_time <= NOW() OR u.next_review_time IS NULL 
        ORDER BY u.next_review_time ASC, s.sort_order ASC 
        LIMIT 20
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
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
            
            --btn-again: #de350b;
            --btn-hard: #ff991f;
            --btn-good: #00875a;
            --btn-easy: #00b8d9;
        }

        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background-color: var(--bg-color); 
            color: var(--text-main);
            margin: 0; 
            padding: 0;
            display: flex;
            flex-direction: column;
            height: 100vh;
            box-sizing: border-box;
        }

        /* 導航列同步 */
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 0 24px; height: 64px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; }
        .navbar-nav { display: flex; align-items: center; gap: 20px; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container {
            max-width: 600px;
            margin: 0 auto;
            padding: 24px 20px;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            width: 100%;
            box-sizing: border-box;
        }

        .header { margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-end; }
        .header h2 { margin: 0; font-size: 1.25rem; }
        .progress-text { font-size: 0.9rem; color: var(--text-muted); font-weight: 500; }
        
        .flashcard {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(9, 30, 66, 0.04);
            padding: 30px;
            text-align: center;
            position: relative;
            transition: all 0.2s ease;
            -webkit-tap-highlight-color: transparent;
            min-height: 250px;
        }
        
        .flashcard:hover { border-color: var(--primary-color); }
        .instruction { position: absolute; top: 15px; font-size: 0.85rem; color: #a5adba; font-weight: 500; }

        .content-jp-plain { font-size: 1.5rem; font-weight: 600; margin-bottom: 15px; color: var(--text-main); display: none; }
        .content-jp-html { font-size: 1.8rem; font-weight: 600; margin-bottom: 15px; display: none; }
        .content-tw { font-size: 1.05rem; color: var(--text-muted); margin-top: 15px; display: none; border-top: 1px dashed var(--border-color); padding-top: 15px; width: 100%; }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; font-weight: 500; color: var(--primary-color); letter-spacing: 0; }

        .action-group {
            display: flex; gap: 12px; margin-top: 24px;
        }

        .action-btn {
            background: transparent; border: 1px solid var(--border-color);
            padding: 10px 20px; border-radius: 4px; color: var(--text-main);
            cursor: pointer; font-size: 0.95rem; font-weight: 600; transition: all 0.2s;
        }
        .action-btn:hover:not(:disabled) { background: #fafbfc; border-color: #c1c7d0; }
        .action-btn:disabled { color: #a5adba; cursor: not-allowed; background: #fafbfc; border-color: #dfe1e6; }
        
        /* 錄音按鈕狀態 */
        .action-btn.recording-active { color: white; background-color: var(--danger-color); border-color: var(--danger-color); animation: pulse 1.5s infinite; }
        .action-btn.has-audio { color: var(--primary-color); border-color: var(--primary-color); background: #e9f2ff; }

        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.7; } 100% { opacity: 1; } }

        .srs-panel {
            margin-top: 24px;
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: space-between;
        }

        .srs-btn {
            flex: 1 1 calc(25% - 12px);
            padding: 14px 0;
            border: none;
            border-radius: 4px;
            color: white;
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            transition: filter 0.2s, opacity 0.2s;
        }
        
        .srs-btn:hover:not(:disabled) { filter: brightness(0.9); }
        .srs-btn:disabled { opacity: 0.4; cursor: not-allowed; }
        
        .btn-again { background-color: var(--btn-again); }
        .btn-hard { background-color: var(--btn-hard); }
        .btn-good { background-color: var(--btn-good); }
        .btn-easy { background-color: var(--btn-easy); }
        
        /* RWD */
        @media (max-width: 600px) {
            .navbar { flex-direction: column; height: auto; padding: 15px 20px; gap: 15px; }
            .navbar-nav { width: 100%; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
            .srs-btn { flex: 1 1 calc(50% - 12px); }
        }
    </style>
</head>
<body>

    <nav class="navbar">
        <div class="navbar-brand">知識孵化器</div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">AI 查詢台</a>
            <a href="waitlist.php" class="nav-link">
                候補清單<span class="badge"><?= $waitlistCount ?></span>
            </a>
            <a href="index.php" class="nav-link">核心特訓</a>
            <a href="review.php" class="nav-link active">智能複習</a>
        </div>
    </nav>

    <div class="container">
        <div class="header">
            <h2>智能複習模式</h2>
            <div class="progress-text" id="progress-indicator">進度: 0 / 0</div>
        </div>

        <div class="flashcard" id="card-area" onclick="advanceCardState()">
            <div class="instruction" id="instruction-text">系統載入中...</div>
            
            <div class="content-jp-plain" id="ui-jp-plain"></div>
            <div class="content-jp-html" id="ui-jp-html"></div>
            <div class="content-tw" id="ui-tw"></div>
            
            <div class="action-group" id="action-group" style="display: none;">
                <button class="action-btn" id="btn-replay" onclick="event.stopPropagation(); replayAudio();">聽發音</button>
                <button class="action-btn" id="btn-record" onclick="event.stopPropagation(); handleRecordClick();">錄音練習</button>
            </div>
        </div>

        <div class="srs-panel">
            <button class="srs-btn btn-again" id="rate-1" onclick="submitRating(1)">忘記</button>
            <button class="srs-btn btn-hard"  id="rate-2" onclick="submitRating(2)">困難</button>
            <button class="srs-btn btn-good"  id="rate-3" onclick="submitRating(3)">記得</button>
            <button class="srs-btn btn-easy"  id="rate-4" onclick="submitRating(4)">太簡單</button>
        </div>
    </div>

    <script>
        const sentences = <?= json_encode($sentences) ?>;
        let currentIndex = 0;
        let cardState = 0; 
        
        const globalAudioPlayer = new Audio();
        let playTwiceTimeout = null; 
        
        let currentRecordUrl = null; 
        let isRecording = false;
        let mediaRecorder = null;
        let audioStream = null;
        let recordedChunks = [];

        window.onload = () => {
            if (sentences.length > 0) {
                document.getElementById('action-group').style.display = 'flex';
                loadCard(currentIndex);
            } else {
                document.getElementById('instruction-text').innerText = "太棒了！今日無複習任務";
                setAllButtonsDisabled(true);
            }
        };

        function loadCard(index) {
            document.getElementById('progress-indicator').innerText = `進度: ${index + 1} / ${sentences.length}`;
            cardState = 0;
            resetRecordState();
            updateUIState();
            playSentenceTwice(sentences[index].jp_plain);
        }

        function advanceCardState() {
            if (isRecording) return;
            if (cardState === 0) {
                cardState = 1;
                updateUIState();
                replayAudio(); 
            } else if (cardState === 1) {
                cardState = 2;
                updateUIState();
                replayAudio(); 
            }
        }

        function updateUIState() {
            const s = sentences[currentIndex];
            const uiPlain = document.getElementById('ui-jp-plain');
            const uiHtml = document.getElementById('ui-jp-html');
            const uiTw = document.getElementById('ui-tw');
            const instruction = document.getElementById('instruction-text');
            
            uiPlain.style.display = 'none';
            uiHtml.style.display = 'none';
            uiTw.style.display = 'none';

            if (cardState === 0) {
                instruction.innerText = "請聆聽語音並試著回想... (點擊卡片看提示)";
            } 
            else if (cardState === 1) {
                instruction.innerText = "漢字提示 (點擊卡片顯示解答)";
                uiPlain.innerText = s.jp_plain;
                uiPlain.style.display = 'block';
            } 
            else if (cardState === 2) {
                instruction.innerText = "完整解答 (請依據您的記憶程度評分)";
                uiHtml.innerHTML = s.jp_html;
                uiTw.innerText = s.tw_translation;
                uiHtml.style.display = 'block';
                uiTw.style.display = 'block';
            }
        }

        function setAllButtonsDisabled(disabled) {
            document.querySelectorAll('.srs-btn, .action-btn').forEach(btn => {
                btn.disabled = disabled;
            });
        }

        async function playSentenceTwice(text) {
            clearTimeout(playTwiceTimeout);
            globalAudioPlayer.onended = null;
            const formData = new FormData();
            formData.append('text', text);
            formData.append('lang', 'ja-JP');
            
            try {
                const res = await fetch('api.php', { method: 'POST', body: formData });
                const data = await res.json();
                globalAudioPlayer.src = data.audioUrl;
                globalAudioPlayer.playbackRate = 1.0;
                globalAudioPlayer.onended = () => {
                    globalAudioPlayer.onended = null;
                    playTwiceTimeout = setTimeout(() => {
                        globalAudioPlayer.play().catch(e => console.log(e));
                    }, 800);
                };
                globalAudioPlayer.play().catch(e => console.log("需互動:", e));
            } catch (err) {
                console.error("語音載入失敗", err);
            }
        }

        function replayAudio() {
            clearTimeout(playTwiceTimeout);
            globalAudioPlayer.onended = null;
            globalAudioPlayer.currentTime = 0;
            globalAudioPlayer.play().catch(e => console.log(e));
        }

        async function handleRecordClick() {
            const btn = document.getElementById('btn-record');
            
            if (currentRecordUrl) {
                btn.disabled = true;
                const originalText = btn.innerText;
                btn.innerText = "播放中...";
                const userAudio = new Audio(currentRecordUrl);
                userAudio.onended = () => { btn.disabled = false; btn.innerText = originalText; };
                userAudio.play().catch(e => { btn.disabled = false; btn.innerText = originalText; });
                return;
            }

            if (isRecording) {
                if (mediaRecorder && mediaRecorder.state !== 'inactive') {
                    mediaRecorder.stop();
                    if (audioStream) audioStream.getTracks().forEach(t => t.stop());
                }
                return;
            }

            try {
                audioStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                recordedChunks = [];
                mediaRecorder = new MediaRecorder(audioStream);
                mediaRecorder.ondataavailable = e => { if (e.data.size > 0) recordedChunks.push(e.data); };
                mediaRecorder.onstop = () => {
                    isRecording = false;
                    document.getElementById('btn-replay').disabled = false;
                    btn.classList.remove('recording-active');
                    if (recordedChunks.length > 0) {
                        const blob = new Blob(recordedChunks, { type: mediaRecorder.mimeType });
                        currentRecordUrl = URL.createObjectURL(blob);
                        btn.innerText = "播放錄音";
                        btn.classList.add('has-audio');
                    } else {
                        btn.innerText = "錄音練習";
                    }
                };
                mediaRecorder.start();
                isRecording = true;
                btn.innerText = "停止錄音";
                btn.classList.add('recording-active');
                document.getElementById('btn-replay').disabled = true;
            } catch (e) {
                alert("麥克風存取失敗。");
            }
        }

        function resetRecordState() {
            const btn = document.getElementById('btn-record');
            if (isRecording) {
                if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
                if (audioStream) audioStream.getTracks().forEach(t => t.stop());
                isRecording = false;
            }
            if (currentRecordUrl) {
                URL.revokeObjectURL(currentRecordUrl);
                currentRecordUrl = null;
            }
            recordedChunks = [];
            btn.innerText = "錄音練習";
            btn.classList.remove('has-audio', 'recording-active');
            btn.disabled = false;
        }

        // 串接 SRS API 的評分功能
        async function submitRating(score) {
            const currentSentenceId = sentences[currentIndex].id;
            
            clearTimeout(playTwiceTimeout);
            globalAudioPlayer.pause();
            resetRecordState();
            setAllButtonsDisabled(true);

            const formData = new FormData();
            formData.append('sentence_id', currentSentenceId);
            formData.append('score', score);

            try {
                // 送出資料給 SRS API
                const response = await fetch('srs_api.php', { method: 'POST', body: formData });
                const result = await response.json();
                if (!result.success) console.error("SRS 記錄失敗:", result.error);
            } catch (err) {
                console.error("API 連線異常:", err);
            }
            
            currentIndex++;
            if (currentIndex < sentences.length) {
                loadCard(currentIndex);
                setAllButtonsDisabled(false);
            } else {
                document.getElementById('card-area').innerHTML = "<div class='content-jp-plain' style='display:block;'>今日複習完成！</div>";
                document.getElementById('instruction-text').innerText = "";
                document.getElementById('action-group').style.display = 'none';
            }
        }
    </script>
</body>
</html>