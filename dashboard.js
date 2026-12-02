// dashboard.js

const HISTORY_KEY = 'ai_prompt_history_' + DashboardConfig.currentLang;

function loadHistory() {
    const container = document.getElementById('history-container');
    if (!container) return;
    let history = JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]');
    container.innerHTML = '';
    
    if(history.length > 0) {
        let label = document.createElement('span');
        label.style.cssText = 'font-size: 0.8rem; color: var(--text-muted); margin-top: 5px; margin-right: 4px;';
        label.innerText = '近期條件設定：';
        container.appendChild(label);
    }

    history.forEach(item => {
        let pill = document.createElement('span');
        pill.className = 'history-pill';
        pill.innerText = item;
        pill.onclick = () => { document.getElementById('customPromptInput').value = item; };
        container.appendChild(pill);
    });
}

function saveHistoryText(val) {
    if (!val) return;
    let history = JSON.parse(localStorage.getItem(HISTORY_KEY) || '[]');
    history = history.filter(item => item !== val); 
    history.unshift(val); 
    if (history.length > 4) history.pop(); 
    localStorage.setItem(HISTORY_KEY, JSON.stringify(history));
}

function saveHistory() {
    const val = document.getElementById('customPromptInput').value.trim();
    saveHistoryText(val);
}

function saveRegenHistory() {
    const val = document.getElementById('regenPromptInput').value.trim();
    saveHistoryText(val);
}

window.onload = loadHistory;

function quickRegen(promptText) {
    document.getElementById('regenPromptInput').value = promptText;
    showLoading();
    saveRegenHistory();
    document.getElementById('regenerateForm').submit();
}

function showLoading() { 
    document.getElementById('loadingOverlay').style.display = 'flex'; 
}

function triggerRecommendation() {
    showLoading();
    saveHistory(); 
    const form = document.createElement('form');
    form.method = 'POST';
    
    const actionInput = document.createElement('input');
    actionInput.type = 'hidden';
    actionInput.name = 'action';
    actionInput.value = 'recommend';
    
    const customPromptInput = document.createElement('input');
    customPromptInput.type = 'hidden';
    customPromptInput.name = 'custom_prompt';
    customPromptInput.value = document.getElementById('customPromptInput').value;

    const countInput = document.createElement('input');
    countInput.type = 'hidden';
    countInput.name = 'generate_count';
    countInput.value = document.getElementById('generateCountInput').value || 3;
    
    form.appendChild(actionInput);
    form.appendChild(customPromptInput);
    form.appendChild(countInput);
    
    document.body.appendChild(form);
    form.submit();
}

function previewAndProcessImage(input) {
    if (input.files && input.files[0]) {
        const file = input.files[0];
        const reader = new FileReader();
        
        reader.onload = function(e) {
            showLoading();
            
            // 💡 加入這兩行暫存圖片資料
            document.getElementById('extractedText').dataset.base64 = e.target.result;
            document.getElementById('extractedText').dataset.mime = file.type;
            
            const formData = new FormData();
            formData.append('action', 'ocr');
            formData.append('image_base64', e.target.result);
            formData.append('mime_type', file.type);
            
            fetch('dashboard.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                document.getElementById('loadingOverlay').style.display = 'none';
                if (data.success) {
                    document.getElementById('editorArea').style.display = 'block';
                    document.getElementById('extractedText').value = data.text;
                } else {
                    alert("解析失敗：" + (data.error || "未知錯誤"));
                }
            })
            .catch(error => {
                document.getElementById('loadingOverlay').style.display = 'none';
                alert("通訊失敗，請檢查網路連線。");
            });
        };
        reader.readAsDataURL(file);
    }
}

function routeToAction(actionType) {
    const textContent = document.getElementById('extractedText').value.trim();
    const contextContent = document.getElementById('commonContext').value.trim();
    const genCount = document.getElementById('commonCount').value;

    if (!textContent) {
        alert("文字內容不得為空。");
        return;
    }

    document.getElementById('routeAction').value = actionType;
    
    if (actionType === 'vocab_compress') {
        document.getElementById('routeVocab').value = textContent;
        document.getElementById('routeContext1').value = contextContent;
        document.getElementById('routeCount').value = genCount;
        showLoading();
    } else if (actionType === 'search') {
        document.getElementById('routeSentence').value = textContent;
        document.getElementById('routeContext2').value = contextContent;
        document.getElementById('routeCount').value = genCount;
        showLoading();
    } else if (actionType === 'save_vocab_direct') {
        document.getElementById('routeVocabText').value = textContent;
    }

    document.getElementById('routingForm').submit();
}

