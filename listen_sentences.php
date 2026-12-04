<?php
// listen_sentences.php
// 句子連續聽（聽力到期的句子複習，口說選「聽不懂」的句子會排進來）：一次播一串句子（不看字），聽完再逐句勾「聽懂／大概／沒聽懂」。
// 勾選結果照聽力模式寫進 user_progress（review_mode = listening）與 review_logs，
// 所以弱點分析的聽力掌握與程度判斷就是看這裡的紀錄。原本的聽寫式聽力模式已退場。
require_once 'db.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$uid = (int)CURRENT_USER_ID;
$lessonId = (int)($_GET['lesson_id'] ?? 0);
$size = max(5, min(40, (int)($_GET['n'] ?? 15)));
const LISTEN_NEW_LIMIT = 10; // 「今天該聽的」每輪最多幾句第一次聽的

$archiveSql = " AND NOT EXISTS (SELECT 1 FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = {$uid} AND sa.review_mode = 'listening') ";
$cols = "s.id, s.jp_plain, s.jp_html, s.tw_translation, s.lesson_id, u.interval_days, u.next_review_time";
$items = [];
try {
    if ($lessonId) {
        // 指定課程：照課本順序，該聽的（到期或沒聽過）排前面
        $st = $pdo->prepare("SELECT {$cols} FROM sentences s LEFT JOIN user_progress u ON u.sentence_id = s.id AND u.user_id = ? AND u.review_mode = 'listening'
            WHERE s.target_lang = ? AND s.lesson_id = ? AND s.is_drill = 0 {$archiveSql}
            ORDER BY (u.id IS NOT NULL AND u.next_review_time > NOW()), s.sort_order, s.id LIMIT {$size}");
        $st->execute([$uid, CURRENT_LANG, $lessonId]);
        $items = $st->fetchAll();
    } else {
        // 今天該聽的：聽力到期的（含口說模式選「聽不懂」排進來的）→ 口說練過但還沒聽過的
        $st = $pdo->prepare("SELECT {$cols} FROM sentences s JOIN user_progress u ON u.sentence_id = s.id AND u.user_id = ? AND u.review_mode = 'listening'
            WHERE s.target_lang = ? AND s.is_drill = 0 AND u.next_review_time <= NOW() {$archiveSql}
            ORDER BY u.next_review_time LIMIT {$size}");
        $st->execute([$uid, CURRENT_LANG]);
        $items = $st->fetchAll();
        $room = min(LISTEN_NEW_LIMIT, $size - count($items));
        if ($room > 0) {
            $st = $pdo->prepare("SELECT s.id, s.jp_plain, s.jp_html, s.tw_translation, s.lesson_id, NULL interval_days, NULL next_review_time FROM sentences s
                JOIN user_progress sp ON sp.sentence_id = s.id AND sp.user_id = ? AND sp.review_mode = 'speaking'
                WHERE s.target_lang = ? AND s.is_drill = 0 {$archiveSql}
                  AND NOT EXISTS (SELECT 1 FROM user_progress u WHERE u.sentence_id = s.id AND u.user_id = ? AND u.review_mode = 'listening')
                ORDER BY sp.last_reviewed_at DESC LIMIT {$room}");
            $st->execute([$uid, CURRENT_LANG, $uid]);
            $items = array_merge($items, $st->fetchAll());
        }
    }
} catch (Exception $e) {
    $items = [];
}

// 聽力到期數、課程選單
$dueCount = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM user_progress u JOIN sentences s ON s.id = u.sentence_id WHERE u.user_id = ? AND u.review_mode = 'listening' AND u.next_review_time <= NOW() AND s.target_lang = ? AND s.is_drill = 0 {$archiveSql}");
    $st->execute([$uid, CURRENT_LANG]);
    $dueCount = (int)$st->fetchColumn();
} catch (Exception $e) {}
$st = $pdo->prepare("SELECT l.id, l.title, t.title book, (SELECT COUNT(*) FROM sentences s WHERE s.lesson_id = l.id AND s.is_drill = 0) n FROM lessons l LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? ORDER BY l.textbook_id IS NULL, l.textbook_id, l.id");
$st->execute([CURRENT_LANG]);
$lessonRows = array_filter($st->fetchAll(), fn($r) => $r['n'] > 0);

$payload = array_map(fn($r) => [
    'id' => (int)$r['id'], 'jp' => $r['jp_plain'], 'html' => $r['jp_html'] ?: $h($r['jp_plain']), 'tw' => (string)$r['tw_translation'],
    'isNew' => $r['interval_days'] === null,
], $items);
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>句子聽力複習 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 720px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; line-height: 1.6; margin-bottom: 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .src { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        .src select { padding: 6px 8px; border-radius: 6px; font-size: 0.88rem; max-width: 100%; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn.on, .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .settings { display: grid; grid-template-columns: auto 1fr; gap: 10px 12px; align-items: center; font-size: 0.85rem; }
        .settings .lbl { color: var(--text-muted); }
        .seg { display: inline-flex; border: 1px solid var(--border-color); border-radius: 6px; overflow: hidden; flex-wrap: wrap; }
        .seg button { background: transparent; border: 0; color: var(--text-muted); padding: 5px 11px; font-size: 0.82rem; cursor: pointer; font-family: inherit; }
        .seg button.on { background: var(--primary-color); color: #121212; font-weight: 600; }

        /* 播放器 */
        .player { text-align: center; padding: 26px 18px; }
        .p-count { font-size: 0.85rem; color: var(--text-muted); }
        .p-big { font-size: 3rem; font-weight: 800; margin: 6px 0; font-variant-numeric: tabular-nums; }
        .p-sub { min-height: 3.2em; margin: 6px 0 14px; font-size: 1.15rem; line-height: 1.6; }
        .p-sub .tw { display: block; font-size: 0.85rem; color: var(--text-muted); }
        .p-sub.hidden-sub { color: var(--text-muted); font-size: 0.9rem; }
        .p-track { display: flex; gap: 3px; margin: 0 auto 18px; max-width: 520px; }
        .p-track i { flex: 1; height: 6px; border-radius: 3px; background: var(--light-bg-1); }
        .p-track i.done { background: #1757ac; } .p-track i.cur { background: #338ced; }
        .p-ctrl { display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
        .p-ctrl .btn { min-width: 64px; }
        .p-ctrl .main { min-width: 120px; font-size: 1rem; padding: 10px 18px; }

        /* 聽完檢查 */
        .check-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; margin-bottom: 6px; }
        .check-head h2 { font-size: 1rem; margin: 0; }
        .check-tip { font-size: 0.8rem; color: var(--text-muted); margin-bottom: 8px; line-height: 1.6; }
        .ck { display: grid; grid-template-columns: auto 1fr; gap: 6px 10px; padding: 10px 0; border-top: 1px solid var(--border-color); }
        .ck .play { padding: 4px 10px; border-radius: 6px; font-size: 0.78rem; font-family: inherit; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); cursor: pointer; }
        .ck .jp { font-size: 1.02rem; line-height: 1.7; }
        .ck .tw { font-size: 0.8rem; color: var(--text-muted); }
        .ck .new { font-size: 0.7rem; padding: 0 5px; border-radius: 3px; background: var(--badge-bg); color: var(--primary-color); margin-left: 4px; vertical-align: 2px; }
        .ck .marks { grid-column: 2; display: flex; gap: 6px; flex-wrap: wrap; }
        .ck .marks button { border: 1px solid var(--border-color); background: transparent; color: var(--text-muted); border-radius: 14px; padding: 3px 12px; font-size: 0.8rem; cursor: pointer; font-family: inherit; }
        .ck .marks button.on[data-v="3"] { background: rgba(54,179,126,0.18); color: #57d9a3; border-color: #36b37e; }
        .ck .marks button.on[data-v="2"] { background: rgba(255,171,0,0.15); color: #ffc400; border-color: #ffab00; }
        .ck .marks button.on[data-v="1"] { background: rgba(255,86,48,0.15); color: #ff8f73; border-color: #ff5630; }
        rt { font-size: 0.55em; }
        .summary { font-size: 0.92rem; line-height: 1.8; }
        .summary b { font-size: 1.1rem; }
        .empty { color: var(--text-muted); text-align: center; padding: 30px 10px; line-height: 1.8; }
        @media (max-width: 480px) { .p-big { font-size: 2.4rem; } }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>句子聽力複習</h1>
    <div class="sub"><a href="listen.php">回聽解練習</a>。一次播一串句子，先不看字，聽完再逐句對答案、勾聽懂了沒。勾的結果就是聽力紀錄：聽懂的會越隔越久才出現，沒聽懂的下次優先出現；弱點分析的聽力掌握與程度判斷也是看這裡。</div>

    <div class="card">
        <form class="src" method="get">
            <select name="lesson_id" onchange="this.form.submit()">
                <option value="0" <?= !$lessonId ? 'selected' : '' ?>>今天該聽的（到期 <?= $dueCount ?> 句＋口說練過還沒聽的）</option>
                <?php foreach ($lessonRows as $lr): ?>
                    <option value="<?= $lr['id'] ?>" <?= $lessonId === (int)$lr['id'] ? 'selected' : '' ?>><?= $h(($lr['book'] ? $lr['book'] . '・' : '') . $lr['title']) ?>（<?= (int)$lr['n'] ?> 句）</option>
                <?php endforeach; ?>
            </select>
            <select name="n" onchange="this.form.submit()">
                <?php foreach ([10, 15, 20, 30, 40] as $n): ?><option value="<?= $n ?>" <?= $size === $n ? 'selected' : '' ?>>一輪 <?= $n ?> 句</option><?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if (!$payload): ?>
        <div class="card empty">
            <?= $lessonId ? '這一課沒有可以聽的句子。' : '今天沒有該聽的句子了。<br>可以在上面選一課來聽，或先去口說模式練新句子，練過的句子會排進這裡。' ?>
        </div>
    <?php else: ?>
    <div class="card">
        <div class="settings">
            <span class="lbl">字幕</span>
            <div class="seg" data-set="sub"><button data-v="off">不顯示</button><button data-v="after">播完才顯示</button><button data-v="on">同時顯示</button></div>
            <span class="lbl">速度</span>
            <div class="seg" data-set="speed"><button data-v="0.8">0.8×</button><button data-v="1">1×</button><button data-v="1.2">1.2×</button></div>
            <span class="lbl">句子間隔</span>
            <div class="seg" data-set="gap"><button data-v="1">1 秒</button><button data-v="2">2 秒</button><button data-v="4">4 秒</button></div>
            <span class="lbl">每句播</span>
            <div class="seg" data-set="repeat"><button data-v="1">1 次</button><button data-v="2">2 次</button></div>
        </div>
    </div>

    <div class="card player" id="player">
        <div class="p-count" id="pCount">共 <?= count($payload) ?> 句</div>
        <div class="p-big" id="pBig">—</div>
        <div class="p-sub hidden-sub" id="pSub">按「開始」連續播放，先專心用耳朵聽</div>
        <div class="p-track" id="pTrack"></div>
        <div class="p-ctrl">
            <button class="btn" id="prevBtn" >上一句</button>
            <button class="btn btn-primary main" id="playBtn">開始</button>
            <button class="btn" id="nextBtn" >下一句</button>
            <button class="btn" id="endBtn">聽完了，對答案</button>
        </div>
    </div>

    <div class="card" id="check" hidden>
        <div class="check-head"><h2>對答案</h2><span class="check-tip" id="ckCount"></span></div>
        <div class="check-tip">可以按「重聽」再聽一次。預設是「聽懂」，只要改沒聽懂或大概聽懂的句子就好。「聽懂」是不看字也知道整句在說什麼。</div>
        <div id="ckList"></div>
        <div style="display: flex; gap: 8px; justify-content: flex-end; margin-top: 12px; flex-wrap: wrap;">
            <button class="btn btn-primary" id="submitBtn">送出，更新聽力紀錄</button>
        </div>
    </div>

    <div class="card" id="done" hidden>
        <div class="summary" id="sumText"></div>
        <div style="display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap;">
            <button class="btn" id="againMissBtn">沒聽懂的再聽一輪</button>
            <a class="btn btn-primary" href="listen_sentences.php<?= $lessonId ? '?lesson_id=' . $lessonId . '&n=' . $size : '?n=' . $size ?>">下一輪</a>
            <a class="btn" href="analysis.php">看弱點分析</a>
        </div>
    </div>
    <?php endif; ?>
</div>

<audio id="audio" preload="auto"></audio>
<script>
const ITEMS = <?= json_encode($payload, JSON_UNESCAPED_UNICODE) ?>;
const TTS_LANG = <?= json_encode(TTS_LANG_CODE) ?>;
const LANG = <?= json_encode(CURRENT_LANG) ?>;
if (ITEMS.length) (function () {
    const $ = id => document.getElementById(id);
    const audio = $('audio');
    const store = { get(k, d) { try { return localStorage.getItem('listen:' + k) ?? d; } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem('listen:' + k, v); } catch (e) {} } };
    const S = { sub: store.get('sub', 'off'), speed: store.get('speed', '1'), gap: store.get('gap', '2'), repeat: store.get('repeat', '1') };
    document.querySelectorAll('.seg[data-set]').forEach(seg => {
        const key = seg.dataset.set;
        const paint = () => seg.querySelectorAll('button').forEach(b => b.classList.toggle('on', b.dataset.v === S[key]));
        seg.addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return; S[key] = b.dataset.v; store.set(key, b.dataset.v); paint(); if (key === 'speed') audio.playbackRate = +S.speed; if (key === 'sub') showSub(false); });
        paint();
    });

    let list = ITEMS.slice();
    let idx = 0, playing = false, timer = null, playId = 0;
    const urls = {};
    const heard = new Set();
    let relearn = false; // 「沒聽懂的再聽一輪」：作答紀錄標成重考

    // 學習時數：只算播放中（暫停不算），送出時存成聽力時數
    let activeSec = 0, tickStart = null;
    const tickOn = () => { if (tickStart === null) tickStart = Date.now(); };
    const tickOff = () => { if (tickStart !== null) { activeSec += (Date.now() - tickStart) / 1000; tickStart = null; } };
    function saveTime(beacon) {
        tickOff();
        const sec = Math.round(activeSec);
        if (sec < 5) return;
        activeSec = 0;
        const fd = new FormData();
        fd.append('action', 'save_time'); fd.append('target_lang', LANG); fd.append('study_mode', 'listening'); fd.append('duration_sec', sec);
        if (beacon && navigator.sendBeacon) navigator.sendBeacon('review.php', fd); else fetch('review.php', { method: 'POST', body: fd }).catch(() => {});
    }
    window.addEventListener('pagehide', () => saveTime(true));

    async function urlFor(it) {
        if (urls[it.id]) return urls[it.id];
        const fd = new FormData(); fd.append('text', it.jp); fd.append('lang', TTS_LANG);
        const r = await fetch('api.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.audioUrl) throw new Error(j.error || '語音載入失敗');
        return (urls[it.id] = j.audioUrl);
    }
    // 先把前幾句的音檔準備好，播放時不會卡
    const prefetch = from => list.slice(from, from + 3).forEach(it => urlFor(it).catch(() => {}));

    function paintTrack() {
        $('pTrack').innerHTML = list.map((_, i) => `<i class="${i < idx ? 'done' : i === idx ? 'cur' : ''}"></i>`).join('');
        $('pCount').textContent = `第 ${Math.min(idx + 1, list.length)} / ${list.length} 句`;
        $('pBig').textContent = `${Math.min(idx + 1, list.length)}`;
    }
    function showSub(afterPlay) {
        const it = list[idx], el = $('pSub');
        if (!it) return;
        const show = S.sub === 'on' || (S.sub === 'after' && afterPlay);
        el.classList.toggle('hidden-sub', !show);
        el.innerHTML = show ? `${it.html}<span class="tw">${escapeHtml(it.tw)}</span>` : (playing ? '用耳朵聽…' : '已暫停');
    }
    const escapeHtml = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const wait = ms => new Promise(r => { timer = setTimeout(r, ms); });

    function playOnce(src) {
        return new Promise((resolve, reject) => {
            audio.src = src;
            audio.playbackRate = +S.speed;
            audio.onended = () => resolve();
            audio.onerror = () => reject(new Error('音檔播放失敗'));
            audio.play().catch(reject);
        });
    }
    async function run() {
        const my = ++playId;
        while (playing && idx < list.length && my === playId) {
            const it = list[idx];
            paintTrack(); showSub(false); prefetch(idx + 1);
            try {
                const src = await urlFor(it);
                for (let r = 0; r < +S.repeat && playing && my === playId; r++) {
                    await playOnce(src);
                    if (r + 1 < +S.repeat) await wait(800);
                }
            } catch (e) {
                $('pSub').innerHTML = escapeHtml(e.message); $('pSub').classList.remove('hidden-sub');
            }
            if (!playing || my !== playId) return;
            heard.add(it.id);
            showSub(true);
            await wait(+S.gap * 1000 + (S.sub === 'after' ? 1200 : 0));
            if (!playing || my !== playId) return;
            idx++;
        }
        if (idx >= list.length && my === playId) { stop(); openCheck(); }
    }
    function start() { if (idx >= list.length) idx = 0; playing = true; tickOn(); $('playBtn').textContent = '暫停'; run(); }
    function stop() { playing = false; playId++; clearTimeout(timer); audio.pause(); tickOff(); $('playBtn').textContent = '繼續'; showSub(true); }
    $('playBtn').onclick = () => playing ? stop() : start();
    $('nextBtn').onclick = () => { const was = playing; stop(); heard.add(list[idx]?.id); idx = Math.min(list.length - 1, idx + 1); paintTrack(); showSub(false); if (was) start(); };
    $('prevBtn').onclick = () => { const was = playing; stop(); idx = Math.max(0, idx - 1); paintTrack(); showSub(false); if (was) start(); };
    $('endBtn').onclick = () => { stop(); if (list[idx]) heard.add(list[idx].id); openCheck(); };

    // 對答案
    const marks = {};
    function openCheck() {
        const items = list.filter(it => heard.has(it.id));
        if (!items.length) { alert('還沒有聽完任何一句。'); return; }
        $('ckCount').textContent = `這輪聽了 ${items.length} 句`;
        $('ckList').innerHTML = items.map(it => {
            marks[it.id] = marks[it.id] || 3;
            return `<div class="ck" data-id="${it.id}">
                <button class="play">重聽</button>
                <div><div class="jp">${it.html}${it.isNew ? '<span class="new">第一次聽</span>' : ''}</div><div class="tw">${escapeHtml(it.tw)}</div></div>
                <div class="marks">${[[3, '聽懂'], [2, '大概'], [1, '沒聽懂']].map(([v, t]) => `<button data-v="${v}" class="${marks[it.id] === v ? 'on' : ''}">${t}</button>`).join('')}</div>
            </div>`;
        }).join('');
        $('check').hidden = false;
        $('done').hidden = true;
        $('check').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    $('ckList').addEventListener('click', async e => {
        const row = e.target.closest('.ck'); if (!row) return;
        const id = +row.dataset.id;
        if (e.target.closest('.play')) {
            const it = ITEMS.find(x => x.id === id);
            try { audio.src = await urlFor(it); audio.playbackRate = +S.speed; audio.play(); } catch (err) { alert(err.message); }
            return;
        }
        const b = e.target.closest('.marks button'); if (!b) return;
        marks[id] = +b.dataset.v;
        row.querySelectorAll('.marks button').forEach(x => x.classList.toggle('on', x === b));
    });
    $('submitBtn').onclick = async () => {
        const btn = $('submitBtn'); btn.disabled = true; btn.textContent = '更新中…';
        const ids = [...document.querySelectorAll('#ckList .ck')].map(r => +r.dataset.id);
        let ok = 0;
        for (const id of ids) {
            const fd = new FormData();
            fd.append('sentence_id', id); fd.append('score', marks[id]); fd.append('mode', 'listening');
            if (marks[id] <= 2) fd.append('reasons', 'listening');
            if (relearn) fd.append('is_relearn', 1);
            try { const r = await fetch('srs_api.php', { method: 'POST', body: fd }); const j = await r.json(); if (j.success) ok++; } catch (e) {}
        }
        saveTime(false);
        const c = v => ids.filter(id => marks[id] === v).length;
        $('sumText').innerHTML = `這輪 <b>${ids.length}</b> 句：聽懂 <b>${c(3)}</b>、大概 <b>${c(2)}</b>、沒聽懂 <b>${c(1)}</b>。` +
            (ok < ids.length ? `<br><span style="color: var(--danger-color);">有 ${ids.length - ok} 句沒有存成功，請檢查網路後再送一次。</span>` : '<br>已更新聽力紀錄：沒聽懂的下次會優先出現，聽懂的會越隔越久。');
        $('againMissBtn').hidden = !(c(1) + c(2));
        $('check').hidden = true; $('done').hidden = false;
        btn.disabled = false; btn.textContent = '送出，更新聽力紀錄';
    };
    $('againMissBtn').onclick = () => {
        const miss = new Set(Object.keys(marks).filter(id => marks[id] <= 2).map(Number));
        list = ITEMS.filter(it => miss.has(it.id));
        idx = 0; heard.clear(); relearn = true;
        Object.keys(marks).forEach(k => delete marks[k]);
        $('done').hidden = true;
        paintTrack(); showSub(false);
        $('player').scrollIntoView({ behavior: 'smooth' });
        start();
    };
    paintTrack();
    prefetch(0);
})();
</script>
</body>
</html>
