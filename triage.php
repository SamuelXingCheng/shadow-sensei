<?php
// triage.php
// 清理熟悉題：快速過一遍句子，已經會的直接在這個模式封存（不影響其他句子的複習排程）
// 先看中文在心裡說一遍，再顯示答案，按 1 封存、按 2 留著。可能已經熟的句子排前面。
require_once 'db.php';

$lang = CURRENT_LANG;
$uid = (int)CURRENT_USER_ID;
$mode = in_array($_GET['mode'] ?? '', ['speaking', 'output'], true) ? $_GET['mode'] : 'speaking';
$modeName = $mode === 'output' ? '輸出' : '口說';
$h = fn($s) => htmlspecialchars((string)($s ?? ''), ENT_QUOTES, 'UTF-8');

// 候選：這個模式還沒封存的一般句子（輸出模式照輸出的門檻）
// 排序：作答紀錄裡沒按過困難的先、複習間隔長的先、前面的課先
$prereq = $mode === 'output'
    ? " AND (EXISTS (SELECT 1 FROM user_progress q WHERE q.sentence_id = s.id AND q.review_mode = 'speaking' AND q.interval_days >= 3 AND q.user_id = {$uid})"
      . " OR EXISTS (SELECT 1 FROM sentence_archives qa WHERE qa.sentence_id = s.id AND qa.review_mode = 'speaking' AND qa.user_id = {$uid}))"
    : '';