function processArticle() {
    const textContent = document.getElementById('extractedText').value.trim();
    const articleId = document.getElementById('articleSelect').value;
    const title = document.getElementById('articleTitle').value.trim();

    if (articleId === 'new' && !title) return alert("請輸入新文章名稱");
    if (!textContent) return alert("未偵測到文字資料，請確認編輯框內有內容");

    // === UI 反饋升級：顯示詳細進度 ===
    const overlay = document.getElementById('loadingOverlay');
    overlay.style.display = 'flex';
    overlay.innerHTML = `
        <div class="spinner"></div>
        <div id="loadingStatus" style="font-size: 1.1rem; font-weight: 600; color: var(--primary-color); margin-top:15px; text-align:center; line-height: 1.6;">
            (1/3) 正在準備發送資料...<br>
            <span style="font-size: 0.85rem; color: var(--text-muted);">本次解析字數：${textContent.length} 字</span>
        </div>
        <button onclick="window.location.reload()" class="btn btn-secondary" style="margin-top: 24px; padding: 6px 12px; font-size: 0.85rem;">取消並重新整理</button>
    `;

    const fd = new FormData();
    fd.append('action', 'parse_article');
    fd.append('text_content', textContent);
    fd.append('article_id', articleId); 
    fd.append('title', title);

    // 狀態更新
    document.getElementById('loadingStatus').innerHTML = "(2/3) 資料已送出，等待 AI 處理中...<br><span style='font-size: 0.85rem; color: var(--text-muted);'>這需要大量的運算，可能耗時 30 至 90 秒，請勿關閉視窗。</span>";

    fetch('api_article.php', { method: 'POST', body: fd })
        .then(async r => {
            document.getElementById('loadingStatus').innerHTML = "(3/3) 伺服器已回應，正在處理結果...";
            const text = await r.text(); 
            try {
                return JSON.parse(text);
            } catch(e) {
                console.error("【伺服器原始回應】:", text);
                throw new Error("伺服器回應異常，可能是文章太長導致 PHP 崩潰，請按 F12 查看 Console。");
            }
        })
        .then(data => {
            if(data.success) {
                let msg = `閱讀包處理成功！新增 ${data.inserted ?? 0} 句`;
                if (data.skipped) msg += `，另有 ${data.skipped} 句因這本書已有相同句子而略過`;
                alert(msg + "。");
                window.location.href = 'reading.php' + (articleId !== 'new' ? '?article_id=' + articleId : '');
            } else {
                overlay.style.display = 'none';
                alert("處理失敗：" + data.error);
            }
        })
        .catch(err => {
            overlay.style.display = 'none';
            alert("發生錯誤：" + err.message);
        });
}

// 💡 切換批次模式顯示狀態
function toggleBatchMode() {
    const singleUI = document.getElementById('singleModeUI');
    const batchUI = document.getElementById('batchModeUI');
    if (batchUI.style.display === 'none') {
        singleUI.style.display = 'none';
        batchUI.style.display = 'block';
    } else {
        singleUI.style.display = 'inline-block';
        batchUI.style.display = 'none';
    }
}

