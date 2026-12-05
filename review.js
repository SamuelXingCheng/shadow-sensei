// review.js

let timerInterval = null;
let secondsElapsed = 0;
let isTracking = false;
let hasAnswered = false; 

let todayPracticedCount = AppConfig.todayPracticedCount;
let todayLCount = AppConfig.todayLCount;
let todaySCount = AppConfig.todaySCount;
let todayOCount = AppConfig.todayOCount; // 新增
let todayFCount = AppConfig.todayFCount; // 新增

let todayNewCount = AppConfig.todayNewCount;
let todayRevCount = AppConfig.todayRevCount;
let currentStreak = AppConfig.currentStreak;
let totalAchievedDays = AppConfig.totalAchievedDays;
let todayAchieved = AppConfig.todayAchieved;
let totalTodayCombined = todayNewCount + todayRevCount;

let currentIndex = 0;
let cardState = 0; 
let currentDictationPassed = 1;

const globalAudioPlayer = new Audio();
// 播放中也算有在練（study_idle.js 只聽得到頁面上的 <audio>）
globalAudioPlayer.addEventListener('timeupdate', () => { if (window.StudyIdle) StudyIdle.mark(); });
let isRecording = false;
let mediaRecorder = null;
let audioChunks = [];
let userAudioUrl = null;

let practicedThisSessionTotal = [];

