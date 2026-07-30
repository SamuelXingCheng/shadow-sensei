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
    const extractedTextEl = document.getElementById('extractedText');
    const base64Data = extractedTextEl.dataset.base64;
    const mimeType = extractedTextEl.dataset.mime;
    const title = document.getElementById('articleTitle').value.trim();

    if (!title) return alert("請輸入文章名稱");
    if (!base64Data) return alert("未偵測到圖片資料，請重新上傳");
    showLoading();

    const fd = new FormData();
    fd.append('action', 'parse_article');
    fd.append('image_base64', base64Data);
    fd.append('mime_type', mimeType);
    fd.append('title', title);

    fetch('api_article.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            document.getElementById('loadingOverlay').style.display = 'none';
            if(data.success) {
                alert("閱讀包建立成功！");
                window.location.href = 'reading.php';
            } else {
                alert("錯誤：" + data.error);
            }
        });
}