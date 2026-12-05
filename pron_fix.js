// pron_fix.js
// 練習時「讀音不對」：列出句子裡有漢字的詞和目前的讀音，改好按儲存，馬上用新讀音重聽。
// openPronFix({ text, html, sentenceId, variantId, onSaved(newHtml), replay(text, html) })
(function () {
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // 跟 tts_ruby.php 的 parseRubyPieces 一樣：相鄰的 ruby 併成一個詞；沒有讀音的文字裡的漢字也列出來，可以補讀音
    function pieces(html, text) {
        const out = [];
        const box = document.createElement('div');
        box.innerHTML = html || esc(text);
        box.childNodes.forEach(n => {
            if (n.nodeType === 1 && n.tagName === 'RUBY') {
                const rt = [...n.querySelectorAll('rt')].map(x => x.textContent.trim()).join('');
                const c = n.cloneNode(true); c.querySelectorAll('rt, rp').forEach(x => x.remove());
                const base = c.textContent;
                const last = out[out.length - 1];
                if (rt && last && last.ruby && last.prevRuby) { last.word += base; last.reading += rt; }
                else if (rt) out.push({ word: base, reading: rt, ruby: true, prevRuby: true });
                else if (last && last.ruby) last.word += base;
            } else {
                const t = n.textContent || '';
                const last = out[out.length - 1];
                if (last) last.prevRuby = false;
                (t.match(/[一-鿿々]+/g) || []).forEach(k => out.push({ word: k, reading: '', ruby: false, prevRuby: false }));
            }
        });
        const seen = new Set();
        return out.filter(p => p.word && !seen.has(p.word) && seen.add(p.word));
    }

    function ensureStyle() {
        if (document.getElementById('pf-style')) return;
        const st = document.createElement('style');
        st.id = 'pf-style';
        st.textContent = `
            .pf-back { position: fixed; inset: 0; background: rgba(0,0,0,0.55); z-index: 3000; display: flex; align-items: flex-end; justify-content: center; }
            .pf { background: var(--card-bg, #1e1e1e); color: var(--text-main, #eee); border: 1px solid var(--border-color, #333); border-radius: 12px 12px 0 0; width: 100%; max-width: 560px; max-height: 80vh; overflow: auto; padding: 16px 18px 20px; box-sizing: border-box; font-family: inherit; }
            @media (min-width: 640px) { .pf-back { align-items: center; } .pf { border-radius: 12px; } }
            .pf h3 { margin: 0 0 4px; font-size: 1rem; }
            .pf .pf-hint { font-size: 0.8rem; color: var(--text-muted, #999); margin-bottom: 10px; line-height: 1.6; }
            .pf .pf-sent { font-size: 1.05rem; margin-bottom: 10px; line-height: 1.9; }
            .pf .pf-row { display: grid; grid-template-columns: minmax(60px, auto) 1fr auto; gap: 8px; align-items: center; padding: 6px 0; border-top: 1px solid var(--border-color, #333); }
            .pf .pf-row.pf-extra { grid-template-columns: 1fr 1fr auto; }
            .pf .pf-w { font-size: 1.05rem; font-weight: 600; }
            .pf input[type=text] { width: 100%; box-sizing: border-box; padding: 7px 9px; border-radius: 6px; border: 1px solid var(--border-color, #333); background: var(--light-bg-1, #2a2a2a); color: inherit; font-size: 0.95rem; font-family: inherit; }
            .pf input[type=text].changed { border-color: var(--primary-color, #4c9aff); }
            .pf label { font-size: 0.75rem; color: var(--text-muted, #999); white-space: nowrap; display: flex; gap: 4px; align-items: center; }
            .pf .pf-btns { display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; }
            .pf button { padding: 8px 14px; border-radius: 6px; border: 1px solid var(--border-color, #333); background: transparent; color: inherit; cursor: pointer; font-family: inherit; font-size: 0.9rem; }
            .pf button.primary { background: var(--primary-color, #4c9aff); border-color: var(--primary-color, #4c9aff); color: #121212; font-weight: 600; }
            .pf .pf-msg { font-size: 0.85rem; margin-top: 8px; }`;
        document.head.appendChild(st);
    }

    window.openPronFix = function (o) {
        ensureStyle();
        const list = pieces(o.html, o.text);
        const back = document.createElement('div');
        back.className = 'pf-back';
        back.innerHTML = `<div class="pf" onclick="event.stopPropagation()">
            <h3>讀音不對</h3>
            <div class="pf-hint">把念錯的詞改成正確的假名，按「儲存並重聽」。勾「所有句子」的話，其他句子念到這個詞也會照這個讀音（單一個漢字建議只改這一句）。</div>
            <div class="pf-sent">${o.html || esc(o.text)}</div>
            ${list.length ? list.map((p, i) => `<div class="pf-row"><span class="pf-w">${esc(p.word)}</span>
                <input type="text" data-i="${i}" value="${esc(p.reading)}" placeholder="輸入假名">
                <label><input type="checkbox" data-all="${i}" ${[...p.word].length >= 2 ? 'checked' : ''}> 所有句子</label></div>`).join('')
                : '<div class="pf-hint">這句沒有漢字。</div>'}
            <div class="pf-row pf-extra"><input type="text" id="pf-extra-w" placeholder="其他詞（照句子裡的寫法）"><input type="text" id="pf-extra-r" placeholder="正確假名"><label><input type="checkbox" id="pf-extra-all"> 所有句子</label></div>
            <div class="pf-msg" id="pf-msg"></div>
            <div class="pf-btns"><button type="button" id="pf-cancel">取消</button><button type="button" class="primary" id="pf-save">儲存並重聽</button></div>
        </div>`;
        document.body.appendChild(back);
        const close = () => back.remove();
        back.onclick = close;
        back.querySelector('#pf-cancel').onclick = close;
        back.querySelectorAll('input[data-i]').forEach(inp => inp.oninput = () => inp.classList.toggle('changed', inp.value.trim() !== list[inp.dataset.i].reading));
        const first = back.querySelector('input[data-i]');
        if (first) setTimeout(() => first.focus(), 50);
        back.addEventListener('keydown', e => { e.stopPropagation(); if (e.key === 'Escape') close(); if (e.key === 'Enter') { e.preventDefault(); back.querySelector('#pf-save').click(); } });
        back.querySelector('#pf-save').onclick = async () => {
            const fixes = [];
            back.querySelectorAll('input[data-i]').forEach(inp => {
                const p = list[inp.dataset.i], r = inp.value.trim();
                if (r && r !== p.reading) fixes.push({ word: p.word, reading: r, all: back.querySelector(`input[data-all="${inp.dataset.i}"]`).checked });
            });
            const ew = back.querySelector('#pf-extra-w').value.trim(), er = back.querySelector('#pf-extra-r').value.trim();
            if (ew && er) fixes.push({ word: ew, reading: er, all: back.querySelector('#pf-extra-all').checked });
            const msg = back.querySelector('#pf-msg');
            if (!fixes.length) { msg.textContent = '沒有改到任何讀音。'; return; }
            const fd = new FormData();
            fd.append('text', o.text); fd.append('html', o.html || ''); fd.append('fixes', JSON.stringify(fixes));
            if (o.sentenceId) fd.append('sentence_id', o.sentenceId);
            if (o.variantId) fd.append('variant_id', o.variantId);
            back.querySelector('#pf-save').disabled = true; msg.textContent = '儲存中…';
            try {
                const j = await (await fetch('pron_fix.php', { method: 'POST', body: fd })).json();
                if (!j.success) throw new Error(j.error || '儲存失敗');
                if (o.onSaved) o.onSaved(j.html);
                close();
                if (o.replay) o.replay(o.text, j.html);
            } catch (e) { msg.textContent = e.message; back.querySelector('#pf-save').disabled = false; }
        };
    };
})();
