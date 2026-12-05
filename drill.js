// drill.js
// 主題特訓的共用流程：選主題 → 產生題目 → 四選一／聽音選答案／自己念 → 記錄 → 結果
// 頁面要先定義 WORDS (課本資料庫的動詞與形容詞) 與 STATS (最近 60 天每一題的作答統計)

let currentTopic = 'verb';
let queue = [], qIndex = 0, correctCount = 0, answeredCount = 0, wrongItems = [], current = null, shownAt = 0, answered = false;
const audio = new Audio();

// ===== 學習時數：只算有在作答的時間，兩次操作間隔超過 90 秒的部分不算（離開去做別的事） =====
const IDLE_CAP_MS = 90 * 1000;
let activeMs = 0, lastActiveAt = 0, roundMs = 0;
function touchActive() {
    const now = Date.now();
    if (lastActiveAt) { const d = Math.min(now - lastActiveAt, IDLE_CAP_MS); activeMs += d; roundMs += d; }
    lastActiveAt = now;
}
function flushStudyTime() {
    if (lastActiveAt) touchActive();
    lastActiveAt = 0;
    const sec = Math.round(activeMs / 1000);
    if (sec <= 5) return;
    activeMs = 0;
    const fd = new FormData();
    fd.append('action', 'save_time');
    fd.append('duration_sec', sec);
    if (!(navigator.sendBeacon && navigator.sendBeacon('drill_api.php', fd))) fetch('drill_api.php', { method: 'POST', body: fd, keepalive: true }).catch(() => {});
}
// 切到別的分頁、關掉頁面時先把時間存起來
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') flushStudyTime(); });
window.addEventListener('pagehide', flushStudyTime);


const GROUP_NAME = { 1: '第一類', 2: '第二類', 3: '第三類' };
const TE_RULE = { 'う': 'う・つ・る → って', 'つ': 'う・つ・る → って', 'る': 'う・つ・る → って', 'む': 'む・ぶ・ぬ → んで', 'ぶ': 'む・ぶ・ぬ → んで', 'ぬ': 'む・ぶ・ぬ → んで', 'く': 'く → いて (行く例外：行って)', 'ぐ': 'ぐ → いで', 'す': 'す → して' };

// 每個主題的勾選項目：value、顯示文字、是否預設勾選、用來算正確率的題目代號比對
const CHIP_SETS = {
    verb: Object.entries(VerbDrill.FORMS).map(([k, f]) => ({ value: k, label: f.label, on: ['te', 'nai', 'ta', 'dict'].includes(k), match: key => key.startsWith('verb:') && key.endsWith(':' + k) })),
    adj: Object.entries(DrillTopics.ADJ_FORMS).map(([k, f]) => ({ value: k, label: f.label, on: ['nai', 'ta', 'nakatta', 'te'].includes(k), match: key => key.startsWith('adj:') && key.endsWith(':' + k) })),
    numberKinds: [
        { value: 'small', label: '11〜99', on: false },
        { value: 'big', label: '百・千・萬', on: true },
        { value: 'price', label: '價錢 (〜円)', on: true },
    ].map(c => Object.assign(c, { match: key => key.startsWith(c.value + ':') })),
    counters: Object.entries(DrillTopics.COUNTERS).map(([k, c]) => ({ value: k, label: c.label, on: ['tsu', 'nin', 'hon', 'mai', 'hiki'].includes(k), match: key => key.startsWith(`counter:${k}:`) })),
    dateKinds: [
        { value: 'month', label: '月份', on: true },
        { value: 'day', label: '日期 (1〜31日)', on: true },
        { value: 'week', label: '星期', on: true },
        { value: 'fulldate', label: '完整日期 (4月8日（火）)', on: false },
        { value: 'time', label: '時刻 (7:40)', on: true },
    ].map(c => Object.assign(c, { match: key => key.startsWith(c.value + ':') })),
    familySides: [
        { value: 'mine', label: '自己家 (謙稱)', on: true, match: key => key.startsWith('family:') && key.endsWith(':mine') },
        { value: 'yours', label: '對方家 (尊稱)', on: true, match: key => key.startsWith('family:') && key.endsWith(':yours') },
    ],
    relTime: Object.entries(DrillMore.REL_TIME).map(([k, c]) => ({ value: k, label: c.label, on: ['day', 'week', 'month', 'year'].includes(k), match: key => key.startsWith(`rel:${k}:`) })),
    periodKinds: Object.entries(DrillMore.PERIOD_KINDS).map(([k, c]) => ({ value: k, label: c.label, on: k !== 'year', match: key => k === 'freq' ? key.startsWith('freq:') : key.startsWith(`dur:${k}:`) })),
    kosoado: Object.entries(DrillMore.KOSOADO).map(([k, c]) => ({ value: k, label: c.label, on: ['thing', 'noun', 'place', 'dir'].includes(k), match: key => key.startsWith(`ko:${k}:`) })),
    colorKinds: Object.entries(DrillVocab.COLOR_KINDS).map(([k, c]) => ({ value: k, label: c.label, on: true, match: key => key.startsWith(`col:${k}:`) })),
    adjWordKinds: Object.entries(DrillVocab.ADJ_KINDS).map(([k, c]) => ({ value: k, label: c.label, on: true, match: key => key.startsWith(`adjw:${k === 'opposite' ? 'opp' : k}:`) })),
    enIrr: Object.entries(DrillEn.IRR_FORMS).map(([k, c]) => ({ value: k, label: c.label, on: true, match: key => key.startsWith(`enirr:${k}:`) })),
    enCmp: Object.entries(DrillEn.CMP_FORMS).map(([k, c]) => ({ value: k, label: c.label, on: true, match: key => key.startsWith(`encmp:${k}:`) })),
    enWord: Object.entries(DrillEn.WORD_KINDS).map(([k, c]) => ({ value: k, label: c.label, on: true, match: key => key.startsWith(`enword:${k === 'opposite' ? 'opp' : k}:`) })),
    positionDirs: [
        { value: 'say', label: '看中文說日文', on: true, match: key => key.startsWith('pos:say:') },
        { value: 'read', label: '看漢字選讀音', on: false, match: key => key.startsWith('pos:read:') },
    ],
};