// 💡 處理多圖批次 OCR，將結果「串接」在一起
async function processMultipleImages(input) {
    if (!input.files || input.files.length === 0) return;
    
    // 將檔案依照檔名排序，確保章節順序正確
    const files = Array.from(input.files).sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
    
    document.getElementById('editorArea').style.display = 'block';
    let extractedArea = document.getElementById('extractedText');
    extractedArea.value = ""; // 清空文字框
    
    showLoading();
    let progress = document.getElementById('batchProgress');
    
    // 依序上傳處理，避免同時發送過多請求把伺服器塞爆
    for (let i = 0; i < files.length; i++) {
        const file = files[i];
        progress.innerText = `⏳ 正在進行 OCR 辨識：第 ${i + 1} / ${files.length} 張圖片 (${file.name})...`;
        
        // 圖片轉 Base64
        const base64 = await new Promise(resolve => {
            const reader = new FileReader();
            reader.onload = e => resolve(e.target.result);
            reader.readAsDataURL(file);
        });
        
        const formData = new FormData();
        formData.append('action', 'ocr');
        formData.append('image_base64', base64);
        formData.append('mime_type', file.type);
        
        try {
            const res = await fetch('dashboard.php', { method: 'POST', body: formData });
            const data = await res.json();
            if (data.success) {
                // 將這頁的文字加上空行，串接到下方
                extractedArea.value += (extractedArea.value ? "\n\n" : "") + data.text;
            } else {
                alert(`第 ${i+1} 張圖片解析失敗：` + data.error);
            }
        } catch (e) {
            alert(`第 ${i+1} 張圖片通訊失敗，請檢查網路。`);
        }
    }
    
    document.getElementById('loadingOverlay').style.display = 'none';
    progress.innerHTML = `<span style="color:var(--success-color);">✅ ${files.length} 張圖片批次辨識完成！請選擇書籍名稱後點擊「開始解析並寫入」。</span>`;
}
// ===== 課本一鍵生成 =====
// 手機照片常常好幾 MB，先在瀏覽器縮小成最長邊 1400px 的 JPEG，避免超過伺服器上傳上限
function shrinkImageFile(file) {
    return new Promise(resolve => {
        const reader = new FileReader();
        reader.onload = e => {
            const img = new Image();
            img.onload = () => {
                const maxSide = 1400;
                const scale = Math.min(1, maxSide / Math.max(img.width, img.height));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(img.width * scale);
                canvas.height = Math.round(img.height * scale);
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                resolve(canvas.toDataURL('image/jpeg', 0.8));
            };
            // 瀏覽器無法解碼 (例如部分 HEIC)，就直接送原檔
            img.onerror = () => resolve(e.target.result);
            img.src = e.target.result;
        };
        reader.onerror = () => resolve(null);
        reader.readAsDataURL(file);
    });
}

async function loadTextbookImage(input, targetId, statusId) {
    const target = document.getElementById(targetId);
    const status = document.getElementById(statusId);
    target.value = '';
    if (!input.files || input.files.length === 0) { status.innerText = ''; return; }

    // 依檔名數字排序，讓頁面順序正確
    const files = Array.from(input.files).sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
    if (files.length > 6) {
        alert('每一種照片最多 6 張，請分批處理。');
        input.value = '';
        status.innerText = '';
        return;
    }
    status.innerText = '處理圖片中...';
    const results = [];
    for (const f of files) {
        const dataUrl = await shrinkImageFile(f);
        if (dataUrl) results.push(dataUrl);
    }
    target.value = JSON.stringify(results);
    status.innerText = `已準備好 ${results.length} 張：` + files.map(f => f.name).join('、');
}

function escapeHtml(t) {
    return String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// 步驟一：送照片給伺服器，只讀出句型與單字
function scanTextbookPages() {
    const busy = ['tbGrammarStatus', 'tbVocabStatus'].some(id => document.getElementById(id).innerText === '處理圖片中...');
    if (busy) return alert('照片還在處理中，請稍等一下再按。');
    const g = document.getElementById('tbGrammarData').value;
    const v = document.getElementById('tbVocabData').value;
    if (!g && !v) return alert('請至少選擇一張句型頁或單字頁的照片。');

    showLoading();
    const fd = new FormData();
    fd.append('action', 'textbook_scan');
    fd.append('grammar_image', g);
    fd.append('vocab_image', v);
    fetch('dashboard.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            document.getElementById('loadingOverlay').style.display = 'none';
            if (!data.success) return alert('掃描失敗：' + (data.error || '未知錯誤'));
            renderTextbookScan(data.patterns || [], data.vocab || []);
        })
        .catch(() => {
            document.getElementById('loadingOverlay').style.display = 'none';
            alert('通訊失敗，請檢查網路連線。');
        });
}

