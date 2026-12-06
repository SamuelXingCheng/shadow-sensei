<?php
// listen.php
// 聽解練習：AI 依程度出會話與廣播題，一組四題（抓重點、接下來做什麼、廣播、即時回應）。
//   - 每題有訓練目的（例如聽出理由、抓數字），答對率照題型、目的、級數分開算
//   - 做過的題目不會再出；答錯的題目用「變化題」重練：同目的換情境、數字和問法
//   - 計分只看前兩次播放內作答；聽力程度 = 由低往上連續「穩固」的最高一級
// 聽力到期的句子（口說選「聽不懂」排進來的）在 listen_sentences.php 複習。
require_once 'db.php';
require_once 'listening_lib.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
$levels = anLevels($lang);
$ready = lsReady($pdo);

function lsLoadItems(PDO $pdo, array $ids) {
    if (!$ids) return [];
    $in = implode(',', array_map('intval', $ids));
    $rows = $pdo->query("SELECT * FROM listening_items WHERE id IN ({$in}) ORDER BY FIELD(id, {$in})")->fetchAll();
    return array_map(fn($r) => [
        'id' => (int)$r['id'], 'type' => $r['type'], 'skill' => $r['skill'], 'level' => $r['level'], 'scene' => (string)$r['scene'],
        'variant' => $r['variant_of'] !== null,
        'script' => json_decode($r['script'], true), 'question' => json_decode($r['question'], true),
    ], $rows);
}

function lsInsert(PDO $pdo, $uid, $lang, $level, array $it, $variantOf = null) {
    $st = $pdo->prepare("INSERT INTO listening_items (user_id, target_lang, type, skill, level, scene, script, question, variant_of) VALUES (?,?,?,?,?,?,?,?,?)");
    $st->execute([$uid, $lang, $it['type'], $it['skill'], $level, $it['scene'], json_encode($it['script'], JSON_UNESCAPED_UNICODE), json_encode($it['question'], JSON_UNESCAPED_UNICODE), $variantOf]);
    return (int)$pdo->lastInsertId();
}

