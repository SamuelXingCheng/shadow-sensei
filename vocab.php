<?php
// vocab.php
// 智能複習的「單字」模式：先看單字，點一下看例句，再點一下看中文。
// 評分跟句子複習一樣四個按鈕（困難／勉強／流利／太簡單），每個單字有自己的排程。
// 不熟的單字（複習時標的、聽解點的、一段話想講但不會的、刷單字按困難的）優先出現；沒有例句的當場請 AI 造一句。
require_once 'db.php';
require_once 'vocab_lib.php';
// 查慢用（?debug=1）：從請求開始到這裡是登入、連資料庫的時間
$T0 = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
$TIMES = ['登入與連線' => round((microtime(true) - $T0) * 1000)];
$ms = fn() => round((microtime(true) - $T0) * 1000);

function vlBuildCards(PDO $pdo, $lang, array $rows) {
    $vocabById = [];
    $vids = array_filter(array_map(fn($c) => (int)$c['lesson_vocab_id'], $rows));
    if ($vids) {
        $st = $pdo->query("SELECT * FROM lesson_vocab WHERE id IN (" . implode(',', array_unique($vids)) . ")");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) $vocabById[(int)$v['id']] = $v;
    }
    $out = [];
    $ext = vlExtGet($pdo, $lang, $rows);
    $extWords = [];
    foreach ($ext as $d) $extWords = array_merge($extWords, vlExtWords($d));
    $extSt = vlExtStatus($pdo, (int)CURRENT_USER_ID, $lang, $extWords);
    foreach ($rows as $c) {
        $o = vlCardOut($pdo, $lang, $c, $vocabById);
        $o['say'] = lcIsLatin($o['word']) ? trim($o['word']) : (lcCleanWord($o['word']) ?: $o['word']);
        // 延伸單字：null＝還沒產生；整句說法不做
        $o['ext'] = $o['phrase'] ? false : ($ext[$o['id']] ?? null);
        if ($o['ext']) $o['ext']['st'] = array_intersect_key($extSt, array_flip(vlExtWords($o['ext'])));
        $out[] = $o;
    }
    return $out;
}