function renderTextbookScan(patterns, vocab) {
    document.getElementById('tbSummary').innerText = `掃描完成：讀到 ${patterns.length} 個句型、${vocab.length} 個單字。`;
    document.getElementById('tbPatternRows').innerHTML = '';
    patterns.forEach(p => addPatternRow(p.formula, p.meaning, document.getElementById('tbDefaultCount').value || 3));

    const list = document.getElementById('tbVocabList');
    list.innerHTML = '';
    vocab.forEach(w => {
        const label = document.createElement('label');
        label.style.cssText = 'display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.85rem; cursor: pointer; background: var(--light-bg-2);';
        const extra = [w.reading, w.meaning].filter(Boolean).join(' / ');
        label.innerHTML = `<input type="checkbox" name="vocab_words[]" value="${escapeHtml(w.word)}" checked onchange="updateTextbookTotal()"> ${escapeHtml(w.word)}` +
            (extra ? ` <span style="color: var(--text-muted);">(${escapeHtml(extra)})</span>` : '');
        list.appendChild(label);
    });

    document.getElementById('textbookForm').style.display = 'block';
    updateTextbookTotal();
    document.getElementById('textbookForm').scrollIntoView({ behavior: 'smooth' });
}

function addPatternRow(formula, meaning, count) {
    const row = document.createElement('div');
    row.className = 'flex-row tb-pattern-row';
    row.style.cssText = 'margin-bottom: 6px; align-items: center;';
    row.innerHTML = `
        <input type="text" name="plan_pattern[]" class="input-control" style="flex: 3;" value="${escapeHtml(formula)}" placeholder="句型，例如：V て ください" oninput="updateTextbookTotal()">
        <span style="flex: 2; font-size: 0.8rem; color: var(--text-muted);">${escapeHtml(meaning)}</span>
        <input type="number" name="plan_count[]" class="input-control tb-count" style="width: 80px;" min="0" max="10" value="${parseInt(count) || 0}" oninput="updateTextbookTotal()">
        <span style="font-size: 0.85rem;">句</span>`;
    document.getElementById('tbPatternRows').appendChild(row);
    updateTextbookTotal();
}

function applyDefaultPatternCount() {
    const n = document.getElementById('tbDefaultCount').value || 0;
    document.querySelectorAll('#tbPatternRows .tb-count').forEach(el => el.value = n);
    updateTextbookTotal();
}

function toggleAllVocab(on) {
    document.querySelectorAll('#tbVocabList input[type=checkbox]').forEach(el => el.checked = on);
    updateTextbookTotal();
}

function updateTextbookTotal() {
    let patterns = 0, total = 0;
    document.querySelectorAll('#tbPatternRows .tb-pattern-row').forEach(row => {
        const text = row.querySelector('input[type=text]').value.trim();
        const n = parseInt(row.querySelector('.tb-count').value) || 0;
        if (text && n > 0) { patterns++; total += n; }
    });
    const words = document.querySelectorAll('#tbVocabList input[type=checkbox]:checked').length;
    document.getElementById('tbCountGroup').style.display = patterns > 0 ? 'none' : 'block';
    const el = document.getElementById('tbTotal');
    el.innerText = patterns > 0
        ? `這次會練 ${patterns} 個句型、共 ${total} 句，用到 ${words} 個單字。`
        : `沒有設定句型，會依上方句數生成，用到 ${words} 個單字。`;
    el.style.color = total > 30 ? 'var(--danger-color)' : 'var(--text-main)';
    if (total > 30) el.innerText += '（總句數最多 30 句，請減少一些）';
}

function submitTextbookCombo() {
    const rows = Array.from(document.querySelectorAll('#tbPatternRows .tb-pattern-row'));
    const total = rows.reduce((sum, r) => sum + (r.querySelector('input[type=text]').value.trim() ? (parseInt(r.querySelector('.tb-count').value) || 0) : 0), 0);
    const words = document.querySelectorAll('#tbVocabList input[type=checkbox]:checked').length;
    if (total === 0 && words === 0) {
        alert('請至少保留一個句型或一個單字。');
        return false;
    }
    if (total > 30) {
        alert('總句數最多 30 句，請減少一些句型的句數。');
        return false;
    }
    showLoading();
    return true;
}