function accuracyFor(match) {
    let n = 0, wrong = 0;
    for (const [k, s] of Object.entries(STATS)) {
        if (match(k)) { n += s.n; wrong += s.wrong; }
    }
    return n ? Math.round((1 - wrong / n) * 100) : null;
}

function initDrill() {
    document.querySelectorAll('[data-chips]').forEach(box => {
        (CHIP_SETS[box.dataset.chips] || []).forEach(c => {
            const acc = accuracyFor(c.match);
            const label = document.createElement('label');
            label.className = 'chip';
            label.innerHTML = `<input type="checkbox" value="${c.value}" ${c.on ? 'checked' : ''}>${c.label}` +
                (acc !== null ? ` <span class="acc" style="color: ${acc < 70 ? 'var(--danger-color)' : 'var(--text-muted)'}">${acc}%</span>` : '');
            box.appendChild(label);
        });
    });
    if (Object.keys(STATS).length) document.getElementById('statNote').innerText = '(勾選項目旁的百分比是最近 60 天的正確率)';
    let saved = null;
    try { saved = localStorage.getItem(DRILL_LANG === 'en' ? 'drillTopicEn' : 'drillTopic'); } catch (e) {}
    // 日文、英文的主題不一樣：記住的主題不在這個語言就選第一個
    selectTopic(saved && document.querySelector(`.topic[data-topic="${saved}"]`) ? saved : document.querySelector('.topic').dataset.topic);
}

function selectTopic(topic) {
    currentTopic = topic;
    try { localStorage.setItem(DRILL_LANG === 'en' ? 'drillTopicEn' : 'drillTopic', topic); } catch (e) {}
    document.querySelectorAll('.topic').forEach(t => t.classList.toggle('on', t.dataset.topic === topic));
    document.querySelectorAll('.topic-panel').forEach(p => p.style.display = p.dataset.topic === topic ? '' : 'none');
    // 聽音選答案只適合數字、日期這類「聽到要知道是哪一個」的主題
    const listenOk = ['number', 'date', 'reltime', 'period'].includes(topic);
    document.getElementById('listenModeChip').style.display = listenOk ? '' : 'none';
    const listenRadio = document.querySelector('input[name="answerMode"][value="listen"]');
    if (!listenOk && listenRadio.checked) document.querySelector('input[name="answerMode"][value="choice"]').checked = true;
}

