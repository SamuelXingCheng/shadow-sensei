// 智能複習：時數計畫圖表（日文 960、英文 700 小時到 C2）（各模式堆疊條、半年熱力圖、最近 14 天長條）
(function () {
    const C = window.STUDY_CHART;
    if (!C) return;
    const COLORS = { listening: '#338ced', speaking: '#e76624', output: '#00a888', fsi: '#d28e05', drill: '#9887ef', speech: '#d6459b', vocab: '#2bb3c0', class: '#8a94a6' };
    const modes = Object.keys(C.modes);
    const tip = document.getElementById('spTip');
    const pad = n => String(n).padStart(2, '0');
    const ymd = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    const parse = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
    const fmtMin = sec => {
        const m = Math.round(sec / 60);
        return m >= 60 ? `${Math.floor(m / 60)} 小時 ${m % 60} 分` : `${m} 分`;
    };
    const dayTotal = d => Object.values(C.daily[d] || {}).reduce((a, b) => a + b, 0);
    const WEEK = ['日', '一', '二', '三', '四', '五', '六'];

    function showTip(el, html) {
        tip.innerHTML = html;
        tip.hidden = false;
        const panel = document.getElementById('studyPanel').getBoundingClientRect();
        const r = el.getBoundingClientRect();
        const w = tip.offsetWidth;
        let left = r.left - panel.left + r.width / 2 - w / 2;
        left = Math.max(8, Math.min(left, panel.width - w - 8));
        tip.style.left = left + 'px';
        tip.style.top = (r.top - panel.top - tip.offsetHeight - 8) + 'px';
    }
    function hideTip() { tip.hidden = true; }
    function bindTip(el, html) {
        el.addEventListener('mouseenter', () => showTip(el, html));
        el.addEventListener('mouseleave', hideTip);
        el.addEventListener('click', e => { e.stopPropagation(); showTip(el, html); });
    }
    document.addEventListener('click', hideTip);
    function breakdown(byMode) {
        return modes.filter(m => (byMode[m] || 0) > 0)
            .map(m => `<div class="sp-tip-row"><i style="background:${COLORS[m]}"></i>${C.modes[m]}<b>${fmtMin(byMode[m])}</b></div>`).join('');
    }

    // 1. 各模式堆疊條（以目標時數為全長，每 100 小時一個刻度）
    const stack = document.getElementById('spStack');
    const targetSec = C.target * 3600;
    modes.forEach(m => {
        const sec = C.modeSeconds[m] || 0;
        if (!sec) return;
        const seg = document.createElement('div');
        seg.className = 'sp-seg';
        seg.style.width = Math.max(0.4, sec / targetSec * 100) + '%';
        seg.style.background = COLORS[m];
        stack.appendChild(seg);
        bindTip(seg, `<div class="sp-tip-row"><i style="background:${COLORS[m]}"></i>${C.modes[m]}<b>${(sec / 3600).toFixed(1)} 小時</b></div>`);
    });
    for (let h = 100; h < C.target; h += 100) {
        const t = document.createElement('span');
        t.className = 'sp-tick';
        t.style.left = (h / C.target * 100) + '%';
        stack.appendChild(t);
    }
    document.getElementById('spLegend').innerHTML = modes.map(m =>
        `<span><i style="background:${COLORS[m]}"></i>${C.modes[m]} <b>${((C.modeSeconds[m] || 0) / 3600).toFixed(1)}h</b></span>`).join('');

    // 1b. 能力階段：條上標出階段分界、目前階段卡、完整階段表
    const stages = C.stages || [];
    const totalH = Object.values(C.modeSeconds).reduce((a, b) => a + b, 0) / 3600;
    if (stages.length) {
        stack.querySelectorAll('.sp-tick').forEach(t => t.remove());
        const wrap = stack.parentElement;
        stages.forEach(s => {
            if (s.h <= 0 || s.h >= C.target) return;
            const mk = document.createElement('span');
            mk.className = 'sp-mark' + (totalH >= s.h ? ' passed' : '');
            mk.style.left = (s.h / C.target * 100) + '%';
            wrap.appendChild(mk);
        });
        let idx = 0;
        stages.forEach((s, i) => { if (totalH >= s.h) idx = i; });
        const cur = stages[idx], next = stages[idx + 1];
        const examIdx = C.hoursByExam != null ? stages.reduce((k, s, i) => (C.hoursByExam >= s.h ? i : k), 0) : -1;
        let html = `<div>目前階段：<b>${cur.name}</b>${cur.level ? `<span class="lvl">${cur.level}</span>` : ''}</div>`;
        if (next) {
            const pct = Math.min(100, (totalH - cur.h) / (next.h - cur.h) * 100);
            html += `<div class="sp-stage-track"><div style="width:${pct}%"></div></div>` +
                `<div class="next">再練 <b>${(next.h - totalH).toFixed(1)} 小時</b>進入「${next.name}」：${next.can[0]}</div>`;
        } else {
            html += `<div class="next">${C.target} 小時達成！</div>`;
        }
        if (examIdx >= 0) html += `<div class="next">照目前速度，JLPT 前約累積 ${C.hoursByExam} 小時，會到「${stages[examIdx].name}」${stages[examIdx].level ? `（${stages[examIdx].level}）` : ''}。</div>`;
        const SL = C.sentenceLevel;
        if (SL) {
            const lv = SL.solid ? `${SL.solid} 穩固${SL.learning ? `，正在學 ${SL.learning}` : ''}` : (SL.learning ? `正在學 ${SL.learning}` : '還在累積');
            const mat = Object.entries(SL.mature).map(([k, v]) => `${k} ${v}`).join('・');
            html += `<div class="sp-sent">依句子掌握：<b>${SL.tagged ? lv : '句型還沒標級數'}</b><span>已掌握 ${mat} 句</span><a href="analysis.php">看弱點分析</a></div>`;
            const LS = SL.listen;
            html += `<div class="sp-sent">聽解答對率：<b>${LS ? (LS.level ? `${LS.level} 穩固，正在練 ${LS.next}` : `正在練 ${LS.next}`) : '還沒做'}</b><span>${LS ? `${LS.total} 題・答對 ${LS.rate}%${LS.audioMin ? `・實際聽 ${LS.audioMin} 分鐘` : ''}` : '會話與廣播四種題型'}</span><a href="listen.php">去聽解練習</a></div>`;
        }
        document.getElementById('spStageNow').innerHTML = html;
        document.getElementById('spStages').innerHTML = stages.map((s, i) => {
            const cls = i < idx ? 'done' : i === idx ? 'now' : 'later';
            const tags = (i === idx ? '<span class="tag">目前</span>' : '') + (i === examIdx && i !== idx ? '<span class="tag exam">JLPT 前預計</span>' : '');
            return `<div class="sp-st ${cls}"><div class="sp-st-head">${s.h} 小時・${s.name}${s.level ? `<small>${s.level}</small>` : ''}${tags}</div>` +
                `<ul>${s.can.map(c => `<li>${c}</li>`).join('')}</ul></div>`;
        }).join('');
    }

    // 2. 熱力圖：26 週 × 7 天（星期一在最上面）
    const today = parse(C.today);
    const dow = (today.getDay() + 6) % 7; // 0 = 星期一
    const start = new Date(today); start.setDate(today.getDate() - dow - 25 * 7);
    const heat = document.getElementById('spHeat');
    let lastMonth = -1;
    for (let w = 0; w < 26; w++) {
        const col = document.createElement('div');
        col.className = 'sp-col';
        const first = new Date(start); first.setDate(start.getDate() + w * 7);
        const label = document.createElement('span');
        label.className = 'sp-month';
        if (first.getMonth() !== lastMonth) { label.textContent = (first.getMonth() + 1) + '月'; lastMonth = first.getMonth(); }
        col.appendChild(label);
        for (let d = 0; d < 7; d++) {
            const day = new Date(first); day.setDate(first.getDate() + d);
            const cell = document.createElement('i');
            if (day > today) { cell.className = 'future'; col.appendChild(cell); continue; }
            const key = ymd(day), sec = dayTotal(key), min = sec / 60;
            cell.className = min <= 0 ? 'h0' : min < 15 ? 'h1' : min < 30 ? 'h2' : min < 60 ? 'h3' : 'h4';
            if (key === C.today) cell.classList.add('today');
            col.appendChild(cell);
            bindTip(cell, `<div class="sp-tip-date">${day.getMonth() + 1}/${day.getDate()}（${WEEK[day.getDay()]}）</div>` +
                (sec ? `<div class="sp-tip-total">${fmtMin(sec)}</div>${breakdown(C.daily[key])}` : '<div class="sp-tip-total">沒有練習</div>'));
        }
        heat.appendChild(col);
    }

    // 連續天數：今天還沒練就從昨天算起
    let streak = 0;
    const cur = new Date(today);
    if (!dayTotal(C.today)) cur.setDate(cur.getDate() - 1);
    while (dayTotal(ymd(cur)) > 0) { streak++; cur.setDate(cur.getDate() - 1); }
    document.getElementById('spStreak').textContent = streak ? `連續 ${streak} 天` : '';

    // 3. 最近 14 天長條（依模式堆疊）
    const bars = document.getElementById('spBars');
    const days = [];
    for (let i = 13; i >= 0; i--) { const d = new Date(today); d.setDate(today.getDate() - i); days.push(d); }
    const max = Math.max(30 * 60, ...days.map(d => dayTotal(ymd(d))));
    let thisWeek = 0, lastWeek = 0;
    days.forEach((d, i) => {
        const key = ymd(d), sec = dayTotal(key);
        if (i >= 7) thisWeek += sec; else lastWeek += sec;
        const col = document.createElement('div');
        col.className = 'sp-bar';
        const plot = document.createElement('div');
        plot.className = 'sp-bar-plot';
        const fill = document.createElement('div');
        fill.className = 'sp-bar-fill';
        fill.style.height = (sec / max * 100) + '%';
        modes.slice().reverse().forEach(m => {
            const s = (C.daily[key] || {})[m] || 0;
            if (!s) return;
            const seg = document.createElement('div');
            seg.style.flexGrow = s;
            seg.style.background = COLORS[m];
            fill.appendChild(seg);
        });
        plot.appendChild(fill);
        if (sec >= 60) { const v = document.createElement('span'); v.className = 'sp-bar-val'; v.style.bottom = (sec / max * 100) + '%'; v.textContent = Math.round(sec / 60); plot.appendChild(v); }
        const lbl = document.createElement('span');
        lbl.className = 'sp-bar-lbl' + (key === C.today ? ' today' : '');
        lbl.textContent = key === C.today ? '今' : d.getDate();
        col.append(plot, lbl);
        bars.appendChild(col);
        bindTip(col, `<div class="sp-tip-date">${d.getMonth() + 1}/${d.getDate()}（${WEEK[d.getDay()]}）</div>` +
            (sec ? `<div class="sp-tip-total">${fmtMin(sec)}</div>${breakdown(C.daily[key])}` : '<div class="sp-tip-total">沒有練習</div>'));
    });
    let weekText = `最近 7 天 ${fmtMin(thisWeek)}`;
    if (lastWeek > 0) {
        const diff = Math.round((thisWeek - lastWeek) / lastWeek * 100);
        weekText += diff >= 0 ? `，比前 7 天多 ${diff}%` : `，比前 7 天少 ${-diff}%`;
    }
    document.getElementById('spWeek').textContent = weekText;
})();