// 輸出模式：AI 換情境的題目（有就用，沒有用原句）、看到中文到看答案的秒數
const isOutput = () => AppConfig.currentMode === 'output';
function curItem(s = AppConfig.sentences[currentIndex]) {
    if (s && isOutput() && s.variant) return { jp_plain: s.variant.jp_plain, jp_html: s.variant.jp_html, tw_translation: s.variant.tw, focus: s.variant.focus, isVariant: true };
    return s;
}
let outT0 = 0, outSec = null, outSug = 0, outTick = null, outThr = 3.5;
// 幾秒內算流利：依答案長短調整（日文每字 0.15 秒、英文每字 0.4 秒，至少 2.5 秒）
function outputThreshold(text) {
    const t = String(text || '');
    const sec = AppConfig.currentLang === 'en'
        ? 1.5 + 0.4 * t.trim().split(/\s+/).filter(Boolean).length
        : 1.5 + 0.15 * t.replace(/[\s、。，,？！?!「」『』（）()…・〜~ー]/g, '').length;
    return Math.round(Math.max(2.5, Math.min(12, sec)) * 10) / 10;
}
function startOutputClock() {
    clearInterval(outTick);
    outT0 = performance.now(); outSec = null; outSug = 0;
    outThr = outputThreshold(curItem().jp_plain);
    const el = document.getElementById('out-timer');
    if (!el) return;
    el.style.display = 'block'; el.classList.remove('slow'); el.innerText = '0.0';
    outTick = setInterval(() => {
        const sec = (performance.now() - outT0) / 1000;
        el.innerText = sec.toFixed(1);
        el.classList.toggle('slow', sec > outThr);
        if (sec > 60) clearInterval(outTick);
    }, 100);
}
function stopOutputClock() {
    clearInterval(outTick);
    if (!outT0) return;
    outSec = Math.min(60, Math.round((performance.now() - outT0) / 100) / 10);
    outSug = outSec <= outThr ? 3 : 2;
    const el = document.getElementById('out-timer');
    if (el) el.innerHTML = `${outSec.toFixed(1)} 秒<small>這句 ${outThr} 秒內算流利。說對的話記為「${outSug === 3 ? '流利' : '勉強'}」</small>`;
}
// 輸出模式只有三個按鈕：說錯（排到這輪最後再考）、說對（依秒數記流利或勉強）、太簡單（記錄後封存）
function setupOutputPanel() {
    const panel = document.getElementById('srs-panel');
    if (!panel || !isOutput()) return;
    panel.classList.add('out-mode');
    panel.innerHTML = `
        <button class="srs-btn btn-again" onclick="outputRate('wrong')" title="說錯或想不出來，這一輪最後再考一次">說錯<small>按 1</small></button>
        <button class="srs-btn btn-good" onclick="outputRate('ok')" title="依秒數自動記為流利或勉強">說對<small>Enter</small></button>
        <button class="srs-btn btn-easy" onclick="outputRate('easy')" title="記為太簡單，並在輸出模式封存這句">太簡單，封存<small>按 3</small></button>`;
    const link = document.querySelector('.btn-archive');
    if (link) link.style.display = 'none';
}
function outputRate(kind) {
    if (cardState === 0) { cardState = 1; stopOutputClock(); updateUIState(); return; } // 還沒看答案就按：先翻面
    if (kind === 'wrong') return submitRating(1);
    if (kind === 'ok') {
        // 說對但 AI 說可以更自然：照秒數評分，AI 找到的問題和單字一樣記進弱點
        const j = ojLast && ojLast.sid === AppConfig.sentences[currentIndex].id ? ojLast : null;
        return finalizeRating(outSec !== null && outSec > outThr ? 2 : 3, j ? j.reasons : [], j ? j.words : []);
    }
    const s = AppConfig.sentences[currentIndex];
    finalizeRating(4, [], []);
    postArchive('archive', s.id).then(res => {
        if (res.success) { lastArchivedId = s.id; bumpArchived(1); showArchiveToast('已在輸出模式封存，之後不會再出現', true); }
    }).catch(() => {});
}
// 我的說法不一樣：打字或錄音，請 AI 判斷（評分照樣用看答案時的秒數）
let ojRecorder = null, ojChunks = [], ojLast = null, ojThink = null; // ojLast：這張卡 AI 判斷的結果（卡在哪、哪些單字），評分時一起記進弱點
const OJ_REASON_NAMES = { vocab: '單字', grammar: '文法', recall: '組句' };
function resetJudge() {
    ojLast = null;
    const t = document.getElementById('oj-text'), r = document.getElementById('oj-result');
    if (t) t.value = '';
    if (r) r.innerHTML = '';
    if (ojRecorder && ojRecorder.state === 'recording') { ojRecorder.onstop = null; ojRecorder.stop(); }
    const b = document.getElementById('oj-rec');
    if (b) { b.innerText = '錄音判斷'; b.classList.remove('recording'); }
}
async function sendJudge(fd) {
    const s = AppConfig.sentences[currentIndex], c = curItem(s), box = document.getElementById('oj-result');
    fd.append('action', 'judge'); fd.append('target', c.jp_plain); fd.append('tw', c.tw_translation || '');
    box.innerHTML = '<span class="m">AI 判斷中…</span>';
    try {
        const j = await (await fetch('output_variants.php', { method: 'POST', body: fd })).json();
        if (!j.success) throw new Error(j.error || '判斷失敗');
        if (AppConfig.sentences[currentIndex] !== s) return;
        const label = { correct: '這樣說可以', ok: '意思對，但可以更自然', wrong: '這樣說不對' }[j.verdict];
        const esc = x => String(x || '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
        box.innerHTML = `<div><span class="v ${j.verdict}">${label}</span></div>
            <div><span class="m">你說的：</span>${esc(j.heard)}</div>
            ${j.fixed && j.fixed !== j.heard ? `<div><span class="m">改成：</span>${esc(j.fixed)}</div>` : ''}
            <div class="m">${esc(j.explain)}</div>`;
        ojLast = { sid: s.id, verdict: j.verdict, reasons: j.reasons || [], words: j.weak_words || [] };
        if (ojLast.reasons.length || ojLast.words.length) {
            box.insertAdjacentHTML('beforeend', `<div class="m">評分時會記進弱點分析：${ojLast.reasons.map(r => OJ_REASON_NAMES[r] || r).join('、')}${ojLast.words.length ? '（' + esc(ojLast.words.join('、')) + '）' : ''}</div>`);
        }
        box.insertAdjacentHTML('beforeend', j.verdict === 'wrong'
            ? '<div class="tip">請按「說錯」（按 1）：這句會排到這一輪最後再考一次。</div>'
            : `<div class="tip">請按「說對」（Enter）：依秒數記為「${outSec !== null && outSec > outThr ? '勉強' : '流利'}」。</div>`);
        markSuggestion(j.verdict === 'wrong' ? 1 : 2);
        const ti = document.getElementById('oj-text'); if (ti) ti.blur(); // 判斷完 Enter／1 直接評分
    } catch (e) { box.innerHTML = `<span class="v wrong">${e.message}</span>`; }
}
// 還沒看答案就送判斷：先停表（秒數算到開口或開始打字為止）再翻面
function ojFlipIfFront() {
    if (cardState !== 0) return;
    if (!isTracking) startTimer();
    if (outSec === null) stopOutputClock();
    cardState = 1; playAudio(1.0); updateUIState();
}
function ojTyping() { if (isOutput() && cardState === 0 && outSec === null) { if (!isTracking) startTimer(); stopOutputClock(); } }
function judgeOutput() {
    const t = document.getElementById('oj-text').value.trim();
    if (!t) { document.getElementById('oj-text').focus(); return; }
    ojFlipIfFront();
    const fd = new FormData(); fd.append('said', t); sendJudge(fd);
}
async function judgeRecord() {
    const btn = document.getElementById('oj-rec');
    if (ojRecorder && ojRecorder.state === 'recording') { ojRecorder.stop(); return; }
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        ojChunks = []; ojRecorder = new MediaRecorder(stream);
        ojRecorder.ondataavailable = e => { if (e.data.size > 0) ojChunks.push(e.data); };
        ojRecorder.onstop = () => {
            stream.getTracks().forEach(t => t.stop());
            btn.innerText = '錄音判斷'; btn.classList.remove('recording');
            ojFlipIfFront();
            if (ojThink !== null && outSec !== null) {
                const el = document.getElementById('out-timer');
                const talk = Math.max(0, Math.round((outSec - ojThink) * 10) / 10);
                if (el) el.innerHTML = `${outSec.toFixed(1)} 秒<small>開口前想了 ${ojThink.toFixed(1)} 秒，講了 ${talk.toFixed(1)} 秒。這句 ${outThr} 秒內算流利，說對的話記為「${outSug === 3 ? '流利' : '勉強'}」</small>`;
                ojThink = null;
            }
            const mime = ojRecorder.mimeType || 'audio/webm';
            const fd = new FormData();
            fd.append('audio', new Blob(ojChunks, { type: mime }), 'said');
            fd.append('audio_mime', mime);
            sendJudge(fd);
        };
        // 秒數照常繼續算到說完（跟不錄音時一樣算「想＋講」），另外記下開口前想了幾秒
        ojThink = null;
        if (isOutput() && cardState === 0 && outSec === null) { if (!isTracking) startTimer(); ojThink = Math.round((performance.now() - outT0) / 100) / 10; }
        ojRecorder.start(); btn.innerText = '說完按這裡'; btn.classList.add('recording');
    } catch (e) { alert('麥克風存取失敗。'); }
}
function markSuggestion(score) {
    document.querySelectorAll('#srs-panel .srs-btn').forEach((b, i) => b.classList.toggle('sug', i + 1 === score));
}
// 背景請 AI 幫還沒有新題的句子出題，出好了套到後面還沒出現的卡片
function prefetchOutputVariants() {
    if (!isOutput() || !AppConfig.outputVariants) return;
    const ids = AppConfig.sentences.filter(s => !s.variant).map(s => s.id);
    if (!ids.length) return;
    const fd = new FormData();
    fd.append('action', 'prepare');
    fd.append('ids', [...new Set(ids)].join(','));
    fetch('output_variants.php', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
        if (!j.success) { console.warn(j.error); return; }
        AppConfig.sentences.forEach((s, i) => {
            if (s.variant || !j.variants[s.id]) return;
            if (i > currentIndex) s.variant = j.variants[s.id];
        });
    }).catch(e => console.warn(e));
}

// DOM 元素快取
const displayEl = document.getElementById('timerDisplay');
const btnStartTimer = document.getElementById('btnStartTimer');
const btnPauseTimer = document.getElementById('btnPauseTimer');
const btnStopTimer = document.getElementById('btnStopTimer');
const btnDiscardTimer = document.getElementById('btnDiscardTimer');
const statusDot = document.getElementById('statusDot');
const inlineTimerEl = document.getElementById('inlineTimer');

// 格式化時間
function formatTime(totalSeconds) {
    const h = String(Math.floor(totalSeconds / 3600)).padStart(2, '0');
    const m = String(Math.floor((totalSeconds % 3600) / 60)).padStart(2, '0');
    const s = String(totalSeconds % 60).padStart(2, '0');
    return `${h}:${m}:${s}`;
}