const checkedValues = selector => [...document.querySelectorAll(selector + ' input:checked')].map(c => c.value);

function shuffle(a) { for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; }

// 題目顯示的動詞：課本寫的是辭書形時，考辭書形就改給ます形（反過來也一樣），不會題目等於答案
function verbPrompt(raw, v, form) {
    const from = form === 'dict' ? 'masu' : form === 'masu' ? 'dict' : '';
    const word = String(raw.word || '').trim();
    if (from) {
        const target = VerbDrill.conjugate(v.dictKana, v.group, form);
        const isTarget = word === VerbDrill.withKanji(v, target) || word === target || (raw.reading || '') === target;
        if (isTarget || form === 'dict') {
            const kana = VerbDrill.conjugate(v.dictKana, v.group, from);
            const shown = VerbDrill.withKanji(v, kana);
            return { main: shown, sub: shown !== kana ? kana : '' };
        }
    }
    return { main: raw.word, sub: raw.reading || '' };
}

// 課本式的解析：從ます形出發，列出這一類動詞的變化表，標出這個動詞的那一列與變化的假名
const VR_ROWS = [ // ます形語尾 → 辭書形語尾
    ['い', 'う'], ['ち', 'つ'], ['り', 'る'], ['み', 'む'], ['び', 'ぶ'], ['に', 'ぬ'], ['き', 'く'], ['ぎ', 'ぐ'], ['し', 'す'],
];
const VR_A = { 'う': 'わ', 'つ': 'た', 'る': 'ら', 'む': 'ま', 'ぶ': 'ば', 'ぬ': 'な', 'く': 'か', 'ぐ': 'が', 'す': 'さ' };
const VR_E = { 'う': 'え', 'つ': 'て', 'る': 'れ', 'む': 'め', 'ぶ': 'べ', 'ぬ': 'ね', 'く': 'け', 'ぐ': 'げ', 'す': 'せ' };
const VR_O = { 'う': 'お', 'つ': 'と', 'る': 'ろ', 'む': 'も', 'ぶ': 'ぼ', 'ぬ': 'の', 'く': 'こ', 'ぐ': 'ご', 'す': 'そ' };
function verbRuleHtml(v, form, answerKana) {
    const box = t => `<span class="vr-box">${t}</span>`;
    const masuKana = VerbDrill.conjugate(v.dictKana, v.group, 'masu');
    const masu = VerbDrill.withKanji(v, masuKana);
    const answer = VerbDrill.withKanji(v, answerKana);
    const label = VerbDrill.FORMS[form].label;
    const head = `<div class="vr-head"><span class="vr-tag">${v.group}グループ</span>${label}</div>`;
    const ex = `<div class="vr-ex">${form === 'masu' ? VerbDrill.withKanji(v, v.dictKana) : masu} → <b>${answer}</b></div>`;
    const last = v.dictKana.slice(-1);
    const isIku = v.dictKana === 'いく' || v.dictKana.endsWith('でいく');
    const isAru = v.dictKana === 'ある';
    let line = '', rows = [], note = '';
    if (v.group === 1) {
        const te = { 'う': 'って', 'つ': 'って', 'る': 'って', 'む': 'んで', 'ぶ': 'んで', 'ぬ': 'んで', 'く': 'いて', 'ぐ': 'いで', 'す': 'して' };
        const spec = {
            masu: { line: 'V -u → V -iます', to: (i, u) => [`-${box(u)}`, `-${box(i)}ます`] },
            dict: { line: 'V -iます → V -u', to: (i, u) => [`-${box(i)}ます`, `-${box(u)}`] },
            nai: { line: 'V -iます → V -aない', to: (i, u) => [`-${box(i)}ます`, `-${box(VR_A[u])}ない`] },
            nakatta: { line: 'V -iます → V -aなかった', to: (i, u) => [`-${box(i)}ます`, `-${box(VR_A[u])}なかった`] },
            potential: { line: 'V -iます → V -eる', to: (i, u) => [`-${box(i)}ます`, `-${box(VR_E[u])}る`] },
            volitional: { line: 'V -iます → V -oう', to: (i, u) => [`-${box(i)}ます`, `-${box(VR_O[u])}う`] },
            te: { line: '看ます形前面那個假名決定音便', to: (i, u) => [`-${box(i)}ます（V-${u}）`, `-${box(te[u])}`] },
            ta: { line: '看ます形前面那個假名決定音便', to: (i, u) => [`-${box(i)}ます（V-${u}）`, `-${box(te[u].replace('て', 'た').replace('で', 'だ'))}`] },
        }[form];
        line = spec.line;
        rows = VR_ROWS.map(([i, u]) => ({ on: u === last && !(isIku && (form === 'te' || form === 'ta')) && !(isAru && (form === 'nai' || form === 'nakatta')), cells: spec.to(i, u) }));
        if (form === 'te' || form === 'ta') note = `※行きます → 行っ${form === 'te' ? 'て' : 'た'}（例外）`;
        if (form === 'nai' || form === 'nakatta') note = `※あります → ${form === 'nai' ? 'ない' : 'なかった'}`;
        if ((isIku && (form === 'te' || form === 'ta')) || (isAru && (form === 'nai' || form === 'nakatta'))) note = `<b class="vr-on-text">${note}</b>（這題就是例外）`;
    } else if (v.group === 2) {
        const suf = { masu: ['る', 'ます'], dict: ['ます', 'る'], te: ['ます', 'て'], ta: ['ます', 'た'], nai: ['ます', 'ない'], nakatta: ['ます', 'なかった'], potential: ['ます', 'られる'], volitional: ['ます', 'よう'] }[form];
        line = `V -${suf[0]} → V -${suf[1]}`;
        rows = [{ on: true, cells: [`-${box(suf[0])}`, `-${box(suf[1])}`] }];
        note = '去掉ます（或る），直接接上去，前面不變';
    } else {
        const suru = { masu: 'します', dict: 'する', te: 'して', ta: 'した', nai: 'しない', nakatta: 'しなかった', potential: 'できる', volitional: 'しよう' };
        const kuru = { masu: 'きます', dict: 'くる', te: 'きて', ta: 'きた', nai: 'こない', nakatta: 'こなかった', potential: 'こられる', volitional: 'こよう' };
        const isKuru = v.dictKana.endsWith('くる');
        line = '不規則（irregular），整組背';
        rows = [
            { on: !isKuru, cells: [form === 'masu' ? 'する' : 'します', suru[form]] },
            { on: isKuru, cells: [form === 'masu' ? '来る（くる）' : '来ます（きます）', `来${kuru[form].slice(1)}（${kuru[form]}）`] },
        ];
    }
    const table = `<div class="vr-table">${rows.map(r => `<div class="vr-row${r.on ? ' on' : ''}"><span>${r.cells[0]}</span><span class="vr-arrow">→</span><span>${r.cells[1]}</span></div>`).join('')}</div>`;
    return `<div class="vr">${head}<div class="vr-line">${line}</div>${ex}${table}${note ? `<div class="vr-note">${note}</div>` : ''}</div>`;
}

