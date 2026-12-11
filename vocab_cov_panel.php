<?php
// vocab_cov_panel.php
// 單字覆蓋度熱力圖＋單字趨勢（API 是 vocab_coverage.php）。弱點分析頁和刷單字頁上方共用。
// 引入前可以設：$vcWrapClass 外框的 class；$vcActions = false 不顯示快速篩選／補強（刷單字頁的鍵盤 1–4 會跟篩選衝到）
$vcWrapClass = $vcWrapClass ?? 'card';
$vcActions = $vcActions ?? true;
?>
    <div class="<?= htmlspecialchars($vcWrapClass) ?> vc-panel" id="vcCard">
        <h2>單字覆蓋度 <small><?= CURRENT_LANG === 'en' ? '對照 CEFR 標準單字表（A1–C2）' : '對照 JLPT 標準單字表（N5–N1）' ?>，看每一級會了多少；點格子看字<?= $vcActions ? '，補強可以把常用但還沒碰過的字加進單字卡' : '' ?></small></h2>
        <div id="vcBody" class="muted">正在計算…</div>
        <div id="vcList"></div>
        <div class="vt">
            <div class="vt-head"><h3>單字趨勢</h3>
                <div class="vt-range"><?php foreach ([7 => '7 天', 30 => '30 天', 90 => '90 天', 365 => '1 年'] as $d => $t): ?><button class="btn<?= $d === 30 ? ' on' : '' ?>" data-days="<?= $d ?>"><?= $t ?></button><?php endforeach; ?></div>
            </div>
            <div id="vtBody" class="muted">正在計算…</div>
        </div>
    </div>
    <style>
        .vc-panel h2 { font-size: 1rem; margin: 0 0 12px; display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; }
        .vc-panel h2 small { font-size: 0.78rem; color: var(--text-muted); font-weight: 500; }
        .vc-panel .muted { color: var(--text-muted); }
        .vc-panel .btn { border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 6px 10px; font-size: 0.85rem; cursor: pointer; font-family: inherit; }
        .vc-box { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 16px; margin-bottom: 16px; }
        .vh { width: 100%; border-collapse: separate; border-spacing: 2px; table-layout: fixed; font-size: 0.7rem; }
        .vh th { font-weight: 500; color: var(--text-muted); font-size: 0.65rem; white-space: nowrap; overflow: visible; text-align: left; height: 14px; padding: 0; }
        .vh td { height: 24px; text-align: center; border-radius: 3px; padding: 0; font-weight: 700; }
        .vh td.lv, .vh th.lv { width: 44px; text-align: left; font-weight: 700; font-size: 0.8rem; background: none; }
        .vh td.sum, .vh th.sum { width: 92px; text-align: right; background: none; font-weight: 500; font-size: 0.75rem; white-space: nowrap; padding-left: 6px; }
        @media (max-width: 640px) { .vh.dense td:not(.lv):not(.sum) { color: transparent; } .vh td.sum, .vh th.sum { width: 70px; } }
        .vh tr.pr td.lv { font-weight: 500; color: var(--text-muted); font-size: 0.72rem; }
        .vc-table { width: 100%; border-collapse: separate; border-spacing: 3px; font-size: 0.85rem; }
        .vc-table th { font-size: 0.75rem; color: var(--text-muted); font-weight: 600; text-align: center; padding: 2px 4px; }
        .vc-table td { text-align: center; padding: 8px 4px; border-radius: 4px; }
        .vc-table td.lv { font-weight: 700; text-align: left; padding-left: 6px; white-space: nowrap; }
        .vc-cell { cursor: pointer; }
        .vc-cell:hover { outline: 1px solid var(--primary-color); }
        .vc-cell.on { outline: 2px solid var(--primary-color); }
        .vc-cell small { display: block; font-size: 0.7rem; opacity: 0.8; }
        .vc-fill { display: flex; gap: 4px; justify-content: center; align-items: center; }
        .vc-fill select { padding: 3px; font-size: 0.75rem; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); border-radius: 4px; }
        .vc-words { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 10px; font-size: 0.85rem; max-height: 360px; overflow: auto; padding: 6px 2px; }
        .vc-w { display: inline-flex; gap: 5px; align-items: baseline; }
        .vc-w .r { color: var(--primary-color); font-size: 0.78rem; }
        .vc-w .g { color: var(--text-muted); font-size: 0.75rem; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .vc-add { font-size: 0.72rem; border: 1px solid var(--primary-color); color: var(--primary-color); background: none; border-radius: 999px; padding: 0 8px; cursor: pointer; font-family: inherit; }
        .vc-st { font-size: 0.7rem; color: var(--text-muted); border: 1px solid var(--border-color); border-radius: 999px; padding: 0 6px; }
        .vc-know { border-color: #36b37e; color: #36b37e; margin-left: 4px; }
        .vc-scr { margin-top: 14px; padding: 18px; border: 1px solid var(--border-color); border-radius: 8px; text-align: center; display: flex; flex-direction: column; gap: 12px; align-items: center; }
        .vc-scr-w { font-size: 2.4rem; font-weight: 800; }
        .vc-scr-m { min-height: 1.6em; cursor: pointer; }
        .vc-scr-m .r { color: var(--primary-color); }
        .vc-scr-m .zh { font-size: 1.25rem; font-weight: 700; }
        .vc-scr-b { display: flex; gap: 10px; flex-wrap: wrap; justify-content: center; }
        .vc-scr-b .btn { min-width: 110px; padding: 12px 14px; font-size: 1rem; }
        .vc-b1 { border-color: #36b37e; color: #36b37e; } .vc-b2 { border-color: #ff8f73; color: #ff8f73; }
        @media (max-width: 640px) { .vc-table .hide-s { display: none; } }
        .vc-d { display: block; font-size: 0.68rem; font-weight: 700; }
        .vc-d.up { color: #36b37e; } .vc-d.down { color: #ff8f73; }
        .vt { margin-top: 18px; border-top: 1px solid var(--border-color); padding-top: 12px; }
        .vt-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
        .vt-head h3 { margin: 0; font-size: 1rem; }
        .vt-range { display: flex; gap: 4px; }
        .vt-range .btn { padding: 4px 10px; font-size: 0.8rem; }
        .vt-range .btn.on { border-color: var(--primary-color); color: var(--primary-color); }
        .vt h4 { margin: 14px 0 4px; font-size: 0.85rem; color: var(--text-muted); font-weight: 600; }
        .vt-tbl { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        .vt-tbl th { font-size: 0.75rem; color: var(--text-muted); font-weight: 600; text-align: right; padding: 4px 6px; border-bottom: 1px solid var(--border-color); }
        .vt-tbl td { text-align: right; padding: 6px; border-bottom: 1px solid var(--border-color); }
        .vt-tbl th:first-child, .vt-tbl td:first-child { text-align: left; font-weight: 700; }
        .vt-tbl .z { color: var(--text-muted); opacity: 0.6; }
    </style>
    <script>
    (() => {
        const $ = id => document.getElementById(id);
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const COLORS = { mastered: '54,179,126', learning: '255,171,0', card: '76,154,255', none: '255,86,48' };
        const COLS = ['mastered', 'learning', 'card', 'none'];
        const ACTIONS = <?= $vcActions ? 'true' : 'false' ?>;
        let ST = {}, sel = null, LV = [], TR = null, trDays = 30;
        async function post(data) {
            const fd = new FormData();
            Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
            const j = await (await fetch('vocab_coverage.php', { method: 'POST', body: fd })).json();
            if (!j.success) throw new Error(j.error || '失敗');
            return j;
        }
        const pct = (a, b) => b ? Math.round(a / b * 100) : 0;
        async function load() {
            try {
                const j = await post({ action: 'summary' });
                ST = j.status; LV = j.levels;
                const rows = j.levels.map(l => {
                    const cov = pct(l.mastered + l.learning, l.total);
                    const cells = COLS.map(c => {
                        const share = l.total ? l[c] / l.total : 0;
                        // 顏色深淺＝這一格佔這一級的比例（熱力圖）
                        return `<td class="vc-cell${sel && sel.level === l.level && sel.status === c ? ' on' : ''}${c === 'card' ? ' hide-s' : ''}" data-lv="${l.level}" data-st="${c}" style="background: rgba(${COLORS[c]}, ${(0.08 + share * 0.8).toFixed(2)})">${l[c]}<small>${pct(l[c], l.total)}%</small></td>`;
                    }).join('');
                    return `<tr><td class="lv">${l.level}</td><td class="hide-s">${l.total}</td>${cells}
                        <td style="background: rgba(54,179,126, ${(0.08 + cov / 100 * 0.8).toFixed(2)})"><b>${cov}%</b></td>
                        ${ACTIONS ? `<td><div class="vc-fill">${l.none ? `<button class="btn" data-screen="${l.level}" title="一張一張快速看還沒碰過的字：會／不會／不確定">快速篩選</button><select data-n="${l.level}"><option>10</option><option selected>20</option><option>50</option></select><button class="btn" data-fill="${l.level}">補強</button>` : '<span class="muted">都碰過了</span>'}</div></td>` : ''}</tr>`;
                }).join('');
                $('vcBody').className = '';
                $('vcBody').innerHTML = `<table class="vc-table"><tr><th></th><th class="hide-s">全部</th><th>已掌握</th><th>學習中</th><th class="hide-s">單字卡裡還沒學</th><th>還沒碰過</th><th>覆蓋度</th>${ACTIONS ? '<th>篩選／補強</th>' : ''}</tr>${rows}</table>
                    <p class="muted" style="margin:8px 0 0">覆蓋度＝已掌握＋學習中。已掌握＝刷單字間隔 21 天以上或已斬。你的單字卡共 ${j.cards} 個字，其中約 ${j.outside} 個不在標準表（課本專有的字、錄音／文件的專業單字等）。
                    ${ACTIONS ? '' : '想快速篩選或補強，到<a href="analysis.php#vcCard">弱點分析</a>。'}${ACTIONS ? `補強會請 AI 從這一級還沒碰過的字挑最常用的，加進單字卡當新字（照每天新單字上限慢慢出，重複的不加）。` : ''}標準表來源：<?= CURRENT_LANG === 'en' ? 'CEFR-J Wordlist 1.5（東京外國語大學投野研究室）、Octanove Vocabulary Profile C1/C2' : 'Jonathan Waller 的 JLPT 單字表（tanos.co.uk，非官方推估）' ?>。</p>`;
                drawDeltas();
            } catch (err) { $('vcBody').innerHTML = `<span class="muted">${esc(err.message)}</span>`; }
        }
        // ===== 單字趨勢 =====
        async function loadTrend() {
            try { TR = await post({ action: 'trend', days: trDays }); drawTrend(); drawDeltas(); document.dispatchEvent(new Event('vc-loaded')); }
            catch (err) { $('vtBody').innerHTML = `<span class="muted">${esc(err.message)}</span>`; }
        }
        // 熱力圖每格加「比 7 天前」
        function drawDeltas() {
            if (!TR || !LV.length) return;
            document.querySelectorAll('.vc-d').forEach(x => x.remove());
            LV.forEach(l => COLS.forEach(c => {
                const w = TR.week_ago[l.level]; if (!w) return;
                const d = l[c] - w[c]; if (!d) return;
                const cell = document.querySelector(`.vc-cell[data-lv="${l.level}"][data-st="${c}"]`);
                if (cell) cell.insertAdjacentHTML('beforeend', `<span class="vc-d ${(c === 'none') === (d < 0) ? 'up' : 'down'}" title="比 7 天前">${d > 0 ? '+' : ''}${d}（7 天）</span>`);
            }));
        }
        const md = d => { const [y, m, dd] = d.split('-'); return `${y !== String(new Date().getFullYear()) ? y + '/' : ''}${+m}/${+dd}`; };
        // 進步熱力圖：每一列一個級數，每一格一天（7、30 天）或一週（90 天、1 年）；顏色越深＝那段時間新覆蓋的字越多
        function drawTrend() {
            const t = TR, lvs = Object.keys(t.total), n = t.dates.length, per = n > 31 ? 7 : 1;
            const bk = []; // [起, 迄]（迄＝最後一天往前每 per 天一格）
            for (let e = n - 1; e >= 0; e -= per) bk.unshift([Math.max(0, e - per + 1), e]);
            const gain = (l, [a, z]) => t.covered[l][z] - (a > 0 ? t.covered[l][a - 1] : t.covered_before[l]);
            const G = lvs.map(l => bk.map(x => gain(l, x)));
            const P = bk.map(([a, z]) => t.practice.slice(a, z + 1).reduce((s, p) => ({ r: s.r + p.reviews, n: s.n + p.new }), { r: 0, n: 0 }));
            const gmax = Math.max(1, ...G.flat().map(Math.abs)), pmax = Math.max(1, ...P.map(p => p.r));
            const lab = ([a, z]) => a === z ? md(t.dates[a]) : `${md(t.dates[a])}–${md(t.dates[z])}`;
            const step = Math.ceil(bk.length / 8);
            const head = `<tr><th class="lv"></th>${bk.map(([a], k) => `<th>${(bk.length - 1 - k) % step === 0 ? md(t.dates[a]) : ''}</th>`).join('')}<th class="sum">合計／現在</th></tr>`;
            const rows = lvs.map((l, li) => {
                const tot = G[li].reduce((s, v) => s + v, 0), now = t.coverage[l][n - 1];
                return `<tr><td class="lv">${l}</td>${G[li].map((v, k) => {
                    const bg = v > 0 ? `rgba(54,179,126,${(0.18 + 0.75 * v / gmax).toFixed(2)})` : v < 0 ? `rgba(255,86,48,${(0.18 + 0.6 * -v / gmax).toFixed(2)})` : 'rgba(127,127,127,0.08)';
                    return `<td style="background:${bg}" title="${l}・${lab(bk[k])}：${v > 0 ? '新覆蓋 ' + v : v < 0 ? '少了 ' + -v : '沒有變化'} 個字，覆蓋度 ${t.coverage[l][bk[k][1]]}%">${v || ''}</td>`;
                }).join('')}<td class="sum">${tot > 0 ? '+' : ''}${tot}・<b>${now}%</b></td></tr>`;
            }).join('');
            const prow = `<tr class="pr"><td class="lv">練習</td>${P.map((p, k) => `<td style="background:${p.r ? `rgba(76,154,255,${(0.15 + 0.75 * p.r / pmax).toFixed(2)})` : 'rgba(127,127,127,0.08)'}" title="${lab(bk[k])}：作答 ${p.r} 次，第一次學 ${p.n} 個字"></td>`).join('')}<td class="sum">${P.reduce((s, p) => s + p.r, 0)} 次</td></tr>`;
            const C = t.changes, f = v => v ? `+${v}` : '<span class="z">0</span>';
            const trows = lvs.map(l => {
                const a = t.coverage[l][0], z = t.coverage[l][n - 1], d = Math.round((z - a) * 10) / 10;
                return `<tr><td>${l}</td><td>${f(C[l].added)}</td><td>${f(C[l].started)}</td><td>${f(C[l].mastered)}</td><td>${f(C[l].known)}</td><td>${a}% → <b>${z}%</b> ${d ? `<span class="vc-d ${d > 0 ? 'up' : 'down'}" style="display:inline">${d > 0 ? '+' : ''}${d}</span>` : ''}</td></tr>`;
            }).join('');
            $('vtBody').className = '';
            $('vtBody').innerHTML = `
                <h4>每${per === 1 ? '天' : '週'}新覆蓋幾個字（顏色越深越多；滑鼠移上去看日期和覆蓋度）</h4>
                <table class="vh${bk.length > 16 ? ' dense' : ''}">${head}${rows}${prow}</table>
                <h4>這段期間（${md(t.dates[0])}–${md(t.dates[n - 1])}）各級的變化</h4>
                <table class="vt-tbl"><tr><th>級數</th><th title="新加進單字卡">補充</th><th title="從沒學變成學習中以上">開始學</th><th title="進到已掌握（間隔 21 天以上或斬掉）">進到已掌握</th><th title="斬掉、早就會">斬掉</th><th>覆蓋度</th></tr>${trows}</table>
                <p class="muted" style="margin:6px 0 0;font-size:0.75rem">新覆蓋＝那段時間從還沒學變成學習中或已掌握的標準單字（忘記變回還沒學的算負的）。練習那一列是作答次數（同一輪再出不算）。過去的狀態是照作答紀錄和評分規則回推的${t.first_log ? `，最早的作答紀錄是 ${md(t.first_log.slice(0, 10))}，在那之前只看得到什麼時候加進單字卡` : '，目前還沒有作答紀錄'}；在單字管理重設、解封這類沒有紀錄的動作會有一點誤差。</p>`;
        }
        document.querySelector('.vt-range').addEventListener('click', e => {
            const b = e.target.closest('[data-days]'); if (!b) return;
            document.querySelectorAll('.vt-range .btn').forEach(x => x.classList.toggle('on', x === b));
            trDays = +b.dataset.days; $('vtBody').classList.add('muted'); loadTrend();
        });
        async function showList(level, status) {
            sel = { level, status };
            document.querySelectorAll('.vc-cell').forEach(c => c.classList.toggle('on', c.dataset.lv === level && c.dataset.st === status));
            $('vcList').innerHTML = '<p class="muted">讀取中…</p>';
            try {
                const j = await post({ action: 'list', level, status });
                $('vcList').innerHTML = `<p class="muted" style="margin:12px 0 0">${level}・${ST[status]}：${j.items.length} 個${j.items.length >= 1000 ? '（只列前 1000 個）' : ''}</p>
                    <div class="vc-words">${j.items.map(w => `<span class="vc-w"><b>${esc(w.word)}</b>${w.reading ? `<span class="r">${esc(w.reading)}</span>` : ''}<span class="g" data-zh="${w.zh ? '' : w.id}" title="${esc(w.gloss)}">${esc(w.zh || w.gloss)}</span>${
                        w.status === 'none' ? `<button class="vc-add" data-add="${w.id}">加入</button><button class="vc-add vc-know" data-know="${w.id}">早就會</button>` : (w.card_word && w.card_word !== w.word ? `<span class="vc-st">卡片：${esc(w.card_word)}</span>` : '')}</span>`).join('') || '<span class="muted">沒有。</span>'}</div>`;
                listZh(j.items.filter(w => !w.zh).slice(0, 200).map(w => w.id), sel);
            } catch (err) { $('vcList').innerHTML = `<p class="muted">${esc(err.message)}</p>`; }
        }
        // 清單裡沒有中文的字，一批 40 個請 AI 翻（只翻前 200 個；換清單就停）
        let zhOff = false;
        async function listZh(ids, mySel) {
            for (let k = 0; k < ids.length && !zhOff && sel === mySel; k += 40) {
                try {
                    const j = await post({ action: 'zh', ids: ids.slice(k, k + 40).join(',') });
                    Object.entries(j.zh).forEach(([id, zh]) => { const g = document.querySelector(`.vc-w .g[data-zh="${id}"]`); if (g) { g.textContent = zh; g.dataset.zh = ''; } });
                } catch (err) { if (/migrations/.test(err.message)) zhOff = true; return; }
            }
        }
        $('vcCard').addEventListener('click', async e => {
            const cell = e.target.closest('.vc-cell');
            if (cell) { showList(cell.dataset.lv, cell.dataset.st); return; }
            const add = e.target.closest('[data-add],[data-know]');
            if (add) {
                const know = !!add.dataset.know, id = add.dataset.add || add.dataset.know;
                const pair = add.parentElement.querySelectorAll('[data-add],[data-know]');
                pair.forEach(b => b.disabled = true); add.textContent = know ? '記下中' : '加入中';
                try {
                    const j = await post({ action: know ? 'know' : 'add', id });
                    pair.forEach(b => { if (b !== add) b.remove(); });
                    add.outerHTML = `<span class="vc-st">${j.dup && j.status !== 'known' ? '已經有：' + esc(j.dup) : know ? '早就會（已斬）' : '已加入'}</span>`;
                    load();
                } catch (err) { pair.forEach(b => b.disabled = false); add.textContent = know ? '早就會' : '加入'; alert('失敗：' + err.message); }
                return;
            }
            const scr = e.target.closest('[data-screen]');
            if (scr) { startScreen(scr.dataset.screen); return; }
            const fill = e.target.closest('[data-fill]');
            if (fill) {
                const level = fill.dataset.fill, n = document.querySelector(`select[data-n="${level}"]`).value;
                if (!confirm(`請 AI 從 ${level} 還沒碰過的字挑 ${n} 個最常用的，加進單字卡？`)) return;
                fill.disabled = true; fill.textContent = 'AI 挑選中…';
                try {
                    const j = await post({ action: 'fill', level, n });
                    alert(j.added.length ? `已加入 ${j.added.length} 個字：${j.added.join('、')}${j.skipped ? `\n（${j.skipped} 個單字卡裡已經有，沒有重複加）` : ''}\n到刷單字就會當新字出現。` : '沒有加入新的字。');
                    await load();
                    if (sel) showList(sel.level, sel.status);
                } catch (err) { alert('補強失敗：' + err.message); fill.disabled = false; fill.textContent = '補強'; }
            }
        });
        // ===== 快速篩選：一張一張看這一級還沒碰過的字 =====
        // 會（1 或 J）：早就會，斬掉算已掌握；不會（2 或 K）：加進單字卡排著學；不確定（3 或 L）：跳過；空白鍵看意思
        let SC = null;
        async function startScreen(level) {
            $('vcList').innerHTML = '<p class="muted">讀取中…</p>';
            try {
                const j = await post({ action: 'list', level, status: 'none' });
                if (!j.items.length) { $('vcList').innerHTML = `<p class="muted">${level} 沒有還沒碰過的字了。</p>`; return; }
                SC = { level, items: j.items, i: 0, show: false, n: { know: 0, add: 0, skip: 0 }, chain: Promise.resolve(), fails: 0, hist: [], zhBusy: false, zhErr: '' };
                drawScreen();
                screenZh();
                $('vcList').scrollIntoView({ behavior: 'smooth', block: 'start' });
            } catch (err) { $('vcList').innerHTML = `<p class="muted">${esc(err.message)}</p>`; }
        }
        function drawScreen() {
            const w = SC.items[SC.i];
            const done = `會 ${SC.n.know}・不會 ${SC.n.add}・跳過 ${SC.n.skip}${SC.fails ? `・<span style="color:var(--danger-color)">${SC.fails} 個沒存到</span>` : ''}`;
            if (!w) {
                $('vcList').innerHTML = `<div class="vc-scr"><p><b>${SC.level} 篩選完了</b></p><p class="muted">${done}</p><div class="vc-scr-b"><button class="btn" data-scr="back">上一個（Backspace）</button><button class="btn" data-scr="close">回到熱力圖</button></div></div>`;
                SC.chain.then(load);
                return;
            }
            $('vcList').innerHTML = `<div class="vc-scr">
                <div class="muted">${SC.level} 快速篩選・${SC.i + 1} / ${SC.items.length}・${done}</div>
                <div class="vc-scr-w">${esc(w.word)}</div>
                <div class="vc-scr-m">${SC.show ? `${w.reading ? `<span class="r">${esc(w.reading)}</span> ` : ''}<span class="zh">${w.zh ? esc(w.zh) : SC.zhErr ? '' : '<span class="muted">翻譯中…</span>'}</span>${w.gloss ? ` <span class="muted">${esc(w.gloss)}</span>` : ''}` : '<span class="muted">空白鍵或點這裡看意思</span>'}</div>
                ${SC.zhErr && SC.show ? `<div class="muted" style="font-size:0.75rem">${esc(SC.zhErr)}</div>` : ''}
                <div class="vc-scr-b">
                    <button class="btn vc-b1" data-scr="know">會（1）</button>
                    <button class="btn vc-b2" data-scr="add">不會（2）</button>
                    <button class="btn" data-scr="skip">不確定（3）</button>
                </div>
                <div class="muted" style="font-size:0.75rem">會：斬掉、算已掌握，不會出現在刷單字。不會：加進單字卡，刷單字時當新字出現。按太快按錯了，按「上一個」回去重選。</div>
                <div class="vc-scr-b" style="margin-top:6px">${SC.hist.length ? '<button class="btn" data-scr="back">上一個（Backspace）</button>' : ''}<button class="btn" data-scr="close">結束篩選</button></div>
            </div>`;
        }
        function answer(kind) {
            if (!SC || !SC.items[SC.i]) return;
            const w = SC.items[SC.i];
            SC.n[kind]++;
            let p = null;
            if (kind !== 'skip') {
                // 背景依序存，失敗重試；結果留著給「上一個」還原用
                p = SC.chain.then(async () => {
                    for (let t = 0; t < 3; t++) {
                        try { return await post({ action: kind === 'know' ? 'know' : 'add', id: w.id }); }
                        catch (e) { if (t === 2) { SC.fails++; return null; } await new Promise(r => setTimeout(r, 800)); }
                    }
                });
                SC.chain = p;
            }
            SC.hist.push({ i: SC.i, kind, p });
            SC.i++; SC.show = false;
            drawScreen();
            screenZh();
        }
        // 上一個：回到前一個字，剛剛存的那一下還原（新建的卡刪掉、改成斬掉的改回來）
        function back() {
            if (!SC || !SC.hist.length) return;
            const h = SC.hist.pop();
            SC.i = h.i; SC.n[h.kind]--; SC.show = false;
            if (h.p) {
                SC.chain = SC.chain.then(async () => {
                    const j = await h.p;
                    if (!j) { SC.fails = Math.max(0, SC.fails - 1); return; }
                    if (!j.undo) return;
                    for (let t = 0; t < 3; t++) {
                        try { await post({ action: 'undo', card_id: j.card_id, how: j.undo }); return; }
                        catch (e) { if (t === 2) SC.fails++; else await new Promise(r => setTimeout(r, 800)); }
                    }
                });
            }
            drawScreen();
        }
        // 預先翻接下來 30 個字的中文（一次一批 40 個）
        async function screenZh() {
            const s = SC;
            if (!s || s.zhBusy || s.zhErr) return;
            const ids = s.items.slice(s.i, s.i + 30).filter(w => !w.zh && !w.zhTried).map(w => w.id);
            if (!ids.length) return;
            const more = s.items.slice(s.i, s.i + 60).filter(w => !w.zh && !w.zhTried).map(w => w.id).slice(0, 40);
            s.zhBusy = true;
            try {
                const j = await post({ action: 'zh', ids: more.join(',') });
                s.items.forEach(w => { if (more.includes(w.id)) { w.zhTried = true; if (j.zh[w.id]) w.zh = j.zh[w.id]; } });
            } catch (err) {
                if (/migrations/.test(err.message)) s.zhErr = err.message;
                else s.items.forEach(w => { if (more.includes(w.id)) w.zhTried = true; });
            }
            s.zhBusy = false;
            if (SC === s) { if (s.show) drawScreen(); screenZh(); }
        }
        $('vcList').addEventListener('click', e => {
            const b = e.target.closest('[data-scr]');
            if (b) {
                if (b.dataset.scr === 'close') { const s = SC; SC = null; $('vcList').innerHTML = ''; (s ? s.chain : Promise.resolve()).then(load); }
                else if (b.dataset.scr === 'back') back();
                else answer(b.dataset.scr);
                return;
            }
            if (SC && e.target.closest('.vc-scr-m')) { SC.show = true; drawScreen(); }
        });
        document.addEventListener('keydown', e => {
            if (!SC || e.target.closest('input, select, textarea')) return;
            if (e.key === 'Backspace') { e.preventDefault(); back(); return; }
            if (!SC.items[SC.i]) return;
            const k = e.key.toLowerCase();
            if (k === '1' || k === 'j') answer('know');
            else if (k === '2' || k === 'k') answer('add');
            else if (k === '3' || k === 'l') answer('skip');
            else if (k === ' ') { e.preventDefault(); SC.show = true; drawScreen(); }
        });

        load().then(loadTrend);
    })();
    </script>