// 計時器功能
function startTimer() {
    if (isTracking) return;
    isTracking = true;
    btnStartTimer.style.display = 'none';
    btnPauseTimer.style.display = 'block';
    btnStopTimer.style.display = 'block';
    btnDiscardTimer.style.display = 'block';
    statusDot.classList.add('active');

    timerInterval = setInterval(() => {
        // 90 秒沒操作（也沒在播音檔）就不累加，見 study_idle.js
        if (window.StudyIdle && StudyIdle.isIdle()) {
            displayEl.innerText = formatTime(secondsElapsed) + ' 閒置';
            statusDot.classList.remove('active');
            return;
        }
        statusDot.classList.add('active');
        secondsElapsed++;
        displayEl.innerText = formatTime(secondsElapsed);
    }, 1000);
}

function pauseTimer() {
    if (!isTracking) return;
    clearInterval(timerInterval);
    isTracking = false;
    btnStartTimer.innerText = '繼續';
    btnStartTimer.style.display = 'block';
    btnPauseTimer.style.display = 'none';
    statusDot.classList.remove('active');
}

function discardTimer() {
    if (confirm('確定要放棄這段時間的紀錄嗎？時間將歸零且不會寫入資料庫。')) {
        clearInterval(timerInterval);
        isTracking = false;
        hasAnswered = false;
        secondsElapsed = 0;
        displayEl.innerText = formatTime(0);
        btnStartTimer.innerText = '開始';
        btnStartTimer.style.display = 'block';
        btnPauseTimer.style.display = 'none';
        btnStopTimer.style.display = 'none';
        btnDiscardTimer.style.display = 'none';
        statusDot.classList.remove('active');
    }
}

function stopAndSaveTimer(isAsync = true) {
    if (!isTracking && secondsElapsed === 0) return; 
    
    clearInterval(timerInterval);
    isTracking = false;
    const finalSeconds = secondsElapsed;
    
    secondsElapsed = 0;
    displayEl.innerText = formatTime(0);
    btnStartTimer.innerText = '開始';
    btnStartTimer.style.display = 'block';
    btnPauseTimer.style.display = 'none';
    btnStopTimer.style.display = 'none';
    btnDiscardTimer.style.display = 'none';
    statusDot.classList.remove('active');

    if (finalSeconds < 5) return;

    const formData = new FormData();
    formData.append('action', 'save_time');
    formData.append('target_lang', AppConfig.currentLang);
    formData.append('study_mode', AppConfig.currentMode);
    formData.append('duration_sec', finalSeconds);

    if (isAsync) {
        fetch('review.php', { method: 'POST', body: formData })
            .then(() => { window.location.reload(); });
    } else {
        navigator.sendBeacon('review.php', formData);
    }
}

// 頁面可見性處理
document.addEventListener("visibilitychange", function() {
    if (document.hidden && (isTracking || secondsElapsed > 0)) stopAndSaveTimer(false);
});

window.addEventListener("beforeunload", function() {
    if (isTracking || secondsElapsed > 0) stopAndSaveTimer(false);
});

// 🚀 跳過本題功能
function skipCard(e) {
    if (e) e.stopPropagation();
    if(!isTracking) startTimer();
    
    globalAudioPlayer.pause();
    
    currentIndex++;
    if (currentIndex < AppConfig.sentences.length) {
        loadCard(currentIndex);
    } else {
        document.getElementById('card-area').style.display = 'none';
        document.getElementById('srs-panel').style.display = 'none';
        document.getElementById('dictation-toggle-panel').style.display = 'none';
        document.getElementById('skip-panel').style.display = 'none';
        document.getElementById('end-screen').style.display = 'flex';
        if(isTracking) stopAndSaveTimer(true);
    }
}


// 🗄️ 封存句子：太簡單的句子封存後不再出現在練習中 (可到「句子管理」取消封存)
let lastArchivedId = null;
const ARCHIVE_MODE_NAMES = { listening: '聽力', speaking: '口說', output: '輸出', fsi: 'FSI' };
let archiveToastTimer = null;

function showArchiveToast(text, showUndo) {
    const toast = document.getElementById('archive-toast');
    if (!toast) return;
    document.getElementById('archive-toast-text').innerText = text;
    document.getElementById('archive-undo-btn').style.display = showUndo ? '' : 'none';
    toast.style.display = 'flex';
    clearTimeout(archiveToastTimer);
    archiveToastTimer = setTimeout(() => { toast.style.display = 'none'; }, showUndo ? 6000 : 3000);
}

function postArchive(action, sentenceId) {
    const formData = new FormData();
    formData.append('action', action);
    formData.append('sentence_id', sentenceId);
    formData.append('mode', AppConfig.currentMode);
    return fetch('archive_api.php', { method: 'POST', body: formData }).then(r => r.json());
}

function bumpArchived(d) {
    const el = document.getElementById('lesson-archived');
    if (el) el.innerText = Math.max(0, (parseInt(el.innerText, 10) || 0) + d);
}

function archiveCard(e) {
    if (e) e.stopPropagation();
    const s = AppConfig.sentences[currentIndex];
    if (!s) return;

    postArchive('archive', s.id).then(res => {
        if (res.success) {
            lastArchivedId = s.id;
            bumpArchived(1);
            showArchiveToast(`已在${ARCHIVE_MODE_NAMES[AppConfig.currentMode] || ''}模式封存，之後不會再出現`, true);
        } else {
            showArchiveToast('封存失敗：' + (res.error || '未知錯誤'), false);
        }
    }).catch(err => {
        console.error(err);
        showArchiveToast('封存失敗，請檢查網路連線', false);
    });

    // 還沒評分過的卡片，從本課進度的分母與剩餘數中扣掉
    if (!practicedThisSessionTotal.includes(s.id)) {
        AppConfig.lessonTotal = Math.max(0, AppConfig.lessonTotal - 1);
        if (s.ease_factor === null) {
            AppConfig.lessonNewLeft = Math.max(0, AppConfig.lessonNewLeft - 1);
            const newEl = document.getElementById('lesson-new-left');
            if (newEl) newEl.innerText = AppConfig.lessonNewLeft;
        } else {
            AppConfig.lessonDueLeft = Math.max(0, AppConfig.lessonDueLeft - 1);
            const dueEl = document.getElementById('lesson-due-left');
            if (dueEl) dueEl.innerText = AppConfig.lessonDueLeft;
        }
        const progText = document.getElementById('lesson-progress-text');
        if (progText) progText.innerText = `${AppConfig.lessonReviewed} / ${AppConfig.lessonTotal}`;
        const progBar = document.getElementById('lesson-progress-bar');
        if (progBar) progBar.style.width = `${AppConfig.lessonTotal > 0 ? (AppConfig.lessonReviewed / AppConfig.lessonTotal * 100).toFixed(1) : 0}%`;
    }

    // 直接換下一題 (與「跳過」相同，不計入練習紀錄)
    skipCard(null);
}