// 把課本資料庫的動詞轉成共用的題目格式
function verbItems(lessonIds, forms) {
    const items = [];
    WORDS.forEach(raw => {
        if (raw.part_of_speech !== '動詞' || !lessonIds.includes(String(raw.lesson_id))) return;
        const v = VerbDrill.normalize(raw);
        if (!v) return;
        forms.forEach(form => {
            if (!VerbDrill.supports(v, form)) return;
            const kana = VerbDrill.conjugate(v.dictKana, v.group, form);
            if (!kana) return;
            const display = VerbDrill.withKanji(v, kana);
            const rule = verbRuleHtml(v, form, kana);
            items.push({
                key: `verb:${raw.id}:${form}`,
                ...verbPrompt(raw, v, form),
                cue: `→ ${VerbDrill.FORMS[form].label}`,
                answer: display, kana,
                wrongs: VerbDrill.distractors(v, form, kana).map(k => VerbDrill.withKanji(v, k)).filter(d => d !== display),
                rule,
                tag: GROUP_NAME[v.group],
            });
        });
    });
    return items;
}

function buildItems(count) {
    const t = currentTopic;
    if (t === 'verb' || t === 'adj') {
        const lessonIds = [...document.querySelectorAll(`.lesson-pick-${t}:checked`)].map(c => c.value);
        const forms = checkedValues(`[data-chips="${t}"]`);
        if (!document.querySelector(`.lesson-pick-${t}`)) return { error: '課本資料庫裡還沒有可以出題的單字。' };
        if (!lessonIds.length) return { error: '請至少勾選一課。' };
        if (!forms.length) return { error: '請至少勾選一種變化。' };
        if (t === 'verb') return { items: verbItems(lessonIds, forms) };
        const adjs = WORDS.filter(w => (w.part_of_speech === 'い形容詞' || w.part_of_speech === 'な形容詞') && lessonIds.includes(String(w.lesson_id)));
        return { items: DrillTopics.adjItems(adjs, forms) };
    }
    if (t === 'number') {
        const kinds = checkedValues('[data-chips="numberKinds"]');
        const counters = checkedValues('[data-chips="counters"]');
        if (!kinds.length && !counters.length) return { error: '請至少勾選一項。' };
        return { items: [...(kinds.length ? DrillTopics.numberItems(kinds, count) : []), ...DrillTopics.counterItems(counters)] };
    }
    if (t === 'date') {
        const kinds = checkedValues('[data-chips="dateKinds"]');
        if (!kinds.length) return { error: '請至少勾選一項。' };
        return { items: DrillTopics.dateItems(kinds) };
    }
    if (t === 'family') {
        const sides = checkedValues('[data-chips="familySides"]');
        if (!sides.length) return { error: '請至少勾選一邊。' };
        return { items: DrillTopics.familyItems(sides) };
    }
    if (t === 'reltime') {
        const groups = checkedValues('[data-chips="relTime"]');
        if (!groups.length) return { error: '請至少勾選一項。' };
        return { items: DrillMore.relTimeItems(groups) };
    }
    if (t === 'period') {
        const kinds = checkedValues('[data-chips="periodKinds"]');
        if (!kinds.length) return { error: '請至少勾選一項。' };
        return { items: DrillMore.periodItems(kinds) };
    }
    if (t === 'kosoado') {
        const groups = checkedValues('[data-chips="kosoado"]');
        const dirs = checkedValues('[data-chips="positionDirs"]');
        if (!groups.length && !dirs.length) return { error: '請至少勾選一項。' };
        return { items: [...DrillMore.kosoadoItems(groups), ...DrillMore.positionItems(dirs)] };
    }
    const need = (sel, fn) => { const v = checkedValues(`[data-chips="${sel}"]`); return v.length ? { items: fn(v) } : { error: '請至少勾選一項。' }; };
    if (t === 'color') return need('colorKinds', DrillVocab.colorItems);
    if (t === 'adjword') return need('adjWordKinds', DrillVocab.adjWordItems);
    if (t === 'en_irr') return need('enIrr', DrillEn.irrItems);
    if (t === 'en_cmp') return need('enCmp', DrillEn.cmpItems);
    if (t === 'en_word') return need('enWord', DrillEn.wordItems);
    if (t === 'en_emo') return { items: DrillEn.emoItems() };
    if (t === 'en_prep') return { items: DrillEn.prepItems() };
    return { error: '未知的主題' };
}

