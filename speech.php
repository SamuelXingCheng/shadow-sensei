<?php
// speech.php
// 一段話口說：給一個題目講 1–2 分鐘，錄音直接交給 AI 聽（不先轉文字），依 CEFR 口說標準評分。
//   - 五個項目各自給等級：用字句型、文法、流暢度、組織、發音
//   - 逐句修正、發音問題、用自己的內容改寫成目標等級的範例說法、值得學的表達
//   - 時間記成口說時數
require_once 'db.php';
require_once 'analysis_lib.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
$ready = anTableExists($pdo, 'speech_logs');

const SP_TYPES = [
    'explain'   => ['name' => '說明', 'desc' => '說明一個經驗、做法或自己的研究，讓沒背景的人也聽得懂'],
    'argue'     => ['name' => '表達立場', 'desc' => '對一個說法表達同意或不同意，提出理由和例子，最後下結論'],
    'compare'   => ['name' => '比較與建議', 'desc' => '比較兩個選擇的優缺點，並給出建議'],
    'situation' => ['name' => '情境回應', 'desc' => '在一個具體情境中回應，例如發表後回答提問、跟教授或同事溝通、處理問題'],
    'own'       => ['name' => '自己出題', 'desc' => '學生自己給的題目'],
];
const SP_LEVELS = ['A2', 'B1', 'B2', 'C1', 'C2'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        if (!$ready) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-05_add_speech_logs.sql。');
        $level = in_array($_POST['level'] ?? '', SP_LEVELS, true) ? $_POST['level'] : 'C1';

        if ($action === 'topic') {
            $type = $_POST['type'] ?? 'explain';
            if (!isset(SP_TYPES[$type])) throw new Exception('題型不正確');
            if ($type === 'own') {
                $own = trim(mb_substr((string)($_POST['own'] ?? ''), 0, 500));
                if ($own === '') throw new Exception('請先輸入題目。');
                $topic = ['title' => mb_substr($own, 0, 40), 'prompt' => $own, 'points' => [], 'prompt_tw' => ''];
            } else {
                $st = $pdo->prepare("SELECT JSON_UNQUOTE(JSON_EXTRACT(topic, '$.title')) FROM speech_logs WHERE user_id = ? AND target_lang = ? ORDER BY id DESC LIMIT 15");
                $st->execute([$uid, $lang]);
                $topic = (new AiService($config))->generateSpeechTopic($type, SP_TYPES[$type]['desc'], array_filter($st->fetchAll(PDO::FETCH_COLUMN)), $level);
            }
            echo json_encode(['success' => true, 'topic' => $topic], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'evaluate') {
            $type = isset(SP_TYPES[$_POST['type'] ?? '']) ? $_POST['type'] : 'own';
            $topic = json_decode((string)($_POST['topic'] ?? ''), true);
            if (!is_array($topic) || trim((string)($topic['prompt'] ?? '')) === '') throw new Exception('題目不見了，請重新出題。');
            if (empty($_FILES['audio']['tmp_name']) || !is_uploaded_file($_FILES['audio']['tmp_name'])) throw new Exception('沒有收到錄音。');
            if ($_FILES['audio']['size'] > 15 * 1024 * 1024) throw new Exception('錄音檔太大了（超過 15MB），請錄短一點。');
            if ($_FILES['audio']['size'] < 2000) throw new Exception('錄音太短了，請再錄一次。');
            $mime = preg_replace('/;.*$/', '', (string)($_POST['audio_mime'] ?? $_FILES['audio']['type'] ?? 'audio/webm')) ?: 'audio/webm';
            if (strpos($mime, 'audio/') !== 0) $mime = 'audio/webm';
            $sec = max(1, min(600, (int)($_POST['seconds'] ?? 0)));
            $topic = ['title' => mb_substr((string)($topic['title'] ?? ''), 0, 80), 'prompt' => mb_substr((string)$topic['prompt'], 0, 600),
                'points' => array_slice(array_map(fn($p) => mb_substr((string)$p, 0, 80), (array)($topic['points'] ?? [])), 0, 4), 'prompt_tw' => mb_substr((string)($topic['prompt_tw'] ?? ''), 0, 400)];
            $r = (new AiService($config))->evaluateSpeech($topic, ['mime' => $mime, 'data' => base64_encode(file_get_contents($_FILES['audio']['tmp_name']))], $sec, $level);
            $r['level'] = $level;
            $pdo->prepare("INSERT INTO speech_logs (user_id, target_lang, task_type, topic, duration_sec, overall, result) VALUES (?,?,?,?,?,?,?)")
                ->execute([$uid, $lang, $type, json_encode($topic, JSON_UNESCAPED_UNICODE), $sec, $r['overall'], json_encode($r, JSON_UNESCAPED_UNICODE)]);
            echo json_encode(['success' => true, 'id' => (int)$pdo->lastInsertId(), 'result' => $r, 'topic' => $topic], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'load') {
            $st = $pdo->prepare("SELECT topic, result, duration_sec FROM speech_logs WHERE id = ? AND user_id = ?");
            $st->execute([(int)($_POST['id'] ?? 0), $uid]);
            $row = $st->fetch();
            if (!$row) throw new Exception('找不到這筆紀錄。');
            echo json_encode(['success' => true, 'topic' => json_decode($row['topic'], true), 'result' => json_decode($row['result'], true), 'seconds' => (int)$row['duration_sec']], JSON_UNESCAPED_UNICODE);
            exit;
        }
        throw new Exception('未知的動作');
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 歷史紀錄
$history = [];
if ($ready) {
    $st = $pdo->prepare("SELECT id, task_type, JSON_UNQUOTE(JSON_EXTRACT(topic, '$.title')) title, duration_sec, overall, created_at FROM speech_logs WHERE user_id = ? AND target_lang = ? ORDER BY id DESC LIMIT 20");
    $st->execute([$uid, $lang]);
    $history = $st->fetchAll();
}
// 最近 5 次的平均等級（A1=1 … C2=6，+ 算半級）
$lvNum = fn($v) => $v ? (array_search(rtrim($v, '+'), ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'], true) + 1) + (substr($v, -1) === '+' ? 0.5 : 0) : null;
$recent = array_values(array_filter(array_map(fn($r) => $lvNum($r['overall']), array_slice($history, 0, 5))));
$avgLabel = '';
if ($recent) {
    $avg = array_sum($recent) / count($recent);
    $base = ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'][max(0, min(5, (int)floor($avg) - 1))];
    $avgLabel = $base . (($avg - floor($avg)) >= 0.5 ? '+' : '');
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>一段話口說 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        h2 { font-size: 1rem; margin: 0 0 10px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; margin-bottom: 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .btn.rec { background: #ff5630; border-color: #ff5630; color: #fff; font-weight: 600; }
        .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        select, textarea { padding: 6px 8px; border-radius: 6px; font-size: 0.88rem; font-family: inherit; max-width: 100%; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); }
        textarea { width: 100%; box-sizing: border-box; min-height: 60px; margin-top: 8px; }
        .muted { color: var(--text-muted); font-size: 0.82rem; line-height: 1.7; }
        .err { color: var(--danger-color); font-size: 0.85rem; margin-top: 8px; }
        .loading { text-align: center; padding: 30px 10px; color: var(--text-muted); }
        .topic-title { font-size: 0.8rem; color: var(--primary-color); font-weight: 700; }
        .topic-prompt { font-size: 1.15rem; line-height: 1.7; margin: 4px 0; }
        .topic-tw { font-size: 0.85rem; color: var(--text-muted); }
        .points { margin: 10px 0 0; padding-left: 18px; font-size: 0.92rem; line-height: 1.8; }
        .timer { font-size: 2.4rem; font-weight: 800; font-variant-numeric: tabular-nums; text-align: center; margin: 14px 0 6px; }
        .timer small { display: block; font-size: 0.8rem; font-weight: 500; color: var(--text-muted); }
        .bar { height: 6px; border-radius: 3px; background: var(--light-bg-1); overflow: hidden; margin-bottom: 12px; }
        .bar div { height: 100%; background: var(--primary-color); width: 0; }
        .center { display: flex; justify-content: center; gap: 8px; flex-wrap: wrap; }
        .overall { display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
        .overall b { font-size: 2.2rem; }
        .crit { display: grid; grid-template-columns: 110px 46px 1fr; gap: 6px 10px; font-size: 0.88rem; line-height: 1.6; padding: 6px 0; border-top: 1px solid var(--border-color); }
        .crit .lv { font-weight: 800; color: var(--primary-color); }
        .fix { padding: 8px 0; border-top: 1px solid var(--border-color); font-size: 0.92rem; line-height: 1.6; }
        .fix .o { color: #ff8f73; text-decoration: line-through; text-decoration-thickness: 1px; }
        .fix .b { color: #57d9a3; }
        .fix .w { font-size: 0.8rem; color: var(--text-muted); }
        .model, .transcript { font-size: 0.95rem; line-height: 1.8; white-space: pre-wrap; }
        .hist { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        .hist td, .hist th { text-align: left; padding: 6px 4px; border-top: 1px solid var(--border-color); }
        .hist th { color: var(--text-muted); font-weight: 500; border-top: 0; }
        .hist tr[data-id] { cursor: pointer; }
        .hist tr[data-id]:hover td { background: var(--light-bg-1); }
        .tag { font-size: 0.75rem; border: 1px solid var(--border-color); border-radius: 999px; padding: 1px 8px; color: var(--text-muted); }
        @media (max-width: 520px) { .crit { grid-template-columns: 90px 40px 1fr; } }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>一段話口說</h1>
    <div class="sub">給一個題目，準備 30 秒後講 1 到 2 分鐘。錄音直接交給 AI 聽（不先轉文字），依 CEFR 口說標準評五個項目：用字句型、文法、流暢度、組織、發音，再告訴你哪些句子可以怎麼改，並用你自己的內容改寫成目標等級的範例說法。練習時間算進口說時數。</div>

    <?php if (!$ready): ?>
        <div class="card">還沒有一段話口說的資料表。請先在 phpMyAdmin 執行 <code>migrations/2026-12-05_add_speech_logs.sql</code>。</div>
    <?php else: ?>
    <div class="card" id="startCard">
        <div class="row">
            <select id="typePick"><?php foreach (SP_TYPES as $k => $t): ?><option value="<?= $k ?>"><?= $h($t['name']) ?></option><?php endforeach; ?></select>
            <select id="levelPick"><?php foreach (SP_LEVELS as $lv): ?><option value="<?= $lv ?>">目標 <?= $lv ?></option><?php endforeach; ?></select>
            <select id="lenPick"><option value="60">講 1 分鐘</option><option value="120" selected>講 2 分鐘</option></select>
            <button class="btn btn-primary" id="topicBtn">出題</button>
        </div>
        <textarea id="ownTopic" hidden placeholder="輸入你想講的題目，例如：Explain your research to someone outside your field."></textarea>
        <div class="muted" id="typeDesc" style="margin-top: 8px;"></div>
        <div class="err" id="startErr" hidden></div>
    </div>

    <div class="card" id="task" hidden></div>
    <div class="card" id="result" hidden></div>

    <div class="card">
        <h2>紀錄<?php if ($avgLabel): ?> <span class="muted">（最近 <?= count($recent) ?> 次平均約 <?= $h($avgLabel) ?>）</span><?php endif; ?></h2>
        <?php if (!$history): ?>
            <div class="muted">還沒有紀錄。</div>
        <?php else: ?>
            <table class="hist">
                <tr><th>日期</th><th>題目</th><th>長度</th><th>等級</th></tr>
                <?php foreach ($history as $r): ?>
                    <tr data-id="<?= (int)$r['id'] ?>"><td><?= $h(substr($r['created_at'], 5, 11)) ?></td><td><span class="tag"><?= $h(SP_TYPES[$r['task_type']]['name'] ?? $r['task_type']) ?></span> <?= $h($r['title']) ?></td><td><?= floor($r['duration_sec'] / 60) ?>:<?= str_pad($r['duration_sec'] % 60, 2, '0', STR_PAD_LEFT) ?></td><td><b><?= $h($r['overall'] ?: '-') ?></b></td></tr>
                <?php endforeach; ?>
            </table>
            <div class="muted" style="margin-top: 6px;">點一列可以看當時的評分。</div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<script src="study_idle.js?v=<?= time() ?>"></script>
<script>
const LANG = <?= json_encode($lang) ?>;
const TYPES = <?= json_encode(SP_TYPES, JSON_UNESCAPED_UNICODE) ?>;
const READY = <?= $ready ? 'true' : 'false' ?>;
const CRIT = { range: '用字與句型', accuracy: '文法正確度', fluency: '流暢度', coherence: '組織與連接', pronunciation: '發音與語調' };
if (READY) (function () {
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const store = { get(k, d) { try { return localStorage.getItem('speech:' + k) ?? d; } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem('speech:' + k, v); } catch (e) {} } };
    const defLevel = LANG === 'en' ? 'C1' : 'B1';
    $('typePick').value = store.get('type', 'explain');
    $('levelPick').value = store.get('level', defLevel);
    $('lenPick').value = store.get('len', '120');
    const syncType = () => {
        $('ownTopic').hidden = $('typePick').value !== 'own';
        $('typeDesc').textContent = TYPES[$('typePick').value].desc;
        store.set('type', $('typePick').value);
    };
    $('typePick').onchange = syncType; syncType();
    $('levelPick').onchange = () => store.set('level', $('levelPick').value);
    $('lenPick').onchange = () => store.set('len', $('lenPick').value);

    // 學習時數：算口說，90 秒沒操作不算；錄音中一直算有在練
    const clock = StudyIdle.counter();
    function saveTime(beacon) {
        clock.stop();
        if (clock.peek() < 5) return;
        const fd = new FormData();
        fd.append('action', 'save_time'); fd.append('target_lang', LANG); fd.append('study_mode', 'speaking'); fd.append('duration_sec', clock.take());
        if (beacon && navigator.sendBeacon) navigator.sendBeacon('review.php', fd); else fetch('review.php', { method: 'POST', body: fd }).catch(() => {});
    }
    window.addEventListener('pagehide', () => saveTime(true));

    async function post(data, file) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
        if (file) fd.append('audio', file.blob, 'speech');
        const r = await fetch('speech.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.success) throw new Error(j.error || '失敗');
        return j;
    }

    let topic = null, type = '', level = '', maxSec = 120, timerId = null, recorder = null, chunks = [], recBlob = null, recMime = '', recSec = 0, recUrl = '';
    $('topicBtn').onclick = async () => {
        $('topicBtn').disabled = true; $('startErr').hidden = true;
        type = $('typePick').value; level = $('levelPick').value; maxSec = +$('lenPick').value;
        $('result').hidden = true;
        $('task').hidden = false; $('task').innerHTML = '<div class="loading">AI 正在出題…</div>';
        try {
            const j = await post({ action: 'topic', type, level, own: $('ownTopic').value });
            topic = j.topic; recBlob = null;
            clock.start();
            renderTask();
            $('task').scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (e) { $('task').hidden = true; $('startErr').textContent = e.message; $('startErr').hidden = false; }
        $('topicBtn').disabled = false;
    };

    const fmt = s => Math.floor(s / 60) + ':' + String(Math.floor(s % 60)).padStart(2, '0');
    function topicHtml(t) {
        return `<div class="topic-title">${esc(TYPES[type]?.name || '')}${t.title ? '・' + esc(t.title) : ''}</div>
            <div class="topic-prompt">${esc(t.prompt)}</div>
            ${t.prompt_tw ? `<div class="topic-tw">${esc(t.prompt_tw)}</div>` : ''}
            ${(t.points || []).length ? `<ul class="points">${t.points.map(p => `<li>${esc(p)}</li>`).join('')}</ul>` : ''}`;
    }
    function renderTask() {
        clearInterval(timerId);
        $('task').innerHTML = topicHtml(topic) + `
            <div class="timer" id="tm">0:30<small id="tmNote">準備時間，想一下要講的重點</small></div>
            <div class="bar"><div id="tmBar"></div></div>
            <div class="center" id="ctl"><button class="btn btn-primary" id="recBtn">開始錄音</button><button class="btn" id="newBtn">換一題</button></div>
            <div class="err" id="taskErr" hidden></div>`;
        let prep = 30;
        timerId = setInterval(() => {
            prep--;
            if (!$('tm')) return clearInterval(timerId);
            $('tm').firstChild.nodeValue = fmt(Math.max(0, prep));
            $('tmBar').style.width = ((30 - prep) / 30 * 100) + '%';
            if (prep <= 0) { clearInterval(timerId); $('tmNote').textContent = '準備時間到了，可以開始錄音'; }
        }, 1000);
        $('recBtn').onclick = startRec;
        $('newBtn').onclick = () => $('topicBtn').click();
    }

    async function startRec() {
        clearInterval(timerId);
        let stream;
        try { stream = await navigator.mediaDevices.getUserMedia({ audio: true }); }
        catch (e) { showTaskErr('麥克風存取失敗，請允許瀏覽器使用麥克風。'); return; }
        chunks = []; recorder = new MediaRecorder(stream);
        recorder.ondataavailable = e => { if (e.data.size > 0) chunks.push(e.data); };
        const t0 = performance.now();
        recorder.onstop = () => {
            stream.getTracks().forEach(t => t.stop());
            recSec = Math.round((performance.now() - t0) / 1000);
            recMime = recorder.mimeType || 'audio/webm';
            recBlob = new Blob(chunks, { type: recMime });
            if (recUrl) URL.revokeObjectURL(recUrl);
            recUrl = URL.createObjectURL(recBlob);
            renderRecorded();
        };
        recorder.start();
        $('tmNote').textContent = '錄音中，講完按「講完了」';
        $('ctl').innerHTML = '<button class="btn rec" id="stopBtn">講完了</button>';
        $('stopBtn').onclick = () => recorder.state === 'recording' && recorder.stop();
        timerId = setInterval(() => {
            const s = (performance.now() - t0) / 1000;
            StudyIdle.mark();
            if (!$('tm')) return;
            $('tm').firstChild.nodeValue = fmt(s);
            $('tmBar').style.width = Math.min(100, s / maxSec * 100) + '%';
            if (s >= maxSec) { clearInterval(timerId); if (recorder.state === 'recording') recorder.stop(); }
        }, 250);
    }
    function renderRecorded() {
        clearInterval(timerId);
        $('tm').firstChild.nodeValue = fmt(recSec);
        $('tmNote').textContent = recSec < 20 ? '錄得有點短，評分會不太準，可以重錄' : '錄好了，可以先聽一遍再送出';
        $('ctl').innerHTML = `<audio controls src="${recUrl}" style="width: 100%; margin-bottom: 8px;"></audio>
            <button class="btn btn-primary" id="sendBtn">送出評分</button><button class="btn" id="againBtn">重錄</button>`;
        $('sendBtn').onclick = evaluate;
        $('againBtn').onclick = startRec;
    }
    function showTaskErr(m) { const e = $('taskErr'); if (e) { e.textContent = m; e.hidden = false; } }

    async function evaluate() {
        $('sendBtn').disabled = true; $('againBtn').disabled = true;
        $('result').hidden = false; $('result').innerHTML = '<div class="loading">AI 正在聽你的錄音並評分（大約 20–60 秒）…</div>';
        $('result').scrollIntoView({ behavior: 'smooth', block: 'start' });
        try {
            const j = await post({ action: 'evaluate', type, level, topic: JSON.stringify(topic), seconds: recSec, audio_mime: recMime }, { blob: recBlob });
            renderResult(j.topic, j.result, recSec);
            saveTime(false); clock.start(); // 看評分的時間也算
        } catch (e) {
            $('result').innerHTML = `<div class="err">${esc(e.message)}</div>`;
            $('sendBtn').disabled = false; $('againBtn').disabled = false;
        }
    }

    function renderResult(t, r, sec) {
        const c = r.criteria || {};
        $('result').hidden = false;
        $('result').innerHTML = `
            <div class="overall"><span class="muted">整體</span><b>${esc(r.overall || '無法判斷')}</b><span class="muted">目標 ${esc(r.level || '')}・${fmt(sec || 0)}</span></div>
            ${r.strengths ? `<div class="muted"><b>做得好：</b>${esc(r.strengths)}</div>` : ''}
            ${r.focus ? `<div class="muted" style="margin-bottom: 8px;"><b>下次加強：</b>${esc(r.focus)}</div>` : ''}
            ${Object.keys(CRIT).map(k => `<div class="crit"><span>${CRIT[k]}</span><span class="lv">${esc(c[k]?.level || '-')}</span><span>${esc(c[k]?.comment || '')}</span></div>`).join('')}
            ${(r.corrections || []).length ? `<h2 style="margin-top: 16px;">可以這樣改</h2>` + r.corrections.map(f => `<div class="fix"><div class="o">${esc(f.original)}</div><div class="b">${esc(f.better)}</div><div class="w">${esc(f.why)}</div></div>`).join('') : ''}
            ${(r.pronunciation_notes || []).length ? `<h2 style="margin-top: 16px;">發音</h2>` + r.pronunciation_notes.map(p => `<div class="fix"><b>${esc(p.word)}</b>：${esc(p.issue)}</div>`).join('') : ''}
            ${(r.phrases || []).length ? `<h2 style="margin-top: 16px;">值得學的表達</h2>` + r.phrases.map(p => `<div class="fix"><b>${esc(p.expr)}</b><div class="w">${esc(p.tw)}</div></div>`).join('') : ''}
            ${r.model ? `<h2 style="margin-top: 16px;">${esc(r.level || '')} 範例說法（用你的內容改寫）</h2><div class="model">${esc(r.model)}</div>` : ''}
            <details style="margin-top: 14px;"><summary class="muted">AI 聽到的內容（逐字稿）</summary><div class="transcript" style="margin-top: 6px;">${esc(r.transcript)}</div></details>
            <details style="margin-top: 8px;"><summary class="muted">題目</summary><div style="margin-top: 6px;">${topicHtml(t)}</div></details>
            <div class="row" style="margin-top: 14px;"><button class="btn btn-primary" id="nextTopic">再一題</button>${recBlob ? '<button class="btn" id="retry">同一題再講一次</button>' : ''}</div>`;
        $('nextTopic').onclick = () => { $('startCard').scrollIntoView({ behavior: 'smooth' }); $('topicBtn').click(); };
        if ($('retry')) $('retry').onclick = () => { topic = t; recBlob = null; clock.start(); renderTask(); $('result').hidden = true; $('task').scrollIntoView({ behavior: 'smooth', block: 'start' }); };
    }

    // 看以前的評分
    document.querySelectorAll('.hist tr[data-id]').forEach(tr => tr.addEventListener('click', async () => {
        $('result').hidden = false; $('result').innerHTML = '<div class="loading">載入中…</div>';
        try {
            const j = await post({ action: 'load', id: tr.dataset.id });
            recBlob = null; type = '';
            renderResult(j.topic, j.result, j.seconds);
            $('result').scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (e) { $('result').innerHTML = `<div class="err">${esc(e.message)}</div>`; }
    }));
})();
</script>
</body>
</html>