function undoArchive() {
    if (!lastArchivedId) return;
    const id = lastArchivedId;
    lastArchivedId = null;
    postArchive('unarchive', id).then(res => {
        if (res.success) bumpArchived(-1);
        showArchiveToast(res.success ? '已取消封存，下一組練習會再出現' : '復原失敗：' + (res.error || '未知錯誤'), false);
    }).catch(() => showArchiveToast('復原失敗，請檢查網路連線', false));
}


function clearDictation(e) {
    e.stopPropagation();
    if(!isTracking) startTimer();
    const dictBox = document.getElementById('dictation-box');
    dictBox.value = '';
    dictBox.focus();
}

window.onload = () => {
    if (AppConfig.sentences.length > 0) {
        setupOutputPanel();
        loadCard(currentIndex);
        prefetchOutputVariants();
    } else {
        document.getElementById('card-area').style.display = 'none';
        document.getElementById('srs-panel').style.display = 'none';
        document.getElementById('dictation-toggle-panel').style.display = 'none';
        document.getElementById('skip-panel').style.display = 'none';
        document.getElementById('end-screen').style.display = 'flex';
        let msg = '目前指定的範圍內，沒有需要複習或新學的卡片了。';
        if (AppConfig.currentMode === 'speaking') {
            msg = '口說模式需先在「聽力模式」完成學習後才會解鎖。若目前無卡片，請切換至聽力模式進行訓練。';
        }
        document.getElementById('end-screen').innerHTML = `
            <h2 style="margin: 0; color: var(--text-main);">太棒了！</h2>
            <p style="color: var(--text-muted); padding: 0 20px;">${msg}</p>
        `;
    }
};