// 依過去答錯比例加權抽題：沒練過的稍微優先，常錯的明顯優先；同一題不重複 (題目不夠才重複)
function weightedPick(pool, count) {
    const seen = new Set();
    const items = [];
    pool.forEach(it => { if (!seen.has(it.key)) { seen.add(it.key); items.push(it); } });
    const weighted = items.map(it => {
        const s = STATS[it.key];
        return { it, w: s ? 1 + 4 * (s.wrong / s.n) : 1.5 };
    });
    const picked = [];
    while (picked.length < count && weighted.length) {
        const total = weighted.reduce((t, x) => t + x.w, 0);
        let r = Math.random() * total;
        let idx = weighted.findIndex(x => (r -= x.w) <= 0);
        if (idx < 0) idx = weighted.length - 1;
        picked.push(weighted[idx].it);
        weighted.splice(idx, 1);
    }
    while (picked.length < count && items.length) picked.push(items[Math.floor(Math.random() * items.length)]);
    return picked;
}

function answerMode() {
    const el = document.querySelector('input[name="answerMode"]:checked');
    return el ? el.value : 'choice';
}

function startDrill(items) {
    if (!items) {
        const count = parseInt(document.querySelector('input[name="count"]:checked').value, 10);
        const res = buildItems(count);
        if (res.error) return alert(res.error);
        let pool = res.items;
        if (answerMode() === 'listen') pool = pool.filter(it => it.listen);
        if (!pool.length) return alert('這些設定出不了題目。動詞、形容詞請確認課本資料庫裡的讀音和分類都有填。');
        items = weightedPick(pool, count);
    }
    queue = items.slice();
    qIndex = 0; correctCount = 0; answeredCount = 0; wrongItems = [];
    roundMs = 0;
    lastActiveAt = Date.now();
    document.getElementById('setupScreen').style.display = 'none';
    document.getElementById('endScreen').style.display = 'none';
    document.getElementById('drillScreen').style.display = 'block';
    showQuestion();
}