$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!vlReady($pdo)) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-07_add_vocab_cards.sql。');
        $action = $_POST['action'] ?? '';
        if ($action === 'rate') {
            $score = (int)($_POST['score'] ?? 0);
            if ($score < 1 || $score > 4) throw new Exception('評分不對');
            $r = vlRate($pdo, $uid, (int)($_POST['card_id'] ?? 0), $score, (int)($_POST['stage'] ?? 0), !empty($_POST['is_relearn']), !empty($_POST['is_extra']));
            echo json_encode(['success' => true, 'server_ms' => $ms()] + $r, JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'ext') {
            // 延伸單字（最多 6 張）：已經存過的直接拿，沒有的請 AI 產生後存起來
            if (!vlExtReady($pdo)) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-10_add_vocab_extensions.sql。');
            $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))))), 0, 6);
            if (!$ids) throw new Exception('沒有要延伸的單字');
            $st = $pdo->prepare("SELECT id, word, reading, meaning FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $st->execute(array_merge([$uid, $lang], $ids));
            $rows = []; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!vlIsPhrase($r['word'])) $rows[(int)$r['id']] = $r;
            $have = vlExtGet($pdo, $lang, array_values($rows));
            $need = array_diff_key($rows, $have);
            if ($need) {
                require_once 'AiService.php';
                $ai = new AiService($config);
                $res = $ai->generateVocabExtensions(array_map(fn($r) => ['word' => $r['word'], 'reading' => (string)$r['reading'], 'meaning' => (string)$r['meaning']], $need));
                foreach ($res as $id => $d) { vlExtSave($pdo, $lang, $rows[$id], $d); $have[$id] = $d; }
            }
            $all = []; foreach ($have as $d) $all = array_merge($all, vlExtWords($d));
            $stMap = vlExtStatus($pdo, $uid, $lang, $all);
            foreach ($have as $id => $d) $have[$id]['st'] = array_intersect_key($stMap, array_flip(vlExtWords($d)));
            echo json_encode(['success' => true, 'items' => (object)$have, 'server_ms' => $ms()], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'ext_add') {
            $id = vlAddCard($pdo, $uid, $lang, (string)($_POST['word'] ?? ''), (string)($_POST['reading'] ?? ''), (string)($_POST['meaning'] ?? ''), 'extend');
            echo json_encode(['success' => true, 'card_id' => $id, 'server_ms' => $ms()], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'unknow') {
            $ok = vlUnknow($pdo, $uid, (int)($_POST['card_id'] ?? 0));
            echo json_encode(['success' => true, 'restored' => $ok, 'server_ms' => $ms()], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'known_list') {
            echo json_encode(['success' => true, 'items' => vlKnownList($pdo, $uid, $lang), 'server_ms' => $ms()], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'sync') {
            if (vlSyncNeeded($pdo, $uid, $lang)) vlSync($pdo, $uid, $lang);
            echo json_encode(['success' => true, 'server_ms' => $ms()], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'more') {
            $scope = (string)($_POST['scope'] ?? 'all');
            if (!vlScopeOk($pdo, $uid, $lang, $scope)) $scope = 'all';
            $rows = vlExtra($pdo, $uid, $lang, $scope, explode(',', (string)($_POST['exclude'] ?? '')), 20);
            $built = vlBuildCards($pdo, $lang, $rows);
            echo json_encode(['success' => true, 'server_ms' => $ms(), 'cards' => $built], JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'gen') {
            // 幫這幾張卡造例句（最多 6 張）；force=1 時就算已經有例句也換一句新的。
            // 已經有例句、只是缺讀音或意思的（複習時標的字不在課本裡），AI 一樣造一句，但只拿它的讀音和意思
            $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))))), 0, 6);
            if (!$ids) throw new Exception('沒有要造句的單字');
            $force = !empty($_POST['force']);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT c.id, c.word, c.reading, c.meaning, c.ex_plain FROM vocab_cards c WHERE c.user_id = ? AND c.target_lang = ? AND c.id IN ($in)");
            $st->execute(array_merge([$uid, $lang], $ids));
            $words = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (vlIsPhrase($c['word']) && trim((string)$c['meaning']) !== '') continue; // 整句說法不用造例句
                $hasEx = trim((string)$c['ex_plain']) !== '';
                if (!$force && $hasEx && trim((string)$c['meaning']) !== '') continue;
                $words[(int)$c['id']] = ['word' => $c['word'], 'reading' => (string)$c['reading'], 'meaning' => (string)$c['meaning'], 'keep' => ($hasEx || vlIsPhrase($c['word'])) && !$force];
            }
            $out = [];
            if ($words) {
                require_once 'AiService.php';
                $ai = new AiService($config);
                $res = $ai->generateVocabExamples($words);
                $missing = array_diff_key($words, $res);
                if ($missing) $res += $ai->generateVocabExamples($missing); // 漏掉的再問一次
                $up = $pdo->prepare("UPDATE vocab_cards SET ex_plain = ?, ex_html = ?, ex_tw = ?, ex_source = 'ai',
                    reading = IF(reading IS NULL OR reading = '', ?, reading), meaning = IF(meaning IS NULL OR meaning = '', ?, meaning) WHERE id = ? AND user_id = ?");
                $gloss = $pdo->prepare("UPDATE vocab_cards SET reading = IF(reading IS NULL OR reading = '', ?, reading), meaning = IF(meaning IS NULL OR meaning = '', ?, meaning) WHERE id = ? AND user_id = ?");
                foreach ($res as $id => $r) {
                    if ($words[$id]['keep']) {
                        $gloss->execute([$r['reading'] ?: null, $r['meaning'] ?: null, $id, $uid]);
                        $out[$id] = ['reading' => $r['reading'], 'meaning' => $r['meaning']];
                    } else {
                        $up->execute([$r['jp_plain'], $r['jp_html'], $r['tw'], $r['reading'] ?: null, $r['meaning'] ?: null, $id, $uid]);
                        $out[$id] = $r;
                    }
                }
            }
            echo json_encode(['success' => true, 'server_ms' => $ms(), 'items' => $out], JSON_UNESCAPED_UNICODE);
        } else {
            throw new Exception('不知道要做什麼');
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$ready = vlReady($pdo);
$scope = (string)($_GET['scope'] ?? 'all');
if (!$ready || !vlScopeOk($pdo, $uid, $lang, $scope)) $scope = 'all';
$vlDomainList = $ready ? vlDomains($pdo, $uid, $lang) : [];
$newLimit = $ready ? vlNewLimit($pdo, $uid, $lang, $_GET['n'] ?? null) : 20;

$cards = []; $queue = null; $lessons = [];
if ($ready) {
    // 整理不熟單字：資料沒變就跳過；有變但已經有卡片時，先讓頁面出來，整理改在背景做（下次打開就是新的）
    $t = microtime(true);
    $syncLater = false;
    if (vlSyncNeeded($pdo, $uid, $lang)) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM vocab_cards WHERE user_id = ? AND target_lang = ?");
        $st->execute([$uid, $lang]);
        if ((int)$st->fetchColumn() > 0) $syncLater = true; else vlSync($pdo, $uid, $lang);
    }
    $TIMES[$syncLater ? '檢查不熟單字（背景整理）' : '整理不熟單字'] = round((microtime(true) - $t) * 1000);
    $t = microtime(true); $queue = vlQueue($pdo, $uid, $lang, $scope, $newLimit); $TIMES['挑卡片'] = round((microtime(true) - $t) * 1000);
    $t = microtime(true); $cards = vlBuildCards($pdo, $lang, $queue['cards']); $TIMES['找例句'] = round((microtime(true) - $t) * 1000);
    // 範圍選單：有課本單字的課
    try {
        $st = $pdo->prepare("SELECT l.id, l.title, COALESCE(t.title, '') AS book, COUNT(v.id) AS n FROM lessons l JOIN lesson_vocab v ON v.lesson_id = l.id
            LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? GROUP BY l.id, l.title, t.id, t.title ORDER BY t.id, l.id");
        $st->execute([$lang]);
        $lessons = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $lessons = []; }
}
$stats = $queue['stats'] ?? [];
$isJa = $lang === 'ja';
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>刷單字 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 20px 16px 60px; box-sizing: border-box; }
        .mode-switch { display: flex; background: var(--light-bg-1); border-radius: 6px; padding: 4px; margin-bottom: 14px; }
        .mode-btn { flex: 1; text-align: center; padding: 8px 0; font-size: 0.95rem; font-weight: 600; color: var(--text-muted); text-decoration: none; border-radius: 4px; }
        .mode-btn:hover:not(.active) { background: var(--border-color); }
        .mode-btn.active { background: var(--card-bg); color: var(--primary-color); pointer-events: none; }
        .bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; font-size: 0.85rem; color: var(--text-muted); }
        .bar b { color: var(--text-main); }
        .bar .sp { flex: 1; }
        select { padding: 6px 8px; border-radius: 6px; font-size: 0.85rem; font-family: inherit; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); max-width: 100%; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px 20px; min-height: 300px; display: flex; flex-direction: column; cursor: pointer; user-select: none; -webkit-tap-highlight-color: transparent; }
        .card-top { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; font-size: 0.78rem; color: var(--text-muted); }
        .card-top .sp { flex: 1; }
        .tag { border: 1px solid var(--border-color); border-radius: 999px; padding: 1px 8px; }
        .tag.weak { border-color: #ff8f73; color: #ff8f73; }
        .tag.new { border-color: var(--primary-color); color: var(--primary-color); }
        .face { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 18px 0 6px; gap: 10px; }
        .word { font-size: 2.6rem; font-weight: 800; line-height: 1.3; word-break: break-word; }
        .word-note { font-size: 0.95rem; color: var(--text-muted); margin-top: -6px; }
        .word.phrase { font-size: 1.6rem; line-height: 1.6; }
        .reading { font-size: 1.05rem; color: var(--primary-color); }
        .meaning { font-size: 1.05rem; color: #57d9a3; font-weight: 600; }
        .ex { font-size: 1.3rem; line-height: 2.1; margin-top: 8px; padding-top: 14px; border-top: 1px dotted var(--border-color); width: 100%; }
        .ex rt { font-size: 0.55em; color: var(--primary-color); }
        .ex-tw { font-size: 1rem; color: var(--text-muted); }
        .ex-note { font-size: 0.75rem; color: var(--text-muted); }
        .hint { font-size: 0.82rem; color: var(--text-muted); margin-top: 6px; }
        .tools { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; margin-top: 12px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 8px 14px; font-size: 0.9rem; cursor: pointer; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn.primary { background: var(--primary-color); border-color: var(--primary-color); color: #fff; font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .rate { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-top: 14px; }
        .rate button { border: 0; border-radius: 6px; padding: 16px 0; font-size: 1rem; font-weight: 700; color: #fff; cursor: pointer; font-family: inherit; }
        .rate .r1 { background: var(--btn-again, #ff5630); } .rate .r2 { background: var(--btn-hard, #ffab00); } .rate .r3 { background: var(--btn-good, #36b37e); } .rate .r4 { background: var(--btn-easy, #00b8d9); }
        .rate button:disabled { opacity: 0.5; }
        .muted { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; }
        .err { color: var(--danger-color); font-size: 0.85rem; }
        .done { text-align: center; padding: 30px 10px; }
        .done b { font-size: 1.6rem; }
        .today { display: flex; flex-wrap: wrap; gap: 4px 14px; align-items: center; font-size: 0.9rem; margin-bottom: 6px; }
        .today b { font-size: 1.05rem; }
        .today .tbar { flex-basis: 100%; height: 6px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; }
        .today .tbar i { display: block; height: 100%; background: var(--primary-color); transition: width .2s; }
        .progress { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 0.8rem; color: var(--text-muted); margin-bottom: 12px; }
        .progress b { color: var(--text-main); }
        .pbar { flex-basis: 100%; height: 4px; background: var(--light-bg-1); border-radius: 2px; overflow: hidden; display: flex; }
        .pbar i { display: block; height: 100%; background: #36b37e; } .pbar i.lt { background: #ffab00; opacity: .6; }
        .ext { width: 100%; margin-top: 10px; padding-top: 10px; border-top: 1px dotted var(--border-color); text-align: left; font-size: 0.85rem; display: flex; flex-direction: column; gap: 6px; cursor: default; }
        .xrow { display: flex; gap: 8px; align-items: baseline; line-height: 1.6; }
        .xh { flex: 0 0 auto; min-width: 64px; color: var(--primary-color); font-weight: 600; font-size: 0.8rem; }
        .xh.warn { color: #ff8f73; }
        .xws { display: flex; flex-wrap: wrap; gap: 4px 12px; }
        .xw { display: inline-flex; gap: 5px; align-items: baseline; flex-wrap: wrap; }
        .xr { color: var(--primary-color); font-size: 0.8rem; }
        .xm { color: var(--text-muted); }
        .xn { color: var(--text-muted); font-size: 0.78rem; }
        .xs { font-size: 0.72rem; border: 1px solid var(--border-color); border-radius: 999px; padding: 0 6px; color: var(--text-muted); }
        .xs.xs-learned { border-color: #36b37e; color: #36b37e; }
        .xadd { font-size: 0.72rem; border: 1px solid var(--primary-color); color: var(--primary-color); background: none; border-radius: 999px; padding: 0 8px; cursor: pointer; font-family: inherit; }
        .undo { margin-top: 10px; font-size: 0.85rem; color: var(--text-muted); display: flex; gap: 10px; align-items: center; }
        .known-box { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; font-size: 0.85rem; max-height: 320px; overflow: auto; }
        .known-box .kr { display: flex; gap: 10px; align-items: center; padding: 4px 0; border-top: 1px solid var(--border-color); }
        .known-box .kr:first-of-type { border-top: 0; }
        .known-box .kr span { flex: 1; }
        .btn.sm { padding: 3px 10px; font-size: 0.8rem; }
        #knownLink { color: inherit; }
        .rules summary { cursor: pointer; list-style: none; text-decoration: underline dotted; } .rules summary::-webkit-details-marker { display: none; }
        .rules table { border-collapse: collapse; margin: 8px 0; font-size: 0.82rem; }
        .rules th, .rules td { border-top: 1px solid var(--border-color); padding: 6px 8px; text-align: left; vertical-align: top; }
        .rules th { white-space: nowrap; }
        .notice { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; line-height: 1.8; }
        @media (max-width: 520px) { .word { font-size: 2.2rem; } .word.phrase { font-size: 1.3rem; } .ex { font-size: 1.15rem; } .mode-btn { font-size: 0.85rem; } }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <div class="mode-switch">
        <a href="listen.php" class="mode-btn">聽解</a>
        <a href="review.php?mode=speaking" class="mode-btn">口說</a>
        <a href="review.php?mode=output" class="mode-btn">輸出</a>
        <a href="fsi.php" class="mode-btn">FSI</a>
        <a href="speech.php" class="mode-btn">一段話</a>
        <a href="vocab.php" class="mode-btn active">單字</a>
    </div>

<?php if (!$ready): ?>
    <div class="notice">刷單字需要新的資料表。請先在 phpMyAdmin 執行 <b>migrations/2026-12-07_add_vocab_cards.sql</b>，再重新整理這頁。</div>
<?php else: ?>
    <form class="bar" method="get" id="scopeForm">
        <span class="sp"></span>
        <select name="scope" onchange="this.form.submit()">
            <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>全部（不熟的優先）</option>
            <option value="weak" <?= $scope === 'weak' ? 'selected' : '' ?>>只刷不熟的單字</option>
            <?php if ($vlDomainList): ?><optgroup label="錄音／文件的領域">
                <?php foreach ($vlDomainList as $d => $n): ?><option value="<?= $h('D:' . $d) ?>" <?= $scope === 'D:' . $d ? 'selected' : '' ?>><?= $h($d) ?>（<?= (int)$n ?> 字）</option><?php endforeach; ?>
            </optgroup><?php endif; ?>
            <?php $book = null; foreach ($lessons as $l): if ($l['book'] !== $book): if ($book !== null) echo '</optgroup>'; $book = $l['book']; ?><optgroup label="<?= $h($book !== '' ? $book : '未指定課本') ?>"><?php endif; ?>
                <option value="L<?= (int)$l['id'] ?>" <?= $scope === 'L' . $l['id'] ? 'selected' : '' ?>><?= $h($l['title']) ?>（<?= (int)$l['n'] ?> 字）</option>
            <?php endforeach; if ($book !== null) echo '</optgroup>'; ?>
        </select>
        <select name="n" onchange="this.form.submit()" title="每天最多加入幾個新單字（選了某一課時不限）">
            <?php foreach ([0, 5, 10, 20, 30, 50] as $n): ?><option value="<?= $n ?>" <?= $newLimit === $n ? 'selected' : '' ?>>每天新單字 <?= $n ?></option><?php endforeach; ?>
        </select>
    </form>
    <div class="today" id="today"></div>
    <div class="progress" title="學過的字／這個範圍全部的字">
        <span>學習進度 <b><?= (int)$stats['started'] ?></b> / <?= (int)$stats['total'] ?></span>
        <span>已掌握 <b><?= (int)$stats['mastered'] ?></b></span>
        <span>不熟 <b><?= (int)$stats['weak'] ?></b></span>
        <span>還沒學 <b><?= (int)$stats['fresh'] ?></b></span>
        <span>已斬 <a href="#" id="knownLink"><b><?= (int)$stats['known'] ?></b></a></span>
        <div class="pbar"><i style="width:<?= $stats['total'] ? round(($stats['mastered'] + $stats['known']) / $stats['total'] * 100, 1) : 0 ?>%"></i><i class="lt" style="width:<?= $stats['total'] ? round(($stats['started'] - $stats['mastered'] - $stats['known']) / $stats['total'] * 100, 1) : 0 ?>%"></i></div>
    </div>

    <div class="known-box" id="knownBox" style="display:none"></div>
    <div class="err" id="saveErr" style="display:none"></div>
    <div id="stage"></div>
    <div class="rate" id="rateRow">
        <button class="r1" data-s="1">困難</button>
        <button class="r2" data-s="2">勉強</button>
        <button class="r3" data-s="3">流利</button>
        <button class="r4" data-s="4">太簡單</button>
    </div>
    <div class="undo" id="undoBar" style="display:none"></div>
    <details class="muted rules" style="margin-top:14px"><summary>四個評分是什麼意思、下次什麼時候出現</summary>
        <table>
            <tr><th>困難</th><td><?= $h(VL_RATINGS[1][1]) ?>。</td><td>這一輪隔幾張再出，直到按出流利（最多 3 次），過了明天再複習。學會過又忘記的字記一次「忘記」，以後排前面。</td></tr>
            <tr><th>勉強</th><td><?= $h(VL_RATINGS[2][1]) ?>。</td><td>這一輪後面再出一次。新字明天，舊字間隔拉長一點（×1.2）。</td></tr>
            <tr><th>流利</th><td><?= $h(VL_RATINGS[3][1]) ?>。</td><td>1 天、3 天，之後每次約 ×2.5（越順越長）。</td></tr>
            <tr><th>太簡單</th><td><?= $h(VL_RATINGS[4][1]) ?>。</td><td>斬掉，以後不會再出現，算在上方的「已斬」。按錯可以馬上按「復原」，或在上方「已斬」清單裡還原。困難之後同一輪再出時按太簡單，當流利算。</td></tr>
        </table>
        <p>每天凌晨 4 點換日：排到「明天」的字，明天早上就會出現。間隔 <?= VL_MASTERED_DAYS ?> 天以上算已掌握。「不熟」是按過困難後忘記，或在複習卡在哪、聽解、一段話標過的字；錄音／文件的專業單字是新字，不算不熟。</p>
        <p>翻到中文時下面會有延伸單字：英文是字首、字根、字尾和同根字，日文是同漢字同音讀的詞、自他動詞、跟中文意思不同的提醒。沒學過的字可以按「加入」放進單字卡。</p>
        <p>點卡片：單字 → 例句 → 中文。鍵盤：空白鍵翻面，1–4 評分，P 播放單字，S 播放例句。例句先從句庫找，找不到會請 AI 造一句。</p>
    </details>
<?php endif; ?>
</div>

<?php if ($ready): ?>
<script src="study_idle.js?v=<?= @filemtime(__DIR__ . '/study_idle.js') ?>"></script>
<script>
(() => {
    const LANG = <?= json_encode($lang) ?>;
    const TTS = <?= json_encode(TTS_LANG_CODE) ?>;
    const IS_JA = <?= $isJa ? 'true' : 'false' ?>;
    const SOURCES = <?= json_encode(VL_SOURCES, JSON_UNESCAPED_UNICODE) ?>;
    const cards = <?= json_encode($cards, JSON_UNESCAPED_UNICODE) ?>;
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const MAX_RELEARN = 3; // 困難的字這一輪最多再出 3 次
    const SCOPE = <?= json_encode($scope) ?>;
    const ST = <?= json_encode($stats) ?>;

    let queue = cards.map(c => ({ c, relearn: 0, kind: c.isNew ? 'new' : 'review' }));
    // 今天的任務（像扇貝）：今日新詞、複習，答錯的待再練；數字邊刷邊更新
    const NEW_TOTAL = cards.filter(c => c.isNew).length;
    const DUE_LOADED = cards.length - NEW_TOTAL;
    let doneNew = 0, doneRev = 0, doneExtra = 0;
    function renderToday() {
        const box = $('today'); if (!box) return;
        const pend = queue.slice(idx).filter(q => q.relearn).length;
        const newAll = ST.new_today + NEW_TOTAL, newDone = ST.new_today + doneNew;
        const revAll = ST.reviewed_today + ST.due, revDone = ST.reviewed_today + doneRev;
        const base = NEW_TOTAL + DUE_LOADED;
        const pct = base ? Math.min(100, (doneNew + doneRev) / base * 100) : 100;
        box.innerHTML = `<span>今日新詞 <b>${newDone}</b> / ${newAll}${ST.new_limit !== null && ST.new_room === 0 && !NEW_TOTAL ? '（今天的上限到了）' : ''}</span>
            <span>複習 <b>${revDone}</b> / ${revAll}</span>
            <span>待再練 <b>${pend}</b></span>
            ${doneExtra ? `<span>加練 <b>${doneExtra}</b></span>` : ''}
            ${ST.due > DUE_LOADED ? `<span class="muted">（到期 ${ST.due} 張，這次先出最不熟的 ${DUE_LOADED} 張）</span>` : ''}
            <div class="tbar"><i style="width:${pct}%"></i></div>`;
    }
    let idx = 0, stage = 0, busy = false;
    const tally = { 1: 0, 2: 0, 3: 0, 4: 0 };
    const genPending = new Set();
    const genFailed = new Set();

    // 學習時數：算「單字」，90 秒沒操作不算
    const clock = StudyIdle.counter();
    function saveTime(beacon) {
        if (clock.peek() < 5) return;
        const fd = new FormData();
        fd.append('action', 'save_time'); fd.append('target_lang', LANG); fd.append('study_mode', 'vocab'); fd.append('duration_sec', clock.take());
        if (beacon && navigator.sendBeacon) navigator.sendBeacon('review.php', fd); else fetch('review.php', { method: 'POST', body: fd }).catch(() => {});
    }
    window.addEventListener('pagehide', () => saveTime(true));
    setInterval(() => saveTime(false), 5 * 60 * 1000);

    // 網址加 ?debug=1：右下角顯示每個請求花多久，用來查哪裡慢
    const DEBUG = new URLSearchParams(location.search).has('debug');
    const SERVER_T = <?= json_encode($TIMES + ['伺服器合計' => $ms()], JSON_UNESCAPED_UNICODE) ?>;
    const SYNC_LATER = <?= !empty($syncLater) ? 'true' : 'false' ?>;
    const timings = [];
    function logTiming(label, ms) {
        if (!DEBUG) return;
        timings.unshift(`${new Date().toLocaleTimeString()} ${label} ${Math.round(ms)}ms`);
        timings.length = Math.min(timings.length, 16);
        let box = $('dbgBox');
        if (!box) { box = document.createElement('div'); box.id = 'dbgBox'; box.style.cssText = 'position:fixed;right:8px;bottom:8px;background:rgba(0,0,0,.85);color:#9fe;font:12px monospace;padding:8px;border-radius:6px;z-index:99;white-space:pre;pointer-events:none;user-select:text'; document.body.appendChild(box); }
        box.textContent = timings.join('\n');
    }
    async function post(data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
        const t = performance.now();
        const j = await (await fetch('vocab.php', { method: 'POST', body: fd })).json();
        logTiming(data.action + (data.ids ? `(${String(data.ids).split(',').length})` : '') + (j.server_ms != null ? `（伺服器 ${j.server_ms}ms）` : ''), performance.now() - t);
        if (!j.success) throw new Error(j.error || '失敗');
        return j;
    }

    // 沒有例句的卡：一進來就幫後面的卡先造好，翻到時就有。
    // 第一批只送 3 張（AI 回得快，第一張不用等太久），之後每批 6 張，最多同時 3 批，往後最多準備 24 張
    const needsGen = c => (c.phrase ? !c.meaning : (!c.ex_plain || !c.meaning)) && !genPending.has(c.id) && !genFailed.has(c.id);
    let genInFlight = 0;
    function prefetchExamples(force = null) {
        if (force) { genBatch([force.id], true); return; }
        while (genInFlight < 3) {
            const ids = [...new Set(queue.slice(idx, idx + 24).map(q => q.c).filter(needsGen).map(c => c.id))];
            if (!ids.length) return;
            const first = genInFlight === 0 && !genStarted;
            genBatch(ids.slice(0, first ? 3 : 6), false);
        }
    }
    let genStarted = false;
    function genBatch(ids, force) {
        genStarted = true;
        genInFlight++;
        ids.forEach(id => genPending.add(id));
        if (cur() && ids.includes(cur().id)) render();
        post({ action: 'gen', ids: ids.join(','), force: force ? 1 : '' }).then(j => {
            ids.forEach(id => { genPending.delete(id); if (!j.items[id]) genFailed.add(id); });
            Object.entries(j.items).forEach(([id, r]) => {
                cards.filter(c => c.id === +id).forEach(c => {
                    if (r.jp_plain) { c.ex_html = r.jp_html; c.ex_plain = r.jp_plain; c.ex_tw = r.tw; c.ex_source = 'ai'; }
                    if (!c.reading && r.reading) c.reading = r.reading;
                    if (!c.meaning && r.meaning) c.meaning = r.meaning;
                });
            });
            if (cur() && ids.includes(cur().id)) { render(); warmAudio(); }
        }).catch(err => {
            ids.forEach(id => { genPending.delete(id); genFailed.add(id); });
            if (cur() && ids.includes(cur().id)) { render(); const e = $('exErr'); if (e) e.textContent = '例句生成失敗：' + err.message; }
        }).finally(() => { genInFlight--; prefetchExamples(); });
    }

    const cur = () => queue[idx] ? queue[idx].c : null;

    function render() {
        renderToday();
        const c = cur();
        const box = $('stage');
        document.querySelectorAll('#rateRow button').forEach(b => b.disabled = !c || busy);
        if (!c) {
            if (loadingMore) { box.innerHTML = `<div class="card done" style="cursor:default"><p class="muted">正在找下一批不熟的單字…</p></div>`; return; }
            const total = doneNew + doneRev + doneExtra;
            const more = noMore ? '<p class="muted">這個範圍的單字都刷過一遍了。</p>'
                : '<div class="tools"><button class="btn primary" data-act="more">繼續刷（最不熟的先出）</button></div><p class="muted">一直刷下去，不受每天數量限制。還沒到期的單字答對不會把下次複習排更遠，按困難一樣會排回來。</p>';
            box.innerHTML = `<div class="card done" style="cursor:default">${total ? `<div><b>今天的任務完成</b></div>
                <p class="muted">新詞 ${doneNew}、複習 ${doneRev}${doneExtra ? `、加練 ${doneExtra}` : ''}。第一次作答：困難 ${tally[1]}、勉強 ${tally[2]}、流利 ${tally[3]}、太簡單 ${tally[4]}</p>` : `<div><b>今天到期的單字都刷完了</b></div>`}
                ${more}
                <div class="tools"><a class="btn" href="vocab.php?<?= $h(http_build_query(['scope' => $scope, 'n' => $newLimit])) ?>">重新整理</a><a class="btn" href="analysis.php">看弱點分析</a></div></div>`;
            saveTime(false);
            return;
        }
        const tags = [];
        if (c.isNew) tags.push('<span class="tag new">新單字</span>');
        if (c.source !== 'lesson') tags.push(`<span class="tag weak">${esc(SOURCES[c.source] || '')}</span>`);
        else if (c.weak > 0) tags.push(`<span class="tag weak">標過不熟 ${c.weak} 次</span>`);
        if (c.lapses > 0) tags.push(`<span class="tag weak">困難 ${c.lapses} 次</span>`);
        if (c.phrase) tags.push('<span class="tag">常用說法</span>');
        if (c.level) tags.push(`<span class="tag">${esc(c.level)}</span>`);
        if (queue[idx].relearn) tags.push('<span class="tag">再來一次</span>');
        else if (queue[idx].extra) tags.push('<span class="tag">加練</span>');

        let face = `<div class="word${c.phrase ? ' phrase' : ''}">${esc(c.main || c.word)}</div>`;
        if (c.note) face += `<div class="word-note">${esc(c.note)}</div>`;
        if (c.phrase) {
            // 整句說法：本身就是一句，不另外找例句，翻一次就看讀音和中文
            if (stage >= 1) {
                if (c.reading && c.reading !== c.word) face += `<div class="reading">${esc(c.reading)}</div>`;
                if (c.meaning) face += `<div class="meaning">${esc(c.meaning)}</div>`;
                else if (genPending.has(c.id)) face += `<div class="muted">正在查中文意思…</div>`;
            }
        } else if (stage >= 1) {
            if (c.reading && c.reading !== c.word) face += `<div class="reading">${esc(c.reading)}</div>`;
            if (c.ex_plain) {
                face += `<div class="ex">${c.ex_html || esc(c.ex_plain)}</div>`;
            } else if (genPending.has(c.id)) {
                face += `<div class="ex muted">句庫裡沒有這個字的句子，正在請 AI 造一句…</div>`;
            } else {
                face += `<div class="ex muted">句庫裡沒有這個字的句子。<div class="err" id="exErr"></div><div class="tools"><button class="btn" data-act="gen">請 AI 造一句</button></div></div>`;
            }
        }
        if (!c.phrase && stage >= 2) {
            if (c.meaning) face += `<div class="meaning">${esc(c.meaning)}</div>`;
            if (c.ex_tw) face += `<div class="ex-tw">${esc(c.ex_tw)}</div>`;
            if (c.ex_plain) face += `<div class="ex-note">${c.ex_source === 'ai' ? '例句由 AI 造' : c.ex_source === 'context' ? '例句是你當時遇到這個字的句子' : '例句來自句庫'}</div>`;
            face += extHtml(c);
        }
        const hint = c.phrase ? (stage === 0 ? '點一下看中文' : '') : stage === 0 ? '點一下看例句' : stage === 1 ? '再點一下看中文' : '';
        box.innerHTML = `<div class="card" id="card">
            <div class="card-top">${tags.join('')}<span class="sp"></span><span>剩 ${queue.length - idx} 張</span></div>
            <div class="face">${face}${hint ? `<div class="hint">${hint}</div>` : ''}</div>
            <div class="tools">
                <button class="btn" data-act="say">${c.phrase ? '播放' : '播放單字'}</button>
                ${c.phrase ? '<button class="btn" data-act="sayslow">慢速</button>' : `<button class="btn" data-act="ex" ${c.ex_plain ? '' : 'disabled'}>播放例句</button>
                <button class="btn" data-act="exslow" ${c.ex_plain ? '' : 'disabled'}>慢速例句</button>`}
                ${!c.phrase && stage >= 1 && c.ex_plain ? `<button class="btn" data-act="regen" ${genPending.has(c.id) ? 'disabled' : ''}>換一句例句</button>` : ''}
            </div>
        </div>`;
    }

    // ===== 延伸單字 =====
    // 英文：字首字根字尾、同根字、詞性變化；日文：同漢字同音讀的詞、自他動詞、跟中文意思不同、反義／類義
    const EXT_ON = <?= vlExtReady($pdo) ? 'true' : 'false' ?>;
    const extPending = new Set(), extFailed = new Set();
    const ST_LABEL = { learned: '學過', card: '單字卡裡', known: '已斬' };
    function extWord(c, w) {
        const st = (c.ext.st || {})[w.word];
        const r = w.reading && w.reading !== w.word ? `<span class="xr">${esc(w.reading)}</span>` : '';
        const tail = st ? `<span class="xs xs-${st}">${ST_LABEL[st]}</span>`
            : `<button class="xadd" data-act="xadd" data-w="${esc(w.word)}" data-r="${esc(w.reading || '')}" data-m="${esc(w.meaning || '')}">加入</button>`;
        return `<span class="xw"><b>${esc(w.word)}</b>${r}<span class="xm">${esc(w.meaning || '')}</span>${w.note ? `<span class="xn">${esc(w.note)}</span>` : ''}${tail}</span>`;
    }
    function extHtml(c) {
        if (!EXT_ON || c.ext === false) return '';
        if (!c.ext) return extPending.has(c.id) ? '<div class="ext muted">正在整理延伸單字…</div>'
            : `<div class="ext"><div class="tools"><button class="btn sm" data-act="xgen">看延伸單字</button></div></div>`;
        const d = c.ext, sec = [];
        if (d.false_friend) sec.push(`<div class="xrow"><span class="xh warn">跟中文不同</span><span>${esc(d.false_friend)}</span></div>`);
        if (d.parts && d.parts.length) sec.push(`<div class="xrow"><span class="xh">拆解</span><span>${d.parts.map(p => `<b>${esc(p.part)}</b> ${esc(p.meaning)}`).join('　＋　')}</span></div>`);
        (d.kanji || []).forEach(k => sec.push(`<div class="xrow"><span class="xh">${esc(k.kanji)}（${esc(k.on)}）</span><span class="xws">${k.words.map(w => extWord(c, w)).join('')}</span></div>`));
        if (d.pair) sec.push(`<div class="xrow"><span class="xh">自他動詞</span><span class="xws">${extWord(c, d.pair)}</span></div>`);
        if (d.family && d.family.length) sec.push(`<div class="xrow"><span class="xh">同字根</span><span class="xws">${d.family.map(w => extWord(c, w)).join('')}</span></div>`);
        if (d.forms && d.forms.length) sec.push(`<div class="xrow"><span class="xh">詞性變化</span><span class="xws">${d.forms.map(w => extWord(c, { ...w, meaning: (w.pos ? w.pos + ' ' : '') + w.meaning })).join('')}</span></div>`);
        if (d.related && d.related.length) sec.push(`<div class="xrow"><span class="xh">相關</span><span class="xws">${d.related.map(w => extWord(c, { ...w, meaning: (w.rel ? w.rel + '：' : '') + w.meaning })).join('')}</span></div>`);
        if (d.tip) sec.push(`<div class="xrow"><span class="xh">記法</span><span>${esc(d.tip)}</span></div>`);
        return sec.length ? `<div class="ext">${sec.join('')}</div>` : '';
    }
    // 先幫接下來的卡準備延伸單字（一次 6 張、同時一批），翻到中文時就有
    let extBusy = false;
    function prefetchExt(force) {
        if (!EXT_ON || extBusy) return;
        const ids = [...new Set(queue.slice(idx, idx + 12).map(q => q.c).filter(c => c.ext === null && !extPending.has(c.id) && (force || !extFailed.has(c.id))).map(c => c.id))].slice(0, 6);
        if (!ids.length) return;
        extBusy = true; ids.forEach(id => extPending.add(id));
        post({ action: 'ext', ids: ids.join(',') }).then(j => {
            ids.forEach(id => { extPending.delete(id); if (!j.items[id]) extFailed.add(id); });
            Object.entries(j.items).forEach(([id, d]) => cards.filter(c => c.id === +id).forEach(c => { c.ext = d; }));
        }).catch(() => ids.forEach(id => { extPending.delete(id); extFailed.add(id); }))
          .finally(() => { extBusy = false; if (cur() && ids.includes(cur().id)) render(); prefetchExt(); });
    }

    // 播放：日文單字有讀音時用假名標注念，避免 TTS 念錯
    // 播放：音檔網址記起來，同一句第二次直接播；每張卡出現時先在背景把單字和例句的音檔準備好，按播放就不用等產生
    const player = new Audio();
    const audioUrls = new Map();
    function audioUrl(text, html) {
        const key = text + '\u0000' + (html || '');
        if (!audioUrls.has(key)) {
            const fd = new FormData();
            fd.append('text', text); fd.append('lang', TTS); fd.append('html', html || '');
            // 已經有假名標注、或根本沒有漢字：不用到句子庫找讀音
            if (!IS_JA || /<ruby/.test(html || '') || !/[一-鿿々]/.test(text)) fd.append('quick', '1');
            const t = performance.now();
            const pr = fetch('api.php', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
                logTiming('audio ' + text.slice(0, 6), performance.now() - t);
                if (!j.audioUrl) throw new Error(j.error || '沒有音檔');
                return j.audioUrl;
            });
            pr.catch(() => audioUrls.delete(key));
            audioUrls.set(key, pr);
        }
        return audioUrls.get(key);
    }
    async function play(text, html, rate = 1) {
        if (!text) return;
        clock.start(); StudyIdle.mark();
        try {
            player.src = await audioUrl(text, html); player.playbackRate = rate; await player.play();
        } catch (e) { console.log('播放失敗', e); }
    }
    const wordArgs = c => {
        const kanji = /[一-鿿]/.test(c.say);
        return [c.say, IS_JA && kanji && c.reading && !c.phrase && !/[（(／\/・、]/.test(c.reading) ? `<ruby>${esc(c.say)}<rt>${esc(c.reading)}</rt></ruby>` : ''];
    };
    function warmAudio() {
        [queue[idx], queue[idx + 1]].forEach(q => {
            if (!q) return;
            audioUrl(...wordArgs(q.c)).catch(() => {});
            if (q.c.ex_plain) audioUrl(q.c.ex_plain, q.c.ex_html).catch(() => {});
        });
    }
    function sayWord(rate = 1) {
        const c = cur(); if (!c) return;
        play(...wordArgs(c), rate);
    }
    const sayEx = (rate = 1) => { const c = cur(); if (c && c.ex_plain) play(c.ex_plain, c.ex_html, rate); };

    function flip() {
        const c = cur(); if (!c || stage >= (c.phrase ? 1 : 2)) return;
        if (DEBUG) { const t = performance.now(); requestAnimationFrame(() => logTiming('flip 畫面', performance.now() - t)); }
        clock.start();
        stage++;
        if (stage === 1 && c.phrase && !c.meaning && !genPending.has(c.id) && !genFailed.has(c.id)) prefetchExamples();
        else if (stage === 1 && !c.phrase && !c.ex_plain && !genPending.has(c.id) && !genFailed.has(c.id)) prefetchExamples();
        render();
    }

    // 評分不等伺服器：馬上換下一張，背景依序存；沒存到的會重試，真的失敗才提示
    let saveChain = Promise.resolve();
    let saveFails = 0;
    function saveRate(data) {
        saveChain = saveChain.then(async () => {
            for (let i = 0; i < 3; i++) {
                try { await post(data); return; } catch (e) { if (i === 2) { saveFails++; showSaveErr(e.message); } else await new Promise(r => setTimeout(r, 800 * (i + 1))); }
            }
        });
    }
    function showSaveErr(msg) { const e = $('saveErr'); if (e) { e.textContent = `有 ${saveFails} 次評分沒有存到（${msg}），請檢查網路後重新整理。`; e.style.display = 'block'; } }

    function rate(score) {
        const q = queue[idx];
        if (!q || busy) return;
        clock.start();
        saveRate({ action: 'rate', card_id: q.c.id, score, stage, is_relearn: q.relearn ? 1 : '', is_extra: q.extra ? 1 : '' });
        seen.add(q.c.id);
        if (!q.relearn) {
            tally[score]++;
            if (q.extra) doneExtra++; else if (q.kind === 'new') doneNew++; else doneRev++;
            // 學會過（間隔大於 0）又按困難才算忘記一次
            if (score === 1 && !q.c.isNew && q.c.interval > 0) q.c.lapses++;
            q.c.isNew = false;
        }
        // 困難：隔 4 張再出；第一次就勉強：隔 8 張再出一次
        // 困難過的字要按到流利才算過，勉強也再出（最多 3 次）
        const hard = q.hard || score === 1;
        const again = q.relearn < MAX_RELEARN && (score === 1 || (score === 2 && (hard || q.relearn === 0)));
        if (again) {
            const at = Math.min(queue.length, idx + 1 + (score === 1 ? 4 : 8));
            queue.splice(at, 0, { c: q.c, relearn: q.relearn + 1, extra: q.extra, kind: q.kind, hard });
        }
        if (score === 4 && (!q.relearn || q.extra)) showUndo(q); else hideUndo();
        idx++; stage = 0;
        if (keepGoing && queue.length - idx <= 3) loadMore();
        render();
        prefetchExamples(); prefetchExt(); warmAudio();
    }

    // 太簡單＝斬掉：按錯可以馬上復原（改回到期，放回下一張）
    function hideUndo() { $('undoBar').style.display = 'none'; }
    function showUndo(q) {
        const bar = $('undoBar');
        bar.innerHTML = `<span>已斬掉「${esc(q.c.main || q.c.word)}」，以後不再出現。</span><button class="btn sm" id="undoBtn">復原</button>`;
        bar.style.display = 'flex';
        $('undoBtn').onclick = async () => {
            bar.innerHTML = '<span>復原中…</span>';
            try {
                await saveChain; await post({ action: 'unknow', card_id: q.c.id });
                if (!q.relearn) { tally[4]--; if (q.extra) doneExtra--; else if (q.kind === 'new') doneNew--; else doneRev--; }
                queue.splice(idx, 0, { c: q.c, relearn: 0, extra: q.extra, kind: q.kind }); stage = 0;
                hideUndo(); render();
            } catch (e) { bar.innerHTML = `<span class="err">復原失敗：${esc(e.message)}</span>`; }
        };
    }
    $('knownLink').addEventListener('click', async e => {
        e.preventDefault();
        const box = $('knownBox');
        if (box.style.display !== 'none') { box.style.display = 'none'; return; }
        box.style.display = 'block'; box.innerHTML = '<span class="muted">讀取中…</span>';
        try {
            const j = await post({ action: 'known_list' });
            box.innerHTML = j.items.length ? '<div class="muted" style="margin-bottom:6px">斬掉的單字（還原後會馬上當到期的字出）</div>' + j.items.map(r =>
                `<div class="kr"><span><b>${esc(r.word)}</b> ${esc(r.reading || '')} <span class="muted">${esc(r.meaning || '')}</span></span><button class="btn sm" data-restore="${r.id}">還原</button></div>`).join('')
                : '<span class="muted">還沒有斬掉的單字。</span>';
        } catch (err) { box.innerHTML = `<span class="err">讀取失敗：${esc(err.message)}</span>`; }
    });
    $('knownBox').addEventListener('click', async e => {
        const b = e.target.closest('[data-restore]'); if (!b) return;
        b.disabled = true;
        try { await post({ action: 'unknow', card_id: b.dataset.restore }); b.textContent = '已還原'; }
        catch (err) { b.disabled = false; alert('還原失敗：' + err.message); }
    });

    // 一直刷：今天的份刷完後，接著出還沒到期、但最不熟的單字
    const seen = new Set();
    let keepGoing = false, loadingMore = false, noMore = false;
    async function loadMore() {
        if (loadingMore || noMore) return;
        loadingMore = true; if (!cur()) render();
        try {
            const exclude = [...new Set([...seen, ...queue.slice(idx).map(q => q.c.id)])];
            const j = await post({ action: 'more', scope: SCOPE, exclude: exclude.join(',') });
            if (!j.cards.length) noMore = true;
            j.cards.forEach(c => { cards.push(c); queue.push({ c, relearn: 0, extra: true, kind: c.isNew ? 'new' : 'review' }); });
        } catch (e) { alert('載入更多單字失敗：' + e.message); keepGoing = false; }
        loadingMore = false;
        render();
        prefetchExamples(); prefetchExt(); warmAudio();
    }

    $('stage').addEventListener('click', e => {
        const b = e.target.closest('[data-act]');
        if (b) {
            e.stopPropagation();
            const act = b.dataset.act;
            if (act === 'say') sayWord();
            else if (act === 'sayslow') sayWord(0.7);
            else if (act === 'ex') sayEx(1);
            else if (act === 'exslow') sayEx(0.7);
            else if (act === 'gen') { genFailed.delete(cur().id); prefetchExamples(); render(); }
            else if (act === 'regen') prefetchExamples(cur());
            else if (act === 'more') { keepGoing = true; loadMore(); }
            else if (act === 'xgen') { extFailed.delete(cur().id); prefetchExt(true); render(); }
            else if (act === 'xadd') {
                b.disabled = true; b.textContent = '加入中';
                const c = cur();
                post({ action: 'ext_add', word: b.dataset.w, reading: b.dataset.r, meaning: b.dataset.m })
                    .then(() => { if (c && c.ext) { c.ext.st = c.ext.st || {}; c.ext.st[b.dataset.w] = 'card'; } render(); })
                    .catch(err => { b.disabled = false; b.textContent = '加入'; alert('加入失敗：' + err.message); });
            }
            return;
        }
        if (e.target.closest('#card') && !e.target.closest('.tools')) flip();
    });
    document.querySelectorAll('#rateRow button').forEach(b => b.addEventListener('click', () => rate(+b.dataset.s)));
    document.addEventListener('keydown', e => {
        if (e.target.closest('input, select, textarea')) return;
        if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); flip(); }
        else if (['1', '2', '3', '4'].includes(e.key)) rate(+e.key);
        else if (e.key === 'p' || e.key === 'P') sayWord();
        else if (e.key === 's' || e.key === 'S') { if (cur() && cur().phrase) sayWord(0.7); else sayEx(1); }
    });

    if (DEBUG) {
        Object.entries(SERVER_T).reverse().forEach(([k, v]) => logTiming('頁面 ' + k, v));
        window.addEventListener('load', () => setTimeout(() => {
            const n = performance.getEntriesByType('navigation')[0];
            if (n) { logTiming('頁面 等伺服器回應', n.responseStart - n.requestStart); logTiming('頁面 全部載完', n.loadEventStart); }
        }, 0));
    }
    render();
    prefetchExamples(); prefetchExt(); warmAudio();
    // 不熟單字有新的標記：等頁面和第一批例句送出後，在背景整理（不影響現在刷的卡）
    if (SYNC_LATER) setTimeout(() => post({ action: 'sync' }).catch(e => console.log('整理不熟單字失敗', e)), 1500);
})();
</script>
<?php endif; ?>
</body>
</html>
