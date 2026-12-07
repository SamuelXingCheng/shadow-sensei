<?php
// fsi.php
// FSI 連續變換：一個母句連續 5 個提示，每個提示都在上一步的句子上變換，看到提示就馬上說出來。
//   - 提示對準：比較弱的變換種類、主題特訓常錯的動詞變化形、這一課的課本句型；每輪由 AI 重新出，不會背到答案
//   - 記錄從看到提示到看答案的秒數，依秒數建議分數（順／卡住／說錯），結果進弱點分析
require_once 'db.php';
require_once 'fsi_lib.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
$ready = fsiReady($pdo);
$types = fsiTypes($lang);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        if (!$ready) throw new Exception('資料庫還沒有 FSI 作答紀錄表，請先執行 migrations/2026-12-04_add_fsi_logs.sql。');

        if ($action === 'generate') {
            $lid = (int)($_POST['lesson_id'] ?? 0);
            $n = max(2, min(6, (int)($_POST['n'] ?? 4)));
            // 單一變換連發：整組同一種變換，每題從母句直接變，提示用中文意思
            $focusType = (string)($_POST['focus'] ?? '');
            if ($focusType !== '' && (!isset($types[$focusType]) || $focusType === 'substitute')) throw new Exception('變換種類不正確');
            if ($focusType !== '') $n = in_array((int)($_POST['n'] ?? 8), [8, 10], true) ? (int)$_POST['n'] : 8;
            $take = $focusType !== '' ? $n * 2 : $n;  // 有些母句不適合這種變換（尤其是套用句型），多給一倍讓 AI 挑
            // 母句：口說練過的一般句子（指定課程時該課全部），最近 FSI 練得少的優先
            $lessonSql = $lid ? ' AND s.lesson_id = ' . $lid : '';
            $learnedSql = $lid ? '' : " AND EXISTS (SELECT 1 FROM user_progress u WHERE u.sentence_id = s.id AND u.user_id = {$uid} AND u.review_mode = 'speaking')";
            $st = $pdo->prepare("SELECT s.id, s.lesson_id, s.jp_plain, s.jp_html, s.tw_translation,
                    (SELECT COUNT(*) FROM fsi_logs f WHERE f.sentence_id = s.id AND f.user_id = {$uid} AND f.created_at >= NOW() - INTERVAL 30 DAY) used
                FROM sentences s WHERE s.target_lang = ? AND s.is_drill = 0 AND s.jp_plain <> '' AND CHAR_LENGTH(s.jp_plain) >= 6 {$lessonSql} {$learnedSql}
                ORDER BY used, RAND() LIMIT " . ($n * 5 + 20));
            $st->execute([$lang]);
            // 太短、只是附和的句子（うん。いつごろ？）變不出東西，不拿來當母句
            $all = $st->fetchAll();
            $okBase = function ($r, $maxWords = 14) use ($lang) {
                $t = (string)$r['jp_plain'];
                // 中間有句號的是兩句話（分かりませんでした。楽しみにしています），變換時不知道要改哪一句
                if ($lang !== 'en' && preg_match('/[。！？]\s*\S/u', trim($t))) return false;
                // 英文太長（兩三個子句）時，變換一路累積下來容易不知道在改哪裡、錯誤也會疊加
                if ($lang === 'en') { $w = count(preg_split('/\s+/', trim($t))); return $w >= 4 && $w <= $maxWords; }
                $core = preg_replace('/^(うん|ええ|はい|いいえ|いや|あ|あの|えっと|そう|ああ)[、。，！!？?]*/u', '', $t);
                return mb_strlen(preg_replace('/[\s、。，,？?！!「」…ー〜~]/u', '', $core)) >= 7;
            };
            $rows = array_values(array_filter($all, $okBase));
            // 英文句子都很長時，不限長度（總比沒題目好）
            if ($lang === 'en' && count($rows) < $take) $rows = array_values(array_filter($all, fn($r) => $okBase($r, 999)));
            $rows = array_slice($rows, 0, $take * 3);
            // 課本句型在 FSI 的使用情況：用過幾次、順幾次（還沒學過的不算）
            require_once __DIR__ . '/coverage_lib.php';
            $skips = fsiSkips($pdo, $lang, $uid);
            $gUse = [];
            foreach ($pdo->query("SELECT grammar_id, COUNT(*) n, SUM(score = 3) ok FROM fsi_logs WHERE user_id = {$uid} AND grammar_id > 0 GROUP BY grammar_id")->fetchAll() as $g)
                $gUse[(int)$g['grammar_id']] = ['n' => (int)$g['n'], 'ok' => (int)$g['ok']];
            // 母句：含有 FSI 還沒套過的句型的優先（同分維持原本「最近少練」的順序）
            $sPats = cvSentencePatterns($pdo, $rows);
            $fresh = fn($r) => count(array_filter($sPats[(int)$r['id']] ?? [], fn($g) => !isset($gUse[$g]) && !isset($skips['grammar'][$g])));
            $order = array_keys($rows);
            usort($order, fn($a, $b) => ($fresh($rows[$b]) <=> $fresh($rows[$a])) ?: $a - $b);
            $rows = array_slice(array_map(fn($i) => $rows[$i], $order), 0, $take);
            if (!$rows) throw new Exception($lid ? '這一課沒有句子。' : '還沒有口說練過的句子。先去口說模式練幾句，或選一課。');
            $bases = []; $lessonIds = [];
            foreach ($rows as $r) { $bases[(int)$r['id']] = ['jp' => $r['jp_plain'], 'tw' => (string)$r['tw_translation']]; $lessonIds[] = (int)$r['lesson_id']; }
            // 句型：還沒用過的優先，再來是用過但不順的（順的比例低的先），最多 15 個；還沒學過的不出
            $patterns = []; $newPatterns = [];
            if ($lessonIds) {
                $in = implode(',', array_unique($lessonIds));
                $all = array_filter($pdo->query("SELECT id, pattern FROM lesson_grammar WHERE lesson_id IN ({$in}) ORDER BY RAND()")->fetchAll(), fn($g) => !isset($skips['grammar'][(int)$g['id']]));
                $rank = fn($g) => isset($gUse[(int)$g['id']]) ? $gUse[(int)$g['id']]['ok'] / max(1, $gUse[(int)$g['id']]['n']) : -1;
                usort($all, fn($a, $b) => $rank($a) <=> $rank($b));
                foreach (array_slice($all, 0, 15) as $g) {
                    $patterns[(int)$g['id']] = $g['pattern'];
                    if (!isset($gUse[(int)$g['id']])) $newPatterns[] = (int)$g['id'];
                }
            }
            if ($focusType !== '') {
                if ($focusType === 'pattern' && !$patterns) throw new Exception('這些句子的課沒有課本句型可以練，請選一課或換一種變換。');
                // 句型：從排最前面的（還沒在 FSI 用過、或最不順的）開始試；套得上的句子太少就換下一個句型，最多試 3 個
                $ai = new AiService($config);
                $cands = $focusType === 'pattern' ? array_slice($patterns, 0, 3, true) : [0 => ''];
                $pat = []; $items = [];
                foreach ($cands as $gid => $ptext) {
                    $try = $focusType === 'pattern' ? [$gid, $ptext] : [];
                    $got = $ai->generateFsiFocus($bases, $focusType, $types[$focusType][1], $try);
                    if (count($got) > count($items)) { $items = $got; $pat = $try; }
                    if (count($items) >= min($n, 6)) break;
                }
                $out = [];
                foreach ($rows as $r) {
                    $sid = (int)$r['id'];
                    if (empty($items[$sid]) || count($out) >= $n) continue;
                    $it = $items[$sid];
                    $out[] = ['id' => $sid, 'html' => $r['jp_html'] ?: $h($r['jp_plain']), 'text' => $r['jp_plain'], 'tw' => (string)$r['tw_translation'],
                        'steps' => [['type' => $focusType, 'grammar_id' => $pat ? (int)$pat[0] : null, 'cue' => $it['cue'], 'form' => $it['form'],
                            'jp_html' => $it['jp_html'], 'jp_plain' => $it['jp_plain'], 'tw' => $it['tw'], 'typeName' => $types[$focusType][0], 'pattern' => $pat ? $pat[1] : '']]];
                }
                if (count($out) < 3) throw new Exception($focusType === 'pattern' ? '試了 ' . count($cands) . ' 個課本句型，這些句子都很難自然套用。請選一課（句型和句子同一課比較套得上），或換一種變換。' : '這些句子大多不適合這種變換，請換一課或換一種變換再試。');
                $label = $pat ? $pat[1] : $types[$focusType][0];
                echo json_encode(['success' => true, 'session' => bin2hex(random_bytes(8)), 'chains' => $out, 'focusMode' => true, 'focusLabel' => $label, 'focus' => []], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $useTypes = array_diff_key($types, array_flip($skips['type']));
            if (!$patterns) unset($useTypes['pattern']);
            $stats = fsiStats($pdo, $lang, $uid);
            $focus = array_values(array_filter(fsiFocusTypes($stats, fsiWeakVerbForms($pdo, $uid), $lang), fn($t) => isset($useTypes[$t])));
            $typeDesc = array_map(fn($t) => $t[1], $useTypes);
            $chains = (new AiService($config))->generateFsiChains($bases, $typeDesc, $focus, $patterns, FSI_STEPS, $newPatterns);
            $out = [];
            foreach ($rows as $r) {
                $sid = (int)$r['id'];
                if (empty($chains[$sid])) continue;
                $out[] = ['id' => $sid, 'html' => $r['jp_html'] ?: $h($r['jp_plain']), 'text' => $r['jp_plain'], 'tw' => (string)$r['tw_translation'],
                    'steps' => array_map(fn($s) => $s + ['typeName' => $types[$s['type']][0] ?? $s['type'], 'pattern' => $s['grammar_id'] ? ($patterns[$s['grammar_id']] ?? '') : ''], $chains[$sid])];
            }
            if (!$out) throw new Exception('AI 出的題目格式不對，請再按一次。');
            echo json_encode(['success' => true, 'session' => bin2hex(random_bytes(8)), 'chains' => $out, 'focus' => array_map(fn($t) => $types[$t][0], array_slice($focus, 0, 4))], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'log') {
            $type = (string)($_POST['cue_type'] ?? '');
            if (!isset($types[$type])) throw new Exception('變換種類不正確');
            $score = (int)($_POST['score'] ?? 0);
            if ($score < 1 || $score > 3) throw new Exception('分數不正確');
            $gid = (int)($_POST['grammar_id'] ?? 0);
            $pdo->prepare("INSERT INTO fsi_logs (user_id, target_lang, sentence_id, session_id, step, cue_type, grammar_id, cue, prompt_text, answer_text, seconds, score) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$uid, $lang, (int)($_POST['sentence_id'] ?? 0) ?: null, substr((string)($_POST['session'] ?? ''), 0, 32), (int)($_POST['step'] ?? 0), $type, $gid ?: null,
                    mb_substr((string)($_POST['cue'] ?? ''), 0, 100), mb_substr((string)($_POST['prompt_text'] ?? ''), 0, 255), mb_substr((string)($_POST['answer_text'] ?? ''), 0, 255),
                    min(999, max(0, round((float)($_POST['seconds'] ?? 0), 1))), $score]);
            echo json_encode(['success' => true]);
            exit;
        }
        if ($action === 'skip' || $action === 'unskip') {
            if (!anTableExists($pdo, 'fsi_skips')) throw new Exception('請先重新執行 migrations/2026-12-04_add_fsi_logs.sql（新增 fsi_skips）。');
            $kind = ($_POST['kind'] ?? '') === 'grammar' ? 'grammar' : 'type';
            $key = (string)($_POST['key'] ?? '');
            if ($kind === 'grammar') { $key = (string)(int)$key; if ($key === '0') throw new Exception('句型不正確'); }
            elseif (!isset($types[$key]) || $key === 'substitute') throw new Exception('變換種類不正確');
            if ($action === 'skip') $pdo->prepare("INSERT IGNORE INTO fsi_skips (user_id, target_lang, kind, skip_key) VALUES (?,?,?,?)")->execute([$uid, $lang, $kind, $key]);
            else $pdo->prepare("DELETE FROM fsi_skips WHERE user_id = ? AND target_lang = ? AND kind = ? AND skip_key = ?")->execute([$uid, $lang, $kind, $key]);
            echo json_encode(['success' => true]);
            exit;
        }
        throw new Exception('未知的動作');
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$stats = fsiStats($pdo, $lang, $uid);
$skips = $ready ? fsiSkips($pdo, $lang, $uid) : ['type' => [], 'grammar' => []];
$st = $pdo->prepare("SELECT l.id, l.title, t.title book, (SELECT COUNT(*) FROM sentences s WHERE s.lesson_id = l.id AND s.is_drill = 0) n FROM lessons l LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? ORDER BY l.textbook_id IS NULL, l.textbook_id, l.id");
$st->execute([$lang]);
$lessonRows = array_filter($st->fetchAll(), fn($r) => $r['n'] > 0);
$pct = fn($a, $b) => $b ? round($a / $b * 100) : 0;
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FSI 連續變換 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 720px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        h2 { font-size: 1rem; margin: 0 0 10px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; margin-bottom: 16px; }
        .sub a, .muted a { color: var(--primary-color); }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        select { padding: 6px 8px; border-radius: 6px; font-size: 0.88rem; font-family: inherit; max-width: 100%; }
        .muted { color: var(--text-muted); font-size: 0.82rem; line-height: 1.7; }
        .err { color: var(--danger-color); font-size: 0.85rem; margin-top: 8px; }
        .loading { text-align: center; padding: 30px 10px; color: var(--text-muted); }
        label.chk { font-size: 0.85rem; color: var(--text-muted); display: inline-flex; gap: 4px; align-items: center; }

        .steps { display: flex; gap: 4px; margin-bottom: 12px; }
        .steps i { flex: 1; height: 6px; border-radius: 3px; background: var(--light-bg-1); }
        .steps i.s3 { background: #36b37e; } .steps i.s2 { background: #ffab00; } .steps i.s1 { background: #ff5630; } .steps i.cur { background: #338ced; } .steps i.s0 { background: var(--text-muted); opacity: .5; }
        .meta { display: flex; justify-content: space-between; font-size: 0.8rem; color: var(--text-muted); margin-bottom: 10px; gap: 8px; flex-wrap: wrap; }
        .cur-label { font-size: 0.78rem; color: var(--text-muted); }
        .cur-sent { font-size: 1.25rem; line-height: 1.9; margin: 2px 0 14px; }
        .cue-box { border: 2px solid #d28e05; border-radius: 8px; padding: 12px 14px; margin-bottom: 14px; }
        .cue-type { font-size: 0.78rem; color: #d28e05; font-weight: 700; }
        .cue { font-size: 1.7rem; font-weight: 800; margin-top: 2px; }
        .timer { font-size: 2.2rem; font-weight: 800; font-variant-numeric: tabular-nums; text-align: center; margin: 4px 0 12px; color: var(--text-muted); }
        .timer.slow { color: #ffab00; }
        .answer { border-top: 1px solid var(--border-color); padding-top: 12px; margin-top: 4px; }
        .ans-label { font-size: 0.78rem; color: #57d9a3; font-weight: 700; }
        .ans { font-size: 1.25rem; line-height: 1.9; }
        .ans-tw { font-size: 0.85rem; color: var(--text-muted); margin-bottom: 12px; }
        .rate { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
        .rate button { padding: 12px 6px; border-radius: 8px; border: 1px solid var(--border-color); background: transparent; color: var(--text-main); font-size: 0.95rem; cursor: pointer; font-family: inherit; }
        .rate button small { display: block; font-size: 0.72rem; color: var(--text-muted); margin-top: 2px; }
        .skip-row { display: flex; justify-content: flex-end; margin-top: 8px; }
        .skip-btn { background: none; border: none; color: var(--text-muted); font-size: 0.85rem; cursor: pointer; text-decoration: underline; font-family: inherit; padding: 4px 0; }
        .skips { margin-top: 10px; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 0.85rem; }
        .skip-chip { border: 1px solid var(--border-color); background: transparent; color: var(--text-main); border-radius: 999px; padding: 3px 10px; font-size: 0.8rem; cursor: pointer; font-family: inherit; }
        .skip-chip:hover { border-color: var(--primary-color); }
        .rate button.sug { outline: 2px solid var(--primary-color); }
        .rate button[data-s="3"]:hover, .rate button[data-s="3"].sug { background: rgba(54,179,126,0.15); }
        .rate button[data-s="2"]:hover, .rate button[data-s="2"].sug { background: rgba(255,171,0,0.12); }
        .rate button[data-s="1"]:hover, .rate button[data-s="1"].sug { background: rgba(255,86,48,0.12); }
        .main-btn { width: 100%; padding: 12px; font-size: 1rem; }
        rt { font-size: 0.55em; }
        table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        th, td { text-align: left; padding: 6px 4px; border-top: 1px solid var(--border-color); }
        th { color: var(--text-muted); font-weight: 500; border-top: 0; }
        td.num, th.num { text-align: right; }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>FSI 連續變換</h1>
    <div class="sub">兩種練法：「連續變換」一個母句連續 <?= FSI_STEPS ?> 個提示，每個提示都在上一步的句子上變換，適合綜合複習；「單一變換連發」整組只練一種變換、提示用中文意思，練到反射（原版 FSI 的練法）。看到提示就馬上說出來，再按「看答案」。系統記錄你花幾秒，在流利門檻內建議「順」，超過建議「卡住」，說錯自己改。門檻依答案長短調整（日文每字 0.15 秒、英文每字 0.4 秒，最少 2.5 秒）。每輪由 AI 重新出提示，優先出你比較弱的變換和主題特訓常錯的變化形，不會背到答案。遇到還沒學過的文法，按「還沒學過」（或 0），不記分，之後也先不出。</div>

    <?php if (!$ready): ?>
        <div class="card">還沒有 FSI 作答紀錄表。請先在 phpMyAdmin 執行 <code>migrations/2026-12-04_add_fsi_logs.sql</code>。</div>
    <?php else: ?>
    <div class="card" id="startCard">
        <div class="row">
            <select id="lessonPick">
                <option value="0">口說練過的句子（自動挑）</option>
                <?php foreach ($lessonRows as $lr): ?><option value="<?= $lr['id'] ?>"><?= $h(($lr['book'] ? $lr['book'] . '・' : '') . $lr['title']) ?></option><?php endforeach; ?>
            </select>
            <select id="modePick">
                <option value="">連續變換（綜合複習）</option>
                <option value="focus">單一變換連發</option>
            </select>
            <select id="focusPick" hidden>
                <?php foreach ($types as $code => $t): if ($code === 'substitute' || in_array($code, $skips['type'], true)) continue; ?>
                    <option value="<?= $h($code) ?>"><?= $h($code === 'pattern' ? '課本句型（自動挑一個還沒練熟的）' : $t[0]) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="nPick"><?php foreach ([2, 3, 4, 6] as $n): ?><option value="<?= $n ?>" <?= $n === 4 ? 'selected' : '' ?>><?= $n ?> 個母句（<?= $n * FSI_STEPS ?> 個提示）</option><?php endforeach; ?></select>
            <select id="nPickF" hidden><option value="8">8 句</option><option value="10">10 句</option></select>
            <button class="btn btn-primary" id="genBtn">開始</button>
        </div>
        <div class="muted" id="focusHelp" style="margin-top: 8px;" hidden>整組只練一種變換，每題都從母句直接變。提示是中文意思（例如「（說你昨天沒去）」），要懂意思才說得出來；說錯或卡住的句子會在這一輪最後再出一次。</div>
        <div class="row" style="margin-top: 8px;">
            <label class="chk"><input type="checkbox" id="playPrompt"> 每一步先播放現在的句子（聽完才開始計時）</label>
        </div>
        <?php if ($stats['weak']): ?><div class="muted" style="margin-top: 8px;">這次會多出：<?= $h(implode('、', array_map(fn($t) => $types[$t][0] ?? $t, $stats['weak']))) ?>（最近比較慢或比較常卡）</div><?php endif; ?>
        <div class="skips" id="skipList"<?= ($skips['type'] || $skips['grammar']) ? '' : ' hidden' ?>>
            <span class="muted">還沒學過，先不出：</span>
            <?php foreach ($skips['type'] as $t): ?><button class="skip-chip" data-kind="type" data-key="<?= $h($t) ?>" title="點一下恢復"><?= $h($types[$t][0] ?? $t) ?> 恢復</button><?php endforeach; ?>
            <?php foreach ($skips['grammar'] as $gid => $pt): ?><button class="skip-chip" data-kind="grammar" data-key="<?= (int)$gid ?>" title="點一下恢復"><?= $h($pt ?: '句型 ' . $gid) ?> 恢復</button><?php endforeach; ?>
        </div>
        <div class="err" id="genErr" hidden></div>
    </div>

    <div class="card" id="drill" hidden></div>

    <?php if ($stats['total']): ?>
    <div class="card">
        <h2>最近 60 天 <span class="muted">（<?= (int)$stats['sessions'] ?> 輪，<?= (int)$stats['total'] ?> 個提示，順 <?= $pct($stats['smooth'], $stats['total']) ?>%）</span></h2>
        <table>
            <tr><th>變換</th><th class="num">次數</th><th class="num">順</th><th class="num">平均秒數</th></tr>
            <?php $rows = $stats['types']; uasort($rows, fn($a, $b) => $b['sec'] <=> $a['sec']);
            foreach ($rows as $t => $T): ?>
                <tr><td><?= $h($types[$t][0] ?? $t) ?></td><td class="num"><?= $T['n'] ?></td><td class="num"><?= $pct($T['smooth'], $T['n']) ?>%</td><td class="num"><?= $T['sec'] ?></td></tr>
            <?php endforeach; ?>
        </table>
        <div class="muted" style="margin-top: 8px;"><a href="analysis.php">在弱點分析看完整結果</a></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<audio id="audio" preload="auto"></audio>
<script src="study_idle.js?v=<?= time() ?>"></script>
<script src="pron_fix.js?v=<?= time() ?>"></script>
<script>
const TTS_LANG = <?= json_encode(TTS_LANG_CODE) ?>;
const LANG = <?= json_encode($lang) ?>;
// 幾秒內算「順」：依答案長短（跟輸出模式一樣）
function fastFor(text) {
    const t = String(text || '');
    const sec = LANG === 'en'
        ? 1.5 + 0.4 * t.trim().split(/\s+/).filter(Boolean).length
        : 1.5 + 0.15 * t.replace(/[\s、。，,？！?!「」『』（）()…・〜~ー]/g, '').length;
    return Math.round(Math.max(2.5, Math.min(12, sec)) * 10) / 10;
}
let FAST = 3.5;
const READY = <?= $ready ? 'true' : 'false' ?>;
if (READY) (function () {
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const store = { get(k, d) { try { return localStorage.getItem('fsi:' + k) ?? d; } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem('fsi:' + k, v); } catch (e) {} } };
    const audio = $('audio');
    $('playPrompt').checked = store.get('play', '0') === '1';
    $('playPrompt').onchange = () => store.set('play', $('playPrompt').checked ? '1' : '0');
    $('lessonPick').value = store.get('lesson', '0');
    if ($('lessonPick').selectedIndex < 0) $('lessonPick').value = '0';
    $('lessonPick').onchange = () => store.set('lesson', $('lessonPick').value);
    // 模式：連續變換／單一變換連發
    const syncMode = () => {
        const f = $('modePick').value === 'focus';
        $('focusPick').hidden = !f; $('nPickF').hidden = !f; $('nPick').hidden = f; $('focusHelp').hidden = !f;
        store.set('mode', $('modePick').value);
    };
    $('modePick').value = store.get('mode', '');
    if ($('modePick').selectedIndex < 0) $('modePick').value = '';
    $('focusPick').value = store.get('focusType', $('focusPick').value);
    if ($('focusPick').selectedIndex < 0) $('focusPick').selectedIndex = 0;
    $('modePick').onchange = syncMode;
    $('focusPick').onchange = () => store.set('focusType', $('focusPick').value);
    syncMode();

    // 學習時數：練習中、頁面看得到的時間算 FSI 時數
    // 計時：頁面看得到、而且 90 秒內有操作（或音檔在播）才算，見 study_idle.js
    const clock = StudyIdle.counter();
    let running = false;
    const tickOn = () => clock.start();
    const tickOff = () => clock.stop();
    function saveTime(beacon) {
        tickOff();
        if (clock.peek() < 5) return;
        const sec = clock.take();
        const fd = new FormData();
        fd.append('action', 'save_time'); fd.append('target_lang', LANG); fd.append('study_mode', 'fsi'); fd.append('duration_sec', sec);
        if (beacon && navigator.sendBeacon) navigator.sendBeacon('review.php', fd); else fetch('review.php', { method: 'POST', body: fd }).catch(() => {});
    }
    window.addEventListener('pagehide', () => saveTime(true));

    const urlCache = {}, htmlFor = {};
    async function urlFor(text) {
        if (urlCache[text]) return urlCache[text];
        const fd = new FormData(); fd.append('text', text); fd.append('lang', TTS_LANG); fd.append('html', htmlFor[text] || '');
        const r = await fetch('api.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.audioUrl) throw new Error(j.error || '語音載入失敗');
        return (urlCache[text] = j.audioUrl);
    }
    function play(text) {
        return urlFor(text).then(src => new Promise(res => { audio.src = src; audio.onended = res; audio.onerror = res; audio.play().catch(res); })).catch(() => {});
    }

    async function post(data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
        const r = await fetch('fsi.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.success) throw new Error(j.error || '失敗');
        return j;
    }

    let focusMode = false, focusLabel = '';
    let session = '', chains = [], ci = 0, si = 0, results = [], t0 = 0, timerId = null, revealed = false, curSec = 0, sug = 3;
    $('genBtn').onclick = async () => {
        $('genBtn').disabled = true; $('genErr').hidden = true;
        $('drill').hidden = false; $('drill').innerHTML = '<div class="loading">AI 正在出題（大約 20–40 秒）…</div>';
        try {
            const f = $('modePick').value === 'focus';
            const j = await post({ action: 'generate', lesson_id: $('lessonPick').value, n: f ? $('nPickF').value : $('nPick').value, focus: f ? $('focusPick').value : '' });
            session = j.session; chains = j.chains; ci = 0; si = 0; results = [];
            focusMode = !!j.focusMode; focusLabel = j.focusLabel || '';
            running = true; tickOn();
            chains.forEach(c => c.steps.forEach(s => { htmlFor[s.jp_plain] = s.jp_html || ''; urlFor(s.jp_plain).catch(() => {}); }));
            renderStep();
            $('drill').scrollIntoView({ behavior: 'smooth', block: 'start' });
        } catch (e) {
            $('drill').hidden = true; $('genErr').textContent = e.message; $('genErr').hidden = false;
        }
        $('genBtn').disabled = false;
    };

    const curSentence = () => si === 0 ? { html: chains[ci].html, text: chains[ci].text } : { html: chains[ci].steps[si - 1].jp_html, text: chains[ci].steps[si - 1].jp_plain };

    async function renderStep() {
        clearInterval(timerId);
        const c = chains[ci];
        if (!c) return renderSummary();
        const s = c.steps[si], cur = curSentence();
        revealed = false;
        const total = chains.reduce((a, x) => a + x.steps.length, 0), done = results.length;
        $('drill').innerHTML = `
            ${focusMode
                ? `<div class="steps">${chains.map((_, k) => { const r = results.find(x => x.ci === k); return `<i class="${r ? 's' + r.score : k === ci ? 'cur' : ''}"></i>`; }).join('')}</div>
                   <div class="meta"><span>這組練：${esc(focusLabel)}</span><span>第 ${ci + 1} / ${chains.length} 句${c.retry ? '・再練一次' : ''}</span></div>`
                : `<div class="steps">${c.steps.map((_, k) => { const r = results.find(x => x.ci === ci && x.si === k); return `<i class="${r ? 's' + r.score : k === si ? 'cur' : ''}"></i>`; }).join('')}</div>
                   <div class="meta"><span>母句 ${ci + 1} / ${chains.length}・第 ${si + 1} / ${c.steps.length} 步</span><span>全部 ${done} / ${total}</span></div>`}
            ${flash ? `<div class="muted" style="margin-bottom: 8px;">${esc(flash)}</div>` : ''}
            <div class="cur-label">${si === 0 ? '母句' : '現在的句子'}</div>
            <div class="cur-sent">${cur.html}</div>
            ${focusMode
                ? `<div class="cue-box"><div class="cue-type">${esc(focusLabel)}${s.form ? '・' + esc(s.form) : ''}</div><div class="cue">${esc(s.cue || s.form || s.typeName)}</div></div>`
                : `<div class="cue-box"><div class="cue-type">${esc(s.typeName)}${s.pattern ? '・' + esc(s.pattern) : ''}</div><div class="cue">${esc(s.cue || s.typeName)}</div></div>`}
            <div class="timer" id="timer">0.0</div>
            <button class="btn btn-primary main-btn" id="revealBtn">看答案（空白鍵）</button>
            <div id="ansArea"></div>
            <div class="skip-row"><button class="skip-btn" id="skipBtn" title="不記分，直接看答案接著練">${esc(skipLabel(s))}（按 0）</button></div>`;
        flash = '';
        $('revealBtn').onclick = reveal;
        $('skipBtn').onclick = skip;
        if ($('playPrompt').checked) { $('timer').textContent = '播放中'; await play(cur.text); if (chains[ci] !== c || revealed) return; }
        FAST = fastFor(s.jp_plain);
        t0 = performance.now();
        timerId = setInterval(() => {
            const sec = (performance.now() - t0) / 1000;
            const el = $('timer'); if (!el) return;
            el.textContent = sec.toFixed(1); el.classList.toggle('slow', sec > FAST);
        }, 100);
    }
    function reveal() {
        if (revealed || !t0) return;
        revealed = true; clearInterval(timerId);
        curSec = Math.round((performance.now() - t0) / 100) / 10;
        sug = curSec <= FAST ? 3 : 2;
        const s = chains[ci].steps[si];
        $('timer').innerHTML = curSec.toFixed(1) + ' 秒<small style="display: block; font-size: 0.8rem; font-weight: 500;">這句 ' + FAST + ' 秒內算順</small>';
        $('revealBtn').remove();
        $('ansArea').innerHTML = `<div class="answer">
            <div class="ans-label">正解</div><div class="ans">${s.jp_html}</div><div class="ans-tw">${esc(s.tw)}</div>
            <div class="rate">
                <button data-s="1">說錯<small>按 1</small></button>
                <button data-s="2">卡住<small>按 2</small></button>
                <button data-s="3">順<small>按 3</small></button>
            </div>
            <div class="row" style="justify-content: space-between; margin-top: 10px;"><span class="muted">已依秒數選好建議分數，按 Enter 確認，說錯就按「說錯」。</span><span class="row" style="gap: 8px;">${LANG === 'ja' ? '<button class="btn" id="pronBtn">讀音不對</button>' : ''}<button class="btn" id="replayBtn">重聽</button></span></div>
        </div>`;
        document.querySelector(`.rate button[data-s="${sug}"]`).classList.add('sug');
        document.querySelectorAll('.rate button').forEach(b => b.onclick = () => rate(+b.dataset.s));
        $('replayBtn').onclick = () => play(s.jp_plain);
        // 語音念錯：當場改讀音，存好用新讀音重聽（AI 出的句子不在句子庫，勾「所有句子」才會記住）
        if ($('pronBtn')) $('pronBtn').onclick = () => openPronFix({
            text: s.jp_plain, html: s.jp_html,
            sentenceId: si === 0 && chains[ci].text === s.jp_plain ? chains[ci].id : 0,
            onSaved: h => { s.jp_html = h; htmlFor[s.jp_plain] = h; delete urlCache[s.jp_plain]; const a = document.querySelector('#ansArea .ans'); if (a) a.innerHTML = h; },
            replay: () => play(s.jp_plain)
        });
        play(s.jp_plain);
    }
    // 還沒學過：不記分。課本句型記住那個句型、其他變換記住種類，之後出題先不出；換單字只跳過這一題
    const skipKind = s => focusMode ? '' : s.type === 'pattern' && s.grammar_id ? 'grammar' : (s.type === 'substitute' ? '' : 'type');
    const skipName = s => s.type === 'pattern' && s.grammar_id ? (s.pattern || s.cue) : s.typeName;
    const skipLabel = s => skipKind(s) ? `還沒學過「${skipName(s)}」，先不出` : '這題跳過';
    function skip() {
        if (saving || !chains[ci]) return;
        const c = chains[ci], s = c.steps[si], kind = skipKind(s);
        results.push({ ci, si, score: 0, sec: 0, type: s.typeName, skipped: true });
        if (kind) {
            const key = kind === 'grammar' ? s.grammar_id : s.type, name = skipName(s);
            post({ action: 'skip', kind, key }).then(() => addSkipChip(kind, key, name)).catch(e => console.warn(e));
            notice = `已記住：還沒學過「${name}」，之後先不出。可以在開始的地方恢復。`;
            // 後面幾步是接著這一步的結果變的，會用到還沒學過的形，這個母句到這裡結束
            if (si < c.steps.length - 1) { c.steps = c.steps.slice(0, si + 1); notice += '這個母句後面幾步都是接著這一步變的，直接換下一個母句。'; }
        } else notice = '';
        if (!revealed) { showSkipped(s); return; }
        flash = notice;
        advance();
    }
    // 沒看答案就跳過時，先給他看一下這一步的句子（下一步要接著變）
    function showSkipped(s) {
        revealed = true; clearInterval(timerId);
        $('timer').textContent = '跳過';
        $('revealBtn').remove(); $('skipBtn').remove();
        $('ansArea').innerHTML = `<div class="answer"><div class="ans-label">這一步的句子</div><div class="ans">${s.jp_html}</div><div class="ans-tw">${esc(s.tw)}</div>
            ${notice ? `<div class="muted" style="margin-top: 8px;">${esc(notice)}</div>` : ''}
            <div class="row" style="margin-top: 10px;"><button class="btn btn-primary" id="nextBtn">下一步（Enter）</button></div></div>`;
        $('nextBtn').onclick = advance;
        sug = 0; play(s.jp_plain);
    }
    let notice = '', flash = '';
    function addSkipChip(kind, key, name) {
        const box = $('skipList');
        if (box.querySelector(`[data-kind="${kind}"][data-key="${key}"]`)) return;
        const b = document.createElement('button');
        b.className = 'skip-chip'; b.dataset.kind = kind; b.dataset.key = key; b.title = '點一下恢復'; b.textContent = name + ' 恢復';
        box.appendChild(b); box.hidden = false;
    }
    $('skipList').addEventListener('click', async e => {
        const b = e.target.closest('.skip-chip'); if (!b) return;
        b.disabled = true;
        try { await post({ action: 'unskip', kind: b.dataset.kind, key: b.dataset.key }); b.remove(); if (!$('skipList').querySelector('.skip-chip')) $('skipList').hidden = true; }
        catch (err) { b.disabled = false; alert(err.message); }
    });
    function advance() {
        audio.pause();
        si++;
        if (si >= chains[ci].steps.length) { ci++; si = 0; }
        t0 = 0; saving = false;
        renderStep();
    }
    let saving = false;
    async function rate(score) {
        if (!revealed || saving) return;
        saving = true;
        const c = chains[ci], s = c.steps[si], cur = curSentence();
        results.push({ ci, si, score, sec: curSec, type: s.typeName, retry: !!c.retry });
        // 單一變換連發：說錯或卡住的句子排到這一輪最後再練一次（只重出一次）
        if (focusMode && score < 3 && !c.retry) chains.push({ ...c, retry: true, steps: [{ ...s }] });
        post({ action: 'log', session, sentence_id: c.id, step: si, cue_type: s.type, grammar_id: s.grammar_id || 0, cue: s.cue, prompt_text: cur.text, answer_text: s.jp_plain, seconds: curSec, score })
            .catch(e => console.warn(e));
        advance();
    }
    document.addEventListener('keydown', e => {
        if ($('drill').hidden || ['INPUT', 'SELECT', 'TEXTAREA'].includes(e.target.tagName)) return;
        if (e.code === 'Space' && !revealed && t0) { e.preventDefault(); reveal(); }
        else if (e.key === '0' && $('skipBtn')) { e.preventDefault(); skip(); }
        else if (revealed && e.key === 'Enter') { e.preventDefault(); sug ? rate(sug) : advance(); }
        else if (revealed && sug && ['1', '2', '3'].includes(e.key)) rate(+e.key);
    });
    function renderSummary() {
        running = false; saveTime(false);
        const skipped = results.filter(r => r.skipped).length;
        results = results.filter(r => !r.skipped);
        const byType = {};
        results.forEach(r => { const b = byType[r.type] = byType[r.type] || { n: 0, ok: 0, sec: 0 }; b.n++; b.ok += r.score === 3; b.sec += r.sec; });
        const rows = Object.entries(byType).sort((a, b) => b[1].sec / b[1].n - a[1].sec / a[1].n)
            .map(([t, b]) => `<tr><td>${esc(t)}</td><td class="num">${b.n}</td><td class="num">${b.ok}</td><td class="num">${(b.sec / b.n).toFixed(1)}</td></tr>`).join('');
        const ok = results.filter(r => r.score === 3).length;
        const retried = results.filter(r => r.retry);
        const retryNote = focusMode && retried.length ? `<div class="muted" style="margin-top: 8px;">說錯或卡住的 ${retried.length} 句在最後再練了一次，第二次順了 ${retried.filter(r => r.score === 3).length} 句。</div>` : '';
        const avg = results.length ? results.reduce((a, r) => a + r.sec, 0) / results.length : 0;
        $('drill').innerHTML = `<h2>這一輪 ${results.length} 個提示，順 ${ok} 個，平均 ${avg.toFixed(1)} 秒${skipped ? `，跳過 ${skipped} 個` : ''}</h2>
            <table><tr><th>變換</th><th class="num">次數</th><th class="num">順</th><th class="num">平均秒數</th></tr>${rows}</table>${retryNote}
            <div class="row" style="margin-top: 12px;"><button class="btn btn-primary" id="againBtn">再一輪</button><a class="btn" href="analysis.php">看弱點分析</a></div>`;
        $('againBtn').onclick = () => $('genBtn').click();
    }
})();
</script>
</body>
</html>