function setupChunks(text) {
    let chunks = [];
    if (AppConfig.currentLang === 'en') {
        let rawChunks = text.split(/(?<=[.,?!;:]\s*)/g).map(c => c.trim()).filter(c => c.length > 0);
        rawChunks.forEach(rawChunk => {
            let wordCount = rawChunk.split(/\s+/).length;
            if (wordCount > 4) {
                let subChunks = rawChunk.split(/(?=\b(?:and|but|or|because|so|that|which|who|where|when|if|although|while|to|for|with|in|on|at|about|as)\b)/ig);
                let currentStr = "";
                for (let i = 0; i < subChunks.length; i++) {
                    let piece = subChunks[i].trim();
                    currentStr += (currentStr.length > 0 ? " " : "") + piece;
                    let currentWordCount = currentStr.trim().split(/\s+/).length;
                    if (i === subChunks.length - 1 || currentWordCount >= 3) {
                        chunks.push(currentStr.trim());
                        currentStr = "";
                    }
                }
            } else {
                chunks.push(rawChunk);
            }
        });
    } else {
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

    const container = document.getElementById('segment-container');
    container.innerHTML = '';
    if (chunks.length > 1) {
        chunks.forEach((chunk, idx) => {
            const btn = document.createElement('button');
            btn.className = 'btn-segment';
            btn.innerText = `段落 ${idx + 1}`;
            btn.title = chunk; 
            btn.onclick = (e) => { 
                e.stopPropagation(); 
                if(!isTracking) startTimer();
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
    cardState = 0;
    setDictationState(1); 
    resetRecordState();
    
    const dictBox = document.getElementById('dictation-box');
    if(dictBox) {
        dictBox.value = '';
        dictBox.readOnly = false; // 🚀 新增這行：確實解除鎖定
    }

    setupChunks(curItem(AppConfig.sentences[index]).jp_plain);
    markSuggestion(0);
    const outTimer = document.getElementById('out-timer');
    if (outTimer) outTimer.style.display = 'none';
    resetJudge();
    if (isOutput()) startOutputClock();
    updateUIState();
    
    // 輸出與 FSI 模式第一階段「絕對靜音」，逼迫大腦檢索
    if (AppConfig.currentMode !== 'output' && AppConfig.currentMode !== 'fsi') {
        playAudio(1.0);
    }

    if(index === 0 && !isTracking) {
        if (inlineTimerEl) {
            inlineTimerEl.style.transform = 'scale(1.05)';
            inlineTimerEl.style.borderColor = 'var(--primary-color)';
            setTimeout(() => {
                inlineTimerEl.style.transform = 'scale(1)';
                inlineTimerEl.style.borderColor = 'var(--border-color)';
            }, 1000);
        }
    }
}

function advanceCardState(e) {
    if(!isTracking) startTimer();

    if (e.target.closest('.tool-bar') || e.target.closest('.segment-container') || e.target.closest('#dictation-wrapper') || e.target.closest('.inline-timer') || e.target.closest('.srs-panel') || e.target.closest('.dictation-toggle-panel') || e.target.closest('.skip-panel')) return;

    if (AppConfig.currentMode === 'speaking' || AppConfig.currentMode === 'listening') {
        if (cardState === 0) cardState = 1; 
    } else if (AppConfig.currentMode === 'output' || AppConfig.currentMode === 'fsi') {
        // 🚀 輸出與 FSI 模式：翻面看解答時才播放聲音
        if (cardState === 0) {
            cardState = 1;
            if (isOutput()) stopOutputClock();
            playAudio(1.0);
        }
    }
    updateUIState();
}

function setDictationState(passed) {
    currentDictationPassed = passed;
    const btnPass = document.getElementById('btn-dict-pass');
    const btnFail = document.getElementById('btn-dict-fail');
    
    if (passed === 1) {
        btnPass.classList.add('active', 'pass');
        btnFail.classList.remove('active', 'fail');
    } else {
        btnPass.classList.remove('active', 'pass');
        btnFail.classList.add('active', 'fail');
    }
}

function updateGoalProgressUI() {
    const newUI = Math.min(5, todayNewCount);
    const revUI = Math.min(15, todayRevCount);
    
    const textNew = document.getElementById('goal-new-text');
    const barNew = document.getElementById('goal-new-bar');
    textNew.innerText = `${newUI} / 5 ${todayNewCount >= 5 ? ' [已達標]' : ''}`;
    textNew.style.color = todayNewCount >= 5 ? 'var(--success-color)' : 'var(--text-main)';
    barNew.style.width = `${(newUI/5)*100}%`;
    barNew.style.background = todayNewCount >= 5 ? 'var(--success-color)' : 'var(--primary-color)';

    const textRev = document.getElementById('goal-rev-text');
    const barRev = document.getElementById('goal-rev-bar');
    textRev.innerText = `${revUI} / 15 ${todayRevCount >= 15 ? ' [已達標]' : ''}`;
    textRev.style.color = todayRevCount >= 15 ? 'var(--success-color)' : 'var(--text-main)';
    barRev.style.width = `${(revUI/15)*100}%`;
    barRev.style.background = todayRevCount >= 15 ? 'var(--success-color)' : 'var(--primary-color)';
}

function updateUIState() {
    const s = AppConfig.sentences[currentIndex];
    const uiPlain = document.getElementById('ui-jp-plain');
    const uiHtml = document.getElementById('ui-jp-html');
    const uiTw = document.getElementById('ui-tw');
    const dictWrapper = document.getElementById('dictation-wrapper');
    const inst = document.getElementById('instruction-text');
    const segmentContainer = document.getElementById('segment-container'); 
    const srsPanel = document.getElementById('srs-panel');
    const dictTogglePanel = document.getElementById('dictation-toggle-panel');
    const historyBadge = document.getElementById('historical-status');
    
    // 🚀 計算並顯示上次複習時間差
    let timeText = "";
    if (s.last_reviewed_at) {
        const lastRev = new Date(s.last_reviewed_at.replace(/-/g, '/'));
        const now = new Date();
        const diffMs = now - lastRev;
        
        if (diffMs > 0) {
            const diffMins = Math.floor(diffMs / 60000);
            if (diffMins < 60) {
                timeText = `${diffMins}分鐘前`;
            } else if (diffMins < 1440) {
                const diffHours = (diffMins / 60).toFixed(1);
                timeText = `${diffHours}小時前`;
            } else {
                const diffDays = Math.floor(diffMins / 1440);
                timeText = `${diffDays}天前`;
            }
        } else {
            timeText = "剛剛";
        }
    }
    
    let historyText = "新卡片";
    if (s.ease_factor !== null) {
        const ease = parseFloat(s.ease_factor).toFixed(1);
        let diffStatus = "練習中";
        if (ease < 2.0) diffStatus = "困難";
        else if (ease > 2.6) diffStatus = "熟練";

        if (AppConfig.currentMode === 'listening') {
            const dictStatus = (s.dictation_passed == 1 || s.dictation_passed == "1") ? "通過" : "失敗";
            historyText = `記憶: ${diffStatus} (${ease}) | 聽寫: ${dictStatus} | ${timeText}練過`;
        } else {
            historyText = `記憶: ${diffStatus} (${ease}) | ${timeText}練過`;
        }
    }
    if (s._relearnCount) historyText = `剛才答錯，再考一次 | ${historyText}`;
    historyBadge.innerText = historyText;

    uiPlain.style.display = 'none'; uiHtml.style.display = 'none'; uiTw.style.display = 'none'; 
    dictWrapper.style.display = 'none';

    if (segmentContainer.hasChildNodes()) {
        segmentContainer.style.display = 'flex';
    } else {
        segmentContainer.style.display = 'none';
    }

    srsPanel.style.display = 'flex';

    if (AppConfig.currentMode === 'speaking') {
        dictTogglePanel.style.display = 'none';

        if (cardState === 0) {
            inst.innerText = `【盲說階段】請聽音跟讀 (點擊畫面顯示解析)`;
        } else {
            // 🚀 修正：只要點擊後 (cardState 變成 1)，就直接顯示所有資訊
            inst.innerText = "【核對與評分】請依據您的順暢度進行評估";
            
            // 加入語言判定，避免英文模式下找不到 html 而留白
            if (AppConfig.currentLang === 'ja' && s.jp_html) {
                uiHtml.innerHTML = s.jp_html; 
                uiHtml.style.display = 'block'; 
            } else {
                uiPlain.innerText = s.jp_plain;
                uiPlain.style.display = 'block';
            }
            
            uiTw.innerText = s.tw_translation;
            uiTw.style.display = 'block'; 
        }
    } else if (AppConfig.currentMode === 'listening') {
        dictTogglePanel.style.display = 'flex';

        if (cardState === 0) {
            inst.innerText = "【聽寫階段】請聽音並輸入內容 (點擊空白處看解答)";
            dictWrapper.style.display = 'block';
            document.getElementById('dictation-box').readOnly = false;
        } else if (cardState === 1) {
            inst.innerText = "【核對與評分】請核對聽寫結果並評估難度";
            uiHtml.innerHTML = s.jp_html; 
            uiTw.innerText = s.tw_translation;
            dictWrapper.style.display = 'block'; 
            document.getElementById('dictation-box').readOnly = true; 
            uiHtml.style.display = 'block'; 
            uiTw.style.display = 'block'; 
        }
    } else if (AppConfig.currentMode === 'output') {
        dictTogglePanel.style.display = 'none';
        const c = curItem(s);
        const orig = document.getElementById('out-orig');
        if (orig) orig.style.display = 'none';
        // 錄音判斷一開始就顯示：可以先說（或打）再看答案
        { const judge = document.getElementById('out-judge'); if (judge) judge.style.display = 'block'; }

        if (cardState === 0) {
            // 階段一：純中文極限檢索（有 AI 換情境的題目就用新題）
            inst.innerText = c.isVariant
                ? `【換情境】用練過的句型，看中文馬上說出${AppConfig.currentLang === 'en' ? '英文' : '日文'}（空白鍵或點擊看解答）`
                : `【中翻${AppConfig.currentLang === 'en' ? '英' : '日'}】看中文，馬上說出來（空白鍵或點擊看解答）`;
            uiTw.innerText = c.tw_translation;
            uiTw.style.display = 'block'; 
            // 絕對隱藏日文
            uiHtml.style.display = 'none';
            uiPlain.style.display = 'none';
        } else if (cardState === 1) {
            // 階段二：正解確認與跟讀
            inst.innerText = "【核對】說對按 Enter，說錯按 1；流利或勉強依秒數自動判斷";
            uiTw.innerText = c.tw_translation;
            uiTw.style.display = 'block'; 
            
            if (AppConfig.currentLang === 'ja' && c.jp_html) {
                uiHtml.innerHTML = c.jp_html; 
                uiHtml.style.display = 'block'; 
            } else {
                uiPlain.innerText = c.jp_plain;
                uiPlain.style.display = 'block';
            }
            const judge = document.getElementById('out-judge');
            if (judge) judge.style.display = 'block';
            if (orig && c.isVariant) {
                orig.innerText = (c.focus ? `練習：${c.focus}　` : '') + `原句：${s.jp_plain}`;
                orig.style.display = 'block';
            }
        }
    } else if (AppConfig.currentMode === 'fsi') {
        dictTogglePanel.style.display = 'none';

        if (cardState === 0) {
            // 第 1 階段：極限施壓 (無聲、無中文、2秒視覺倒數)
            inst.innerText = "【FSI 極限變形】請在 2 秒內大聲說出變形後的句子！(點擊看解答)";
            inst.style.color = "var(--danger-color)";
            
            // 動態產生 FSI 戰鬥面板與 CSS 倒數計時條 (深色模式適配版)
            uiHtml.innerHTML = `
                <div style="background: var(--card-bg); border: 2px solid var(--danger-color); padding: 24px; border-radius: 8px; margin-bottom: 20px; position: relative; overflow: hidden; box-shadow: 0 4px 12px rgba(222, 53, 11, 0.15);">
                    <div id="fsi-timer-bar" style="position: absolute; top: 0; left: 0; height: 6px; background: var(--danger-color); width: 100%; transition: width 2s linear;"></div>
                    
                    <div style="font-size: 0.95rem; color: var(--text-muted); font-weight: 600; margin-bottom: 8px; margin-top: 8px;">母句 (Base Sentence)：</div>
                    <div style="font-size: 1.3rem; font-weight: 500; color: var(--text-main); margin-bottom: 20px;">${s.base_sentence || '(無母句資料)'}</div>
                    
                    <div style="font-size: 0.95rem; color: var(--danger-color); font-weight: 700; margin-bottom: 8px;">轉換提示 (Cue)：</div>
                    <div style="font-size: 1.8rem; font-weight: 800; color: var(--danger-color);">${s.drill_cue || '(無提示詞)'}</div>
                </div>
            `;
            uiHtml.style.display = 'block';
            uiTw.style.display = 'none';
            uiPlain.style.display = 'none';

            // 觸發 CSS 動畫 (使用 setTimeout 確保 DOM 已經渲染完畢)
            setTimeout(() => {
                const timerBar = document.getElementById('fsi-timer-bar');
                if (timerBar) timerBar.style.width = '0%';
            }, 50);

        } else if (cardState === 1) {
            // 第 2 階段：看解答、聽原音跟讀、嚴格評分
            inst.innerText = "【核對與評分】請聽原音跟讀，並誠實評估變形速度與準確度";
            inst.style.color = "var(--text-muted)"; // 恢復預設顏色

            // 顯示正解與拼音
            if (AppConfig.currentLang === 'ja' && s.jp_html) {
                uiHtml.innerHTML = `<div style="font-size: 0.9rem; color: var(--success-color); font-weight: 700; margin-bottom: 8px;">[ 目標正解 Target Sentence ]</div>` + s.jp_html; 
                uiHtml.style.display = 'block'; 
            } else {
                uiPlain.innerHTML = `<div style="font-size: 0.9rem; color: var(--success-color); font-weight: 700; margin-bottom: 8px;">[ 目標正解 Target Sentence ]</div>` + s.jp_plain;
                uiPlain.style.display = 'block';
            }
            
            // 顯示中文翻譯作為輔助確認
            uiTw.innerText = s.tw_translation;
            uiTw.style.display = 'block'; 
        }
    }
    
    setTimeout(() => {
        if (cardState === 0) {
            // 新卡片載入時：瞬間置底（behavior: 'auto'）。
            // 這樣既能保持在最底部，又不會因為平滑動畫干擾 Safari 的輸入框定位計算。
            window.scrollTo({ top: document.body.scrollHeight, behavior: 'auto' }); 
        } else {
            // 看答案、評分階段：維持原本的平滑置底（behavior: 'smooth'），視覺體驗比較好。
            window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
        }
    }, 50);
}

async function playAudio(speed = 1.0, customText = null) {
    if(!isTracking) startTimer();
    const textToPlay = customText || curItem().jp_plain;
    const formData = new FormData();
    formData.append('text', textToPlay);
    formData.append('lang', AppConfig.ttsLangCode);
    formData.append('html', curItem().jp_html || '');
    try {
        const res = await fetch('api.php', { method: 'POST', body: formData });
        const data = await res.json();
        globalAudioPlayer.src = data.audioUrl;
        globalAudioPlayer.playbackRate = speed;
        globalAudioPlayer.play().catch(e => console.log(e));
    } catch (err) { console.error("語音載入失敗", err); }
}

// 語音念錯時當場改讀音：改這一句的假名（可選擇存進讀音字典），存好馬上用新讀音重聽
function openPronFixHere() {
    const s = AppConfig.sentences[currentIndex], c = curItem();
    if (!s || !c || typeof openPronFix !== 'function') return;
    const oldHtml = c.jp_html || '';
    openPronFix({
        text: c.jp_plain, html: oldHtml,
        sentenceId: c.isVariant ? 0 : s.id,
        variantId: c.isVariant ? s.variant.id : 0,
        onSaved: h => {
            // 同一句在這輪可能出現不只一次（重考），一起更新
            AppConfig.sentences.forEach(x => {
                if (c.isVariant) { if (x.variant && x.variant.id === s.variant.id) x.variant.jp_html = h; }
                else if (x.id === s.id) x.jp_html = h;
            });
            const ui = document.getElementById('ui-jp-html');
            if (ui && oldHtml) {
                const tmp = document.createElement('div'); tmp.innerHTML = oldHtml;
                if (ui.innerHTML.includes(tmp.innerHTML)) ui.innerHTML = ui.innerHTML.replace(tmp.innerHTML, h);
            }
        },
        replay: () => playAudio(1.0)
    });
}

async function toggleRecord() {
    if(!isTracking) startTimer();
    const btn = document.getElementById('btn-record');
    if (userAudioUrl && !isRecording) {
        const originalText = btn.innerText; btn.innerText = "播放中...";
        const audio = new Audio(userAudioUrl);
        audio.onended = () => { btn.innerText = "播放錄音"; }; audio.play(); return;
    }
    if (isRecording) {
        mediaRecorder.stop(); isRecording = false; btn.classList.remove('recording'); return;
    }
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        audioChunks = []; mediaRecorder = new MediaRecorder(stream);
        mediaRecorder.ondataavailable = e => { if (e.data.size > 0) audioChunks.push(e.data); };
        mediaRecorder.onstop = () => {
            const blob = new Blob(audioChunks, { type: 'audio/webm' });
            if (userAudioUrl) URL.revokeObjectURL(userAudioUrl);
            userAudioUrl = URL.createObjectURL(blob);
            btn.innerText = "播放錄音"; stream.getTracks().forEach(t => t.stop());
        };
        mediaRecorder.start(); isRecording = true; btn.innerText = "結束錄音"; btn.classList.add('recording');
    } catch (e) { alert("麥克風存取失敗。"); }
}

function resetRecordState() {
    const btn = document.getElementById('btn-record');
    if (isRecording && mediaRecorder) mediaRecorder.stop();
    isRecording = false;
    if (userAudioUrl) URL.revokeObjectURL(userAudioUrl);
    userAudioUrl = null;
    btn.innerText = "開始錄音"; btn.classList.remove('recording');
}

// 評分「困難」「勉強」時，先問卡在哪 (單字、聽力、跟讀、想不出來、文法)，再送出
let pendingScore = null;
const MAX_RELEARN = 2; // 同一輪最多重考幾次

function submitRating(score) {
    if (!isTracking) startTimer();
    if (score <= 2) {
        openReasonSheet(score);
        return;
    }
    finalizeRating(score, [], []);
}

function openReasonSheet(score) {
    pendingScore = score;
    globalAudioPlayer.pause();
    const dictBox = document.getElementById('dictation-box');
    if (dictBox) dictBox.blur();

    document.querySelectorAll('#reason-chips .reason-chip').forEach(c => c.classList.remove('on'));
    const s = AppConfig.sentences[currentIndex];
    const wordBox = document.getElementById('reason-word-chips');
    wordBox.innerHTML = '';
    buildWordChoices(Object.assign({}, s, { jp_plain: curItem(s).jp_plain })).forEach(w => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'reason-chip';
        b.dataset.word = w;
        b.innerText = w;
        b.onclick = () => b.classList.toggle('on');
        wordBox.appendChild(b);
    });
    document.getElementById('reason-word-input').value = '';
    document.getElementById('reason-words').style.display = 'none';
    // 輸出模式有 AI 判斷過：先幫忙勾好卡在哪和單字，可以再改
    if (isOutput() && ojLast && ojLast.sid === s.id) {
        ojLast.reasons.forEach(r => { const c = document.querySelector(`#reason-chips .reason-chip[data-r="${r}"]`); if (c) c.classList.add('on'); });
        ojLast.words.forEach(w => {
            let b = [...wordBox.children].find(x => x.dataset.word === w);
            if (!b) { b = document.createElement('button'); b.type = 'button'; b.className = 'reason-chip'; b.dataset.word = w; b.innerText = w; b.onclick = () => b.classList.toggle('on'); wordBox.prepend(b); }
            b.classList.add('on');
        });
        if (ojLast.reasons.includes('vocab')) document.getElementById('reason-words').style.display = 'block';
    }
    document.getElementById('reason-backdrop').style.display = 'flex';
}

// 單字選項：先放單字庫比對到的字，再用瀏覽器內建的斷詞把句子拆開補上 (舊句子多半不在單字庫裡)
const JA_PARTICLES = new Set(['は', 'が', 'を', 'に', 'で', 'と', 'へ', 'も', 'の', 'や', 'ね', 'よ', 'から', 'まで', 'より', 'けど', 'ので', 'のに', 'って', 'など']);
const JA_SKIP_CHUNKS = new Set(['です', 'でした', 'ます', 'ました', 'ません', 'ませんでした', 'でしょう', 'だ', 'た', 'て', 'する', 'ある', 'いる']);
const hasKanjiOrKana = t => /[\u4e00-\u9fff\u3005\u30a0-\u30ff]/.test(t);
const leadingKanji = t => (t.match(/^[\u4e00-\u9fff\u3005]+/) || [''])[0];

function segmentJapanese(text) {
    if (typeof Intl === 'undefined' || !Intl.Segmenter) return [];
    const tokens = [...new Intl.Segmenter('ja', { granularity: 'word' }).segment(text)]
        .filter(t => t.isWordLike).map(t => t.segment);
    // 斷詞會把「書いて」切成「書／い／て」，把漢字或片假名後面的平假名接回去；遇到助詞或「て／で」結尾就斷開
    const chunks = [];
    let cur = '';
    const flush = () => { if (cur) chunks.push(cur); cur = ''; };
    for (const t of tokens) {
        const hiraOnly = /^[\u3040-\u309f]+$/.test(t);
        if (hiraOnly && JA_PARTICLES.has(t)) { flush(); continue; }
        if (!hiraOnly) { flush(); cur = t; }
        else cur += t;
        if (/[てで]$/.test(cur) && cur.length > 1) flush();
    }
    flush();
    return chunks.filter(c => !JA_SKIP_CHUNKS.has(c) && (hasKanjiOrKana(c) || c.length >= 2));
}

function buildWordChoices(s) {
    const list = [...(s.candidate_words || [])];
    if (AppConfig.currentLang === 'en') {
        (s.jp_plain || '').split(/[^A-Za-z'-]+/).forEach(w => {
            if (w.length >= 3 && !list.some(x => x.toLowerCase() === w.toLowerCase())) list.push(w);
        });
        return list.slice(0, 20);
    }
    const kanjiHeads = new Set(list.map(leadingKanji).filter(Boolean));
    segmentJapanese(s.jp_plain || '').forEach(c => {
        if (list.includes(c)) return;
        const head = leadingKanji(c);
        if (head && kanjiHeads.has(head)) return; // 例如單字庫已有「書きます」，就不再列「書いて」
        list.push(c);
        if (head) kanjiHeads.add(head);
    });
    return list.slice(0, 20);
}

function toggleReason(btn) {
    btn.classList.toggle('on');
    if (btn.dataset.r === 'vocab') {
        document.getElementById('reason-words').style.display = btn.classList.contains('on') ? 'block' : 'none';
    }
}

function confirmReasons(withReasons) {
    if (pendingScore === null) return;
    const score = pendingScore;
    pendingScore = null;
    document.getElementById('reason-backdrop').style.display = 'none';

    let reasons = [];
    let words = [];
    if (withReasons) {
        reasons = Array.from(document.querySelectorAll('#reason-chips .reason-chip.on')).map(c => c.dataset.r);
        if (reasons.includes('vocab')) {
            words = Array.from(document.querySelectorAll('#reason-word-chips .reason-chip.on')).map(c => c.dataset.word);
            document.getElementById('reason-word-input').value.split(/[\s　、,，]+/).forEach(w => {
                w = w.trim();
                if (w && !words.includes(w)) words.push(w);
            });
        }
    }
    finalizeRating(score, reasons, words);
}

function finalizeRating(score, reasons, weakWords) {
    if(!isTracking) startTimer();
    hasAnswered = true; 
    
    const s = AppConfig.sentences[currentIndex];
    globalAudioPlayer.pause();

    // 🚀 新增這行：在切換前強制失焦，清除 iOS Safari 的鍵盤暫存狀態
    const dictBox = document.getElementById('dictation-box');
    if(dictBox) dictBox.blur();

    if (!practicedThisSessionTotal.includes(s.id)) {
        practicedThisSessionTotal.push(s.id);
        todayPracticedCount++;
        
        // 🚀 新增：動態更新「本課進度」數字
        AppConfig.lessonReviewed++;
        let progPercent = 0;
        if (AppConfig.lessonTotal > 0) {
            progPercent = (AppConfig.lessonReviewed / AppConfig.lessonTotal * 100).toFixed(1);
        }
        document.getElementById('lesson-progress-text').innerText = `${AppConfig.lessonReviewed} / ${AppConfig.lessonTotal}`;
        document.getElementById('lesson-progress-bar').style.width = `${progPercent}%`;

        // 🚀 動態更新「剩餘新卡」與「待複習」數量
        if (s.ease_factor === null) {
            todayNewCount++;
            AppConfig.lessonNewLeft = Math.max(0, AppConfig.lessonNewLeft - 1);
            document.getElementById('lesson-new-left').innerText = AppConfig.lessonNewLeft;
        } else {
            todayRevCount++;
            // 因為這是舊卡片，代表我們完成了一次複習，所以待複習數量減 1
            AppConfig.lessonDueLeft = Math.max(0, AppConfig.lessonDueLeft - 1);
            const dueEl = document.getElementById('lesson-due-left');
            if (dueEl) dueEl.innerText = AppConfig.lessonDueLeft;
        }
        
        totalTodayCombined++;
        document.getElementById('progress-indicator').innerText = `今日已練: ${totalTodayCombined} 句`;
        updateGoalProgressUI();

        const statData = new FormData();
        statData.append('action', 'log_stat');
        statData.append('target_lang', AppConfig.currentLang);
        statData.append('study_mode', AppConfig.currentMode);
        fetch('review.php', { method: 'POST', body: statData });

        if (totalTodayCombined >= 20 && !todayAchieved) {
            todayAchieved = true;
            currentStreak++;
            totalAchievedDays++;
            document.getElementById('streak-text').innerText = `${currentStreak} 天 (總計 ${totalAchievedDays} 天)`;
            document.getElementById('streak-box').style.borderColor = 'var(--success-color)';
            document.getElementById('streak-title').style.color = 'var(--success-color)';
        }
    }

    if (AppConfig.currentMode === 'listening') {
        if (typeof todayLCount === 'number') {
           todayLCount++;
           const el = document.getElementById('stat-today-l');
           if (el) el.innerText = todayLCount;
        }
    } else if (AppConfig.currentMode === 'speaking') {
        if (typeof todaySCount === 'number') {
            todaySCount++;
            const el = document.getElementById('stat-today-s');
            if (el) el.innerText = todaySCount;
        }
    } else if (AppConfig.currentMode === 'output') {
        if (typeof todayOCount === 'number') {
            todayOCount++;
            const el = document.getElementById('stat-today-o');
            if (el) el.innerText = todayOCount;
        }
    } else if (AppConfig.currentMode === 'fsi') {
        if (typeof todayFCount === 'number') {
            todayFCount++;
            const el = document.getElementById('stat-today-f');
            if (el) el.innerText = todayFCount;
        }
    }

    const formData = new FormData();
    formData.append('sentence_id', s.id);
    formData.append('score', score);
    formData.append('mode', AppConfig.currentMode);
    formData.append('dictation_passed', AppConfig.currentMode === 'listening' ? currentDictationPassed : 1);
    formData.append('reasons', reasons.join(','));
    formData.append('weak_words', weakWords.join('、'));
    formData.append('is_relearn', s._relearnCount ? 1 : 0);
    if (isOutput()) {
        if (outSec !== null) formData.append('seconds', outSec);
        if (s.variant) formData.append('variant_id', s.variant.id);
    }
    outT0 = 0;

    // 口說模式只選「聽不懂」(跟讀順)：口說照流利排程，這句改排進聽力模式 (srs_api.php 處理)
    const routeToListening = AppConfig.currentMode === 'speaking' && score <= 2 && reasons.length === 1 && reasons[0] === 'listening';
    fetch('srs_api.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(j => { if (j && j.routed_listening) showArchiveToast('口說照流利排程，這句已排進句子聽力複習（聽解頁裡的「句子聽力複習」）', false); })
        .catch(e => console.error(e));

    // 按「困難」的句子排到這一輪最後再考一次 (最多 MAX_RELEARN 次)，當場鞏固
    if (score === 1 && !routeToListening && (s._relearnCount || 0) < MAX_RELEARN) {
        AppConfig.sentences.push(Object.assign({}, s, { _relearnCount: (s._relearnCount || 0) + 1 }));
    }

    currentIndex++;
    if (currentIndex < AppConfig.sentences.length) {
        loadCard(currentIndex);
    } else {
        document.getElementById('card-area').style.display = 'none';
        document.getElementById('srs-panel').style.display = 'none';
        document.getElementById('dictation-toggle-panel').style.display = 'none';
        document.getElementById('skip-panel').style.display = 'none';
        document.getElementById('end-screen').style.display = 'flex';
        if(isTracking) stopAndSaveTimer(true);
    }
}
// 輸出模式鍵盤：空白鍵看答案，Enter 確認建議分數，1–4 直接評分
document.addEventListener('keydown', e => {
    if (!isOutput() || ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) return;
    const reasonOpen = document.getElementById('reason-backdrop') && document.getElementById('reason-backdrop').style.display === 'flex';
    if (reasonOpen) { if (e.key === 'Enter') { e.preventDefault(); confirmReasons(true); } return; }
    if (document.getElementById('card-area').style.display === 'none') return;
    if (e.code === 'Space' && cardState === 0) {
        e.preventDefault();
        if (!isTracking) startTimer();
        cardState = 1; stopOutputClock(); playAudio(1.0); updateUIState();
    } else if (cardState === 1 && (e.key === 'Enter' || e.key === '2')) { e.preventDefault(); outputRate('ok'); }
    else if (cardState === 1 && e.key === '1') { e.preventDefault(); outputRate('wrong'); }
    else if (cardState === 1 && e.key === '3') { e.preventDefault(); outputRate('easy'); }
});
