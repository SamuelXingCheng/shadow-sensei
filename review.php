<?php
require_once 'db.php';

try {
    $stmt = $pdo->prepare("SELECT * FROM sentences WHERE lesson_id = 1 ORDER BY sort_order ASC LIMIT 10");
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
    <title>間隔重複系統 - 智能複習</title>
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
            max-width: 600px; 
            margin: 0 auto; 
            padding: 20px; 
            height: 100vh;
            display: flex;
            flex-direction: column;
            box-sizing: border-box;
        }

        .header { margin-bottom: 20px; text-align: center; }
        .progress-text { font-size: 0.9rem; color: var(--text-muted); margin-bottom: 8px; }
        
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
            box-shadow: 0 4px 12px rgba(9, 30, 66, 0.08);
            padding: 30px;
            text-align: center;
            position: relative;
            transition: all 0.2s ease;
            -webkit-tap-highlight-color: transparent;
        }
        
        .flashcard:hover { border-color: var(--primary-color); }
        .instruction { position: absolute; top: 15px; font-size: 0.8rem; color: #a5adba; }

        .content-jp-plain { font-size: 1.5rem; font-weight: 600; margin-bottom: 15px; color: var(--text-main); display: none; }
        .content-jp-html { font-size: 1.8rem; font-weight: 600; margin-bottom: 15px; display: none; }
        .content-tw { font-size: 1.1rem; color: var(--text-muted); margin-top: 15px; display: none; border-top: 1px dashed var(--border-color); padding-top: 15px; width: 100%; }
        
        ruby { ruby-position: over; margin-right: 0.1em; }
        rt { font-size: 0.55em; font-weight: 400; color: var(--primary-color); }

        .action-group {
            display: flex; gap: 10px; margin-top: 20px;
        }

        .action-btn {
            background: transparent; border: 1px solid var(--border-color);
            padding: 8px 16px; border-radius: 4px; color: var(--text-main);
            cursor: pointer; font-size: 0.9rem; transition: background 0.2s;
        }
        .action-btn:hover:not(:disabled) { background: var(--bg-color); }
        .action-btn:disabled { color: #a5adba; cursor: not-allowed; background: #fafbfc; }
        
        /* 錄音中與有音檔的樣式 */
        .action-btn.recording-active { color: white; background-color: var(--danger-color); border-color: var(--danger-color); font-weight: bold; }
        .action-btn.recording-active:hover:not(:disabled) { background-color: #bf2600; }
        .action-btn.has-audio { color: var(--primary-color); border-color: var(--primary-color); font-weight: bold; }

        .srs-panel {
            margin-top: 20px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: space-between;
        }

        .srs-btn {
            flex: 1 1 calc(25% - 10px);
            padding: 12px 0;
            border: none;
            border-radius: 4px;
            color: white;
            font-weight: 600;
            font-size: 0.95rem;
            cursor: pointer;
            opacity: 1; 
            transition: filter 0.2s;
        }
        
        .srs-btn:hover:not(:disabled) { filter: brightness(0.9); }
        .srs-btn:disabled { opacity: 0.4; cursor: not-allowed; }
        
        .btn-again { background-color: var(--btn-again); }
        .btn-hard { background-color: var(--btn-hard); }
        .btn-good { background-color: var(--btn-good); }
        .btn-easy { background-color: var(--btn-easy); }
        
        .btn-reserve {
            flex: 1 1 100%;
            background-color: white;
            color: var(--primary-color);
            border: 1px solid var(--primary-color);
            margin-top: 10px;
        }
        .btn-reserve:hover:not(:disabled) { background-color: #ebecf0; }

    </style>
</head>
<body>

    <div class="header">
        <h2 style="margin: 0 0 5px 0;">智能複習模式</h2>
        <div class="progress-text" id="progress-indicator">進度: 0 / 0</div>
    </div>

    <div class="flashcard" id="card-area" onclick="advanceCardState()">
        <div class="instruction" id="instruction-text">系統發音中...請專注盲聽</div>
        
        <div class="content-jp-plain" id="ui-jp-plain"></div>
        <div class="content-jp-html" id="ui-jp-html"></div>
        <div class="content-tw" id="ui-tw"></div>
        
        <div class="action-group" id="action-group">
            <button class="action-btn" id="btn-replay" onclick="event.stopPropagation(); replayAudio();">重播語音</button>
            <button class="action-btn" id="btn-record" onclick="event.stopPropagation(); handleRecordClick();">錄音練習</button>
        </div>
    </div>

    <div class="srs-panel">
        <button class="srs-btn btn-again" id="rate-1" onclick="submitRating(1)">忘記</button>
        <button class="srs-btn btn-hard"  id="rate-2" onclick="submitRating(2)">困難</button>
        <button class="srs-btn btn-good"  id="rate-3" onclick="submitRating(3)">記得</button>
        <button class="srs-btn btn-easy"  id="rate-4" onclick="submitRating(4)">太簡單</button>
        <button class="srs-btn btn-reserve" id="btn-reserve" onclick="enterDeepPractice()">保留 (進入深度練習)</button>
    </div>

    <script>
        const sentences = <?= json_encode($sentences) ?>;
        let currentIndex = 0;
        let cardState = 0; 
        
        const globalAudioPlayer = new Audio();
        let playTwiceTimeout = null; 
        
        // 錄音相關全域變數
        let currentRecordUrl = null; 
        let isRecording = false;
        let mediaRecorder = null;
        let audioStream = null;
        let recordedChunks = [];

        window.onload = () => {
            if (sentences.length > 0) {
                loadCard(currentIndex);
            } else {
                document.getElementById('instruction-text').innerText = "今日無複習任務";
                setAllButtonsDisabled(true);
            }
        };

        function loadCard(index) {
            document.getElementById('progress-indicator').innerText = `進度: ${index + 1} / ${sentences.length}`;
            cardState = 0;
            
            // 重置上一題的錄音狀態
            resetRecordState();
            
            updateUIState();
            playSentenceTwice(sentences[index].jp_plain);
        }

        function advanceCardState() {
            // 如果正在錄音中，禁止翻牌干擾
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
                instruction.innerText = "請聆聽語音並試著回想... (點擊空白處看提示，或直接評分)";
            } 
            else if (cardState === 1) {
                instruction.innerText = "漢字提示 (點擊空白處顯示解答，或直接評分)";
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
                
                globalAudioPlayer.play().catch(e => console.log("需使用者互動:", e));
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

        // 核心：處理手動開始/停止錄音，以及播放錄音
        async function handleRecordClick() {
            const btn = document.getElementById('btn-record');
            
            // 狀態 3：已經錄完音了，點擊播放
            if (currentRecordUrl) {
                btn.disabled = true;
                const originalText = btn.innerText;
                btn.innerText = "播放中...";
                
                const userAudio = new Audio(currentRecordUrl);
                userAudio.onended = () => {
                    btn.disabled = false;
                    btn.innerText = originalText;
                };
                userAudio.play().catch(e => {
                    console.error("播放失敗:", e);
                    btn.disabled = false;
                    btn.innerText = originalText;
                });
                return;
            }

            // 狀態 2：錄音中，點擊停止
            if (isRecording) {
                if (mediaRecorder && mediaRecorder.state !== 'inactive') {
                    mediaRecorder.stop();
                    // 釋放硬體軌道，強制結束連線
                    if (audioStream) audioStream.getTracks().forEach(t => t.stop());
                }
                return;
            }

            // 狀態 1：準備錄音，點擊開始
            try {
                audioStream = await navigator.mediaDevices.getUserMedia({ 
                    audio: { echoCancellation: false, noiseSuppression: false, autoGainControl: false } 
                });
                
                recordedChunks = [];
                mediaRecorder = new MediaRecorder(audioStream);
                
                mediaRecorder.ondataavailable = e => { 
                    if (e.data.size > 0) recordedChunks.push(e.data); 
                };
                
                // 綁定錄音停止後的資料處理
                mediaRecorder.onstop = () => {
                    isRecording = false;
                    document.getElementById('btn-replay').disabled = false;
                    btn.classList.remove('recording-active');
                    
                    if (recordedChunks.length > 0) {
                        const blob = new Blob(recordedChunks, { type: mediaRecorder.mimeType });
                        currentRecordUrl = URL.createObjectURL(blob);
                        
                        btn.innerText = "聽我的錄音";
                        btn.classList.add('has-audio');
                    } else {
                        btn.innerText = "錄音練習";
                    }
                };

                mediaRecorder.start();
                isRecording = true;
                
                // 更新 UI 狀態為錄音中
                btn.innerText = "停止錄音";
                btn.classList.add('recording-active');
                document.getElementById('btn-replay').disabled = true; // 錄音時暫停重播語音功能

            } catch (e) {
                alert("麥克風存取失敗，請確認瀏覽器權限。");
                isRecording = false;
                btn.classList.remove('recording-active');
                btn.innerText = "錄音練習";
                document.getElementById('btn-replay').disabled = false;
            }
        }

        // 清除單題錄音的狀態與記憶體
        function resetRecordState() {
            const btn = document.getElementById('btn-record');
            
            // 安全防護：如果上一題錄音沒關閉就按下一題，強制關閉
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

        async function submitRating(score) {
            const currentSentenceId = sentences[currentIndex].id;
            
            // 停止任何正在播放的語音
            clearTimeout(playTwiceTimeout);
            globalAudioPlayer.pause();
            resetRecordState();

            // 鎖定按鈕避免重複點擊
            setAllButtonsDisabled(true);

            // 背景傳送評分資料給演算法 API
            const formData = new FormData();
            formData.append('sentence_id', currentSentenceId);
            formData.append('score', score);

            try {
                const response = await fetch('srs_api.php', {
                    method: 'POST',
                    body: formData
                });
                const result = await response.json();
                
                if (!result.success) {
                    console.error("SRS 記錄失敗:", result.error);
                } else {
                    console.log(`句子 ${currentSentenceId} 已排程至 ${result.new_interval} 天後`);
                }
            } catch (err) {
                console.error("API 連線異常:", err);
            }
            
            // 推進到下一題
            currentIndex++;
            if (currentIndex < sentences.length) {
                loadCard(currentIndex);
            } else {
                document.getElementById('card-area').innerHTML = "<div class='content-jp-plain' style='display:block;'>今日複習完成！</div>";
                document.getElementById('action-group').style.display = 'none';
                setAllButtonsDisabled(true);
            }
        }

        function enterDeepPractice() {
            alert(`準備進入句子 ID: ${sentences[currentIndex].id} 的深度抽換練習模式... (功能開發中)`);
        }
    </script>
</body>
</html>