function tts(text, force = false) {
    if (!force && !document.getElementById('autoSpeak').checked) return;
    const fd = new FormData();
    fd.append('text', text);
    fd.append('lang', DRILL_LANG === 'en' ? 'en-US' : 'ja-JP');
    fetch('api.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
        if (d.audioUrl) { audio.src = d.audioUrl; audio.play().catch(() => {}); }
    }).catch(() => {});
}

function playCurrent() { if (current) tts(current.kana, true); }

function showQuestion() {
    if (qIndex >= queue.length) return finishDrill();
    current = queue[qIndex];
    answered = false;
    const mode = answerMode();
    const listen = mode === 'listen' && current.listen;
    document.getElementById('progText').innerText = `第 ${qIndex + 1} / ${queue.length} 題`;
    document.getElementById('scoreText').innerText = answeredCount ? `答對 ${correctCount} / ${answeredCount}` : '';
    document.getElementById('progBar').style.width = `${qIndex / queue.length * 100}%`;
    document.getElementById('listenBox').style.display = listen ? 'block' : 'none';
    document.getElementById('promptWord').innerText = listen ? '聽到的是哪一個？' : current.main;
    document.getElementById('promptWord').style.fontSize = listen ? '1.4rem' : (current.main.length > 24 ? '1.25rem' : current.main.length > 12 ? '1.6rem' : '');
    document.getElementById('promptReading').innerText = listen ? '' : (current.sub || '');
    document.getElementById('promptForm').innerText = listen ? '' : (current.cue || '');
    document.getElementById('feedback').style.display = 'none';
    document.getElementById('nextBtn').style.display = 'none';

    const opts = document.getElementById('options');
    const speakBox = document.getElementById('speakBox');
    if (mode === 'speak') {
        opts.style.display = 'none';
        speakBox.style.display = 'block';
        document.getElementById('revealBtn').style.display = 'block';
        document.getElementById('speakAnswer').style.display = 'none';
    } else {
        speakBox.style.display = 'none';
        opts.style.display = 'grid';
        const right = listen ? current.listen.answer : current.answer;
        const pool = listen ? current.listen.wrongs : current.wrongs;
        const wrongs = shuffle([...new Set(pool)].filter(w => w && w !== right)).slice(0, 3);
        opts.innerHTML = '';
        shuffle([right, ...wrongs]).forEach(c => {
            const b = document.createElement('button');
            b.className = 'option';
            b.innerText = c;
            if (c.length > 9) b.style.fontSize = '0.95rem';
            b.onclick = () => choose(b, c, right);
            opts.appendChild(b);
        });
        if (listen) tts(current.kana, true);
    }
    shownAt = Date.now();
}

function topicOfKey(key) {
    const p = key.split(':')[0];
    if (p === 'verb' || p === 'adj' || p === 'family') return p;
    if (['small', 'big', 'price', 'counter'].includes(p)) return 'number';
    if (p === 'rel') return 'reltime';
    if (p === 'dur' || p === 'freq') return 'period';
    if (p === 'ko' || p === 'pos') return 'kosoado';
    if (p === 'col') return 'color';
    if (p === 'adjw') return 'adjword';
    const en = { enirr: 'en_irr', encmp: 'en_cmp', enemo: 'en_emo', enprep: 'en_prep', enword: 'en_word' };
    if (en[p]) return en[p];
    return 'date';
}

// 答案後面補讀音；答案已經帶讀音、或是英文（kana 是要念的整句）就不再補
function withKana(it) {
    if (DRILL_LANG === 'en' || it.answer === it.kana || it.answer.includes(`（${it.kana}）`)) return it.answer;
    return `${it.answer}（${it.kana}）`;
}

