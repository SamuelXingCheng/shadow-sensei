<?php
// speech.php
// 一段話口說：給一個題目講 1–2 分鐘，錄音直接交給 AI 聽（不先轉文字），依程度評分（日文用 JLPT N5–N1，英文用 CEFR）。
//   - 五個項目各自給等級：用字句型、文法、流暢度、組織、發音
//   - 逐句修正、發音問題、用自己的內容改寫成目標等級的範例說法、值得學的表達
//   - 時間記成「一段話」（study_mode speech，獨立一類）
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
$spLevels = $lang === 'ja' ? ['N5', 'N4', 'N3', 'N2', 'N1'] : ['A2', 'B1', 'B2', 'C1', 'C2'];
// 前端傳回來的題目只留振假名標籤
$rubyOnly = function ($v, $plain) use ($h) {
    $v = trim((string)$v);
    if ($v === '' || stripos($v, '<ruby') === false) return $h($plain);
    return mb_substr(preg_replace('/<(ruby|rt)\b[^>]*>/i', '<$1>', strip_tags($v, '<ruby><rt>')), 0, 2000);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        if (!$ready) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-05_add_speech_logs.sql。');
        $level = in_array($_POST['level'] ?? '', $spLevels, true) ? $_POST['level'] : ($lang === 'ja' ? 'N5' : 'C1');

        if ($action === 'topic') {
            $type = $_POST['type'] ?? 'explain';
            if (!isset(SP_TYPES[$type])) throw new Exception('題型不正確');
            if ($type === 'own') {
                $own = trim(mb_substr((string)($_POST['own'] ?? ''), 0, 500));
                if ($own === '') throw new Exception('請先輸入題目。');
                $topic = ['title' => mb_substr($own, 0, 40), 'prompt' => $own, 'points' => [], 'prompt_tw' => '', 'prompt_html' => '', 'points_tw' => [], 'starters' => []];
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
                'points' => array_slice(array_map(fn($p) => mb_substr((string)$p, 0, 80), (array)($topic['points'] ?? [])), 0, 4), 'prompt_tw' => mb_substr((string)($topic['prompt_tw'] ?? ''), 0, 400),
                'prompt_html' => $lang === 'ja' ? $rubyOnly($topic['prompt_html'] ?? '', mb_substr((string)$topic['prompt'], 0, 600)) : '',
                'points_tw' => array_slice(array_map(fn($p) => mb_substr((string)$p, 0, 80), (array)($topic['points_tw'] ?? [])), 0, 4),
                'starters' => array_slice(array_values(array_filter(array_map(fn($x) => is_array($x) && trim((string)($x['text'] ?? '')) !== '' ? ['text' => mb_substr((string)$x['text'], 0, 120), 'html' => $lang === 'ja' ? $rubyOnly($x['html'] ?? '', mb_substr((string)$x['text'], 0, 120)) : $h(mb_substr((string)$x['text'], 0, 120)), 'tw' => mb_substr((string)($x['tw'] ?? ''), 0, 120)] : null, (array)($topic['starters'] ?? [])))), 0, 4)];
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
            echo json_encode(['success' => true, 'id' => (int)($_POST['id'] ?? 0), 'topic' => json_decode($row['topic'], true), 'result' => json_decode($row['result'], true), 'seconds' => (int)$row['duration_sec']], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // 把修正句、表達例句加入口說複習（存成句子），不會的字存到弱點分析的不熟單字
        if ($action === 'save') {
            $kind = $_POST['kind'] ?? '';
            $idx = (int)($_POST['idx'] ?? -1);
            $st = $pdo->prepare("SELECT id, topic, result FROM speech_logs WHERE id = ? AND user_id = ?");
            $st->execute([(int)($_POST['id'] ?? 0), $uid]);
            $row = $st->fetch();
            if (!$row) throw new Exception('找不到這筆紀錄。');
            $r = json_decode($row['result'], true) ?: [];
            $tp = json_decode($row['topic'], true) ?: [];
            $key = $kind . $idx;
            $out = ['success' => true];
            if ($kind === 'fix' || $kind === 'phrase') {
                $x = ($kind === 'fix' ? ($r['corrections'] ?? []) : ($r['phrases'] ?? []))[$idx] ?? null;
                if (!$x) throw new Exception('找不到這一項。');
                if ($kind === 'fix') {
                    $plain = $x['fix'] ?? ($x['better'] ?? '');
                    $html = $x['html'] ?? '';
                    $tw = $x['tw'] ?? '';
                    $exp = implode("\n", array_filter(['一段話口說的修正', '原本：' . $x['original'], !empty($x['why']) ? '為什麼：' . $x['why'] : '', !empty($x['tip']) ? '記法：' . $x['tip'] : '', !empty($x['natural']) ? '參考說法：' . $x['natural'] : '']));
                } else {
                    $plain = ($x['example'] ?? '') !== '' ? $x['example'] : $x['expr'];
                    $html = ($x['example'] ?? '') !== '' ? ($x['example_html'] ?? '') : '';
                    $tw = ($x['example'] ?? '') !== '' ? ($x['example_tw'] ?? '') : ($x['tw'] ?? '');
                    $exp = implode("\n", array_filter(['一段話口說的表達', '表達：' . $x['expr'] . (!empty($x['tw']) ? '（' . $x['tw'] . '）' : ''), !empty($x['said']) ? '你原本說：' . $x['said'] : '']));
                }
                if (trim($plain) === '') throw new Exception('這一項沒有句子可以存。');
                if ($html === '') $html = $h($plain);
                $title = '一段話口說（' . (CURRENT_USER_ID === 2 ? '倚恩' : '信呈') . '）';
                $sl = $pdo->prepare("SELECT id FROM lessons WHERE title = ? AND target_lang = ? LIMIT 1");
                $sl->execute([$title, $lang]);
                $lessonId = (int)$sl->fetchColumn();
                if (!$lessonId) {
                    $pdo->prepare("INSERT INTO lessons (target_lang, textbook_id, title, description, status) VALUES (?, NULL, ?, '一段話口說評分後存下的修正句和表達例句', 1)")->execute([$lang, $title]);
                    $lessonId = (int)$pdo->lastInsertId();
                }
                $dup = $pdo->prepare("SELECT id FROM sentences WHERE lesson_id = ? AND jp_plain = ? LIMIT 1");
                $dup->execute([$lessonId, $plain]);
                if (!$dup->fetchColumn()) {
                    $pdo->prepare("INSERT INTO sentences (lesson_id, target_lang, jp_plain, jp_html, tw_translation, ai_explanation, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$lessonId, $lang, $plain, $html, $tw, $exp, time() % 1000000]);
                }
                $out['lesson'] = $lessonId;
            } elseif ($kind === 'word') {
                $x = ($r['vocab'] ?? [])[$idx] ?? null;
                if (!$x) throw new Exception('找不到這個字。');
                if (!anTableExists($pdo, 'listening_words')) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-05_add_listening_comprehension.sql。');
                $ctx = mb_substr('一段話口說：' . ($tp['title'] ?? ''), 0, 500);
                $ctw = mb_substr(implode('。', array_filter([$x['tw'] ?? '', $x['note'] ?? ''])), 0, 500);
                $pdo->prepare("INSERT INTO listening_words (user_id, target_lang, word, context, context_tw, item_id) VALUES (?,?,?,?,?,NULL) ON DUPLICATE KEY UPDATE context = VALUES(context), context_tw = VALUES(context_tw), item_id = NULL")
                    ->execute([$uid, $lang, mb_substr($x['word'], 0, 100), $ctx, $ctw]);
            } else {
                throw new Exception('不知道要存什麼。');
            }
            $r['saved'][$key] = true;
            $pdo->prepare("UPDATE speech_logs SET result = ? WHERE id = ?")->execute([json_encode($r, JSON_UNESCAPED_UNICODE), $row['id']]);
            echo json_encode($out, JSON_UNESCAPED_UNICODE);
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
$scale = $lang === 'ja' ? ['N5', 'N4', 'N3', 'N2', 'N1'] : ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'];
$lvNum = function ($v) use ($scale) {
    $i = $v ? array_search(rtrim($v, '+'), $scale, true) : false;
    return $i === false ? null : $i + 1 + (substr($v, -1) === '+' ? 0.5 : 0);
};
$recent = array_values(array_filter(array_map(fn($r) => $lvNum($r['overall']), array_slice($history, 0, 5))));
$avgLabel = '';
if ($recent) {
    $avg = array_sum($recent) / count($recent);
    $base = $scale[max(0, min(count($scale) - 1, (int)floor($avg) - 1))];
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
        .starters { margin-top: 12px; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 6px; background: var(--light-bg-1); }
        .starters .st { display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline; padding: 2px 0; }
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
        .fx-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 4px; }
        .fx-line { display: grid; grid-template-columns: 38px 1fr; gap: 6px; }
        .fx-l { font-size: 0.75rem; color: var(--text-muted); padding-top: 3px; }
        mark.del { background: rgba(255, 86, 48, 0.22); color: #ff8f73; text-decoration: line-through; border-radius: 3px; padding: 0 2px; }
        mark.add { background: rgba(54, 179, 126, 0.22); color: #57d9a3; border-radius: 3px; padding: 0 2px; font-weight: 600; }
        .fix .tip { font-size: 0.82rem; color: var(--primary-color); margin-top: 2px; }
        .ruby { font-size: 1rem; line-height: 2.1; }
        .btn-sm { padding: 3px 10px; font-size: 0.78rem; }
        .plan { margin: 0; padding-left: 20px; font-size: 0.92rem; line-height: 1.8; }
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
    <div class="sub">給一個題目，準備後講 30 秒到 2 分鐘。錄音直接交給 AI 聽（不先轉文字），依程度（日文 JLPT N5–N1，英文 CEFR）評五個項目：用字句型、文法、流暢度、組織、發音，再從你自己的講法出發給最小的改法和記法、下次可以換用的表達；修正句和表達可以加入口說複習，不會的字可以存到弱點分析。練習時間在時數圖單獨算成「一段話」。</div>

    <?php if (!$ready): ?>
        <div class="card">還沒有一段話口說的資料表。請先在 phpMyAdmin 執行 <code>migrations/2026-12-05_add_speech_logs.sql</code>。</div>
    <?php else: ?>
    <div class="card" id="startCard">
        <div class="row">
            <select id="typePick"><?php foreach (SP_TYPES as $k => $t): ?><option value="<?= $k ?>"><?= $h($t['name']) ?></option><?php endforeach; ?></select>
            <select id="levelPick"><?php foreach ($spLevels as $lv): ?><option value="<?= $lv ?>">目標 <?= $lv ?></option><?php endforeach; ?></select>
            <select id="lenPick"><option value="30">講 30 秒</option><option value="60">講 1 分鐘</option><option value="120" selected>講 2 分鐘</option></select>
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
    const LEVELS = <?= json_encode($spLevels) ?>;
    const defLevel = LANG === 'en' ? 'C1' : 'N5';
    const lowLv = lv => ['N5', 'N4', 'A2'].includes(lv);
    $('typePick').value = store.get('type', 'explain');
    const savedLv = store.get('level_' + LANG, defLevel);
    $('levelPick').value = LEVELS.includes(savedLv) ? savedLv : defLevel;
    $('lenPick').value = store.get('len_' + LANG, lowLv($('levelPick').value) ? '60' : '120');
    const syncType = () => {
        $('ownTopic').hidden = $('typePick').value !== 'own';
        $('typeDesc').textContent = TYPES[$('typePick').value].desc;
        store.set('type', $('typePick').value);
    };
    $('typePick').onchange = syncType; syncType();
    $('levelPick').onchange = () => { store.set('level_' + LANG, $('levelPick').value); if (store.get('len_' + LANG, '') === '') $('lenPick').value = lowLv($('levelPick').value) ? '60' : '120'; };
    $('lenPick').onchange = () => store.set('len_' + LANG, $('lenPick').value);

    // 學習時數：算口說，90 秒沒操作不算；錄音中一直算有在練
    const clock = StudyIdle.counter();
    function saveTime(beacon) {
        clock.stop();
        if (clock.peek() < 5) return;
        const fd = new FormData();
        fd.append('action', 'save_time'); fd.append('target_lang', LANG); fd.append('study_mode', 'speech'); fd.append('duration_sec', clock.take());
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
            <div class="topic-prompt">${LANG !== 'en' && /<ruby>/i.test(t.prompt_html || '') ? t.prompt_html : esc(t.prompt)}</div>
            ${t.prompt_tw ? `<div class="topic-tw">${esc(t.prompt_tw)}</div>` : ''}
            ${(t.points || []).length ? `<ul class="points">${t.points.map((p, i) => `<li>${esc(p)}${t.points_tw?.[i] ? `<span class="topic-tw">（${esc(t.points_tw[i])}）</span>` : ''}</li>`).join('')}</ul>` : ''}
            ${(t.starters || []).length ? `<div class="starters"><div class="topic-title" style="margin-bottom: 4px;">開口可以這樣說</div>${t.starters.map(x => `<div class="st"><span class="ruby">${x.html || esc(x.text)}</span>${x.tw ? `<span class="topic-tw">${esc(x.tw)}</span>` : ''}</div>`).join('')}</div>` : ''}`;
    }
    const prepSec = () => lowLv(level) ? 60 : 30; // 低程度準備時間給 60 秒
    function renderTask() {
        clearInterval(timerId);
        $('task').innerHTML = topicHtml(topic) + `
            <div class="timer" id="tm">${fmt(prepSec())}<small id="tmNote">準備時間，想一下要講的重點${(topic.starters || []).length ? '，可以先看「開口可以這樣說」' : ''}</small></div>
            <div class="bar"><div id="tmBar"></div></div>
            <div class="center" id="ctl"><button class="btn btn-primary" id="recBtn">開始錄音</button><button class="btn" id="newBtn">換一題</button></div>
            <div class="err" id="taskErr" hidden></div>`;
        const P = prepSec(); let prep = P;
        timerId = setInterval(() => {
            prep--;
            if (!$('tm')) return clearInterval(timerId);
            $('tm').firstChild.nodeValue = fmt(Math.max(0, prep));
            $('tmBar').style.width = ((P - prep) / P * 100) + '%';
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
            curId = j.id; renderResult(j.topic, j.result, recSec);
            saveTime(false); clock.start(); // 看評分的時間也算
        } catch (e) {
            $('result').innerHTML = `<div class="err">${esc(e.message)}</div>`;
            $('sendBtn').disabled = false; $('againBtn').disabled = false;
        }
    }

    // 找出兩句話差在哪：英文以單字比，日文以字比（LCS），讓你一眼看到只改了哪裡
    const toks = str => LANG === 'en' ? (String(str).match(/[\w'’-]+|\s+|[^\s\w]/g) || []) : Array.from(String(str));
    function diff(a, b) {
        const A = toks(a), B = toks(b), n = A.length, m = B.length;
        if (n * m > 40000) return { o: esc(a), f: esc(b) };
        const norm = x => LANG === 'en' ? x.toLowerCase().replace(/’/g, "'") : x;
        const L = Array.from({ length: n + 1 }, () => new Int16Array(m + 1));
        for (let i = n - 1; i >= 0; i--) for (let j = m - 1; j >= 0; j--) L[i][j] = norm(A[i]) === norm(B[j]) ? L[i + 1][j + 1] + 1 : Math.max(L[i + 1][j], L[i][j + 1]);
        let i = 0, j = 0, o = '', f = '';
        const ws = x => /^\s+$/.test(x);
        while (i < n || j < m) {
            if (i < n && j < m && norm(A[i]) === norm(B[j])) { o += esc(A[i]); f += esc(B[j]); i++; j++; }
            else if (j < m && (i >= n || L[i][j + 1] >= L[i + 1][j])) { f += ws(B[j]) ? B[j] : `<mark class="add">${esc(B[j])}</mark>`; j++; }
            else { o += ws(A[i]) ? A[i] : `<mark class="del">${esc(A[i])}</mark>`; i++; }
        }
        return { o: o.replace(/<\/mark>(\s*)<mark class="(add|del)">/g, '$1'), f: f.replace(/<\/mark>(\s*)<mark class="(add|del)">/g, '$1') };
    }
    const KIND = { grammar: '文法', word: '用字', natural: '不自然', missing: '少了東西' };
    let curId = 0;
    const saveBtn = (r, key, label) => r.saved?.[key] ? `<button class="btn btn-sm" disabled>已${label}</button>` : `<button class="btn btn-sm sv" data-key="${key}">${label}</button>`;

    function renderResult(t, r, sec) {
        const c = r.criteria || {};
        const hasRuby = h => /<ruby>/i.test(h || '');
        const fixes = (r.corrections || []).map((f, i) => {
            const fix = f.fix || f.better || '';
            const d = diff(f.original, fix);
            return `<div class="fix">
                <div class="fx-head"><span class="tag">${esc(KIND[f.kind] || '修正')}</span>${curId ? saveBtn(r, 'fix' + i, '加入口說複習') : ''}</div>
                <div class="fx-line"><span class="fx-l">你說</span><span class="o2">${d.o}</span></div>
                <div class="fx-line"><span class="fx-l">改成</span><span class="b2">${d.f}</span></div>
                ${LANG !== 'en' && hasRuby(f.html) ? `<div class="fx-line"><span class="fx-l">讀音</span><span class="ruby">${f.html}</span></div>` : ''}
                ${f.tw ? `<div class="w">${esc(f.tw)}</div>` : ''}
                ${f.why ? `<div class="w">為什麼：${esc(f.why)}</div>` : ''}
                ${f.tip ? `<div class="tip">記法：${esc(f.tip)}</div>` : ''}
                ${f.natural ? `<div class="w">參考（更道地的說法）：${esc(f.natural)}</div>` : ''}
            </div>`;
        }).join('');
        const phrases = (r.phrases || []).map((p, i) => `<div class="fix">
                <div class="fx-head"><span><b>${esc(p.expr)}</b></span>${curId && (p.example || p.expr) ? saveBtn(r, 'phrase' + i, '加入口說複習') : ''}</div>
                ${p.said ? `<div class="w">你這次說：${esc(p.said)}</div>` : ''}
                ${p.tw ? `<div class="w">${esc(p.tw)}</div>` : ''}
                ${p.example ? `<div class="fx-line" style="margin-top: 4px;"><span class="fx-l">例句</span><span>${LANG !== 'en' && hasRuby(p.example_html) ? `<span class="ruby">${p.example_html}</span>` : esc(p.example)}${p.example_tw ? `<div class="w">${esc(p.example_tw)}</div>` : ''}</span></div>` : ''}
            </div>`).join('');
        const vocab = (r.vocab || []).map((v, i) => `<div class="fix"><div class="fx-head"><span><b>${esc(v.word)}</b>　${esc(v.tw)}</span>${curId ? saveBtn(r, 'word' + i, '存到不熟單字') : ''}</div>${v.note ? `<div class="w">${esc(v.note)}</div>` : ''}</div>`).join('');
        $('result').hidden = false;
        $('result').innerHTML = `
            <div class="overall"><span class="muted">整體</span><b>${esc(r.overall || '無法判斷')}</b><span class="muted">目標 ${esc(r.level || '')}・${fmt(sec || 0)}</span></div>
            ${r.strengths ? `<div class="muted"><b>做得好：</b>${esc(r.strengths)}</div>` : ''}
            ${r.focus ? `<div class="muted" style="margin-bottom: 8px;"><b>下次加強：</b>${esc(r.focus)}</div>` : ''}
            ${Object.keys(CRIT).map(k => `<div class="crit"><span>${CRIT[k]}</span><span class="lv">${esc(c[k]?.level || '-')}</span><span>${esc(c[k]?.comment || '')}</span></div>`).join('')}
            ${fixes ? `<h2 style="margin-top: 16px;">從你的講法改起</h2><div class="muted">只改必要的地方，紅色是要拿掉或換掉的，綠色是改上去的。</div>` + fixes : ''}
            ${phrases ? `<h2 style="margin-top: 16px;">下次可以這樣講</h2><div class="muted">把你這次比較簡單的說法換成這些，例句用的是你自己的內容。</div>` + phrases : ''}
            ${vocab ? `<h2 style="margin-top: 16px;">想講但不會的字</h2>` + vocab : ''}
            ${(r.pronunciation_notes || []).length ? `<h2 style="margin-top: 16px;">發音</h2>` + r.pronunciation_notes.map(p => `<div class="fix"><b>${esc(p.word)}</b>：${esc(p.issue)}${p.tip ? `<div class="tip">練法：${esc(p.tip)}</div>` : ''}</div>`).join('') : ''}
            ${(r.plan || []).length ? `<h2 style="margin-top: 16px;">同一題再講一次，可以這樣做</h2><ol class="plan">${r.plan.map(p => `<li>${esc(p)}</li>`).join('')}</ol>` : ''}
            ${r.model ? `<details style="margin-top: 14px;"><summary class="muted">參考：${esc(r.level || '')} 程度的完整說法（用你的內容改寫，不用照背）</summary><div class="model" style="margin-top: 6px;">${esc(r.model)}</div></details>` : ''}
            <details style="margin-top: 8px;"><summary class="muted">AI 聽到的內容（逐字稿）</summary><div class="transcript" style="margin-top: 6px;">${esc(r.transcript)}</div></details>
            <details style="margin-top: 8px;"><summary class="muted">題目</summary><div style="margin-top: 6px;">${topicHtml(t)}</div></details>
            <div class="muted" id="saveNote" style="margin-top: 10px;"></div>
            <div class="row" style="margin-top: 14px;"><button class="btn btn-primary" id="nextTopic">再一題</button>${recBlob ? '<button class="btn" id="retry">同一題再講一次</button>' : ''}</div>`;
        $('nextTopic').onclick = () => { $('startCard').scrollIntoView({ behavior: 'smooth' }); $('topicBtn').click(); };
        if ($('retry')) $('retry').onclick = () => { topic = t; recBlob = null; clock.start(); renderTask(); $('result').hidden = true; $('task').scrollIntoView({ behavior: 'smooth', block: 'start' }); };
        $('result').querySelectorAll('.sv').forEach(b => b.onclick = async () => {
            const key = b.dataset.key, kind = key.replace(/\d+$/, ''), idx = key.slice(kind.length);
            b.disabled = true;
            try {
                const j = await post({ action: 'save', id: curId, kind, idx });
                r.saved = r.saved || {}; r.saved[key] = true;
                b.textContent = kind === 'word' ? '已存到不熟單字' : '已加入口說複習';
                $('saveNote').innerHTML = kind === 'word'
                    ? '不熟的字在 <a href="analysis.php#lsWords">弱點分析</a>，可以補例句練。'
                    : `存好的句子在「一段話口說」這一課，<a href="review.php?lesson_id=${j.lesson}&mode=speaking">去口說複習</a>。`;
            } catch (e) { b.disabled = false; alert(e.message); }
        });
    }

    // 看以前的評分
    document.querySelectorAll('.hist tr[data-id]').forEach(tr => tr.addEventListener('click', async () => {
        $('result').hidden = false; $('result').innerHTML = '<div class="loading">載入中…</div>';
        try {
            const j = await post({ action: 'load', id: tr.dataset.id });
            recBlob = null; type = ''; curId = j.id;
            renderResult(j.topic, j.result, j.seconds);
            $('result').scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (e) { $('result').innerHTML = `<div class="err">${esc(e.message)}</div>`; }
    }));
})();
</script>
</body>
</html>