// ===== AJAX =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        if (!$ready) throw new Exception('資料庫還沒有聽解資料表，請先執行 migrations/2026-12-04_add_listening_items.sql。');

        if ($action === 'generate') {
            $stats = lsStats($pdo, $lang, $uid);
            $level = in_array($_POST['level'] ?? '', $levels, true) ? $_POST['level'] : $stats['next'];
            $pick = lsPickSkills($stats);
            $skillDesc = [];
            foreach ($pick as $type => $sk) $skillDesc[$type] = LS_SKILLS[$type][$sk];
            $raw = (new AiService($config))->generateListeningSet($level, $skillDesc, lsHints($pdo, $lang, $uid, $level));
            $ids = [];
            foreach ($pick as $type => $sk) {
                $it = lsNormalizeItem($raw[$type] ?? null, $type, $sk);
                if ($it) $ids[] = lsInsert($pdo, $uid, $lang, $level, $it);
            }
            if (!$ids) throw new Exception('AI 出的題目格式不對，請再按一次。');
            echo json_encode(['success' => true, 'items' => lsLoadItems($pdo, $ids)], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'variants') {
            // 答錯、還沒有變化題的題目，最多 4 題
            $st = $pdo->prepare("SELECT i.* FROM listening_logs g JOIN listening_items i ON i.id = g.item_id
                WHERE g.user_id = ? AND g.target_lang = ? AND g.is_correct = 0
                  AND NOT EXISTS (SELECT 1 FROM listening_items v WHERE v.variant_of = g.item_id AND v.user_id = g.user_id)
                ORDER BY g.created_at DESC LIMIT 4");
            $st->execute([$uid, $lang]);
            $src = []; $desc = [];
            foreach ($st->fetchAll() as $r) {
                $src[(int)$r['id']] = ['type' => $r['type'], 'skill' => $r['skill'], 'level' => $r['level'], 'scene' => $r['scene'],
                    'script' => json_decode($r['script'], true), 'question' => json_decode($r['question'], true)];
                $desc[(int)$r['id']] = LS_SKILLS[$r['type']][$r['skill']] ?? $r['skill'];
            }
            if (!$src) throw new Exception('目前沒有要做變化題的錯題。');
            $raw = (new AiService($config))->generateListeningVariants($src, $desc);
            $ids = [];
            foreach ($src as $id => $o) {
                $it = lsNormalizeItem($raw[$id] ?? $raw[(string)$id] ?? null, $o['type'], $o['skill']);
                if ($it) $ids[] = lsInsert($pdo, $uid, $lang, $o['level'], $it, $id);
            }
            if (!$ids) throw new Exception('AI 出的變化題格式不對，請再按一次。');
            echo json_encode(['success' => true, 'items' => lsLoadItems($pdo, $ids)], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'answer') {
            $id = (int)($_POST['item_id'] ?? 0);
            $st = $pdo->prepare("SELECT * FROM listening_items WHERE id = ? AND user_id = ?");
            $st->execute([$id, $uid]);
            $item = $st->fetch();
            if (!$item) throw new Exception('找不到這一題。');
            $q = json_decode($item['question'], true);
            $chosen = (int)($_POST['chosen'] ?? -1);
            $plays = max(1, min(9, (int)($_POST['plays'] ?? 1)));
            $correct = $chosen === (int)$q['answer'] ? 1 : 0;
            $comp = (int)($_POST['comprehension'] ?? 0);
            $comp = $comp >= 1 && $comp <= 3 ? $comp : null;
            // 欄位分開檢查：有人只加了 comprehension、還沒有 audio_sec 時也能作答
            if (anColumnExists($pdo, 'listening_logs', 'comprehension') && anColumnExists($pdo, 'listening_logs', 'audio_sec'))
                $pdo->prepare("INSERT IGNORE INTO listening_logs (user_id, item_id, target_lang, type, skill, level, chosen, is_correct, plays, comprehension, audio_sec, is_variant) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$uid, $id, $lang, $item['type'], $item['skill'], $item['level'], $chosen, $correct, $plays, $comp, max(0, min(3000, (int)($_POST['audio_sec'] ?? 0))), $item['variant_of'] !== null ? 1 : 0]);
            elseif (anColumnExists($pdo, 'listening_logs', 'comprehension'))
                $pdo->prepare("INSERT IGNORE INTO listening_logs (user_id, item_id, target_lang, type, skill, level, chosen, is_correct, plays, comprehension, is_variant) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$uid, $id, $lang, $item['type'], $item['skill'], $item['level'], $chosen, $correct, $plays, $comp, $item['variant_of'] !== null ? 1 : 0]);
            else
                $pdo->prepare("INSERT IGNORE INTO listening_logs (user_id, item_id, target_lang, type, skill, level, chosen, is_correct, plays, is_variant) VALUES (?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$uid, $id, $lang, $item['type'], $item['skill'], $item['level'], $chosen, $correct, $plays, $item['variant_of'] !== null ? 1 : 0]);
            echo json_encode(['success' => true, 'correct' => (bool)$correct, 'answer' => (int)$q['answer'], 'stats' => lsStats($pdo, $lang, $uid)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($action === 'audio') {
            // 看解答後重聽的秒數，加到這一題
            if (anColumnExists($pdo, 'listening_logs', 'audio_sec'))
                $pdo->prepare("UPDATE listening_logs SET audio_sec = LEAST(3000, audio_sec + ?) WHERE user_id = ? AND item_id = ?")
                    ->execute([max(0, min(3000, (int)($_POST['sec'] ?? 0))), $uid, (int)($_POST['item_id'] ?? 0)]);
            echo json_encode(['success' => true]);
            exit;
        }
        if ($action === 'word') {
            if (!anTableExists($pdo, 'listening_words')) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-05_add_listening_comprehension.sql。');
            $word = trim(mb_substr((string)($_POST['word'] ?? ''), 0, 100));
            if ($lang === 'en') $word = mb_strtolower($word);
            if ($word === '') throw new Exception('沒有單字');
            if (($_POST['op'] ?? '') === 'remove') {
                $pdo->prepare("DELETE FROM listening_words WHERE user_id = ? AND target_lang = ? AND word = ?")->execute([$uid, $lang, $word]);
            } else {
                $pdo->prepare("INSERT IGNORE INTO listening_words (user_id, target_lang, word, context, context_tw, item_id) VALUES (?,?,?,?,?,?)")
                    ->execute([$uid, $lang, $word, mb_substr((string)($_POST['context'] ?? ''), 0, 500), mb_substr((string)($_POST['context_tw'] ?? ''), 0, 500), (int)($_POST['item_id'] ?? 0) ?: null]);
            }
            echo json_encode(['success' => true]);
            exit;
        }
        throw new Exception('未知的動作');
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ===== 頁面資料 =====
$stats = lsStats($pdo, $lang, $uid);
$pending = [];
if ($ready) {
    // 出了還沒作答的題目（例如上次出完就離開），先做完
    $st = $pdo->prepare("SELECT i.id FROM listening_items i WHERE i.user_id = ? AND i.target_lang = ?
        AND NOT EXISTS (SELECT 1 FROM listening_logs g WHERE g.item_id = i.id AND g.user_id = i.user_id) ORDER BY i.id LIMIT 8");
    $st->execute([$uid, $lang]);
    $pending = lsLoadItems($pdo, $st->fetchAll(PDO::FETCH_COLUMN));
}
// 已經存起來的不懂單字（原文裡標出來）
$savedWords = [];
if (anTableExists($pdo, 'listening_words')) {
    $st = $pdo->prepare("SELECT word FROM listening_words WHERE user_id = ? AND target_lang = ?");
    $st->execute([$uid, $lang]);
    $savedWords = $st->fetchAll(PDO::FETCH_COLUMN);
}
$dueSentences = 0;
try {
    $st = $pdo->prepare("SELECT COUNT(*) FROM user_progress u JOIN sentences s ON s.id = u.sentence_id WHERE u.user_id = ? AND u.review_mode = 'listening' AND u.next_review_time <= NOW() AND s.target_lang = ? AND s.is_drill = 0
        AND NOT EXISTS (SELECT 1 FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = u.user_id AND sa.review_mode = 'listening')");
    $st->execute([$uid, $lang]);
    $dueSentences = (int)$st->fetchColumn();
} catch (Exception $e) {}

$skillNames = [];
foreach (LS_SKILLS as $t => $sks) foreach ($sks as $k => $d) $skillNames["{$t}:{$k}"] = ['name' => lsSkillName($t, $k), 'desc' => $d];
$pct = fn($c, $n) => $n ? round($c / $n * 100) : 0;
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>聽解練習 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 720px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        h2 { font-size: 1rem; margin: 0 0 10px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; margin-bottom: 16px; }
        .sub a { color: var(--primary-color); }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        select { padding: 6px 8px; border-radius: 6px; font-size: 0.88rem; font-family: inherit; }
        .muted { color: var(--text-muted); font-size: 0.82rem; line-height: 1.7; }
        .err { color: var(--danger-color); font-size: 0.85rem; margin-top: 8px; }

        /* 程度 */
        .lv-now { font-size: 0.95rem; line-height: 1.7; margin-bottom: 10px; }
        .lv-now b { font-size: 1.15rem; }
        .lv-rows { display: grid; gap: 6px; }
        .lv-row { display: grid; grid-template-columns: 44px 1fr 150px; gap: 10px; align-items: center; font-size: 0.82rem; }
        .lv-bar { height: 8px; border-radius: 4px; background: var(--light-bg-1); position: relative; overflow: hidden; }
        .lv-bar > div { position: absolute; inset: 0 auto 0 0; background: #338ced; border-radius: 4px; }
        .lv-bar .goal { position: absolute; top: -2px; bottom: -2px; left: 70%; width: 2px; background: var(--text-muted); opacity: 0.6; }
        .lv-row.solid .lv-bar > div { background: #36b37e; }
        .lv-row .st { color: var(--text-muted); text-align: right; }
        .lv-row.solid .st { color: #57d9a3; }
        .types { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin-top: 12px; }
        .tile { background: var(--light-bg-1); border-radius: 6px; padding: 8px 10px; font-size: 0.78rem; color: var(--text-muted); }
        .tile b { display: block; font-size: 1.1rem; color: var(--text-main); }
        details { margin-top: 10px; font-size: 0.82rem; }
        summary { cursor: pointer; color: var(--text-muted); }
        .sk { display: grid; grid-template-columns: 1fr auto; gap: 4px 10px; padding: 6px 0; border-top: 1px solid var(--border-color); }
        .sk small { grid-column: 1 / -1; color: var(--text-muted); }

        /* 題目 */
        .q-steps { display: flex; gap: 4px; margin-bottom: 12px; }
        .q-steps i { flex: 1; height: 6px; border-radius: 3px; background: var(--light-bg-1); }
        .q-steps i.ok { background: #36b37e; } .q-steps i.ng { background: #ff5630; } .q-steps i.cur { background: #338ced; }
        .q-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; }
        .q-type { font-size: 1.05rem; font-weight: 700; }
        .q-type small { font-weight: 400; color: var(--text-muted); margin-left: 6px; font-size: 0.78rem; }
        .badge { font-size: 0.72rem; padding: 1px 7px; border-radius: 10px; background: var(--badge-bg); color: var(--primary-color); margin-left: 4px; }
        .q-purpose { margin: 8px 0 12px; padding: 8px 10px; border-left: 3px solid #338ced; background: var(--light-bg-1); border-radius: 0 6px 6px 0; font-size: 0.84rem; line-height: 1.6; }
        .q-purpose b { color: #6cb0f5; }
        .q-desc { font-size: 0.8rem; color: var(--text-muted); margin-bottom: 10px; }
        .q-prompt { font-size: 1.08rem; line-height: 1.7; margin: 6px 0 12px; }
        .q-prompt .tw { display: block; font-size: 0.82rem; color: var(--text-muted); }
        .play-row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 14px; }
        .play-row .main { min-width: 140px; font-size: 1rem; padding: 10px 18px; }
        .play-state { font-size: 0.82rem; color: var(--text-muted); }
        .opts { display: grid; gap: 8px; }
        .opt { text-align: left; border: 1px solid var(--border-color); background: transparent; color: var(--text-main); border-radius: 8px; padding: 10px 12px; font-size: 0.98rem; line-height: 1.5; cursor: pointer; font-family: inherit; display: grid; grid-template-columns: 26px 1fr; gap: 8px; }
        .opt .n { font-weight: 700; color: var(--text-muted); }
        .opt .tw { grid-column: 2; font-size: 0.8rem; color: var(--text-muted); }
        .opt:hover:not(:disabled) { border-color: var(--primary-color); }
        .opt.speaking { border-color: #338ced; background: rgba(51,140,237,0.12); }
        .opt.right { border-color: #36b37e; background: rgba(54,179,126,0.15); }
        .opt.wrong { border-color: #ff5630; background: rgba(255,86,48,0.12); }
        .opt:disabled { cursor: default; }
        .result { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--border-color); }
        .verdict { font-weight: 700; font-size: 1rem; margin-bottom: 6px; }
        .verdict.ok { color: #57d9a3; } .verdict.ng { color: #ff8f73; }
        .explain { font-size: 0.88rem; line-height: 1.7; margin-bottom: 10px; }
        .script { display: grid; gap: 4px; }
        .ln { display: grid; grid-template-columns: 34px 1fr auto; gap: 8px; align-items: start; padding: 6px 8px; border-radius: 6px; }
        .ln.key { background: rgba(255,171,0,0.12); border: 1px solid rgba(255,171,0,0.5); }
        .ln .sp { font-size: 0.75rem; color: var(--text-muted); padding-top: 3px; }
        .ln .tx { font-size: 0.98rem; line-height: 1.6; }
        .ln .tw { display: block; font-size: 0.8rem; color: var(--text-muted); }
        .ln button { font-size: 0.75rem; padding: 3px 8px; border-radius: 5px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); cursor: pointer; font-family: inherit; }
        .key-tag { font-size: 0.7rem; color: #ffc400; margin-left: 4px; }
        .ln .w { cursor: pointer; border-radius: 3px; }
        .ln .w:hover { background: rgba(51,140,237,0.18); }
        .ln .w.on { background: rgba(255,86,48,0.25); text-decoration: underline; }
        .comp-ask { margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--border-color); }
        .comp-q { font-weight: 700; margin-bottom: 8px; }
        .comp-btns { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 8px; }
        .comp-btns button { padding: 10px 6px; border-radius: 8px; border: 1px solid var(--border-color); background: transparent; color: var(--text-main); font-size: 0.92rem; cursor: pointer; font-family: inherit; }
        .comp-btns button:hover { border-color: var(--primary-color); }
        .comp-btns button small { display: block; font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; }
        .opt.picked { outline: 2px solid var(--primary-color); }
        .sum b { font-size: 1.15rem; }
        .sum-list { margin: 8px 0 12px; font-size: 0.86rem; line-height: 1.9; }
        .loading { text-align: center; padding: 30px 10px; color: var(--text-muted); }
        @media (max-width: 520px) {
            .types { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .lv-row { grid-template-columns: 36px 1fr 110px; }
        }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>聽解練習</h1>
    <div class="sub">
        一組四題：抓重點、接下來做什麼、廣播、即時回應。題目由 AI 依你的程度出，盡量用你學過的單字和句型。每題都標出在練哪一種聽力技巧，答對率用來判斷聽力程度。
        前兩次播放內作答才算分，做過的題目不會再出；答錯的題目之後用「變化題」重練，換情境和問法，不會只是背答案。
        <?php if ($dueSentences): ?><br>另有 <a href="listen_sentences.php">句子聽力複習 <?= $dueSentences ?> 句</a>到期（口說選「聽不懂」排進來的）。<?php else: ?><br><a href="listen_sentences.php">句子聽力複習</a>（口說選「聽不懂」的句子會排進這裡）<?php endif; ?>
    </div>

    <?php if (!$ready): ?>
        <div class="card">還沒有聽解資料表。請先在 phpMyAdmin 執行 <code>migrations/2026-12-04_add_listening_items.sql</code>。</div>
    <?php else: ?>

    <div class="card" id="levelCard"></div>

    <div class="card" id="startCard">
        <div class="row">
            <select id="levelPick">
                <option value="auto">程度：自動（<?= $h($stats['next']) ?>）</option>
                <?php foreach ($levels as $lv): ?><option value="<?= $lv ?>"><?= $lv ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-primary" id="genBtn">開始一組（4 題）</button>
            <button class="btn" id="varBtn" <?= $stats['pendingVariants'] ? '' : 'hidden' ?>>錯題變化題（<span id="varN"><?= $stats['pendingVariants'] ?></span>）</button>
            <select id="speedPick" title="播放速度">
                <option value="0.85">速度 0.85</option><option value="1">速度 1</option><option value="1.15">速度 1.15</option>
            </select>
        </div>
        <div class="muted" style="margin-top: 8px;">自動會出你穩固的最高級數的上一級（比它低的級數做夠 20 題卻沒到 70% 時，先回去補那一級）。一個級數最近 20 題裡「答對而且至少大概聽懂」的有 70% 以上才算穩固；只抓到關鍵句答對的算練到技巧，不算進程度；變化題也不算。題目做到一半離開，答過的已經記好，沒答的下次打開會先接著做。</div>
        <div class="err" id="genErr" hidden></div>
    </div>

    <div class="card" id="quiz" hidden></div>
    <?php endif; ?>
</div>

<audio id="audio" preload="auto"></audio>
<script src="study_idle.js?v=<?= time() ?>"></script>
<script>
const TTS_LANG = <?= json_encode(TTS_LANG_CODE) ?>;
const LANG = <?= json_encode($lang) ?>;
const LEVELS = <?= json_encode($levels) ?>;
const TYPES = <?= json_encode(LS_TYPES, JSON_UNESCAPED_UNICODE) ?>;
const SKILLS = <?= json_encode($skillNames, JSON_UNESCAPED_UNICODE) ?>;
const SOLID = { min: <?= LS_SOLID_MIN ?>, rate: <?= LS_SOLID_RATE ?>, recent: <?= LS_RECENT ?> };
let STATS = <?= json_encode($stats, JSON_UNESCAPED_UNICODE) ?>;
const PENDING = <?= json_encode($pending, JSON_UNESCAPED_UNICODE) ?>;
const SAVED_WORDS = <?= json_encode($savedWords, JSON_UNESCAPED_UNICODE) ?>;
const READY = <?= $ready ? 'true' : 'false' ?>;
if (READY) (function () {
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const pct = (c, n) => n ? Math.round(c / n * 100) : 0;
    const store = { get(k, d) { try { return localStorage.getItem('ls:' + k) ?? d; } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem('ls:' + k, v); } catch (e) {} } };
    const audio = $('audio');
    // 實際聽了多少：音檔播放中的真實秒數（慢速播放就算比較久）
    let audioSec = 0, audioT = null;
    audio.addEventListener('timeupdate', () => {
        if (audio.paused) { audioT = null; return; }
        const t = performance.now();
        if (audioT !== null) audioSec += Math.min(1, (t - audioT) / 1000);
        audioT = t;
    });
    ['pause', 'ended', 'play'].forEach(ev => audio.addEventListener(ev, () => { audioT = null; }));
    const takeAudio = () => { const s = Math.round(audioSec); audioSec = 0; return s; };
    // 看完解答離開這一題時，把重聽的秒數補上去
    function flushAudio(beacon) {
        const it = set[idx];
        if (!it || !answered || compPending) return;
        const sec = takeAudio();
        if (sec < 1) return;
        const fd = new FormData(); fd.append('action', 'audio'); fd.append('item_id', it.id); fd.append('sec', sec);
        if (beacon && navigator.sendBeacon) navigator.sendBeacon('listen.php', fd); else fetch('listen.php', { method: 'POST', body: fd }).catch(() => {});
    }
    window.addEventListener('pagehide', () => flushAudio(true));
    const MAX_PLAYS = 2;
    const SPK = { M: '男', F: '女', N: '廣播' };
    const VOICE = { M: 'male', F: 'female', N: 'narrator' };

    $('levelPick').value = store.get('level', 'auto');
    $('levelPick').onchange = () => store.set('level', $('levelPick').value);
    $('speedPick').value = store.get('speed', '1');
    $('speedPick').onchange = () => { store.set('speed', $('speedPick').value); audio.playbackRate = +$('speedPick').value; };

    // ===== 程度卡 =====
    function renderLevel() {
        const S = STATS;
        const solidTxt = S.level ? `聽力程度 <b>${S.level}</b> 穩固` : '還沒有穩固的級數';
        const nextTxt = S.level === LEVELS[LEVELS.length - 1] ? '' : `，正在練 <b>${S.next}</b>`;
        const rows = LEVELS.filter((lv, i) => S.levels[lv].n > 0 || lv === S.next || i === 0).map(lv => {
            // 進度條是「答對而且至少大概聽懂」的比例；只抓到關鍵句答對的另外標出來
            const L = S.levels[lv], p = pct(L.recentUnderstood, L.recentN), key = L.recentKeyOnly ? `・關鍵句答對 ${L.recentKeyOnly}` : '';
            const st = L.status === 'solid' ? `穩固・聽懂答對 ${p}%${key}` : L.n ? (L.recentN < SOLID.min ? `${L.recentN} 題・聽懂答對 ${p}%${key}・再 ${SOLID.min - L.recentN} 題可判斷` : `聽懂答對 ${p}%${key}・未達 70%`) : '還沒練';
            return `<div class="lv-row ${L.status}"><b>${lv}</b><div class="lv-bar"><div style="width:${p}%"></div><span class="goal"></span></div><span class="st">${st}</span></div>`;
        }).join('');
        const tiles = Object.keys(TYPES).map(t => {
            const T = S.types[t];
            return `<div class="tile">${TYPES[t].name}<b>${T.n ? pct(T.correct, T.n) + '%' : '-'}</b>${T.n} 題</div>`;
        }).join('');
        const sk = Object.keys(SKILLS).map(k => {
            const s = S.skills[k] || { n: 0, correct: 0 };
            return `<div class="sk"><span>${TYPES[k.split(':')[0]].name}・${esc(SKILLS[k].name)}</span><b>${s.n ? pct(s.correct, s.n) + '%（' + s.n + ' 題）' : '還沒練'}</b><small>${esc(SKILLS[k].desc)}</small></div>`;
        }).join('');
        $('levelCard').innerHTML = `<h2>聽力程度</h2>
            <div class="lv-now">${S.total ? solidTxt + nextTxt + `。共答 ${S.total} 題，答對 ${pct(S.correct, S.total)}%。` + (S.audioN ? `<div class="muted">實際聽音檔 ${(S.audioSec / 60).toFixed(1)} 分鐘（有記錄的 ${S.audioN} 題，平均每題 ${Math.round(S.audioSec / S.audioN)} 秒）。學習時數另外算，包含讀題、對照原文和看解析的時間。</div>` : '') : '還沒有作答紀錄。先做幾組，一個級數答滿 <?= LS_SOLID_MIN ?> 題就會開始判斷程度。'}</div>
            <div class="lv-rows">${rows}</div>
            <div class="types">${tiles}</div>
            <details><summary>各訓練目的的答對率（出題會優先練答對率低的）</summary>${sk}</details>`;
        $('varN').textContent = S.pendingVariants;
        $('varBtn').hidden = !S.pendingVariants;
        $('levelPick').options[0].textContent = `程度：自動（${S.next}）`;
    }
    renderLevel();

    // ===== 學習時數：作答中、頁面看得到的時間算聽力時數 =====
    // 計時：頁面看得到、而且 90 秒內有操作（或音檔在播）才算，見 study_idle.js
    const clock = StudyIdle.counter();

    const tickOn = () => clock.start();
    const tickOff = () => clock.stop();
    function saveTime(beacon) {
        tickOff();
        if (clock.peek() < 5) return;
        const sec = clock.take();
        const fd = new FormData();
        fd.append('action', 'save_time'); fd.append('target_lang', LANG); fd.append('study_mode', 'listening'); fd.append('duration_sec', sec);
        if (beacon && navigator.sendBeacon) navigator.sendBeacon('review.php', fd); else fetch('review.php', { method: 'POST', body: fd }).catch(() => {});
    }
    window.addEventListener('pagehide', () => saveTime(true));

    // ===== 語音 =====
    const urlCache = {};
    async function urlFor(text, spk) {
        const key = spk + '|' + text;
        if (urlCache[key]) return urlCache[key];
        const fd = new FormData(); fd.append('text', text); fd.append('lang', TTS_LANG); fd.append('voice', VOICE[spk] || 'narrator');
        const r = await fetch('api.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.audioUrl) throw new Error(j.error || '語音載入失敗');
        return (urlCache[key] = j.audioUrl);
    }
    let playToken = 0, gapTimer = null;
    const wait = ms => new Promise(r => { gapTimer = setTimeout(r, ms); });
    function playOnce(src) {
        return new Promise((resolve, reject) => {
            audio.src = src; audio.playbackRate = +$('speedPick').value;
            audio.onended = () => resolve();
            audio.onerror = () => reject(new Error('音檔播放失敗'));
            audio.play().catch(reject);
        });
    }
    function stopAudio() { playToken++; clearTimeout(gapTimer); audio.pause(); }
    // 一題的播放順序：先念問題 → 對話／廣播 → 再念一次問題；即時回應是一句話 → 1、2、3 三個回答
    function segments(it) {
        const q = it.question, segs = [];
        if (it.type === 'response') {
            it.script.forEach(l => segs.push({ text: l.text, spk: l.speaker }));
            const other = (it.script[0] || {}).speaker === 'M' ? 'F' : 'M';
            q.options.forEach((o, i) => segs.push({ text: o.text, spk: other, opt: i, gap: 700 }));
        } else {
            if (q.prompt) segs.push({ text: q.prompt, spk: 'N', gap: 300 });
            it.script.forEach(l => segs.push({ text: l.text, spk: l.speaker, gap: 250 }));
            if (q.prompt) segs.push({ text: q.prompt, spk: 'N', gap: 900 });
        }
        return segs;
    }
    const prefetchItem = it => segments(it).forEach(s => urlFor(s.text, s.spk).catch(() => {}));

    // ===== 出題 =====
    let set = [], idx = 0, results = [], comps = [];
    async function post(data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v));
        const r = await fetch('listen.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.success) throw new Error(j.error || '失敗');
        return j;
    }
    async function load(action) {
        const btns = [$('genBtn'), $('varBtn')];
        btns.forEach(b => b.disabled = true);
        $('genErr').hidden = true;
        $('quiz').hidden = false;
        $('quiz').innerHTML = `<div class="loading">${action === 'variants' ? 'AI 正在改寫錯題：換情境、數字和問法…' : 'AI 正在出題（大約 20–40 秒）…'}</div>`;
        try {
            const data = { action };
            if (action === 'generate' && $('levelPick').value !== 'auto') data.level = $('levelPick').value;
            const j = await post(data);
            startSet(j.items);
        } catch (e) {
            $('quiz').hidden = true;
            $('genErr').textContent = e.message; $('genErr').hidden = false;
        }
        btns.forEach(b => b.disabled = false);
    }
    $('genBtn').onclick = () => load('generate');
    $('varBtn').onclick = () => load('variants');

    function startSet(items) {
        set = items; idx = 0; results = []; comps = [];
        $('quiz').hidden = false;
        if (set[0]) prefetchItem(set[0]);
        renderItem();
        $('quiz').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    let plays = 0, answered = false, playing = false;
    function renderItem() {
        stopAudio();
        const it = set[idx];
        if (!it) return renderSummary();
        tickOn();
        if (set[idx + 1]) prefetchItem(set[idx + 1]);
        plays = 0; answered = false; playing = false;
        const T = TYPES[it.type], q = it.question, sk = SKILLS[it.type + ':' + it.skill] || { name: it.skill, desc: '' };
        const steps = set.map((_, i) => `<i class="${i < results.length ? (results[i] ? 'ok' : 'ng') : i === idx ? 'cur' : ''}"></i>`).join('');
        const isResp = it.type === 'response';
        const opts = q.options.map((o, i) => `<button class="opt" data-i="${i}" disabled><span class="n">${i + 1}</span><span class="tx">${isResp ? '（用聽的）' : esc(o.text)}</span></button>`).join('');
        $('quiz').innerHTML = `
            <div class="q-steps">${steps}</div>
            <div class="q-head"><div class="q-type">第 ${idx + 1} 題・${T.name}<small>${T.jlpt}</small></div>
                <div><span class="badge">${it.level}</span>${it.variant ? '<span class="badge">變化題</span>' : ''}</div></div>
            <div class="q-purpose"><b>這題在練：</b>${esc(sk.desc)}</div>
            <div class="q-desc">${T.desc}${isResp ? '。先聽一句話，接著會念 1、2、3 三個回答。' : '。先看問題和選項，播放時會先念一次問題。'}</div>
            ${q.prompt ? `<div class="q-prompt">${esc(q.prompt)}</div>` : ''}
            <div class="play-row"><button class="btn btn-primary main" id="playBtn">播放</button><span class="play-state" id="playState">可以播 ${MAX_PLAYS} 次，聽完再選</span></div>
            <div class="opts" id="opts">${opts}</div>
            <div id="result"></div>`;
        $('playBtn').onclick = play;
        $('opts').onclick = e => { const b = e.target.closest('.opt'); if (b && !b.disabled) answer(+b.dataset.i); };
        enableOpts();
    }
    function enableOpts() {
        // 至少播完一次才能作答（避免沒聽就猜）；作答後鎖住
        document.querySelectorAll('#opts .opt').forEach(b => b.disabled = answered || plays === 0 || (playing && plays === 1));
    }
    async function play() {
        const it = set[idx];
        if (playing) { stopAudio(); playing = false; $('playBtn').textContent = '播放'; updatePlayState(); enableOpts(); return; }
        if (!answered && plays >= MAX_PLAYS) return;
        const my = ++playToken;
        playing = true; plays++;
        $('playBtn').textContent = '停止';
        updatePlayState();
        enableOpts();
        try {
            for (const s of segments(it)) {
                if (my !== playToken) return;
                document.querySelectorAll('#opts .opt').forEach(b => b.classList.toggle('speaking', s.opt !== undefined && +b.dataset.i === s.opt));
                const src = await urlFor(s.text, s.spk);
                if (my !== playToken) return;
                await playOnce(src);
                await wait(s.gap || 300);
            }
        } catch (e) {
            $('playState').textContent = e.message;
        }
        if (my !== playToken) return;
        document.querySelectorAll('#opts .opt').forEach(b => b.classList.remove('speaking'));
        playing = false;
        $('playBtn').textContent = '播放';
        updatePlayState();
        enableOpts();
    }
    function updatePlayState() {
        const left = MAX_PLAYS - plays;
        $('playState').textContent = compPending ? '先選聽懂多少，再看解答' : answered ? '可以重聽，對照下面的原文' : playing ? `播放中（第 ${plays} 次）` : left > 0 ? `還可以播 ${left} 次${plays ? '，可以作答了' : ''}` : '已播 2 次，請作答';
        $('playBtn').disabled = !answered && !playing && left <= 0;
    }
    // 選完答案先問聽懂多少（看到原文和翻譯之前問，才不會被解答影響），再送出
    let compPending = false;
    function answer(i) {
        answered = true; compPending = true; stopAudio(); playing = false;
        enableOpts(); updatePlayState();
        document.querySelector(`#opts .opt[data-i="${i}"]`)?.classList.add('picked');
        $('result').innerHTML = `<div class="comp-ask"><div class="comp-q">在看解答之前：這段你聽懂多少？</div>
            <div class="comp-btns">
                <button data-c="3">幾乎都懂</button>
                <button data-c="2">大概懂<small>有幾個字不懂，但意思懂</small></button>
                <button data-c="1">只抓到關鍵句<small>很多地方聽不懂</small></button>
            </div>
            <div class="muted">只抓到關鍵句答對的題目，算練到抓重點的技巧，但不算進聽力程度。</div></div>`;
        $('result').querySelectorAll('.comp-btns button').forEach(b => b.onclick = () => submitAnswer(i, +b.dataset.c));
        $('result').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
    async function submitAnswer(i, comp) {
        const it = set[idx];
        $('result').querySelectorAll('.comp-btns button').forEach(b => b.disabled = true);
        let res;
        const preSec = takeAudio();
        try { res = await post({ action: 'answer', item_id: it.id, chosen: i, plays, comprehension: comp, audio_sec: preSec }); }
        catch (e) { answered = false; compPending = false; enableOpts(); updatePlayState(); $('result').innerHTML = ''; alert(e.message); return; }
        compPending = false;
        results.push(res.correct);
        comps.push(comp);
        STATS = res.stats; renderLevel();
        const q = it.question, isResp = it.type === 'response';
        document.querySelectorAll('#opts .opt').forEach(b => {
            const k = +b.dataset.i, o = q.options[k];
            b.querySelector('.tx').textContent = o.text;
            b.insertAdjacentHTML('beforeend', `<span class="tw">${esc(o.tw)}</span>`);
            if (k === res.answer) b.classList.add('right');
            else if (k === i) b.classList.add('wrong');
        });
        if (q.prompt_tw) document.querySelector('.q-prompt')?.insertAdjacentHTML('beforeend', `<span class="tw">${esc(q.prompt_tw)}</span>`);
        const lines = it.script.map((l, k) => `<div class="ln ${k === q.key_line ? 'key' : ''}" data-k="${k}">
            <span class="sp">${SPK[l.speaker] || ''}</span>
            <span class="tx">${wordSpans(l.text)}${k === q.key_line ? '<span class="key-tag">關鍵句</span>' : ''}<span class="tw">${esc(l.tw)}</span></span>
            <button>重聽</button></div>`).join('');
        $('result').innerHTML = `<div class="result">
            <div class="verdict ${res.correct ? 'ok' : 'ng'}">${res.correct ? '答對' : '答錯'}${!res.correct ? '，之後會出變化題重練' : ''}</div>
            <div class="explain">${esc(q.explain_tw)}</div>
            <div class="muted" style="margin: 8px 0 4px;">點原文裡不懂的單字，會存到「聽解不懂的單字」，之後在弱點分析可以補例句練。</div>
            <div class="script">${lines}</div>
            <div class="row" style="justify-content: flex-end; margin-top: 12px;"><button class="btn btn-primary" id="nextBtn">${idx + 1 < set.length ? '下一題' : '看這組結果'}</button></div>
        </div>`;
        $('result').querySelector('.script').onclick = async e => {
            const w = e.target.closest('.w');
            if (w) {
                const row = w.closest('.ln'), l = it.script[+row.dataset.k], on = !w.classList.contains('on');
                document.querySelectorAll(`#result .w`).forEach(x => { if (x.dataset.w === w.dataset.w) x.classList.toggle('on', on); });
                post({ action: 'word', op: on ? 'add' : 'remove', word: w.dataset.w, context: l.text, context_tw: l.tw || '', item_id: it.id })
                    .catch(err => { alert(err.message); w.classList.toggle('on', !on); });
                return;
            }
            const row = e.target.closest('.ln'); if (!row || !e.target.closest('button')) return;
            const l = it.script[+row.dataset.k];
            stopAudio();
            try { await playOnce(await urlFor(l.text, l.speaker)); } catch (err) { alert(err.message); }
        };
        $('nextBtn').onclick = () => { flushAudio(false); idx++; renderItem(); $('quiz').scrollIntoView({ behavior: 'smooth', block: 'start' }); };
        updatePlayState();
    }
    // 原文拆成可以點的單字（英文用空白，日文用瀏覽器內建斷詞）
    const SAVED = new Set(SAVED_WORDS);
    function wordSpans(text) {
        let parts = [];
        if (LANG === 'en') parts = String(text).split(/([A-Za-z][A-Za-z'-]*)/);
        else if (window.Intl && Intl.Segmenter) parts = [...new Intl.Segmenter('ja', { granularity: 'word' }).segment(String(text))].map(x => x.segment);
        else return esc(text);
        return parts.map(p => {
            const word = LANG === 'en' ? /^[A-Za-z]/.test(p) && p.length >= 2 : /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}]/u.test(p) && !/^[はがをにでとへもの]$/.test(p);
            if (!word) return esc(p);
            const key = LANG === 'en' ? p.toLowerCase() : p;
            return `<span class="w${SAVED.has(key) ? ' on' : ''}" data-w="${esc(key)}">${esc(p)}</span>`;
        }).join('');
    }
    function renderSummary() {
        stopAudio();
        saveTime(false);
        const ok = results.filter(Boolean).length;
        const COMP = { 3: '幾乎都懂', 2: '大概懂', 1: '只抓到關鍵句' };
        const list = set.map((it, i) => `${TYPES[it.type].name}・${esc((SKILLS[it.type + ':' + it.skill] || {}).name || it.skill)}：${results[i] ? '答對' : '<span style="color: var(--danger-color);">答錯</span>'}${comps[i] ? '（' + COMP[comps[i]] + '）' : ''}`).join('<br>');
        $('quiz').innerHTML = `<div class="sum">這組 ${set.length} 題，答對 <b>${ok}</b> 題。</div>
            <div class="sum-list">${list}</div>
            <div class="row">
                <button class="btn btn-primary" id="againBtn">再一組</button>
                ${STATS.pendingVariants ? `<button class="btn" id="varBtn2">錯題變化題（${STATS.pendingVariants}）</button>` : ''}
                <a class="btn" href="analysis.php">看弱點分析</a>
            </div>`;
        $('againBtn').onclick = () => load('generate');
        if ($('varBtn2')) $('varBtn2').onclick = () => load('variants');
        set = [];
    }

    if (PENDING.length) startSet(PENDING);
})();
</script>
</body>
</html>