function record(isCorrect, userAnswer, rightAnswer) {
    const ms = Date.now() - shownAt;
    touchActive();
    answeredCount++;
    if (isCorrect) correctCount++;
    else if (!wrongItems.some(w => w.key === current.key)) wrongItems.push(current);
    const fd = new FormData();
    fd.append('action', 'log');
    fd.append('topic', topicOfKey(current.key));
    fd.append('item_key', current.key);
    fd.append('prompt', `${current.main} ${current.cue || ''}`.trim());
    fd.append('answer', rightAnswer);
    fd.append('user_answer', userAnswer);
    fd.append('is_correct', isCorrect ? 1 : 0);
    fd.append('response_ms', ms);
    fetch('drill_api.php', { method: 'POST', body: fd }).catch(() => {});

    // 答錯的題目在 3 題後再考一次 (同一題最多重考一次)
    if (!isCorrect && !current.retried) {
        queue.splice(Math.min(queue.length, qIndex + 4), 0, Object.assign({}, current, { retried: true }));
    }

    const listen = answerMode() === 'listen' && current.listen;
    const fb = document.getElementById('feedback');
    fb.className = 'feedback ' + (isCorrect ? 'ok' : 'ng');
    const full = listen ? `${current.listen.answer}（${current.kana}）` : withKana(current);
    fb.innerHTML = (isCorrect ? `答對了！${listen ? full : ''}` : `正確答案是 <b>${full}</b>，等一下會再考一次。`) +
        (current.rule ? `<div style="margin-top: 6px;">${current.rule}</div>` : '');
    fb.style.display = 'block';
    if (listen) {
        document.getElementById('promptWord').innerText = current.main;
    } else if (answerMode() !== 'speak') {
        tts(current.kana); // 念出來模式在看答案時已經念過
    }

    if (isCorrect) {
        const me = current;
        setTimeout(() => { if (answered && current === me) nextQuestion(); }, 1300);
    } else {
        document.getElementById('nextBtn').style.display = 'block';
    }
}

function choose(btn, choice, right) {
    if (answered) return;
    answered = true;
    const ok = choice === right;
    document.querySelectorAll('#options .option').forEach(b => {
        b.disabled = true;
        if (b.innerText === right) b.classList.add('correct');
    });
    if (!ok) btn.classList.add('wrong');
    record(ok, choice, right);
}

function revealSpeak() {
    document.getElementById('revealBtn').style.display = 'none';
    document.getElementById('speakAnswerText').innerText = withKana(current);
    const sr = document.getElementById('speakRule');
    sr.innerHTML = current.rule || '';
    sr.style.display = current.rule ? 'block' : 'none';
    document.getElementById('speakAnswer').style.display = 'block';
    tts(current.kana, true); // 按「念好了」一定念出正確答案，方便對照
}

function markSpeak(ok) {
    if (answered) return;
    answered = true;
    document.getElementById('speakAnswer').style.display = 'none';
    record(ok, ok ? '(自評念對)' : '(自評念錯)', current.answer);
}

function nextQuestion() {
    qIndex++;
    showQuestion();
}

function finishDrill() {
    touchActive();
    const roundMin = Math.max(1, Math.round(roundMs / 60000));
    flushStudyTime();
    document.getElementById('drillScreen').style.display = 'none';
    document.getElementById('endScreen').style.display = 'block';
    const pct = answeredCount ? Math.round(correctCount / answeredCount * 100) : 0;
    document.getElementById('resultNum').innerText = `${pct}%`;
    document.getElementById('resultSub').innerText = `答對 ${correctCount} / ${answeredCount} 題（含重考）・練習約 ${roundMin} 分鐘，已計入學習時數`;
    const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    document.getElementById('wrongList').innerHTML = wrongItems.length
        ? wrongItems.map(it => `<div>${esc(it.main)} ${esc(it.cue && it.cue.startsWith('→') ? it.cue : '')}：<b>${esc(it.answer)}</b>${withKana(it) !== it.answer ? ` <span class="hint">${esc(it.kana)}</span>` : ''}${it.tag ? ` <span class="hint">${esc(it.tag)}</span>` : ''}</div>`).join('')
        : '<div class="hint">全部答對。</div>';
    document.getElementById('retryWrongBtn').style.display = wrongItems.length ? 'block' : 'none';
}

function retryWrong() {
    startDrill(shuffle(wrongItems.map(it => Object.assign({}, it, { retried: false }))));
}
