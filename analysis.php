<?php
// analysis.php
// 弱點分析：
//   1. 程度：依句型掌握度（複習間隔 ≥21 天算掌握）判斷目前程度，和練習時數的階段對照
//   2. 句型掌握：依級數（N5–N1 / A1–C2）看口說、輸出各掌握多少句型；聽力看聽解練習的答對率
//   3. 弱點：最近 30 天卡在哪、常卡的單字、比較難的課與句型、主題特訓正確率
//   4. AI 診斷：看數據寫出優先處理的弱點與一週計畫（結果只存在瀏覽器）
require_once 'db.php';
require_once 'analysis_lib.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$isEn = CURRENT_LANG === 'en';

// ===== AJAX：AI 標句型級數、AI 診斷 =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'tag_levels' || $action === 'set_level') {
            // kind=grammar：課本句型；kind=vocab：課本單字
            $isVocab = ($_POST['kind'] ?? '') === 'vocab';
            $table = $isVocab ? 'lesson_vocab' : 'lesson_grammar';
            if (!anColumnExists($pdo, $table, 'level')) throw new Exception($isVocab ? '資料庫還沒有單字級數欄位，請先執行 migrations/2026-12-04_add_vocab_level.sql。' : '資料庫還沒有句型級數欄位，請先執行 migrations/2026-12-03_add_grammar_level.sql。');
        }
        if ($action === 'tag_levels') {
            $retag = !empty($_POST['retag']);
            // 全部重新標：第一批從全部拿，AI 成功回來後才清掉舊級數，避免 AI 失敗時級數全不見
            $where = $retag ? '' : "AND (g.level IS NULL OR g.level = '')";
            $cols = $isVocab ? 'g.id, g.word, g.reading, g.meaning' : 'g.id, g.pattern, g.meaning';
            $s = $pdo->prepare("SELECT {$cols} FROM {$table} g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ? {$where} ORDER BY g.lesson_id, g.sort_order, g.id LIMIT 60");
            $s->execute([CURRENT_LANG]);
            $batch = [];
            foreach ($s->fetchAll() as $r) {
                $label = $isVocab ? $r['word'] . ($r['reading'] && $r['reading'] !== $r['word'] ? "［{$r['reading']}］" : '') : $r['pattern'];
                $batch[(int)$r['id']] = $label . ($r['meaning'] ? '（' . mb_substr($r['meaning'], 0, 40) . '）' : '');
            }
            if (!$batch) { echo json_encode(['success' => true, 'tagged' => 0, 'left' => 0]); exit; }
            $levels = (new AiService($config))->tagGrammarLevels($batch, $isVocab ? 'vocab' : 'grammar');
            if ($retag && $levels) {
                $pdo->prepare("UPDATE {$table} g JOIN lessons l ON l.id = g.lesson_id SET g.level = NULL WHERE l.target_lang = ?")->execute([CURRENT_LANG]);
            }
            $upd = $pdo->prepare("UPDATE {$table} SET level = ? WHERE id = ?");
            foreach ($levels as $id => $lv) $upd->execute([$lv, $id]);
            $left = $pdo->prepare("SELECT COUNT(*) FROM {$table} g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ? AND (g.level IS NULL OR g.level = '')");
            $left->execute([CURRENT_LANG]);
            echo json_encode(['success' => true, 'tagged' => count($levels), 'asked' => count($batch), 'left' => (int)$left->fetchColumn()]);
        } elseif ($action === 'set_level') {
            $lv = strtoupper(trim($_POST['level'] ?? ''));
            if ($lv !== '' && !in_array($lv, anLevels(CURRENT_LANG), true)) throw new Exception('級數不正確');
            $pdo->prepare("UPDATE {$table} SET level = ? WHERE id = ?")->execute([$lv ?: null, (int)($_POST['id'] ?? 0)]);
            echo json_encode(['success' => true]);
        } elseif ($action === 'diagnose') {
            $a = anCompute($pdo, CURRENT_LANG, CURRENT_USER_ID, true);
            $st = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ?");
            $st->execute([CURRENT_LANG, CURRENT_USER_ID]);
            $total = (int)$st->fetchColumn();
            $st = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ? AND created_at >= CURDATE() - INTERVAL 30 DAY");
            $st->execute([CURRENT_LANG, CURRENT_USER_ID]);
            $avg = round((int)$st->fetchColumn() / 30 / 60);
            $est = $a['estimate'];
            $text = anDataText($a, [
                '總練習時數' => round($total / 3600, 1) . ' 小時',
                '最近 30 天平均每天' => "{$avg} 分鐘",
                '依聽解答對率的聽力程度' => $a['listening']['level'] ? "{$a['listening']['level']} 穩固" : '還沒有穩固的級數',
                '依句型掌握估的程度' => ($est['solid'] ? "{$est['solid']} 穩固" : '還沒有穩固的級數') . ($est['learning'] ? "，正在學 {$est['learning']}" : ''),
            ]);
            $report = (new AiService($config))->diagnoseWeakness($text);
            $report['at'] = date('Y-m-d H:i');
            echo json_encode(['success' => true, 'report' => $report], JSON_UNESCAPED_UNICODE);
        } else {
            throw new Exception('未知的動作');
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$a = anCompute($pdo, CURRENT_LANG, CURRENT_USER_ID, true);
$levels = $a['levels'];
$est = $a['estimate'];

// 練習時數與時數階段
$st = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ?");
$st->execute([CURRENT_LANG, CURRENT_USER_ID]);
$totalHours = (int)$st->fetchColumn() / 3600;
$stages = anStages(CURRENT_LANG);
$hourStage = $stages[0];
foreach ($stages as $sg) if ($totalHours >= $sg['h']) $hourStage = $sg;

$hasAnyLevel = false;
foreach ($a['byLevel'] as $b) if ($b['total'] || $b['noSentence']) $hasAnyLevel = true;
$noSentenceTotal = array_sum(array_column($a['byLevel'], 'noSentence'));
$modeNames = AN_MODES + ['fsi' => 'FSI'];
$showModes = AN_SHOW_MODES;
$pct = fn($n, $d) => $d ? round($n / $d * 100) : 0;

// 補練習句用的課程選單
$s = $pdo->prepare("SELECT l.id, l.title, t.title book FROM lessons l LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? ORDER BY l.textbook_id IS NULL, l.textbook_id, l.id");
$s->execute([CURRENT_LANG]);
$lessonRows = $s->fetchAll();

// 聽解看解答時點選的不懂單字
$lsWords = [];
if (anTableExists($pdo, 'listening_words')) {
    $s = $pdo->prepare("SELECT word, context, context_tw, item_id FROM listening_words WHERE user_id = ? AND target_lang = ? ORDER BY created_at DESC LIMIT 30");
    $s->execute([CURRENT_USER_ID, CURRENT_LANG]);
    $lsWords = $s->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>弱點分析 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 900px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; margin-bottom: 20px; line-height: 1.6; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 18px 20px; margin-bottom: 16px; }
        .card h2 { font-size: 1rem; margin: 0 0 12px; display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; }
        .card h2 small { font-size: 0.78rem; color: var(--text-muted); font-weight: 500; }
        .muted { color: var(--text-muted); }
        .alert { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; font-size: 0.9rem; }
        .alert-success { background: var(--option-correct-bg); color: var(--option-correct-text); }
        .notice { background: var(--light-bg-2); border: 1px dashed var(--border-color); border-radius: 6px; padding: 10px 12px; font-size: 0.85rem; color: var(--text-muted); margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
        .btn { display: inline-block; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 6px 12px; font-size: 0.82rem; cursor: pointer; text-decoration: none; white-space: nowrap; font-family: inherit; }
        .btn:hover { border-color: var(--primary-color); }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }

        /* 程度 */
        .level-hero { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
        .lh-box { background: var(--light-bg-2); border: 1px solid var(--border-color); border-radius: 8px; padding: 14px; }
        .lh-label { font-size: 0.78rem; color: var(--text-muted); }
        .lh-big { font-size: 1.6rem; font-weight: 800; margin: 4px 0; }
        .lh-big small { font-size: 0.9rem; font-weight: 600; color: var(--text-muted); margin-left: 6px; }
        .lh-note { font-size: 0.82rem; color: var(--text-muted); line-height: 1.6; }
        .compare { margin-top: 12px; font-size: 0.88rem; line-height: 1.7; }
        @media (max-width: 600px) { .level-hero { grid-template-columns: 1fr; } }

        /* 句型掌握 */
        .lv-legend { display: flex; gap: 14px; font-size: 0.78rem; color: var(--text-muted); margin-bottom: 10px; flex-wrap: wrap; }
        .lv-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 5px; vertical-align: -1px; }
        .lv-row { display: grid; grid-template-columns: 70px repeat(2, 1fr); gap: 10px; align-items: center; padding: 10px 0; border-top: 1px solid var(--border-color); }
        .lv-row.head { border-top: 0; padding: 0 0 4px; font-size: 0.75rem; color: var(--text-muted); }
        .lv-name { font-weight: 700; }
        .lv-name small { display: block; font-weight: 500; font-size: 0.72rem; color: var(--text-muted); }
        .lv-cell { font-size: 0.75rem; color: var(--text-muted); cursor: default; }
        .lv-cell .bar { display: flex; gap: 2px; height: 10px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; margin-bottom: 3px; }
        .lv-cell .bar b { display: block; height: 100%; }
        .c-mastered { background: #338ced; } .c-learning { background: #1757ac; }
        .lv-cell .mlabel { display: none; }
        .lv-cell strong { color: var(--text-main); }
        @media (max-width: 600px) {
            .lv-row { grid-template-columns: 1fr; gap: 6px; }
            .lv-row.head { display: none; }
            .lv-cell .mlabel { display: inline; margin-right: 4px; }
        }
        details.pat { margin-top: 4px; }
        details.pat summary { cursor: pointer; color: var(--primary-color); font-size: 0.8rem; }
        .pat-list { margin-top: 8px; font-size: 0.82rem; }
        .pat-item { display: grid; grid-template-columns: 1fr auto auto; gap: 8px; padding: 5px 0; border-top: 1px dashed var(--border-color); align-items: center; }
        .pat-item .dots span { display: inline-block; width: 26px; text-align: center; font-size: 0.72rem; border-radius: 3px; padding: 1px 0; margin-left: 2px; background: var(--light-bg-1); color: var(--text-muted); }
        .pat-item .dots span.m { background: #338ced; color: #121212; font-weight: 700; }
        .pat-item .dots span.l { background: #1757ac; color: var(--text-main); }
        .pat-item select { font-size: 0.75rem; padding: 2px; border-radius: 4px; }

        /* 各模式 */
        .tiles { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
        .tile { background: var(--light-bg-2); border: 1px solid var(--border-color); border-radius: 8px; padding: 12px; }
        .tile .t-name { font-size: 0.8rem; color: var(--text-muted); }
        .tile .t-num { font-size: 1.4rem; font-weight: 800; margin: 2px 0; }
        .tile .t-num small { font-size: 0.8rem; color: var(--text-muted); font-weight: 600; }
        .tile .t-bar { height: 6px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; margin-top: 6px; }
        .tile .t-bar div { height: 100%; background: #338ced; }
        @media (max-width: 600px) { .tiles { grid-template-columns: repeat(2, 1fr); } }

        /* 弱點 */
        .two { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        @media (max-width: 700px) { .two { grid-template-columns: 1fr; } }
        .hbar { display: grid; grid-template-columns: 110px 1fr 40px; gap: 8px; align-items: center; font-size: 0.85rem; margin-bottom: 8px; }
        .hbar .track { height: 10px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; }
        .hbar .track div { height: 100%; background: #e76624; border-radius: 0 3px 3px 0; }
        .hbar .num { text-align: right; color: var(--text-muted); font-variant-numeric: tabular-nums; }
        .chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .chip { background: var(--light-bg-1); border-radius: 12px; padding: 3px 10px; font-size: 0.82rem; }
        .chip b { color: var(--text-muted); font-weight: 500; margin-left: 4px; font-size: 0.75rem; }
        .weak-item { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 10px 0; border-top: 1px solid var(--border-color); flex-wrap: wrap; }
        .weak-item:first-of-type { border-top: 0; }
        .weak-item .wi-main { flex: 1; min-width: 200px; }
        .weak-item .wi-title { font-weight: 600; }
        .weak-item .wi-sub { font-size: 0.8rem; color: var(--text-muted); margin-top: 2px; }
        .rate { display: inline-block; font-size: 0.72rem; padding: 1px 6px; border-radius: 4px; background: var(--option-wrong-bg); color: var(--option-wrong-text); margin-left: 6px; font-weight: 600; }
        .lvtag { display: inline-block; font-size: 0.7rem; padding: 0 5px; border-radius: 3px; background: var(--badge-bg); color: var(--primary-color); margin-left: 4px; }
        .fill-form { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
        .fill-form select { max-width: 160px; font-size: 0.8rem; padding: 4px; border-radius: 4px; }
        .empty { color: var(--text-muted); font-size: 0.85rem; padding: 6px 0; }

        /* AI 診斷 */
        #diag .d-summary { font-size: 0.92rem; line-height: 1.7; margin-bottom: 12px; }
        #diag .d-point { background: var(--light-bg-2); border-left: 3px solid #e76624; border-radius: 4px; padding: 10px 12px; margin-bottom: 8px; }
        #diag .d-point b { display: block; margin-bottom: 2px; }
        #diag .d-point .why { font-size: 0.82rem; color: var(--text-muted); }
        #diag .d-point .act { font-size: 0.85rem; margin-top: 4px; }
        #diag ol { padding-left: 20px; line-height: 1.8; font-size: 0.88rem; margin: 6px 0 0; }
        #diag .d-at { font-size: 0.75rem; color: var(--text-muted); margin-top: 8px; }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>弱點分析</h1>
    <div class="sub">從你練過的句子看程度和弱點。一句話的複習間隔拉到 <?= AN_MATURE_DAYS ?> 天以上算「掌握」；一個句型有 <?= AN_PATTERN_MIN_MASTERED ?> 句掌握就算會了。口說、輸出分開算；聽力看聽解練習的答對率。</div>

    <?php if (!empty($_GET['msg'])): ?><div class="alert alert-success"><?= $h($_GET['msg']) ?></div><?php endif; ?>

    <!-- 1. 程度 -->
    <div class="card">
        <h2>目前程度</h2>
        <div class="level-hero">
            <div class="lh-box">
                <div class="lh-label">依句子掌握（口說）</div>
                <?php if ($est['solid']): ?>
                    <div class="lh-big"><?= $h($est['solid']) ?> 穩固<?php if ($est['learning']): ?><small>正在學 <?= $h($est['learning']) ?></small><?php endif; ?></div>
                <?php elseif ($est['learning']): ?>
                    <div class="lh-big">正在學 <?= $h($est['learning']) ?></div>
                <?php else: ?>
                    <div class="lh-big">還在累積</div>
                <?php endif; ?>
                <div class="lh-note">「穩固」是該級句型口說掌握 40% 以上。聽力看右邊的聽解答對率。</div>
            </div>
            <?php $ls = $a['listening']; ?>
            <div class="lh-box">
                <div class="lh-label">依聽解答對率</div>
                <?php if ($ls['level']): ?>
                    <div class="lh-big"><?= $h($ls['level']) ?> 穩固<?php if ($ls['next'] !== $ls['level']): ?><small>正在練 <?= $h($ls['next']) ?></small><?php endif; ?></div>
                <?php elseif ($ls['total']): ?>
                    <div class="lh-big">正在練 <?= $h($ls['next']) ?><small><?= (int)$ls['total'] ?> 題</small></div>
                <?php else: ?>
                    <div class="lh-big">還沒做</div>
                <?php endif; ?>
                <div class="lh-note">一級最近 <?= LS_RECENT ?> 題裡答對而且至少大概聽懂的有 70% 以上（至少 <?= LS_SOLID_MIN ?> 題）算穩固。<a href="listen.php" style="color: var(--primary-color);">去聽解練習</a></div>
            </div>
            <div class="lh-box">
                <div class="lh-label">依練習時數</div>
                <div class="lh-big"><?= $h($hourStage['name']) ?><small><?= number_format($totalHours, 1) ?> 小時</small></div>
                <div class="lh-note"><?= $hourStage['level'] ? '時數階段約 ' . $h($hourStage['level']) . '。' : '' ?>時數代表投入，句子代表真的記住了。</div>
            </div>
        </div>
        <?php if (!$a['hasLevel']): ?>
            <div class="compare muted">要依句子判斷程度，請先在 phpMyAdmin 執行 <code>migrations/2026-12-03_add_grammar_level.sql</code>，再回來按「請 AI 標級數」。</div>
        <?php elseif (!$hasAnyLevel): ?>
            <div class="compare muted">課本句型還沒有標級數，先按下面的「請 AI 標級數」。</div>
        <?php endif; ?>
    </div>

    <!-- 1b. 聽解 -->
    <?php $ls = $a['listening'];
    $weakSkills = [];
    foreach ($ls['skills'] as $k => $sk) if ($sk['n'] >= 3) $weakSkills[$k] = $sk['correct'] / $sk['n'];
    asort($weakSkills);
    $weakSkills = array_slice($weakSkills, 0, 3, true); ?>
    <div class="card">
        <h2>聽解 <small>聽解練習的答對率，依級數、題型、訓練目的</small></h2>
        <?php if (!$ls['total']): ?>
            <div class="empty">還沒有聽解作答紀錄。<a class="btn btn-primary" href="listen.php">去聽解練習</a></div>
        <?php else: ?>
            <?php foreach ($ls['levels'] as $lv => $L): if (!$L['n']) continue; $p = $pct($L['recentUnderstood'], $L['recentN']); ?>
                <div class="hbar" style="grid-template-columns: 50px 1fr 90px;" title="全部 <?= $L['n'] ?> 題答對 <?= $L['correct'] ?> 題">
                    <span><?= $h($lv) ?></span>
                    <div class="track"><div style="width: <?= $p ?>%; <?= $L['status'] === 'solid' ? 'background: #36b37e;' : '' ?>"></div></div>
                    <span class="num" style="text-align: right;"><?= $L['status'] === 'solid' ? "穩固・{$p}%" : ($L['recentN'] < LS_SOLID_MIN ? "{$L['recentN']} 題・{$p}%" : "{$p}%") ?></span>
                </div>
            <?php endforeach; ?>
            <div class="tiles" style="margin-top: 12px;">
                <?php foreach (LS_TYPES as $t => $T): $tt = $ls['types'][$t]; ?>
                    <div class="tile">
                        <div class="t-name"><?= $h($T['name']) ?></div>
                        <div class="t-num"><?= $tt['n'] ? $pct($tt['correct'], $tt['n']) . '%' : '-' ?><small> / <?= (int)$tt['n'] ?> 題</small></div>
                        <div class="t-bar"><div style="width: <?= $pct($tt['correct'], $tt['n']) ?>%"></div></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($weakSkills): ?>
                <div class="compare">比較弱的聽力技巧：<?= $h(implode('、', array_map(function ($k) use ($ls, $pct) {
                    [$t, $c] = explode(':', $k); $sk = $ls['skills'][$k];
                    return LS_TYPES[$t]['name'] . '・' . lsSkillName($t, $c) . ' ' . $pct($sk['correct'], $sk['n']) . '%';
                }, array_keys($weakSkills)))) ?>。出題會優先練這些。</div>
            <?php endif; ?>
            <div class="compare"><?php if ($ls['pendingVariants']): ?>有 <?= (int)$ls['pendingVariants'] ?> 題答錯的題目等著做變化題。<?php endif; ?><a class="btn" href="listen.php">去聽解練習</a></div>
        <?php endif; ?>
    </div>

    <!-- 1c. FSI 連續變換 -->
    <?php $fs = $a['fsi']; $fsNames = fsiTypes(CURRENT_LANG); ?>
    <div class="card">
        <h2>FSI 連續變換 <small>最近 60 天，看到提示到說出來的秒數與順的比例</small></h2>
        <?php if (!$fs['total']): ?>
            <div class="empty">還沒有連續變換的紀錄。<a class="btn btn-primary" href="fsi.php">去 FSI 連續變換</a></div>
        <?php else: ?>
            <div class="compare" style="margin-top: 0;"><?= (int)$fs['sessions'] ?> 輪、<?= (int)$fs['total'] ?> 個提示，順 <?= $pct($fs['smooth'], $fs['total']) ?>%。<?php if ($fs['weak']): ?>比較弱的變換：<strong><?= $h(implode('、', array_map(function ($t) use ($fs, $fsNames) { $T = $fs['types'][$t]; return ($fsNames[$t][0] ?? $t) . "（平均 {$T['sec']} 秒，順 " . round($T['smooth'] / $T['n'] * 100) . '%）'; }, $fs['weak']))) ?></strong>，出題會優先出這些。<?php endif; ?></div>
            <?php $fRows = $fs['types']; uasort($fRows, fn($x, $y) => ($y['sec'] + ($y['n'] - $y['smooth']) / max(1, $y['n']) * 5) <=> ($x['sec'] + ($x['n'] - $x['smooth']) / max(1, $x['n']) * 5));
            $maxSec = max(array_column($fRows, 'sec') ?: [1]); ?>
            <div style="margin-top: 10px;">
            <?php foreach ($fRows as $t => $T): ?>
                <div class="hbar" style="grid-template-columns: 90px 1fr 150px;" title="說錯 <?= $T['wrong'] ?> 次">
                    <span><?= $h($fsNames[$t][0] ?? $t) ?></span>
                    <div class="track"><div style="width: <?= $T['sec'] / max(1, $maxSec) * 100 ?>%; background: #d28e05;"></div></div>
                    <span class="num" style="text-align: right;"><?= $T['sec'] ?> 秒・順 <?= $pct($T['smooth'], $T['n']) ?>%・<?= $T['n'] ?> 次</span>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if ($fs['patterns']): ?>
                <div class="compare">套用課本句型：<?= $h(implode('、', array_map(fn($p) => "{$p['pattern']} {$p['sec']} 秒（順 {$p['smooth']}/{$p['n']}）", $fs['patterns']))) ?></div>
            <?php endif; ?>
            <div class="compare"><a class="btn" href="fsi.php">去 FSI 連續變換</a></div>
        <?php endif; ?>
    </div>

    <!-- 1d. 輸出速度 -->
    <?php $ov = $a['output']; ?>
    <?php if ($ov['ready']): ?>
    <div class="card">
        <h2>輸出速度 <small>最近 60 天，輸出模式看中文到說出來的秒數</small></h2>
        <?php if (!$ov['total']): ?>
            <div class="empty">還沒有輸出模式的秒數紀錄。<a class="btn btn-primary" href="review.php?mode=output">去輸出模式</a></div>
        <?php else: ?>
            <div class="compare" style="margin-top: 0;"><?= (int)$ov['total'] ?> 題，平均 <strong><?= $ov['sec'] ?> 秒</strong>，在流利門檻內說出來 <?= $pct($ov['fast'], $ov['total']) ?>%（門檻依句子長短，短句約 2.5 秒）。其中 <?= (int)$ov['variant'] ?> 題是 AI 換情境的新題。</div>
            <?php if ($ov['slow']): $maxSec = max(array_column($ov['slow'], 'sec')); ?>
                <div class="compare">說得比較慢的句型：</div>
                <div style="margin-top: 6px;">
                <?php foreach ($ov['slow'] as $p): ?>
                    <div class="hbar" style="grid-template-columns: 140px 1fr 130px;">
                        <span><?= $h($p['pattern']) ?></span>
                        <div class="track"><div style="width: <?= $p['sec'] / max(1, $maxSec) * 100 ?>%; background: #00a888;"></div></div>
                        <span class="num" style="text-align: right;" title="這些句子的流利門檻平均 <?= $p['thr'] ?> 秒"><?= $p['sec'] ?> / <?= $p['thr'] ?> 秒・<?= $p['n'] ?> 題</span>
                    </div>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 2. 句型掌握 -->
    <div class="card">
        <h2>句型掌握 <small>課本資料庫裡的句型，依級數</small></h2>
        <?php if ($a['hasLevel'] && $a['patterns']): ?>
            <div class="notice">
                <?php if ($a['untagged'] > 0): ?>
                    <span>還有 <strong data-left="grammar"><?= (int)$a['untagged'] ?></strong> 個句型沒有標級數。課本新增句型後也要按一次。</span>
                    <button class="btn btn-primary tag-btn" data-kind="grammar">請 AI 標級數</button>
                <?php else: ?>
                    <span>全部 <?= count($a['patterns']) ?> 個句型都標好級數了。之後課本新增句型，這裡會提醒你再按；個別標錯可以在下面「看每個句型」改。</span>
                    <button class="btn tag-btn" data-kind="grammar" data-retag="1">全部重新標</button>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($noSentenceTotal > 0): ?>
            <div class="notice"><span><?= (int)$noSentenceTotal ?> 個句型還沒有練習句，不算進下面的比例。</span><a class="btn" href="library_check.php">去句庫健檢補句</a></div>
        <?php endif; ?>
        <?php if ($hasAnyLevel): ?>
            <div class="lv-legend"><span><i class="c-mastered"></i>掌握</span><span><i class="c-learning"></i>學習中</span><span><i style="background: var(--light-bg-1);"></i>還沒練</span></div>
            <div class="lv-row head"><span></span><?php foreach ($showModes as $name): ?><span><?= $name ?></span><?php endforeach; ?></div>
            <?php foreach ($a['byLevel'] as $lv => $b): if (!$b['total']) continue; ?>
                <div class="lv-row">
                    <div class="lv-name"><?= $h($lv) ?><small><?= (int)$b['total'] ?> 個句型</small></div>
                    <?php foreach ($showModes as $m => $name):
                        $mm = $b['modes'][$m]['mastered'] ?? 0; $ml = $b['modes'][$m]['learning'] ?? 0; ?>
                        <div class="lv-cell" title="<?= $name ?>：掌握 <?= $mm ?>、學習中 <?= $ml ?>、還沒練 <?= $b['total'] - $mm - $ml ?>">
                            <div class="bar"><?php if ($mm): ?><b class="c-mastered" style="width: <?= $mm / $b['total'] * 100 ?>%"></b><?php endif; ?><?php if ($ml): ?><b class="c-learning" style="width: <?= $ml / $b['total'] * 100 ?>%"></b><?php endif; ?></div>
                            <span class="mlabel"><?= $name ?></span><strong><?= $pct($mm, $b['total']) ?>%</strong> 掌握<?= $ml ? "・{$ml} 個學習中" : '' ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        <?php elseif ($a['hasLevel'] && !$a['untagged']): ?>
            <div class="empty">課本資料庫還沒有句型。先到課本資料庫上傳句型頁。</div>
        <?php endif; ?>
        <?php if ($a['patterns'] && $a['hasLevel']): ?>
            <details class="pat">
                <summary>看每個句型（可改級數）</summary>
                <div class="pat-list">
                    <?php foreach ($a['patterns'] as $p): ?>
                        <div class="pat-item">
                            <div><?= $h($p['pattern']) ?> <span class="muted">・<?= $h($a['lessons'][$p['lesson']] ?? '') ?>・<?= (int)$p['sentences'] ?> 句</span></div>
                            <div class="dots"><?php foreach ($showModes as $m => $name): ?><span class="<?= $p['mastered'][$m] ? 'm' : ($p['learning'][$m] ? 'l' : '') ?>" title="<?= $name ?>"><?= mb_substr($name, 0, 1) ?></span><?php endforeach; ?></div>
                            <select data-id="<?= $p['id'] ?>" class="lv-pick"><option value="">—</option><?php foreach ($levels as $lv): ?><option <?= $p['level'] === $lv ? 'selected' : '' ?>><?= $lv ?></option><?php endforeach; ?></select>
                        </div>
                    <?php endforeach; ?>
                </div>
            </details>
        <?php endif; ?>
    </div>

    <!-- 2b. 單字掌握 -->
    <?php $V = $a['vocab'] ?? null; if ($V): $vt = $V['totals'];
    // 一列進度條：$b = ['total' => n, 'modes' => [mode => ['mastered','learning']]]
    $barRow = function ($label, $b) use ($h, $pct, $showModes) {
        ob_start(); ?>
        <div class="lv-row">
            <div class="lv-name"><?= $h($label) ?><small><?= (int)$b['total'] ?> 個單字</small></div>
            <?php foreach ($showModes as $m => $name):
                $mm = $b['modes'][$m]['mastered'] ?? 0; $ml = $b['modes'][$m]['learning'] ?? 0; ?>
                <div class="lv-cell" title="<?= $name ?>：掌握 <?= $mm ?>、學習中 <?= $ml ?>、還沒練 <?= $b['total'] - $mm - $ml ?>">
                    <div class="bar"><?php if ($mm): ?><b class="c-mastered" style="width: <?= $mm / $b['total'] * 100 ?>%"></b><?php endif; ?><?php if ($ml): ?><b class="c-learning" style="width: <?= $ml / $b['total'] * 100 ?>%"></b><?php endif; ?></div>
                    <span class="mlabel"><?= $name ?></span><strong><?= $pct($mm, $b['total']) ?>%</strong> 掌握<?= $ml ? "・{$ml} 個學習中" : '' ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php return ob_get_clean();
    }; ?>
    <div class="card">
        <h2>單字掌握 <small>課本資料庫裡的單字，含這個字的句子有 <?= AN_PATTERN_MIN_MASTERED ?> 句掌握就算會</small></h2>
        <?php if (!$vt['total'] && !$vt['noSentence']): ?>
            <div class="empty">課本資料庫還沒有單字。先到課本資料庫上傳單字頁。</div>
        <?php else: ?>
            <?php if (!$V['hasLevel']): ?>
                <div class="notice"><span>要依級數看單字，請先在 phpMyAdmin 執行 <code>migrations/2026-12-04_add_vocab_level.sql</code>。</span></div>
            <?php elseif ($V['untagged'] > 0): ?>
                <div class="notice"><span>還有 <strong data-left="vocab"><?= (int)$V['untagged'] ?></strong> 個單字沒有標級數。課本新增單字後也要按一次。</span><button class="btn btn-primary tag-btn" data-kind="vocab">請 AI 標單字級數</button></div>
            <?php else: ?>
                <div class="notice"><span>全部 <?= count($V['words']) ?> 個單字都標好級數了；個別標錯可以在下面「看每個單字」改。</span><button class="btn tag-btn" data-kind="vocab" data-retag="1">全部重新標</button></div>
            <?php endif; ?>
            <?php if ($vt['noSentence']): ?>
                <div class="notice"><span><?= (int)$vt['noSentence'] ?> 個單字還沒有練習句，不算進下面的比例。</span><a class="btn" href="library_check.php">去句庫健檢補句</a></div>
            <?php endif; ?>
            <div class="lv-legend"><span><i class="c-mastered"></i>掌握</span><span><i class="c-learning"></i>學習中</span><span><i style="background: var(--light-bg-1);"></i>還沒練</span></div>
            <div class="lv-row head"><span></span><?php foreach ($showModes as $name): ?><span><?= $name ?></span><?php endforeach; ?></div>
            <?php
            $all = ['total' => $vt['total'], 'modes' => []];
            foreach (AN_MODES as $m => $_) {
                $all['modes'][$m]['mastered'] = $vt['modes'][$m] ?? 0;
                $all['modes'][$m]['learning'] = array_sum(array_map(fn($b) => $b['modes'][$m]['learning'] ?? 0, $V['byLesson']));
            }
            echo $barRow('全部', $all);
            foreach ($V['byLevel'] as $lv => $b) if (!empty($b['total'])) echo $barRow($lv, $b);
            $lessonRowsV = array_filter($V['byLesson'], fn($b) => !empty($b['total']));
            ?>
            <?php if ($lessonRowsV): ?>
                <details class="pat"><summary>看每一課</summary>
                    <?php foreach ($lessonRowsV as $lid => $b) echo $barRow($a['lessons'][$lid] ?? '', $b); ?>
                </details>
            <?php endif; ?>
            <?php if ($V['hasLevel']): ?>
                <details class="pat"><summary>看每個單字（可改級數）</summary>
                    <div class="pat-list">
                        <?php foreach ($V['words'] as $w): ?>
                            <div class="pat-item">
                                <div><?= $h($w['word']) ?> <span class="muted">・<?= $h($w['meaning']) ?>・<?= $h($a['lessons'][$w['lesson']] ?? '') ?>・<?= (int)$w['sentences'] ?> 句</span></div>
                                <div class="dots"><?php foreach ($showModes as $m => $name): ?><span class="<?= $w['mastered'][$m] ? 'm' : ($w['learning'][$m] ? 'l' : '') ?>" title="<?= $name ?>"><?= mb_substr($name, 0, 1) ?></span><?php endforeach; ?></div>
                                <select data-id="<?= $w['id'] ?>" data-kind="vocab" class="lv-pick"><option value="">—</option><?php foreach ($levels as $lv): ?><option <?= $w['level'] === $lv ? 'selected' : '' ?>><?= $lv ?></option><?php endforeach; ?></select>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 單字覆蓋度：對照標準單字表（vocab_coverage.php） -->
    <div class="card" id="vcCard">
        <h2>單字覆蓋度 <small><?= CURRENT_LANG === 'en' ? '對照 CEFR 標準單字表（A1–C2）' : '對照 JLPT 標準單字表（N5–N1）' ?>，看每一級會了多少；點格子看字，補強可以把常用但還沒碰過的字加進單字卡</small></h2>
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
        .vt-chart { position: relative; }
        .vt-chart svg { width: 100%; height: auto; display: block; }
        .vt-tip { position: absolute; top: 4px; pointer-events: none; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 6px 8px; font-size: 0.75rem; line-height: 1.5; white-space: nowrap; display: none; }
        .vt-legend { display: flex; flex-wrap: wrap; gap: 12px; font-size: 0.78rem; margin-top: 4px; }
        .vt-legend i { display: inline-block; width: 14px; height: 3px; vertical-align: middle; margin-right: 4px; border-radius: 2px; }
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
                        <td><div class="vc-fill">${l.none ? `<button class="btn" data-screen="${l.level}" title="一張一張快速看還沒碰過的字：會／不會／不確定">快速篩選</button><select data-n="${l.level}"><option>10</option><option selected>20</option><option>50</option></select><button class="btn" data-fill="${l.level}">補強</button>` : '<span class="muted">都碰過了</span>'}</div></td></tr>`;
                }).join('');
                $('vcBody').className = '';
                $('vcBody').innerHTML = `<table class="vc-table"><tr><th></th><th class="hide-s">全部</th><th>已掌握</th><th>學習中</th><th class="hide-s">單字卡裡還沒學</th><th>還沒碰過</th><th>覆蓋度</th><th>篩選／補強</th></tr>${rows}</table>
                    <p class="muted" style="margin:8px 0 0">覆蓋度＝已掌握＋學習中。已掌握＝刷單字間隔 21 天以上或已斬。你的單字卡共 ${j.cards} 個字，其中約 ${j.outside} 個不在標準表（課本專有的字、錄音／文件的專業單字等）。
                    補強會請 AI 從這一級還沒碰過的字挑最常用的，加進單字卡當新字（照每天新單字上限慢慢出，重複的不加）。標準表來源：<?= CURRENT_LANG === 'en' ? 'CEFR-J Wordlist 1.5（東京外國語大學投野研究室）、Octanove Vocabulary Profile C1/C2' : 'Jonathan Waller 的 JLPT 單字表（tanos.co.uk，非官方推估）' ?>。</p>`;
                drawDeltas();
            } catch (err) { $('vcBody').innerHTML = `<span class="muted">${esc(err.message)}</span>`; }
        }
        // ===== 單字趨勢 =====
        const LCOL = ['#4c9aff', '#36b37e', '#ffab00', '#ff8f73', '#b37feb', '#00b8d9'];
        async function loadTrend() {
            try { TR = await post({ action: 'trend', days: trDays }); drawTrend(); drawDeltas(); }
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
        function drawTrend() {
            const t = TR, lvs = Object.keys(t.total), n = t.dates.length;
            const W = 800, H = 220, L = 36, R = 10, T = 10, B = 24, iw = W - L - R, ih = H - T - B;
            const mx = Math.max(...lvs.flatMap(l => t.coverage[l])), top = [4, 8, 20, 40, 60, 80, 100].find(v => v >= mx) || 100;
            const X = i => L + (n === 1 ? iw / 2 : i / (n - 1) * iw), Y = v => T + ih - v / top * ih;
            let g = '';
            for (let k = 0; k <= 4; k++) { const v = top * k / 4, y = Y(v); g += `<line x1="${L}" x2="${W - R}" y1="${y}" y2="${y}" stroke="currentColor" stroke-opacity="0.12"/><text x="${L - 6}" y="${y + 4}" font-size="11" text-anchor="end" fill="currentColor" opacity="0.6">${Math.round(v)}%</text>`; }
            [0, Math.floor((n - 1) / 2), n - 1].forEach(i => g += `<text x="${X(i)}" y="${H - 6}" font-size="11" text-anchor="${i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle'}" fill="currentColor" opacity="0.6">${md(t.dates[i])}</text>`);
            const lines = lvs.map((l, k) => `<polyline fill="none" stroke="${LCOL[k]}" stroke-width="2" stroke-linejoin="round" points="${t.coverage[l].map((v, i) => `${X(i).toFixed(1)},${Y(v).toFixed(1)}`).join(' ')}"/>`).join('');
            // 每天練習量（長條：作答次數；深色：當天第一次學的字）
            const pm = Math.max(1, ...t.practice.map(p => p.reviews)), PH = 90, bw = Math.max(1, iw / n - (n > 60 ? 0 : 2));
            const bars = t.practice.map((p, i) => {
                const x = (n === 1 ? L + iw / 2 : L + i / n * iw), h1 = p.reviews / pm * (PH - 20), h2 = Math.min(h1, p.new / pm * (PH - 20));
                return `<rect x="${x.toFixed(1)}" y="${(PH - 4 - h1).toFixed(1)}" width="${bw.toFixed(1)}" height="${h1.toFixed(1)}" fill="#4c9aff" opacity="0.45"/><rect x="${x.toFixed(1)}" y="${(PH - 4 - h2).toFixed(1)}" width="${bw.toFixed(1)}" height="${h2.toFixed(1)}" fill="#4c9aff"/>`;
            }).join('');
            const sum = t.practice.reduce((a, p) => ({ r: a.r + p.reviews, n: a.n + p.new }), { r: 0, n: 0 });
            const C = t.changes, f = v => v ? `+${v}` : '<span class="z">0</span>';
            const rows = lvs.map((l, k) => {
                const a = t.coverage[l][0], b = t.coverage[l][n - 1], d = Math.round((b - a) * 10) / 10;
                return `<tr><td><span style="color:${LCOL[k]}">${l}</span></td><td>${f(C[l].added)}</td><td>${f(C[l].started)}</td><td>${f(C[l].mastered)}</td><td>${f(C[l].known)}</td><td>${a}% → <b>${b}%</b> ${d ? `<span class="vc-d ${d > 0 ? 'up' : 'down'}" style="display:inline">${d > 0 ? '+' : ''}${d}</span>` : ''}</td></tr>`;
            }).join('');
            $('vtBody').className = '';
            $('vtBody').innerHTML = `
                <h4>各級覆蓋度（已掌握＋學習中佔標準表的比例）</h4>
                <div class="vt-chart" id="vtChart"><svg viewBox="0 0 ${W} ${H}">${g}${lines}<line id="vtCur" y1="${T}" y2="${T + ih}" stroke="currentColor" stroke-opacity="0.4" style="display:none"/><rect x="${L}" y="${T}" width="${iw}" height="${ih}" fill="transparent" id="vtHit"/></svg><div class="vt-tip" id="vtTip"></div></div>
                <div class="vt-legend">${lvs.map((l, k) => `<span><i style="background:${LCOL[k]}"></i>${l}</span>`).join('')}</div>
                <h4>這段期間（${md(t.dates[0])}–${md(t.dates[n - 1])}）各級的變化</h4>
                <table class="vt-tbl"><tr><th>級數</th><th title="新加進單字卡">補充</th><th title="從沒學變成學習中以上">開始學</th><th title="進到已掌握（間隔 21 天以上或斬掉）">進到已掌握</th><th title="斬掉、早就會">斬掉</th><th>覆蓋度</th></tr>${rows}</table>
                <h4>每天練習量（作答 ${sum.r} 次，第一次學 ${sum.n} 個字）</h4>
                <svg viewBox="0 0 ${W} ${PH}" style="width:100%;height:auto;display:block">${bars}<line x1="${L}" x2="${W - R}" y1="${PH - 4}" y2="${PH - 4}" stroke="currentColor" stroke-opacity="0.2"/><text x="${L - 6}" y="16" font-size="11" text-anchor="end" fill="currentColor" opacity="0.6">${pm}</text></svg>
                <p class="muted" style="margin:6px 0 0;font-size:0.75rem">淺色＝當天作答次數（同一輪再出不算），深色＝當天第一次學的字。過去的狀態是照作答紀錄和評分規則回推的${t.first_log ? `，最早的作答紀錄是 ${md(t.first_log.slice(0, 10))}，在那之前只看得到什麼時候加進單字卡` : '，目前還沒有作答紀錄'}；在單字管理重設、解封這類沒有紀錄的動作會有一點誤差。</p>`;
            const hit = $('vtHit'), cur = $('vtCur'), tip = $('vtTip'), box = $('vtChart');
            const move = e => {
                const r = hit.getBoundingClientRect(), x = (e.touches ? e.touches[0].clientX : e.clientX) - r.left;
                const i = Math.max(0, Math.min(n - 1, Math.round(x / r.width * (n - 1))));
                cur.setAttribute('x1', X(i)); cur.setAttribute('x2', X(i)); cur.style.display = '';
                tip.innerHTML = `<b>${t.dates[i]}</b><br>` + lvs.map((l, k) => `<span style="color:${LCOL[k]}">${l}</span> ${t.coverage[l][i]}%`).join('<br>') + `<br><span class="muted">作答 ${t.practice[i].reviews}・新學 ${t.practice[i].new}</span>`;
                tip.style.display = 'block';
                const bx = box.getBoundingClientRect(), px = r.left - bx.left + x;
                tip.style.left = (px > bx.width / 2 ? px - tip.offsetWidth - 10 : px + 10) + 'px';
            };
            hit.addEventListener('mousemove', move); hit.addEventListener('touchmove', move, { passive: true });
            hit.addEventListener('mouseleave', () => { cur.style.display = 'none'; tip.style.display = 'none'; });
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

    <!-- 3. 各模式 -->
    <div class="card">
        <h2>各模式 <small>聽解看答對題數，其他看掌握的句子（共 <?= (int)$a['totalSentences'] ?> 句）</small></h2>
        <div class="tiles">
            <?php $lsT = $a['listening']; ?>
            <div class="tile">
                <div class="t-name">聽解</div>
                <div class="t-num"><?= (int)$lsT['correct'] ?><small> / 答 <?= (int)$lsT['total'] ?> 題</small></div>
                <div class="t-bar"><div style="width: <?= $pct($lsT['correct'], $lsT['total']) ?>%"></div></div>
            </div>
            <?php foreach ($showModes as $m => $name): $c = $a['modeCards'][$m]; ?>
                <div class="tile">
                    <div class="t-name"><?= $name ?></div>
                    <div class="t-num"><?= (int)$c['mature'] ?><small> / 學過 <?= (int)$c['learned'] ?></small></div>
                    <div class="t-bar"><div style="width: <?= $pct($c['mature'], $c['learned']) ?>%"></div></div>
                </div>
            <?php endforeach; ?>
            <?php $fsT = $a['fsi']; ?>
            <div class="tile" title="最近 60 天 FSI 連續變換，說得順的提示數">
                <div class="t-name">FSI 連續變換</div>
                <div class="t-num"><?= (int)$fsT['smooth'] ?><small> / 練 <?= (int)$fsT['total'] ?> 個提示</small></div>
                <div class="t-bar"><div style="width: <?= $pct($fsT['smooth'], $fsT['total']) ?>%"></div></div>
            </div>
        </div>
    </div>

    <!-- 4. 弱點 -->
    <div class="card">
        <h2>最近 30 天卡在哪 <small><?= (int)$a['recent']['total'] ?> 次評分</small></h2>
        <?php if (!$a['hasLogs']): ?>
            <div class="empty">還沒有作答紀錄表。</div>
        <?php elseif (!$a['recent']['reasons'] && !$a['recent']['words']): ?>
            <div class="empty">最近 30 天沒有按「困難／勉強」時選的原因。</div>
        <?php else: ?>
            <div class="two">
                <div>
                    <?php $maxR = max(array_map('array_sum', $a['recent']['reasons']) ?: [1]);
                    foreach ($a['recent']['reasons'] as $r => $ms): $n = array_sum($ms); arsort($ms); ?>
                        <div class="hbar" title="<?= $h(implode('、', array_map(fn($m, $c) => ($modeNames[$m] ?? $m) . " {$c}", array_keys($ms), $ms))) ?>">
                            <span><?= $h(AN_REASONS[$r] ?? $r) ?></span>
                            <div class="track"><div style="width: <?= $n / $maxR * 100 ?>%"></div></div>
                            <span class="num"><?= $n ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div>
                    <div class="muted" style="font-size: 0.8rem; margin-bottom: 8px;">常卡的單字</div>
                    <?php if ($a['recent']['words']): ?>
                        <div class="chips"><?php foreach ($a['recent']['words'] as $w => $c): ?><span class="chip"><?= $h($w) ?><b><?= $c ?></b></span><?php endforeach; ?></div>
                    <?php else: ?><div class="empty">還沒有標記過單字。</div><?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($lsWords): ?>
    <div class="card" id="lsWords">
        <h2>不熟的單字 <small>聽解看解答時點選的字、一段話口說存下的字，可以補例句練；會了就按「會了」拿掉</small></h2>
        <?php foreach ($lsWords as $w): ?>
            <div class="weak-item">
                <div class="wi-main">
                    <div class="wi-title"><?= $h($w['word']) ?></div>
                    <div class="wi-sub"><?= $h($w['context']) ?><?= $w['context_tw'] ? '（' . $h($w['context_tw']) . '）' : '' ?></div>
                </div>
                <form class="fill-form" method="post" action="dashboard.php" onsubmit="return fillWord(this)">
                    <input type="hidden" name="word" value="<?= $h($w['word']) ?>">
                    <input type="hidden" name="meaning" value="<?= $h($w['item_id'] === null && strpos((string)$w['context'], '一段話口說') === 0 ? (string)$w['context_tw'] : '在聽解這句裡出現：' . $w['context'] . ($w['context_tw'] ? '（' . $w['context_tw'] . '）' : '')) ?>">
                    <select name="return_lesson">
                        <?php foreach ($lessonRows as $lr): ?><option value="<?= $lr['id'] ?>"><?= $h(($lr['book'] ? $lr['book'] . '・' : '') . $lr['title']) ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn" type="submit">補 6 句</button>
                    <button class="btn ls-done" type="button" data-w="<?= $h($w['word']) ?>">會了</button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($a['vocab'])): ?>
    <div class="card">
        <h2>比較弱的單字 <small>自己標不熟的次數，以及含這個字的句子困難或勉強的比例</small></h2>
        <?php if (!$a['vocab']['weak']): ?><div class="empty">最近 30 天沒有特別弱的課本單字。按「困難／勉強」時在卡在哪點選不熟的單字，這裡就會累積。</div><?php endif; ?>
        <?php foreach ($a['vocab']['weak'] as $w): ?>
            <div class="weak-item">
                <div class="wi-main">
                    <div class="wi-title"><?= $h($w['word']) ?><?php if ($w['reading'] && $w['reading'] !== $w['word']): ?> <span class="muted" style="font-weight: 400;"><?= $h($w['reading']) ?></span><?php endif; ?><?php if ($w['n']): ?><span class="rate"><?= $pct($w['hard'], $w['n']) ?>%</span><?php endif; ?></div>
                    <div class="wi-sub"><?= $h(implode('・', array_filter([$w['meaning'], $w['title'], $w['marks'] ? "標不熟 {$w['marks']} 次" : '', $w['n'] ? "含這個字的句子 {$w['n']} 次中 {$w['hard']} 次困難或勉強" : '', "{$w['sentences']} 句練習句"]))) ?></div>
                </div>
                <form class="fill-form" method="post" action="dashboard.php" onsubmit="return fillWord(this)">
                    <input type="hidden" name="word" value="<?= $h($w['word']) ?>">
                    <input type="hidden" name="meaning" value="<?= $h($w['meaning']) ?>">
                    <select name="return_lesson">
                        <?php foreach ($lessonRows as $lr): ?><option value="<?= $lr['id'] ?>" <?= (int)$lr['id'] === $w['lesson'] ? 'selected' : '' ?>><?= $h(($lr['book'] ? $lr['book'] . '・' : '') . $lr['title']) ?></option><?php endforeach; ?>
                    </select>
                    <button class="btn" type="submit">補 6 句</button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="two">
        <div class="card">
            <h2>比較難的課 <small>困難或勉強的比例</small></h2>
            <?php if (!$a['recent']['lessons']): ?><div class="empty">最近 30 天沒有特別難的課。</div><?php endif; ?>
            <?php foreach ($a['recent']['lessons'] as $l): ?>
                <div class="weak-item">
                    <div class="wi-main">
                        <div class="wi-title"><?= $h($l['title']) ?><span class="rate"><?= $pct($l['hard'], $l['n']) ?>%</span></div>
                        <div class="wi-sub"><?= $l['n'] ?> 次中 <?= $l['hard'] ?> 次困難或勉強，最常卡在<?= $h($modeNames[$l['mode']] ?? $l['mode']) ?></div>
                    </div>
                    <?php if ($l['lesson']): ?><a class="btn" href="review.php?lesson_id=<?= $l['lesson'] ?>&mode=<?= $h($l['mode']) ?>">複習這課</a><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="card">
            <h2>比較難的句型</h2>
            <?php if (!$a['recent']['patterns']): ?><div class="empty">最近 30 天沒有特別難的句型。</div><?php endif; ?>
            <?php foreach ($a['recent']['patterns'] as $p): ?>
                <div class="weak-item">
                    <div class="wi-main">
                        <div class="wi-title"><?= $h($p['pattern']) ?><?php if ($p['level']): ?><span class="lvtag"><?= $h($p['level']) ?></span><?php endif; ?><span class="rate"><?= $pct($p['hard'], $p['n']) ?>%</span></div>
                        <div class="wi-sub"><?= $h($p['title']) ?>・<?= $p['sentences'] ?> 句練習句・<?= $p['n'] ?> 次中 <?= $p['hard'] ?> 次困難或勉強</div>
                    </div>
                    <form class="fill-form" method="post" action="dashboard.php" onsubmit="return fillPattern(this)">
                        <input type="hidden" name="pattern" value="<?= $h($p['pattern']) ?>">
                        <input type="hidden" name="meaning" value="<?= $h($p['meaning']) ?>">
                        <select name="return_lesson">
                            <?php foreach ($lessonRows as $lr): ?><option value="<?= $lr['id'] ?>" <?= (int)$lr['id'] === $p['lesson'] ? 'selected' : '' ?>><?= $h(($lr['book'] ? $lr['book'] . '・' : '') . $lr['title']) ?></option><?php endforeach; ?>
                        </select>
                        <button class="btn" type="submit">補 6 句</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($a['drill']): ?>
    <div class="card">
        <h2>主題特訓正確率 <small>最近 60 天</small></h2>
        <?php $drillShown = 0; $drillGood = [];
        foreach ($a['drill'] as $t => $d):
            if ($drillShown >= 4 || ($d['rate'] >= 0.95 && $drillShown > 0)) { $drillGood[] = AN_DRILL_TOPICS[$t] ?? $t; continue; }
            $drillShown++; ?>
            <div class="weak-item">
                <div class="wi-main">
                    <div class="hbar" style="grid-template-columns: 130px 1fr 44px; margin: 0;">
                        <span><?= $h(AN_DRILL_TOPICS[$t] ?? $t) ?></span>
                        <div class="track"><div style="width: <?= round($d['rate'] * 100) ?>%; background: #338ced;"></div></div>
                        <span class="num"><?= round($d['rate'] * 100) ?>%</span>
                    </div>
                    <?php if ($d['misses']): ?><div class="wi-sub">常錯：<?= $h(implode('、', array_map(fn($x) => "{$x['prompt']}（答案：{$x['answer']}）", $d['misses']))) ?></div><?php endif; ?>
                </div>
                <a class="btn" href="drill.php">去特訓</a>
            </div>
        <?php endforeach; ?>
        <?php if ($drillGood): ?><div class="wi-sub" style="padding-top: 8px; border-top: 1px solid var(--border-color);">其他主題正確率更高：<?= $h(implode('、', $drillGood)) ?></div><?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 5. AI 診斷 -->
    <div class="card" id="diagCard">
        <h2>AI 診斷與一週計畫 <button class="btn btn-primary" id="diagBtn">請 AI 診斷</button></h2>
        <div id="diag"><div class="empty">AI 會看上面所有數據，找出最該先處理的弱點，排出接下來 7 天的練習。</div></div>
    </div>
</div>

<script>
const USER = <?= (int)CURRENT_USER_ID ?>, LANG = <?= json_encode(CURRENT_LANG) ?>;
const diagKey = `anDiag:${USER}:${LANG}`;
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
async function post(data) {
    const fd = new FormData();
    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    const r = await fetch('analysis.php', { method: 'POST', body: fd });
    const j = await r.json();
    if (!j.success) throw new Error(j.error || '失敗');
    return j;
}

// AI 標級數：一次 60 個，標到沒有為止
document.querySelectorAll('.tag-btn').forEach(tagBtn => tagBtn.addEventListener('click', async () => {
    const kind = tagBtn.dataset.kind, what = kind === 'vocab' ? '單字' : '句型';
    const retag = tagBtn.dataset.retag === '1', label = tagBtn.textContent;
    if (retag && !confirm(`要清掉所有${what}的級數，讓 AI 全部重新標嗎？自己手動改過的級數也會被覆蓋。`)) return;
    tagBtn.disabled = true;
    try {
        let left = Infinity, rounds = 0, stuck = 0;
        while (left > 0 && rounds < 40) {
            tagBtn.textContent = 'AI 標記中…';
            const j = await post({ action: 'tag_levels', kind, retag: retag && rounds === 0 ? 1 : 0 });
            left = j.left; rounds++;
            const n = document.querySelector(`[data-left="${kind}"]`);
            if (n) n.textContent = left;
            if (!j.tagged) { if (++stuck >= 2) break; } else stuck = 0;
        }
        location.reload();
    } catch (e) { alert(e.message); tagBtn.disabled = false; tagBtn.textContent = label; }
}));

// 手動改級數
document.querySelectorAll('.lv-pick').forEach(sel => sel.addEventListener('change', async () => {
    try { await post({ action: 'set_level', kind: sel.dataset.kind || 'grammar', id: sel.dataset.id, level: sel.value }); sel.style.outline = '1px solid var(--success-color)'; }
    catch (e) { alert(e.message); }
}));

// 聽解不懂的單字：會了就拿掉
document.querySelectorAll('.ls-done').forEach(b => b.addEventListener('click', async () => {
    b.disabled = true;
    const fd = new FormData(); fd.append('action', 'word'); fd.append('op', 'remove'); fd.append('word', b.dataset.w);
    try {
        const j = await (await fetch('listen.php', { method: 'POST', body: fd })).json();
        if (!j.success) throw new Error(j.error || '失敗');
        b.closest('.weak-item').remove();
        if (!document.querySelector('#lsWords .weak-item')) document.getElementById('lsWords').remove();
    } catch (e) { b.disabled = false; alert(e.message); }
}));

// 補練習句：帶句型去內容解析台生成，存入後回到這裡
function fillPattern(form) {
    const add = (n, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; form.appendChild(i); };
    add('action', 'textbook_combo');
    add('lesson_context', form.return_lesson.selectedOptions[0].text);
    add('return_to', 'analysis');
    add('plan_pattern[]', form.pattern.value);
    add('plan_count[]', 6);
    add('custom_prompt', '目的：這個句型最近常答錯，需要更多練習。句子要短、日常、好跟讀，用不同的情境和動詞。' + (form.meaning.value ? '\n句型意思：' + form.meaning.value : ''));
    return true;
}

function fillWord(form) {
    const add = (n, v) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; form.appendChild(i); };
    add('action', 'textbook_combo');
    add('lesson_context', form.return_lesson.selectedOptions[0].text);
    add('return_to', 'analysis');
    add('generate_count', 6);
    add('vocab_words[]', form.word.value);
    add('custom_prompt', '目的：「' + form.word.value + '」這個單字最近常卡住，需要更多練習。每一句都要用到這個字（可以變化），句子要短、日常、好跟讀，情境和句型都不一樣。' + (form.meaning.value ? (form.meaning.value.startsWith('在聽解') ? '\n' : '\n意思：') + form.meaning.value : ''));
    return true;
}

// AI 診斷
function renderDiag(r) {
    if (!r) return;
    document.getElementById('diag').innerHTML =
        `<div class="d-summary">${esc(r.summary)}</div>` +
        (r.points || []).map(p => `<div class="d-point"><b>${esc(p.title)}</b><div class="why">${esc(p.why)}</div><div class="act">做法：${esc(p.action)}</div></div>`).join('') +
        ((r.week_plan || []).length ? `<div style="margin-top: 12px; font-weight: 600; font-size: 0.9rem;">接下來 7 天</div><ol>${r.week_plan.map(x => `<li>${esc(x)}</li>`).join('')}</ol>` : '') +
        `<div class="d-at">${esc(r.at)} 診斷・數據變了可以再按一次</div>`;
    document.getElementById('diagBtn').textContent = '重新診斷';
}
try { renderDiag(JSON.parse(localStorage.getItem(diagKey) || 'null')); } catch (e) {}
document.getElementById('diagBtn').addEventListener('click', async e => {
    const b = e.currentTarget; b.disabled = true; b.textContent = 'AI 分析中…';
    try {
        const j = await post({ action: 'diagnose' });
        try { localStorage.setItem(diagKey, JSON.stringify(j.report)); } catch (_) {}
        renderDiag(j.report);
    } catch (err) { alert(err.message); b.textContent = '請 AI 診斷'; }
    b.disabled = false;
});
</script>
</body>
</html>
