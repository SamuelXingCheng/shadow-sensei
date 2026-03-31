<?php
// 載入資料庫連線
require_once 'db.php';

try {
    $stmt = $pdo->prepare("SELECT * FROM sentences WHERE lesson_id = 1 ORDER BY sort_order ASC");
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
    <title>Shadowing Training System - 專業特訓模組</title>
    <style>
        :root {
            --primary-color: #0052cc;
            --primary-hover: #0047b3;
            --secondary-color: #172b4d;
            --success-color: #00875a;
            --danger-color: #de350b;
            --bg-color: #f4f5f7;
            --card-bg: #ffffff;
            --text-main: #172b4d;
            --text-muted: #5e6c84;
            --border-color: #dfe1e6;
        }

        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background-color: var(--bg-color); 
            color: var(--text-main);
            max-width: 800px; 
            margin: 0 auto; 
            padding: 30px 20px; 
            line-height: 1.5;
        }

        .dashboard { 
            background: var(--card-bg); 
            padding: 24px; 
            border: 1px solid var(--border-color); 
            border-radius: 6px; 
            margin-bottom: 24px; 
            box-shadow: 0 1px 3px rgba(9, 30, 66, 0.05);
        }
        
        .dashboard h1 { margin: 0 0 16px 0; font-size: 1.5rem; font-weight: 600; }
        
        .options-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); 
            gap: 12px; 
            margin-bottom: 20px; 
            padding: 15px;
            background: var(--bg-color);
            border-radius: 4px;
        }
        
        .option-item { display: flex; align-items: center; font-size: 0.95rem; }
        .option-item input { margin-right: 8px; cursor: pointer; }
        .option-item.disabled { color: #a5adba; }

        .global-actions { display: flex; gap: 10px; }
        
        .btn {
            padding: 10px 20px; border-radius: 4px; font-size: 0.95rem; font-weight: 600; 
            cursor: pointer; border: none; transition: all 0.2s;
        }
        .btn-primary { background-color: var(--primary-color); color: white; }
        .btn-primary:hover { background-color: var(--primary-hover); }
        .btn-danger { background-color: var(--danger-color); color: white; display: none; }
        .btn-success { background-color: var(--success-color); color: white; display: none; }
        
        .list-container { display: flex; flex-direction: column; gap: 10px; }

        .card { 
            background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; 
            padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; 
            border-left: 4px solid transparent; transition: all 0.2s;
        }
        .card.active-row { border-left-color: var(--primary-color); background-color: #ebecf0; }

        .text-group { flex-grow: 1; padding-right: 15px; }
        .text-jp { font-size: 1.2rem; font-weight: 600; margin-bottom: 6px; letter-spacing: 0.05em; }
        .text-tw { font-size: 0.9rem; color: var(--text-muted); }
        
        ruby { ruby-position: over; margin-right: 0.1em; }
        rt { font-size: 0.6em; font-weight: 400; color: var(--primary-color); letter-spacing: 0; }

        .action-group { display: flex; gap: 8px; flex-shrink: 0; }
        .btn-sm { 
            padding: 6px 12px; font-size: 0.85rem; border: 1px solid var(--border-color); 
            background: white; color: var(--text-main); border-radius: 3px; cursor: pointer;
        }
        .btn-sm:hover:not(:disabled) { background: var(--bg-color); }
        .btn-sm:disabled { color: #a5adba; cursor: not-allowed; background: #fafbfc; }
        
        .btn-record.has-audio { border-color: var(--primary-color); color: var(--primary-color); font-weight: 600; }
        .btn-record.has-audio:hover { background: #e9f2ff; }
        .recording-active { color: var(--danger-color) !important; border-color: var(--danger-color) !important; }

        /* 手機版響應式設計：將按鈕移至左下角 */
        @media (max-width: 600px) {
            .card {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }
            .text-group {
                padding-right: 0;
            }
            .action-group {
                width: 100%;
                justify-content: flex-start;
            }
        }
    </style>
</head>
<body>

    <div class="dashboard">
        <h1>系統設定面板</h1>
        <div class="options-grid">
            <div class="option-item"><input type="checkbox" checked disabled> 全課朗讀 (預設)</div>
            <div class="option-item"><input type="checkbox" id="chk-sentence-rec"> 逐句錄音</div>
            <div class="option-item"><input type="checkbox" id="chk-full-rec"> 全課錄音</div>
            <div class="option-item"><input type="checkbox" id="chk-tw-audio"> 中文翻譯</div>
            <div class="option-item disabled"><input type="checkbox" disabled> 抽換單字</div>
        </div>
        <div class="global-actions">
            <button id="btn-start" class="btn btn-primary" onclick="startTraining()">開始特訓</button>
            <button id="btn-resume" class="btn btn-success" onclick="resumeTraining()">繼續下一句</button>
            <button id="btn-stop" class="btn btn-danger" onclick="stopTraining()">停止執行</button>
        </div>
    </div>

    <div class="list-container" id="lesson-container">
        <?php foreach ($sentences as $s): ?>
        <div class="card" id="card-<?= $s['id'] ?>">
            <div class="text-group">
                <div class="text-jp"><?= $s['jp_html'] ?></div>
                <div class="text-tw"><?= htmlspecialchars($s['tw_translation']) ?></div>
            </div>
            <div class="action-group">
                <button class="btn-sm" onclick="playSingleAudio('<?= addslashes($s['jp_plain']) ?>', 'ja-JP')">日文</button>
                <button class="btn-sm btn-record" id="btn-rec-<?= $s['id'] ?>" onclick="handleManualRecord(<?= $s['id'] ?>, this)">單句錄音</button>
                <button class="btn-sm" disabled>保留</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <script>
        let isTraining = false;
        let globalSentences = <?= json_encode($sentences) ?>;
        let userRecordings = {}; 
        let resumePromiseResolve = null;

        // 核心播放器：共用實體，解決 iOS Safari 連續播放被阻擋的問題
        const globalAudioPlayer = new Audio();

        document.getElementById('chk-sentence-rec').addEventListener('change', function() {
            if(this.checked) document.getElementById('chk-full-rec').checked = false;
        });
        document.getElementById('chk-full-rec').addEventListener('change', function() {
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
                    // 加入 onerror 與 catch，即使被瀏覽器阻擋也會強行繼續，不讓迴圈卡死
                    globalAudioPlayer.onerror = resolve; 
                    globalAudioPlayer.play().catch(e => {
                        console.warn("音訊播放受阻 (可能需手動互動):", e);
                        resolve(); 
                    });
                });
            } catch(e) {
                console.error("API 連線錯誤:", e);
            }
        }

        async function startTraining() {
            if (isTraining) return;
            isTraining = true;
            
            document.getElementById('btn-start').style.display = 'none';
            document.getElementById('btn-stop').style.display = 'inline-block';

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

                await playSingleAudio(s.jp_plain, 'ja-JP', 0.8);
                await wait(600);
                if (!isTraining) break;
                await playSingleAudio(s.jp_plain, 'ja-JP', 1.0);

                if (optSentenceRec || optFullRec) {
                    await handleRecording(s.id, recBtn, true);
                    if (!isTraining) break;
                }

                if (optTwAudio) {
                    await playSingleAudio(s.tw_translation, 'cmn-TW');
                }

                card.classList.remove('active-row');
                
                if (optSentenceRec && i < globalSentences.length - 1) {
                    await waitForResume();
                } else if (i < globalSentences.length - 1) {
                    await wait(1200); 
                }
            }
            stopTraining();
        }

        // 手動點擊單獨錄音的入口
        async function handleManualRecord(id, btnElement) {
            if (userRecordings[id]) {
                playUserRecord(id);
                return;
            }
            // 如果還沒錄音過，就啟動錄音程序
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
            btn.innerText = "播放中...";
            btn.disabled = true;
            
            const audio = new Audio(url);
            audio.onended = () => {
                btn.innerText = "播放錄音";
                btn.disabled = false;
            };
            audio.play().catch(e => {
                console.error("播放失敗:", e);
                btn.innerText = "播放錄音";
                btn.disabled = false;
            });
        }

        async function waitForResume() {
            document.getElementById('btn-stop').style.display = 'none';
            document.getElementById('btn-resume').style.display = 'inline-block';
            return new Promise(resolve => {
                resumePromiseResolve = resolve;
            });
        }

        function resumeTraining() {
            if (resumePromiseResolve) {
                resumePromiseResolve();
                resumePromiseResolve = null;
                document.getElementById('btn-resume').style.display = 'none';
                document.getElementById('btn-stop').style.display = 'inline-block';
            }
        }

        function stopTraining() {
            isTraining = false;
            if (resumePromiseResolve) resumePromiseResolve(); 
            
            document.getElementById('btn-start').style.display = 'inline-block';
            document.getElementById('btn-stop').style.display = 'none';
            document.getElementById('btn-resume').style.display = 'none';
            
            document.querySelectorAll('.card').forEach(c => c.classList.remove('active-row'));
        }
    </script>
</body>
</html>