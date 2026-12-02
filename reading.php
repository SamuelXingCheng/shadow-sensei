<?php
require_once 'db.php';

$stmtA = $pdo->prepare("SELECT * FROM articles WHERE target_lang = ? AND is_archived = 0 ORDER BY id DESC");
$stmtA->execute([CURRENT_LANG]);
$articles = $stmtA->fetchAll();

$currentArticleId = isset($_GET['article_id']) ? (int)$_GET['article_id'] : ($articles[0]['id'] ?? 0);

$sentences = [];
if ($currentArticleId > 0) {
    $stmtS = $pdo->prepare("SELECT * FROM article_sentences WHERE article_id = ? ORDER BY sort_order ASC");
    $stmtS->execute([$currentArticleId]);
    $sentences = $stmtS->fetchAll();
}

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>書籍閱讀 - 知識孵化器 (夜間模式)</title>
    <style>
        :root {
            --primary-color: #4c9aff; --primary-hover: #2684ff;
            --bg-color: #121212; --card-bg: #1e1e1e;
            --text-main: #e0e0e0; --text-muted: #a0aabf; --border-color: #333333;
            --jp-font-size: 1.6rem;
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.6; }
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 4px rgba(0,0,0,0.5); }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); display: flex; align-items: center; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: rgba(76,154,255,0.15); color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
        .header-panel { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 20px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px; box-shadow: 0 4px 6px rgba(0,0,0,0.3); }
        
        .lesson-selector { padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.95rem; background: #2c2c2c; color: var(--text-main); outline: none; cursor: pointer; flex-grow: 1; max-width: 400px; }
        .lesson-selector:focus { border-color: var(--primary-color); }
        
        .btn { padding: 8px 16px; border: none; border-radius: 4px; font-weight: 600; cursor: pointer; transition: 0.2s; font-size: 0.95rem; display: inline-flex; align-items: center; gap: 6px; }
        .btn-primary { background: var(--primary-color); color: #121212; }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-secondary { background: transparent; color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-secondary:hover { background: #2c2c2c; }
        .btn-sm { padding: 6px 12px; font-size: 0.85rem; }

        .sentence-block { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 24px; margin-bottom: 16px; transition: all 0.3s; box-shadow: 0 2px 4px rgba(0,0,0,0.2); }
        .sentence-block:hover { border-color: #555; }
        .sentence-block.playing { border-color: var(--primary-color); box-shadow: 0 0 10px rgba(76,154,255,0.2); background: rgba(76, 154, 255, 0.03); transform: translateX(4px); }
        
        .jp-text { font-size: var(--jp-font-size); font-weight: 600; margin-bottom: 12px; line-height: 2; color: #f0f0f0; transition: font-size 0.2s; }
        .tw-text { color: var(--text-muted); font-size: 1.05rem; padding-top: 16px; border-top: 1px dashed var(--border-color); margin-bottom: 16px; display: none; }
        
        .phrase-chunk { border-bottom: 2px solid rgba(76, 154, 255, 0.6); padding-bottom: 2px; margin-right: 8px; display: inline-block; }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.55em; color: var(--primary-color); font-weight: 600; cursor: pointer; transition: 0.2s; padding: 0 2px; }
        rt:hover { background: rgba(76,154,255,0.2); border-radius: 3px; }
        .tools { display: flex; gap: 10px; }

        /* --- 彈出視窗 (Modal) 必須要有這個才不會跑到最下面 --- */
        .modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.75); z-index: 9999; justify-content: center; align-items: center; padding: 20px; box-sizing: border-box; backdrop-filter: blur(3px); }
        .modal { background: var(--card-bg); border: 1px solid var(--border-color); width: 100%; max-width: 600px; border-radius: 8px; padding: 24px; position: relative; max-height: 80vh; overflow-y: auto; box-shadow: 0 10px 25px rgba(0,0,0,0.5); }
        .modal-close { position: absolute; top: 16px; right: 16px; font-size: 1.5rem; cursor: pointer; color: var(--text-muted); border: none; background: transparent; padding: 0; line-height: 1; }
        .modal-close:hover { color: var(--danger-color); }
        .modal-title { margin-top: 0; color: var(--primary-color); font-size: 1.2rem; margin-bottom: 15px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px; }

        /* --- 視覺化解析彈出視窗專屬美化 --- */
        .visual-analysis-container { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 20px; margin-bottom: 24px; justify-content: flex-start; align-items: flex-end; }
        .segment-block { display: flex; flex-direction: column; align-items: center; text-align: center; max-width: 140px; flex-grow: 1; }
        .segment-reading { font-size: 0.8rem; color: var(--primary-color); font-weight: 600; min-height: 1.2em; }
        .segment-word { font-size: 1.4rem; font-weight: 700; color: var(--text-main); border-bottom: 2px solid var(--border-color); padding-bottom: 4px; margin-bottom: 8px; width: 100%; white-space: nowrap; }
        .segment-block:hover .segment-word { border-bottom-color: var(--primary-color); }
        .segment-exp { font-size: 0.85rem; color: var(--text-muted); line-height: 1.4; background: var(--light-bg-1); padding: 8px; border-radius: 4px; width: 100%; box-sizing: border-box; height: 100%; display: flex; align-items: center; justify-content: center; }
        
        /* --- 視覺化解析彈出視窗專屬美化 --- */
        .analysis-translation { font-size: 1.15rem; margin-bottom: 20px; color: var(--text-main); font-weight: 600; line-height: 1.6; border-left: 4px solid var(--primary-color); padding-left: 12px; }
        .analysis-jp-sentence { font-size: 1.5rem; font-weight: 600; color: var(--text-main); line-height: 2.2; margin-bottom: 24px; padding-bottom: 24px; border-bottom: 1px solid var(--border-color); }
        .highlight-phrase { border-bottom: 2px solid var(--primary-color); padding-bottom: 2px; margin: 0 2px; }
        .phrase-mean { font-size: 0.75rem; color: var(--primary-color); margin-left: 6px; font-weight: 600; vertical-align: baseline; }
        .analysis-grammar { font-size: 0.95rem; color: var(--text-muted); line-height: 1.6; border-top: 1px dashed var(--border-color); padding-top: 16px; }
        
        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; padding: 4px 0; }
        }

        /* === 💡 新增：PDF 匯出專屬列印樣式 === */
        @media print {
            /* 1. 隱藏所有不需要印出來的網頁 UI */
            .navbar, .header-panel, .tools, .tw-text, .modal-overlay {
                display: none !important;
            }
            /* 2. 強制白底黑字，去除邊界 */
            body, .container {
                background: #fff !important;
                color: #000 !important;
                margin: 0 !important;
                padding: 0 !important;
                max-width: 100% !important;
            }
            /* 3. 去除卡片外框，並加入 0.75 行的句子間距 */
            .sentence-block {
                background: #fff !important;
                border: none !important;
                box-shadow: none !important;
                padding: 0 !important;
                margin-bottom: 0.75em !important; /* 💡 句子之間的間距 */
                page-break-inside: avoid;
            }
            /* 4. 嚴格鎖定 12號字 (12pt)，行高微調 */
            .jp-text {
                font-size: 12pt !important; /* 💡 改為 12號字 */
                color: #000 !important;
                line-height: 2.2 !important;
                margin-bottom: 0 !important;
            }
            /* 5. 確保斷句底線貼近文字 */
            .phrase-chunk {
                border-bottom: 1px solid #000 !important; /* 💡 底線稍微改細一點會更精緻 */
                padding-bottom: 0 !important; /* 💡 移除 padding 讓底線貼齊文字 */
                line-height: 1.2 !important; /* 💡 壓扁 chunk 自身的高度，避免底線被撐開 */
            }
            rt {
                color: #555 !important; /* 拼音用深灰色稍微區分 */
                font-size: 7pt !important;
            }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">
            語言加強中心
            <div style="display: inline-flex; background: #2c2c2c; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? '#121212' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: 600;">日文</a>
                <a href="?set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? '#121212' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: 600;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= $waitlistCount ?? 0 ?></span></a>
            <a href="index.php" class="nav-link">系統特訓</a>
            <a href="review.php" class="nav-link">排程複習</a>
            <a href="reading.php" class="nav-link active">書籍閱讀</a>
            <a href="audio_manager.php" class="nav-link">資產管理</a>
            <a href="textbook.php" class="nav-link">課本資料庫</a>
            <a href="drill.php" class="nav-link">主題特訓</a>
        </div>
    </nav>

    <div class="container">
        <div class="header-panel">
            <select class="lesson-selector" onchange="window.location.href='reading.php?article_id='+this.value">
                <?php if (empty($articles)): ?>
                    <option value="">-- 尚未建立任何閱讀文章 --</option>
                <?php else: ?>
                    <?php foreach ($articles as $art): ?>
                        <option value="<?= $art['id'] ?>" <?= $art['id'] == $currentArticleId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($art['title']) ?>
                        </option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <button class="btn btn-secondary" onclick="archiveArticle(<?= $currentArticleId ?>)" <?= $currentArticleId == 0 ? 'disabled' : '' ?>>封存此書</button>
                <button class="btn btn-secondary" onclick="changeFontSize(0.2)">放大字體</button>
                <button class="btn btn-secondary" onclick="changeFontSize(-0.2)">縮小字體</button>
                <button class="btn btn-secondary" onclick="toggleTw()">顯示/隱藏翻譯</button>
                
                <select id="globalSpeed" class="btn btn-secondary" style="appearance: auto; outline: none; cursor: pointer;">
                    <option value="1.0">正常語速 (1.0x)</option>
                    <option value="0.85">稍慢語速 (0.85x)</option>
                    <option value="0.7">極慢語速 (0.7x)</option>
                </select>
                
                <button class="btn btn-secondary" id="batchAnalyzeBtn" onclick="batchAnalyzeArticle()" style="border-color: var(--primary-color); color: var(--primary-color);">批次生成解析</button>
                <button class="btn btn-secondary" onclick="window.print()" style="border-color: #36b37e; color: #36b37e;">匯出 PDF</button>
            </div>
        </div>

        <div id="article-content">
            <?php foreach ($sentences as $s): ?>
                <div class="sentence-block" data-plain="<?= htmlspecialchars($s['jp_plain'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="jp-text" onclick="handleRubyClick(event, <?= $s['id'] ?>)">
                        <?= $s['jp_html'] ?>
                    </div>
                    <div class="tw-text translation-box"><?= htmlspecialchars($s['tw_translation']) ?></div>
                    <div class="tools">
                        <button type="button" class="btn btn-secondary btn-sm btn-play" data-text="<?= htmlspecialchars($s['jp_plain'] ?? '', ENT_QUOTES, 'UTF-8') ?>">單句發音</button>
                        <button type="button" class="btn btn-secondary btn-sm btn-analyze" data-id="<?= $s['id'] ?? '' ?>" data-text="<?= htmlspecialchars($s['jp_plain'] ?? '', ENT_QUOTES, 'UTF-8') ?>">單句解析</button>
                        <?php $isShort = mb_strlen(trim($s['jp_plain'])) < 4; ?>
                        <label style="display: flex; align-items: center; font-size: 0.85rem; color: var(--text-muted); cursor: pointer; margin-left: 8px;">
                            <input type="checkbox" class="batch-cb" <?= $isShort ? '' : 'checked' ?> style="margin-right: 4px; accent-color: var(--primary-color);"> 
                            參與批次
                        </label>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- 解析結果 Modal -->
    <div class="modal-overlay" id="analysisModal" onclick="closeModal(event)">
        <div class="modal" onclick="event.stopPropagation()">
            <button class="modal-close" onclick="document.getElementById('analysisModal').style.display='none'">&times;</button>
            <h3 class="modal-title">語意與文法解析</h3>
            <div id="analysisContent"></div>
        </div>
    </div>

    <script>
    const globalAudioPlayer = new Audio();

    // === 💡 新增：動態萃取畫面上的拼音 (純平假名) ===
    function getPhoneticText(element) {
        if (!element) return '';
        // 複製一份 DOM 避免改到畫面
        const clone = element.cloneNode(true);
        const rubies = clone.querySelectorAll('ruby');
        
        rubies.forEach(ruby => {
            const rt = ruby.querySelector('rt');
            if (rt) {
                // 將整個 <ruby> 漢字區塊，替換成 <rt> 裡面的平假名
                ruby.replaceWith(rt.textContent.trim());
            }
        });
        // 回傳去除 HTML 標籤後的純拼音字串
        return clone.textContent.trim();
    }

    function toggleTw() {
        document.querySelectorAll('.translation-box').forEach(el => {
            el.style.display = (el.style.display === 'none' || el.style.display === '') ? 'block' : 'none';
        });
    }

    function handleRubyClick(e, id) {
        if (e.target.tagName.toLowerCase() === 'rt') {
            const rtNode = e.target;
            const rubyNode = rtNode.parentElement;
            
            const clone = rubyNode.cloneNode(true);
            const rtInClone = clone.querySelector('rt');
            if(rtInClone) clone.removeChild(rtInClone);
            const kanji = clone.textContent.trim();

            const oldReading = rtNode.innerText;
            const newReading = prompt(`修改「${kanji}」的拼音 (系統將會記住此規則)：`, oldReading);
            
            if (newReading && newReading.trim() !== oldReading) {
                rtNode.innerText = newReading.trim();
                
                const fd = new FormData();
                fd.append('action', 'update_ruby');
                fd.append('sentence_id', id);
                fd.append('updated_html', e.currentTarget.innerHTML);
                fd.append('kanji', kanji);
                fd.append('correct_reading', newReading.trim());
                
                fetch('api_article.php', { method: 'POST', body: fd })
                    .then(r => r.json())
                    .then(data => {
                        if(data.error) {
                            content.innerHTML = `<div style="color:var(--danger-color); text-align:center;">錯誤: ${data.error}</div>`;
                        } else if(data.annotated_jp_html) {
                            let pointsHtml = '';
                            if (data.key_points && data.key_points.length > 0) {
                                data.key_points.forEach(pt => {
                                    pointsHtml += `
                                        <div style="margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px dashed var(--border-color);">
                                            <div style="font-size: 1.1rem; font-weight: 600; color: var(--primary-color); margin-bottom: 4px;">${pt.phrase}</div>
                                            <div style="font-size: 0.95rem; color: var(--text-muted); line-height: 1.5;">${pt.explanation}</div>
                                        </div>
                                    `;
                                });
                            }

                            content.innerHTML = `
                                <div class="analysis-translation">
                                    ${data.translation}
                                </div>
                                <div class="analysis-jp-sentence">
                                    ${data.annotated_jp_html}
                                </div>
                                <div style="background: #2c2c2c; padding: 16px; border-radius: 6px; margin-bottom: 24px; font-size: 0.95rem; color: var(--text-main); line-height: 1.6;">
                                    <strong style="color:var(--primary-color);">整體語境與真理意涵：</strong><br>${data.overall_grammar}
                                </div>
                                <div>
                                    <strong style="color: var(--text-main); display: block; margin-bottom: 16px; font-size: 1.05rem;">重點句型與片語解析：</strong>
                                    ${pointsHtml}
                                </div>
                            `;
                        } else {
                            console.error("收到的異常資料:", data);
                            content.innerHTML = `<div style="color:var(--danger-color); text-align:center;">後端回傳格式異常，系統正在自動修復中。<br><br><span style="font-size:0.8rem; color:var(--text-muted);">偵錯資訊：${JSON.stringify(data)}</span></div>`;
                        }
                    }).catch(e => {
                        console.error("Fetch 錯誤:", e);
                        content.innerHTML = "<div style='color:var(--danger-color); text-align:center;'>連線失敗，請檢查網路狀態。</div>";
                    });
            }
        }
    }

    async function playSingleAudio(text, speed = 1.0) {
        const formData = new FormData();
        formData.append('text', text);
        formData.append('lang', '<?= CURRENT_LANG === "ja" ? "ja-JP" : "en-US" ?>');
        try {
            const res = await fetch('api.php', { method: 'POST', body: formData });
            const data = await res.json();
            
            return new Promise((resolve) => {
                globalAudioPlayer.src = data.audioUrl;
                globalAudioPlayer.playbackRate = speed;
                globalAudioPlayer.onended = resolve;
                globalAudioPlayer.onerror = resolve;
                globalAudioPlayer.play();
            });
        } catch(e) {
            console.error("語音播放失敗", e);
        }
    }

    async function playAllSentences() {
        const blocks = document.querySelectorAll('.sentence-block');
        if (blocks.length === 0) return;

        const btn = document.getElementById('playAllBtn');
        btn.disabled = true;
        btn.innerText = "朗讀中...";

        for (let i = 0; i < blocks.length; i++) {
            blocks[i].classList.add('playing');
            blocks[i].scrollIntoView({ behavior: 'smooth', block: 'center' });
            
            const jpTextEl = blocks[i].querySelector('.jp-text');
            const plainText = getPhoneticText(jpTextEl) || blocks[i].getAttribute('data-plain');
            const currentSpeed = parseFloat(document.getElementById('globalSpeed').value) || 1.0;
            await playSingleAudio(plainText, currentSpeed);
            
            blocks[i].classList.remove('playing');
            await new Promise(r => setTimeout(r, 800)); 
        }
        
        btn.disabled = false;
        btn.innerText = "整篇朗讀";
    }

    let currentFontSize = 1.6;
    function changeFontSize(step) {
        currentFontSize += step;
        if (currentFontSize < 1.0) currentFontSize = 1.0; 
        if (currentFontSize > 3.0) currentFontSize = 3.0; 
        document.documentElement.style.setProperty('--jp-font-size', currentFontSize + 'rem');
    }

    // === 6. 單句文法解析邏輯 (加入行內標記排版) ===
    function analyzeGrammar(btnEl) {
        const id = btnEl.getAttribute('data-id');
        const text = btnEl.getAttribute('data-text');
        
        const modal = document.getElementById('analysisModal');
        const content = document.getElementById('analysisContent');
        
        if (!modal || !content) return;

        modal.style.display = 'flex';
        content.innerHTML = '<div style="text-align:center; padding:30px; color:var(--text-muted);">系統正在為您調閱解析...<br>(首次生成約需 5 至 10 秒，後續將瞬間讀取)</div>';

        const fd = new FormData();
        fd.append('action', 'analyze');
        fd.append('sentence_id', id);
        fd.append('sentence', text);

        fetch('api_article.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(data => {
                if(data.error) {
                    content.innerHTML = `<div style="color:var(--danger-color); text-align:center;">錯誤: ${data.error}</div>`;
                } else if(data.annotated_jp_html) { // 👈 關鍵修正：檢查並渲染 annotated_jp_html
                    let pointsHtml = '';
                    if (data.key_points && data.key_points.length > 0) {
                        data.key_points.forEach(pt => {
                            pointsHtml += `
                                <div style="margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px dashed var(--border-color);">
                                    <div style="font-size: 1.1rem; font-weight: 600; color: var(--primary-color); margin-bottom: 4px;">${pt.phrase}</div>
                                    <div style="font-size: 0.95rem; color: var(--text-muted); line-height: 1.5;">${pt.explanation}</div>
                                </div>
                            `;
                        });
                    }

                    content.innerHTML = `
                        <div class="analysis-translation">
                            ${data.translation}
                        </div>
                        
                        <!-- 👈 關鍵修正：將帶有底線與小字的日文原句顯示出來 -->
                        <div class="analysis-jp-sentence">
                            ${data.annotated_jp_html}
                        </div>
                        
                        <div style="background: #2c2c2c; padding: 16px; border-radius: 6px; margin-bottom: 24px; font-size: 0.95rem; color: var(--text-main); line-height: 1.6;">
                            <strong style="color:var(--primary-color);">整體語境與真理意涵：</strong><br>${data.overall_grammar}
                        </div>
                        <div>
                            <strong style="color: var(--text-main); display: block; margin-bottom: 16px; font-size: 1.05rem;">重點句型與片語解析：</strong>
                            ${pointsHtml}
                        </div>
                    `;
                } else {
                    console.error("收到的異常資料:", data);
                    content.innerHTML = `<div style="color:var(--danger-color); text-align:center;">後端回傳格式異常，系統正在自動修復中。<br><br><span style="font-size:0.8rem; color:var(--text-muted);">偵錯資訊：${JSON.stringify(data)}</span></div>`;
                }
            }).catch(e => {
                console.error("Fetch 錯誤:", e);
                content.innerHTML = "<div style='color:var(--danger-color); text-align:center;'>連線失敗，請檢查網路狀態。</div>";
            });
    }

    // === 7. 關閉解析視窗 ===
    function closeModal(e) {
        if(e.target.id === 'analysisModal') {
            document.getElementById('analysisModal').style.display = 'none';
        }
    }

    // === 8. 終極殺手鐧：全域事件捕捉 (Event Delegation) ===
    document.body.addEventListener('click', function(e) {
        // 捕捉發音按鈕
        const playBtn = e.target.closest('.btn-play');
        if (playBtn) {
            e.preventDefault();
            e.stopPropagation();
            
            const block = playBtn.closest('.sentence-block');
            const jpTextEl = block.querySelector('.jp-text');
            const textToPlay = getPhoneticText(jpTextEl) || playBtn.getAttribute('data-text');
            
            // 💡 讀取下拉選單的值並傳入
            const currentSpeed = parseFloat(document.getElementById('globalSpeed').value) || 1.0;
            playSingleAudio(textToPlay, currentSpeed);
            return;
        }

        // 捕捉解析按鈕
        const analyzeBtn = e.target.closest('.btn-analyze');
        if (analyzeBtn) {
            e.preventDefault();
            e.stopPropagation();
            analyzeGrammar(analyzeBtn);
            return;
        }
    });

    // === 新增：封存文章功能 ===
    function archiveArticle(articleId) {
        if (articleId === 0) return;
        if (!confirm('確定要封存此閱讀包嗎？\n封存後將不會出現在下拉選單中，但句子庫仍會保留，以防止未來重複匯入。')) return;

        const fd = new FormData();
        fd.append('action', 'archive_article');
        fd.append('article_id', articleId);

        fetch('api_article.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    alert('書籍已成功封存！');
                    window.location.href = 'reading.php'; // 重新整理並載入下一本未封存的書
                } else {
                    alert('封存失敗：' + data.error);
                }
            }).catch(e => {
                alert('連線失敗，請檢查網路狀態。');
            });
    }

    // === 新增：批次生成單句解析引擎 ===
    async function batchAnalyzeArticle() {
        // 💡 修改：改為掃描所有區塊，只挑出「有打勾」的按鈕
        const blocks = document.querySelectorAll('.sentence-block');
        let analyzeBtns = [];
        
        blocks.forEach(block => {
            const cb = block.querySelector('.batch-cb');
            const btn = block.querySelector('.btn-analyze');
            if (cb && cb.checked && btn) {
                analyzeBtns.push(btn);
            }
        });

        if (analyzeBtns.length === 0) {
            alert('沒有勾選任何需要批次解析的句子！');
            return;
        }

        const batchBtn = document.getElementById('batchAnalyzeBtn');
        batchBtn.disabled = true;

        let successCount = 0;

        // 依序向後端請求...
        for (let i = 0; i < analyzeBtns.length; i++) {
            const btn = analyzeBtns[i];
            const id = btn.getAttribute('data-id');
            const text = btn.getAttribute('data-text');

            batchBtn.innerText = `批次解析中 (${i + 1}/${analyzeBtns.length})...`;

            const fd = new FormData();
            fd.append('action', 'analyze');
            fd.append('sentence_id', id);
            fd.append('sentence', text);

            try {
                // 發送請求 (後端會自動判斷：有快取就瞬間回傳，沒快取才叫 AI)
                const res = await fetch('api_article.php', { method: 'POST', body: fd });
                const data = await res.json();
                
                if (data.annotated_jp_html) {
                    // 成功的話，把該句子的解析按鈕變綠色，作為視覺回饋
                    btn.style.borderColor = "var(--success-color)";
                    btn.style.color = "var(--success-color)";
                    successCount++;
                }
            } catch (e) {
                console.error(`句子 ID ${id} 批次解析通訊失敗`);
            }
        }

        batchBtn.innerText = `批次完成！(共 ${successCount} 句)`;
        setTimeout(() => {
            batchBtn.innerText = "批次生成解析";
            batchBtn.disabled = false;
        }, 3000);
    }
    </script>
</body>
</html>