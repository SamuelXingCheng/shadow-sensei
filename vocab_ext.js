// vocab_ext.js
// 延伸單字的顯示（刷單字 vocab.php、單字管理 vocab_manager.php 共用）
// 英文：字首字根字尾、同根字、詞性變化；日文：同漢字同音讀的詞、自他動詞、跟中文意思不同、反義／類義
// 字旁邊標「學過／單字卡裡／已斬」，不在單字卡裡的有「加入」按鈕（data-act="xadd"，由頁面自己處理）
window.VocabExt = (() => {
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ST_LABEL = { learned: '學過', card: '單字卡裡', known: '已斬' };
    const USE = { 1: '常用', 2: '偶爾', 3: '少見' };
    function word(d, w) {
        const st = (d.st || {})[w.word];
        const r = w.reading && w.reading !== w.word ? `<span class="xr">${esc(w.reading)}</span>` : '';
        const tail = st ? `<span class="xs xs-${st}">${ST_LABEL[st]}</span>`
            : `<button class="xadd" data-act="xadd" data-w="${esc(w.word)}" data-r="${esc(w.reading || '')}" data-m="${esc(w.meaning || '')}">加入</button>`;
        // 程度（N5–N1／A1–C2）和實用程度（常用／偶爾／少見），看值不值得加進來背
        const lv = w.level ? `<span class="xl${w.key ? ' xl-key' : ''}" title="${w.key ? '這一級的重要字' : '這一級裡比較次要'}">${esc(w.level)}${w.key ? ' 重要' : ''}</span>` : '';
        const use = USE[w.use] ? `<span class="xu xu${w.use}">${USE[w.use]}</span>` : '';
        return `<span class="xw${w.use === 3 ? ' xw-rare' : ''}"><b>${esc(w.word)}</b>${r}<span class="xm">${esc(w.meaning || '')}</span>${lv}${use}${w.note ? `<span class="xn">${esc(w.note)}</span>` : ''}${tail}</span>`;
    }
    // d：延伸資料；回傳 HTML（沒有內容回傳空字串）
    function html(d) {
        if (!d) return '';
        const sec = [];
        if (d.false_friend) sec.push(`<div class="xrow"><span class="xh warn">跟中文不同</span><span>${esc(d.false_friend)}</span></div>`);
        if (d.parts && d.parts.length) sec.push(`<div class="xrow"><span class="xh">拆解</span><span>${d.parts.map(p => `<b>${esc(p.part)}</b> ${esc(p.meaning)}`).join('　＋　')}</span></div>`);
        (d.kanji || []).forEach(k => sec.push(`<div class="xrow"><span class="xh">${esc(k.kanji)}（${esc(k.on)}）</span><span class="xws">${k.words.map(w => word(d, w)).join('')}</span></div>`));
        if (d.pair) sec.push(`<div class="xrow"><span class="xh">自他動詞</span><span class="xws">${word(d, d.pair)}</span></div>`);
        if (d.family && d.family.length) sec.push(`<div class="xrow"><span class="xh">同字根</span><span class="xws">${d.family.map(w => word(d, w)).join('')}</span></div>`);
        if (d.forms && d.forms.length) sec.push(`<div class="xrow"><span class="xh">詞性變化</span><span class="xws">${d.forms.map(w => word(d, { ...w, meaning: (w.pos ? w.pos + ' ' : '') + w.meaning })).join('')}</span></div>`);
        if (d.related && d.related.length) sec.push(`<div class="xrow"><span class="xh">相關</span><span class="xws">${d.related.map(w => word(d, { ...w, meaning: (w.rel ? w.rel + '：' : '') + w.meaning })).join('')}</span></div>`);
        if (d.tip) sec.push(`<div class="xrow"><span class="xh">記法</span><span>${esc(d.tip)}</span></div>`);
        return sec.length ? `<div class="ext">${sec.join('')}</div>` : '';
    }
    // 按「加入」：post 是頁面的 POST 函式，回應 {status, dup}；成功後更新 d.st 並呼叫 done()
    async function add(btn, d, post, done) {
        btn.disabled = true; btn.textContent = '加入中';
        try {
            const j = await post({ action: 'ext_add', word: btn.dataset.w, reading: btn.dataset.r, meaning: btn.dataset.m });
            d.st = d.st && !Array.isArray(d.st) ? d.st : {};
            d.st[btn.dataset.w] = j.status || 'card';
            if (j.dup && j.dup !== btn.dataset.w) alert(`單字卡裡已經有「${j.dup}」，跟「${btn.dataset.w}」是同一個字，不重複加。`);
            done();
        } catch (err) { btn.disabled = false; btn.textContent = '加入'; alert('加入失敗：' + err.message); }
    }
    return { html, add, esc };
})();