$items = []; $err = '';
try {
    $hasLogs = (bool)$pdo->query("SHOW TABLES LIKE 'review_logs'")->fetchColumn();
    $hard = $hasLogs ? "(SELECT COUNT(*) FROM review_logs r WHERE r.sentence_id = s.id AND r.user_id = {$uid} AND r.review_mode = '{$mode}' AND r.score = 1)" : '0';
    $st = $pdo->prepare("SELECT s.id, s.jp_plain, s.jp_html, s.tw_translation, s.lesson_id, l.title lesson, u.interval_days, {$hard} hard
        FROM sentences s
        LEFT JOIN lessons l ON l.id = s.lesson_id
        LEFT JOIN user_progress u ON u.sentence_id = s.id AND u.review_mode = ? AND u.user_id = ?
        WHERE s.target_lang = ? AND s.is_drill = 0 AND s.jp_plain <> ''
          AND NOT EXISTS (SELECT 1 FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = ? AND sa.review_mode = ?)
          {$prereq}
        ORDER BY hard > 0, COALESCE(u.interval_days, 0) DESC, l.textbook_id IS NULL, l.textbook_id, s.lesson_id, s.id
        LIMIT 300");
    $st->execute([$mode, $uid, $lang, $uid, $mode]);
    foreach ($st->fetchAll() as $r) $items[] = ['id' => (int)$r['id'], 'html' => $r['jp_html'] ?: $h($r['jp_plain']), 'text' => $r['jp_plain'], 'tw' => (string)$r['tw_translation'],
        'lesson' => (string)$r['lesson'], 'interval' => $r['interval_days'] === null ? null : (int)$r['interval_days'], 'hard' => (int)$r['hard']];
} catch (PDOException $e) {
    $err = '讀取句子失敗，請確認已執行 migrations/2026-12-02_add_sentence_archives.sql。';
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>清理熟悉題 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 720px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        .sub { font-size: 0.85rem; color: var(--text-muted); line-height: 1.7; margin-bottom: 14px; }
        .box { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 18px; margin-bottom: 14px; }
        .tabs { display: flex; gap: 8px; margin-bottom: 14px; }
        .tabs a { padding: 6px 14px; border: 1px solid var(--border-color); border-radius: 999px; color: var(--text-main); text-decoration: none; font-size: 0.9rem; }
        .tabs a.on { border-color: var(--primary-color); color: var(--primary-color); }
        .meta { display: flex; justify-content: space-between; font-size: 0.8rem; color: var(--text-muted); margin-bottom: 10px; }
        .tw { font-size: 1.25rem; font-weight: 600; margin: 6px 0 14px; }
        .jp { font-size: 1.4rem; margin: 4px 0 6px; line-height: 2; }
        rt { font-size: 0.55em; }
        .btns { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 14px; }
        button { font-family: inherit; cursor: pointer; }
        .b { padding: 13px 8px; border-radius: 8px; border: 1px solid var(--border-color); background: transparent; color: var(--text-main); font-size: 1rem; }
        .b small { display: block; font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; }
        .b.primary { background: var(--primary-color); border-color: var(--primary-color); color: #fff; width: 100%; }
        .b.arc:hover { background: rgba(54,179,126,0.15); }
        .row { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: 12px; font-size: 0.85rem; }
        .link { background: none; border: none; color: var(--text-muted); text-decoration: underline; font-size: 0.85rem; padding: 0; }
        .done-num { font-size: 2rem; font-weight: 700; color: var(--primary-color); }
        .log div { padding: 4px 0; border-top: 1px solid var(--border-color); font-size: 0.85rem; display: flex; justify-content: space-between; gap: 8px; }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>清理熟悉題</h1>
    <div class="sub">把已經會的句子在<?= $modeName ?>模式封存，讓複習時間花在還不熟的句子上。先看中文，在心裡（或開口）說一遍，再按「顯示答案」對照。說得出來就按「熟，封存」（1），不確定就按「留著」（2）；留著不會改變原本的複習排程。比較可能已經熟的句子排在前面（沒按過困難、複習間隔長、前面的課）。封存錯了可以在句子管理取消，口說封存的句子會進到輸出模式練。</div>
    <div class="tabs">
        <a href="triage.php?mode=speaking" class="<?= $mode === 'speaking' ? 'on' : '' ?>">口說</a>
        <a href="triage.php?mode=output" class="<?= $mode === 'output' ? 'on' : '' ?>">輸出</a>
        <a href="review.php?mode=<?= $mode ?>" style="margin-left: auto; border: none; color: var(--text-muted);">回到智能複習</a>
    </div>
    <?php if ($err): ?><div class="box"><?= $h($err) ?></div>
    <?php elseif (!$items): ?><div class="box">這個模式沒有可以清理的句子。</div>
    <?php else: ?>
    <div class="box" id="card"></div>
    <div class="box" id="logBox" hidden><div style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 6px;">這次封存的句子（按「復原」取消）</div><div class="log" id="log"></div></div>
    <?php endif; ?>
</div>
<audio id="audio"></audio>
<script>
const ITEMS = <?= json_encode($items, JSON_UNESCAPED_UNICODE) ?>;
const MODE = <?= json_encode($mode) ?>, TTS_LANG = <?= json_encode(TTS_LANG_CODE) ?>, UID = <?= $uid ?>;
(function () {
    if (!ITEMS.length) return;
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // 按過「留著」的句子 14 天內不再出現在這裡（只記在這台瀏覽器）
    const KEY = `triageKept:${UID}:${MODE}`;
    let kept = {};
    try { kept = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) {}
    const now = Date.now();
    Object.keys(kept).forEach(k => { if (now - kept[k] > 14 * 864e5) delete kept[k]; });
    const queue = ITEMS.filter(it => !kept[it.id]);
    let i = 0, shown = false, archived = 0, keptN = 0;

    function play(text) {
        const fd = new FormData(); fd.append('text', text); fd.append('lang', TTS_LANG);
        fetch('api.php', { method: 'POST', body: fd }).then(r => r.json()).then(j => { if (j.audioUrl) { $('audio').src = j.audioUrl; $('audio').play().catch(() => {}); } }).catch(() => {});
    }
    function render() {
        const it = queue[i];
        if (!it) {
            // 這個模式都清理過了：記一個 cookie，智能複習的建議卡 14 天內就不再叫你清理
            document.cookie = `triaged_${MODE}=${Date.now()}; path=/; max-age=${14 * 86400}`;
            const keptAll = ITEMS.length - queue.length + keptN;
            const more = ITEMS.length >= 300 && queue.length > 0;
            $('card').innerHTML = `<div class="done-num">${archived} 句封存</div>
                <div class="sub">${queue.length ? `這一批過完了，留著 ${keptN} 句。` : ''}${more ? '重新整理會再拿一批。' : `這個模式的句子都看過了。按過「留著」的 ${keptAll} 句 14 天內不會再出現在這裡，剩下的照原本的複習排程練就好。`}</div>
                ${more ? '<button class="b primary" onclick="location.reload()">再來一批</button>' : `<a class="b primary" style="display: block; text-align: center; text-decoration: none;" href="review.php?mode=${MODE}">回到智能複習</a>
                <div class="row"><span></span><button class="link" id="resetKept">把「留著」的句子重新拿出來看</button></div>`}`;
            if ($('resetKept')) $('resetKept').onclick = () => { try { localStorage.removeItem(KEY); } catch (e) {} location.reload(); };
            return;
        }
        shown = false;
        const tag = it.interval !== null ? `複習間隔 ${it.interval} 天` : '還沒練過';
        $('card').innerHTML = `<div class="meta"><span>${esc(it.lesson)}・${tag}${it.hard ? `・按過困難 ${it.hard} 次` : ''}</span><span>${i + 1} / ${queue.length}・已封存 ${archived}</span></div>
            <div class="tw">${esc(it.tw) || '（沒有中文）'}</div>
            <div id="ans" hidden><div class="jp">${it.html}</div></div>
            <div id="acts"><button class="b primary" id="showBtn">顯示答案（空白鍵）</button></div>`;
        $('showBtn').onclick = show;
    }
    function show() {
        if (shown) return;
        shown = true;
        const it = queue[i];
        $('ans').hidden = false;
        $('acts').innerHTML = `<div class="btns"><button class="b arc" id="arcBtn">熟，封存<small>按 1</small></button><button class="b" id="keepBtn">留著<small>按 2</small></button></div>
            <div class="row"><button class="link" id="playBtn">播放</button><button class="link" id="backBtn" ${i ? '' : 'hidden'}>上一句</button></div>`;
        $('arcBtn').onclick = archive; $('keepBtn').onclick = keep; $('playBtn').onclick = () => play(it.text);
        $('backBtn').onclick = () => { i = Math.max(0, i - 1); render(); };
        play(it.text);
    }
    function post(action, id) {
        const fd = new FormData(); fd.append('action', action); fd.append('sentence_id', id); fd.append('mode', MODE);
        return fetch('archive_api.php', { method: 'POST', body: fd }).then(r => r.json());
    }
    function archive() {
        if (!shown) return;
        const it = queue[i];
        post('archive', it.id).then(j => { if (!j.success) alert(j.error || '封存失敗'); }).catch(() => alert('封存失敗，請檢查網路'));
        archived++;
        const row = document.createElement('div');
        row.innerHTML = `<span>${esc(it.text)}</span><button class="link">復原</button>`;
        row.querySelector('button').onclick = () => post('unarchive', it.id).then(j => { if (j.success) { row.remove(); archived--; if (!$('log').children.length) $('logBox').hidden = true; } });
        $('log').prepend(row); $('logBox').hidden = false;
        i++; render();
    }
    function keep() {
        if (!shown) return;
        kept[queue[i].id] = Date.now();
        try { localStorage.setItem(KEY, JSON.stringify(kept)); } catch (e) {}
        keptN++; i++; render();
    }
    document.addEventListener('keydown', e => {
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) return;
        if (e.code === 'Space') { e.preventDefault(); show(); }
        else if (e.key === '1') archive();
        else if (e.key === '2') keep();
    });
    render();
})();
</script>
</body>
</html>
