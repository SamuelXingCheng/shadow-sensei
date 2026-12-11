<?php
// vocab_manager.php
// 單字管理：管理刷單字用的「我的單字卡」（vocab_cards）。
// 可以依範圍、來源、狀態篩選和搜尋；看每個字的排程和作答紀錄；改讀音、意思，清掉例句重造；
// 斬掉（封存）／還原（解封），可以勾選好幾個一起做；依級數（JLPT／CEFR）篩選；重設進度；自己加字；把內容解析台的舊單字表匯入。
// 舊的「內容解析台單字表」（vocabulary）移到 vocab_legacy.php。
require_once 'db.php';
require_once 'vocab_lib.php';
require_once 'vocab_ref_lib.php';

$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$ready = vlReady($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$ready) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-07_add_vocab_cards.sql。');
        $action = $_POST['action'] ?? '';
        $id = (int)($_POST['id'] ?? 0);
        $card = null;
        if ($id) {
            $st = $pdo->prepare("SELECT * FROM vocab_cards WHERE id = ? AND user_id = ? AND target_lang = ?");
            $st->execute([$id, $uid, $lang]);
            $card = $st->fetch(PDO::FETCH_ASSOC);
            if (!$card) throw new Exception('找不到這張單字卡');
        }
        $out = ['success' => true];
        if ($action === 'bulk') {
            // 勾選的字一起斬掉（封存）或還原（解封）
            $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? '')))))), 0, 500);
            if (!$ids) throw new Exception('沒有勾選單字');
            $in = implode(',', array_fill(0, count($ids), '?'));
            if (($_POST['op'] ?? '') === 'known') {
                $st = $pdo->prepare("UPDATE vocab_cards SET next_review_time = ?, interval_days = 36500, introduced_at = COALESCE(introduced_at, NOW()) WHERE user_id = ? AND target_lang = ? AND NOT (next_review_time <=> ?) AND id IN ($in)");
                $st->execute(array_merge([VL_KNOWN_AT, $uid, $lang, VL_KNOWN_AT], $ids));
                $out['n'] = $st->rowCount();
            } else {
                $n = 0;
                foreach ($ids as $cid) if (vlUnknow($pdo, $uid, $cid)) $n++;
                $out['n'] = $n;
            }
        } elseif ($action === 'logs') {
            $st = $pdo->prepare("SELECT score, stage, is_relearn, created_at FROM vocab_logs WHERE card_id = ? AND user_id = ? ORDER BY id DESC LIMIT 50");
            $st->execute([$id, $uid]);
            $out['logs'] = $st->fetchAll(PDO::FETCH_ASSOC);
            $ext = (!vlIsPhrase($card['word']) && vlExtReady($pdo)) ? vlExtAnnotate($pdo, $uid, $lang, vlExtGet($pdo, $lang, [$card])) : [];
            $out['ext'] = $ext[$id] ?? null;
            $out['ext_on'] = vlExtReady($pdo) && !vlIsPhrase($card['word']);
            $out['card'] = ['ex_html' => (string)$card['ex_html'], 'ex_plain' => (string)$card['ex_plain'], 'ex_tw' => (string)$card['ex_tw'], 'ease' => round((float)$card['ease_factor'], 2), 'reps' => (int)$card['repetitions']];
        } elseif ($action === 'save') {
            $reading = trim((string)($_POST['reading'] ?? ''));
            $meaning = trim((string)($_POST['meaning'] ?? ''));
            $pdo->prepare("UPDATE vocab_cards SET reading = ?, meaning = ? WHERE id = ?")
                ->execute([$reading !== '' ? mb_substr($reading, 0, 100) : null, $meaning !== '' ? mb_substr($meaning, 0, 255) : null, $id]);
        } elseif ($action === 'clear_ex') {
            // 例句不對：清掉，下次刷到會重新找或請 AI 照意思造
            $pdo->prepare("UPDATE vocab_cards SET ex_plain = NULL, ex_html = NULL, ex_tw = NULL, ex_source = NULL WHERE id = ?")->execute([$id]);
        } elseif ($action === 'known') {
            $pdo->prepare("UPDATE vocab_cards SET next_review_time = ?, interval_days = 36500, introduced_at = COALESCE(introduced_at, NOW()) WHERE id = ?")->execute([VL_KNOWN_AT, $id]);
        } elseif ($action === 'unknow') {
            vlUnknow($pdo, $uid, $id);
        } elseif ($action === 'reset') {
            // 重設進度：當成還沒學過的新字（作答紀錄留著）
            $pdo->prepare("UPDATE vocab_cards SET next_review_time = NULL, interval_days = 0, repetitions = 0, ease_factor = 2.5, lapses = 0, introduced_at = NULL WHERE id = ?")->execute([$id]);
        } elseif ($action === 'delete') {
            // 只有自己加的、延伸加的可以刪；其他來源的刪了下次整理又會出現，要不想練請用斬掉
            if (!in_array($card['source'], ['manual', 'extend', 'ref'], true)) throw new Exception('這個字是從課本或練習來的，刪掉下次又會出現；不想再練請按「斬掉」。');
            $pdo->prepare("DELETE FROM vocab_cards WHERE id = ?")->execute([$id]);
        } elseif ($action === 'ext') {
            $items = vlExtFetch($pdo, $config, $uid, $lang, [$id]);
            if (empty($items[$id])) throw new Exception('AI 沒有回延伸單字，請再試一次。');
            $out['ext'] = $items[$id];
        } elseif ($action === 'add' || $action === 'ext_add') {
            // 已經有同一個字（含不同寫法：ます形／辭書形、只寫假名）就不重複加
            $word = trim((string)($_POST['word'] ?? ''));
            $r = vlAddCard($pdo, $uid, $lang, $word, (string)($_POST['reading'] ?? ''), (string)($_POST['meaning'] ?? ''), $action === 'add' ? 'manual' : 'extend');
            if ($action === 'add' && $r['dup']) throw new Exception($r['dup'] === $word ? "「{$word}」已經在單字卡裡了。" : "單字卡裡已經有「{$r['dup']}」，跟「{$word}」是同一個字，不重複加。");
            $out += ['id' => $r['id'], 'dup' => $r['dup'], 'status' => $r['status']];
        } elseif ($action === 'import_legacy') {
            // 內容解析台的舊單字表 → 單字卡（已經有的不動）
            if (!vlTableExists($pdo, 'vocabulary')) throw new Exception('沒有舊單字表');
            // 一個一個加，已經有同一個字（含不同寫法）的跳過
            $st = $pdo->prepare("SELECT word, reading, meaning FROM vocabulary WHERE target_lang = ? AND TRIM(word) <> '' ORDER BY id");
            $st->execute([$lang]);
            $added = 0; $skipped = 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $r = vlAddCard($pdo, $uid, $lang, $v['word'], (string)$v['reading'], (string)$v['meaning'], 'manual');
                if ($r['dup']) $skipped++; else $added++;
            }
            $out['added'] = $added; $out['skipped'] = $skipped;
        } else {
            throw new Exception('不知道要做什麼');
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ===== 篩選 =====
$scope = (string)($_GET['scope'] ?? 'all');
if (!$ready || !vlScopeOk($pdo, $uid, $lang, $scope)) $scope = 'all';
$src = (string)($_GET['src'] ?? '');
if ($src !== '' && !isset(VL_SOURCES[$src])) $src = '';
const VM_STATUS = ['' => '全部狀態', 'new' => '還沒學', 'due' => '到期', 'learning' => '學習中', 'mastered' => '已掌握', 'weak' => '不熟', 'known' => '已斬'];
$status = (string)($_GET['st'] ?? '');
if (!isset(VM_STATUS[$status])) $status = '';
const VM_SORT = ['recent' => '最近練的', 'next' => '下次複習', 'lapses' => '忘記最多', 'course' => '課本順序'];
$sort = (string)($_GET['sort'] ?? 'recent');
if (!isset(VM_SORT[$sort])) $sort = 'recent';
$lvAll = VR_LEVELS[$lang] ?? [];
$lv = (string)($_GET['lv'] ?? '');
if ($lv !== '' && $lv !== 'none' && !in_array($lv, $lvAll, true)) $lv = '';
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 100;

$rows = []; $total = 0; $stats = []; $lessons = []; $domains = []; $legacyCount = 0; $levels = []; $lvCount = [];
if ($ready) {
    [$where, $params] = vlScopeWhere($uid, $lang, $scope);
    $join = "LEFT JOIN lesson_vocab v ON v.id = c.lesson_vocab_id";
    $known = "(c.next_review_time <=> '" . VL_KNOWN_AT . "')";
    $md = VL_MASTERED_DAYS;
    // 上面的數字：只看範圍，不看來源、狀態、搜尋
    $st = $pdo->prepare("SELECT COUNT(*) total, SUM(c.next_review_time IS NULL) fresh, SUM(c.next_review_time IS NOT NULL AND c.next_review_time <= NOW()) due,
        SUM(c.next_review_time IS NOT NULL AND NOT $known AND c.interval_days < $md) learning, SUM(c.next_review_time IS NOT NULL AND NOT $known AND c.interval_days >= $md) mastered,
        SUM(" . VL_WEAK_SQL . ") weak, SUM($known) known FROM vocab_cards c $join WHERE $where");
    $st->execute($params);
    $stats = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);

    // 級數（標準單字表或課本標的）：每一級幾個字（只看範圍）
    $levels = vrCardLevels($pdo, $uid, $lang);
    $st = $pdo->prepare("SELECT c.id FROM vocab_cards c $join WHERE $where");
    $st->execute($params);
    $lvCount = array_fill_keys(array_merge($lvAll, ['none']), 0);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) $lvCount[$levels[(int)$cid] ?? 'none']++;
    if ($lv !== '') {
        $ids = array_keys(array_filter($levels, fn($x) => $x === $lv));
        if ($lv === 'none') $where .= $levels ? " AND c.id NOT IN (" . implode(',', array_map('intval', array_keys($levels))) . ")" : '';
        else $where .= $ids ? " AND c.id IN (" . implode(',', array_map('intval', $ids)) . ")" : " AND 0";
    }

    if ($src !== '') { $where .= " AND c.source = ?"; $params[] = $src; }
    $where .= [
        '' => '', 'new' => " AND c.next_review_time IS NULL", 'due' => " AND c.next_review_time IS NOT NULL AND c.next_review_time <= NOW()",
        'learning' => " AND c.next_review_time IS NOT NULL AND NOT $known AND c.interval_days < $md",
        'mastered' => " AND c.next_review_time IS NOT NULL AND NOT $known AND c.interval_days >= $md",
        'weak' => " AND " . VL_WEAK_SQL, 'known' => " AND $known",
    ][$status];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where .= " AND (c.word LIKE ? OR c.reading LIKE ? OR c.meaning LIKE ?)";
        array_push($params, $like, $like, $like);
    }
    $order = [
        'recent' => "c.last_reviewed_at IS NULL, c.last_reviewed_at DESC, c.id DESC",
        'next' => "c.next_review_time IS NULL, c.next_review_time ASC, c.id",
        'lapses' => "(c.lapses * 2 + c.weak_count) DESC, c.ease_factor ASC, c.id",
        'course' => "v.lesson_id IS NULL, v.lesson_id, v.sort_order, c.id",
    ][$sort];
    $st = $pdo->prepare("SELECT COUNT(*) FROM vocab_cards c $join WHERE $where");
    $st->execute($params);
    $total = (int)$st->fetchColumn();
    $page = min($page, max(1, (int)ceil($total / $per)));
    $st = $pdo->prepare("SELECT c.id, c.word, c.reading, c.meaning, c.source, c.weak_count, c.lapses, c.interval_days, c.next_review_time, c.last_reviewed_at, c.ex_plain,
            v.lesson_id, (SELECT COUNT(*) FROM vocab_logs g WHERE g.card_id = c.id AND g.is_relearn = 0) AS n_logs
        FROM vocab_cards c $join WHERE $where ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    try {
        $st = $pdo->prepare("SELECT l.id, l.title, COALESCE(t.title, '') AS book FROM lessons l JOIN lesson_vocab v ON v.lesson_id = l.id
            LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? GROUP BY l.id, l.title, t.id, t.title ORDER BY t.id, l.id");
        $st->execute([$lang]);
        $lessons = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $lessons = []; }
    $domains = vlDomains($pdo, $uid, $lang);
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM vocabulary x WHERE x.target_lang = ? AND TRIM(x.word) <> '' AND NOT EXISTS (SELECT 1 FROM vocab_cards c WHERE c.user_id = ? AND c.target_lang = x.target_lang AND c.word = LEFT(TRIM(x.word), 100))");
        $st->execute([$lang, $uid]);
        $legacyCount = (int)$st->fetchColumn();
    } catch (PDOException $e) { $legacyCount = 0; }
}
$qs = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['scope' => $scope, 'src' => $src, 'st' => $status, 'lv' => $lv, 'sort' => $sort, 'q' => $q], $over), fn($v) => $v !== '' && $v !== null && $v !== 'all'));
$statusText = function ($r) use ($h) {
    if ($r['next_review_time'] === null) return '<span class="s-new">還沒學</span>';
    if ($r['next_review_time'] === VL_KNOWN_AT) return '<span class="s-known">已斬</span>';
    $t = strtotime($r['next_review_time']);
    if ($t <= time()) return '<span class="s-due">到期</span>';
    $days = (int)round((strtotime(date('Y-m-d', $t)) - strtotime(date('Y-m-d'))) / 86400);
    return $h(date('n/j', $t)) . '<span class="muted">（' . ($days <= 1 ? '明天' : $days . ' 天後') . '）</span>';
};
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>單字管理 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <link rel="stylesheet" href="vocab_ext.css?v=<?= @filemtime(__DIR__ . '/vocab_ext.css') ?>">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 1100px; margin: 0 auto; padding: 20px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.3rem; margin: 0 0 4px; }
        .muted { color: var(--text-muted); font-size: 0.85rem; }
        .panel { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 14px 16px; margin-bottom: 14px; }
        .stats { display: flex; flex-wrap: wrap; gap: 8px; }
        .stat { flex: 1 1 100px; text-decoration: none; color: var(--text-main); background: var(--light-bg-1); border: 1px solid var(--border-color); border-radius: 6px; padding: 8px 10px; }
        .stat b { display: block; font-size: 1.3rem; }
        .stat span { font-size: 0.78rem; color: var(--text-muted); }
        .stat.on { border-color: var(--primary-color); }
        .filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        select, input[type=text] { padding: 7px 9px; border-radius: 6px; font-size: 0.85rem; font-family: inherit; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); max-width: 100%; box-sizing: border-box; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 12px; font-size: 0.85rem; cursor: pointer; font-family: inherit; white-space: nowrap; text-decoration: none; }
        .btn:hover { border-color: var(--primary-color); }
        .btn.primary { background: var(--primary-color); border-color: var(--primary-color); color: #fff; font-weight: 600; }
        .btn.danger { color: var(--danger-color); }
        .btn.sm { padding: 3px 9px; font-size: 0.78rem; }
        .add { display: grid; grid-template-columns: 2fr 2fr 3fr auto; gap: 8px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
        th { text-align: left; font-size: 0.78rem; color: var(--text-muted); font-weight: 600; padding: 6px 8px; border-bottom: 1px solid var(--border-color); }
        td { padding: 8px; border-bottom: 1px solid var(--border-color); vertical-align: top; }
        tr.row { cursor: pointer; }
        tr.row:hover td { background: var(--light-bg-1); }
        .w { font-weight: 700; font-size: 1rem; }
        .r { color: var(--primary-color); font-size: 0.8rem; }
        .tag { display: inline-block; border: 1px solid var(--border-color); border-radius: 999px; padding: 0 7px; font-size: 0.72rem; color: var(--text-muted); white-space: nowrap; }
        .tag.weak { border-color: #ff8f73; color: #ff8f73; }
        .s-new { color: var(--text-muted); } .s-due { color: #ffab00; font-weight: 600; } .s-known { color: #36b37e; }
        .num { text-align: right; white-space: nowrap; }
        .lvbar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .lvc { text-decoration: none; color: var(--text-main); border: 1px solid var(--border-color); background: var(--light-bg-1); border-radius: 999px; padding: 4px 12px; font-size: 0.85rem; }
        .lvc b { margin-left: 4px; }
        .lvc.on { border-color: var(--primary-color); color: var(--primary-color); }
        .tag.lv { border-color: var(--primary-color); color: var(--primary-color); font-weight: 600; vertical-align: middle; }
        .bulk { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 4px 8px 8px; }
        .ck { width: 22px; cursor: default; }
        .ck input { width: 16px; height: 16px; cursor: pointer; }
        tr.detail td { background: var(--light-bg-1); }
        .dgrid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .dgrid label { display: block; font-size: 0.75rem; color: var(--text-muted); margin: 6px 0 2px; }
        .dgrid input[type=text] { width: 100%; }
        .ex { font-size: 1.05rem; line-height: 2; }
        .ex rt { font-size: 0.55em; color: var(--primary-color); }
        .acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
        .logs { font-size: 0.8rem; line-height: 1.8; max-height: 220px; overflow: auto; }
        .sc1 { color: #ff5630; } .sc2 { color: #ffab00; } .sc3 { color: #36b37e; } .sc4 { color: #00b8d9; }
        .pager { display: flex; gap: 6px; justify-content: center; margin-top: 12px; flex-wrap: wrap; }
        .msg { font-size: 0.85rem; margin-top: 6px; }
        .err { color: var(--danger-color); }
        @media (max-width: 720px) {
            .add, .dgrid { grid-template-columns: 1fr; }
            .hide-m { display: none; }
        }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>單字管理</h1>
    <p class="muted" style="margin-top:0">這裡是刷單字用的單字卡：課本單字、複習時標不熟的字、聽解、一段話、錄音／文件、延伸單字和自己加的字。
        點一列可以看例句、作答紀錄，改讀音和意思，或重設。右邊「封存」＝斬掉（刷單字不再出現），「解封」還原；勾選好幾個可以一起做。內容解析台收的舊單字表在 <a href="vocab_legacy.php">解析台單字表</a>。</p>

<?php if (!$ready): ?>
    <div class="panel">請先在 phpMyAdmin 執行 <b>migrations/2026-12-07_add_vocab_cards.sql</b>。</div>
<?php else: ?>
    <div class="panel stats">
        <?php foreach (['' => ['total', '全部'], 'new' => ['fresh', '還沒學'], 'due' => ['due', '到期'], 'learning' => ['learning', '學習中'], 'mastered' => ['mastered', '已掌握'], 'weak' => ['weak', '不熟'], 'known' => ['known', '已斬']] as $k => [$f, $label]): ?>
            <a class="stat <?= $status === $k ? 'on' : '' ?>" href="<?= $h($qs(['st' => $k, 'p' => null])) ?>"><b><?= (int)($stats[$f] ?? 0) ?></b><span><?= $label ?></span></a>
        <?php endforeach; ?>
    </div>

    <div class="panel lvbar">
        <span class="muted"><?= $lang === 'en' ? 'CEFR' : 'JLPT' ?> 級數</span>
        <a class="lvc <?= $lv === '' ? 'on' : '' ?>" href="<?= $h($qs(['lv' => null, 'p' => null])) ?>">全部</a>
        <?php foreach ($lvCount as $k => $n): ?>
            <a class="lvc <?= $lv === $k ? 'on' : '' ?>" href="<?= $h($qs(['lv' => $k, 'p' => null])) ?>"><?= $k === 'none' ? '未分級' : $h($k) ?> <b><?= (int)$n ?></b></a>
        <?php endforeach; ?>
        <span class="muted" style="flex-basis:100%;font-size:0.75rem">級數照標準單字表（<?= $lang === 'en' ? 'CEFR-J／Octanove' : 'JLPT 單字表，非官方' ?>），表裡沒有的看課本單字標的級數；都沒有的算未分級（專業單字、片語等）。</span>
    </div>

    <form class="panel filters" method="get">
        <?php if ($lv !== ''): ?><input type="hidden" name="lv" value="<?= $h($lv) ?>"><?php endif; ?>
        <select name="scope" onchange="this.form.submit()">
            <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>全部範圍</option>
            <?php if ($domains): ?><optgroup label="錄音／文件的領域"><?php foreach ($domains as $d => $n): ?><option value="<?= $h('D:' . $d) ?>" <?= $scope === 'D:' . $d ? 'selected' : '' ?>><?= $h($d) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
            <?php $book = null; foreach ($lessons as $l): if ($l['book'] !== $book): if ($book !== null) echo '</optgroup>'; $book = $l['book']; ?><optgroup label="<?= $h($book !== '' ? $book : '未指定課本') ?>"><?php endif; ?>
                <option value="L<?= (int)$l['id'] ?>" <?= $scope === 'L' . $l['id'] ? 'selected' : '' ?>><?= $h($l['title']) ?></option>
            <?php endforeach; if ($book !== null) echo '</optgroup>'; ?>
        </select>
        <select name="src" onchange="this.form.submit()">
            <option value="">全部來源</option>
            <?php foreach (VL_SOURCES as $k => $label): ?><option value="<?= $k ?>" <?= $src === $k ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
        </select>
        <select name="st" onchange="this.form.submit()">
            <?php foreach (VM_STATUS as $k => $label): ?><option value="<?= $k ?>" <?= $status === $k ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
        </select>
        <select name="sort" onchange="this.form.submit()">
            <?php foreach (VM_SORT as $k => $label): ?><option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>>排序：<?= $h($label) ?></option><?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= $h($q) ?>" placeholder="搜尋單字、讀音或中文" style="flex:1;min-width:160px">
        <button class="btn" type="submit">搜尋</button>
    </form>

    <div class="panel">
        <div class="add" id="addForm">
            <input type="text" id="addWord" placeholder="單字（例如：飛行機）">
            <input type="text" id="addReading" placeholder="讀音（可空白，刷到時 AI 補）">
            <input type="text" id="addMeaning" placeholder="中文意思（可空白）">
            <button class="btn primary" id="addBtn">加進單字卡</button>
        </div>
        <div class="msg" id="addMsg"></div>
        <?php if ($legacyCount): ?><div class="msg muted">解析台單字表裡有 <?= $legacyCount ?> 個字還不在單字卡裡。<button class="btn sm" id="importBtn">全部匯入</button>（會當成「自己加的」新字，照每天新單字上限慢慢出）</div><?php endif; ?>
    </div>

    <div class="panel" style="padding:8px 8px 14px">
        <div class="bulk">
            <span class="muted">共 <?= $total ?> 個<?= $total > $per ? '，第 ' . $page . ' 頁' : '' ?></span>
            <span class="muted" id="selN"></span>
            <button class="btn sm" data-bulk="known" disabled>斬掉（封存）勾選的</button>
            <button class="btn sm" data-bulk="unknow" disabled>還原（解封）勾選的</button>
        </div>
        <table>
            <thead><tr><th class="ck"><input type="checkbox" id="ckAll" title="全選這一頁"></th><th>單字</th><th>意思</th><th class="hide-m">來源</th><th>下次複習</th><th class="num hide-m">間隔</th><th class="num">忘記</th><th class="num hide-m">作答</th><th></th></tr></thead>
            <tbody id="tb">
            <?php foreach ($rows as $r): ?>
                <tr class="row" data-id="<?= (int)$r['id'] ?>" data-word="<?= $h($r['word']) ?>" data-reading="<?= $h($r['reading']) ?>" data-meaning="<?= $h($r['meaning']) ?>" data-source="<?= $h($r['source']) ?>" data-known="<?= $r['next_review_time'] === VL_KNOWN_AT ? 1 : 0 ?>" data-new="<?= $r['next_review_time'] === null ? 1 : 0 ?>">
                    <td class="ck"><input type="checkbox" class="ckr" value="<?= (int)$r['id'] ?>"></td>
                    <td><div class="w"><?= $h($r['word']) ?><?php if (isset($levels[(int)$r['id']])): ?> <span class="tag lv"><?= $h($levels[(int)$r['id']]) ?></span><?php endif; ?></div><?php if ($r['reading'] !== null && $r['reading'] !== '' && $r['reading'] !== $r['word']): ?><div class="r"><?= $h($r['reading']) ?></div><?php endif; ?></td>
                    <td><?= $h($r['meaning']) ?></td>
                    <td class="hide-m"><span class="tag <?= $r['source'] !== 'lesson' && in_array($r['source'], ['marked', 'listening', 'speech'], true) ? 'weak' : '' ?>"><?= $h(VL_SOURCES[$r['source']] ?? $r['source']) ?></span><?php if ((int)$r['weak_count'] > 0): ?> <span class="tag weak">標不熟 <?= (int)$r['weak_count'] ?></span><?php endif; ?></td>
                    <td><?= $statusText($r) ?></td>
                    <td class="num hide-m"><?= $r['next_review_time'] !== null && $r['next_review_time'] !== VL_KNOWN_AT ? (int)$r['interval_days'] . ' 天' : '' ?></td>
                    <td class="num"><?= (int)$r['lapses'] ?: '' ?></td>
                    <td class="num hide-m"><?= (int)$r['n_logs'] ?: '' ?></td>
                    <td class="num"><?= $r['next_review_time'] === VL_KNOWN_AT ? '<button class="btn sm" data-q="unknow">解封</button>' : '<button class="btn sm" data-q="known">封存</button>' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="9" class="muted" style="text-align:center;padding:24px">沒有符合的單字。</td></tr><?php endif; ?>
            </tbody>
        </table>
        <?php if ($total > $per): ?><div class="pager">
            <?php for ($i = 1; $i <= (int)ceil($total / $per); $i++): ?><a class="btn sm <?= $i === $page ? 'primary' : '' ?>" href="<?= $h($qs(['p' => $i])) ?>"><?= $i ?></a><?php endfor; ?>
        </div><?php endif; ?>
    </div>
<?php endif; ?>
</div>

<?php if ($ready): ?>
<script src="vocab_ext.js?v=<?= @filemtime(__DIR__ . '/vocab_ext.js') ?>"></script>
<script>
(() => {
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const SCORE = { 1: '困難', 2: '勉強', 3: '流利', 4: '太簡單' };
    const STAGE = ['只看單字', '看了例句', '看了中文'];
    async function post(data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
        const j = await (await fetch('vocab_manager.php', { method: 'POST', body: fd })).json();
        if (!j.success) throw new Error(j.error || '失敗');
        return j;
    }

    // 點一列：展開詳細（例句、作答紀錄、修改、斬掉／還原、重設、刪除）
    $('tb').addEventListener('click', async e => {
        const tr = e.target.closest('tr.row');
        if (!tr || e.target.closest('.ck')) return;
        const qb = e.target.closest('[data-q]');
        if (qb) {
            qb.disabled = true;
            try { await post({ action: qb.dataset.q, id: tr.dataset.id }); location.reload(); }
            catch (err) { qb.disabled = false; alert('失敗：' + err.message); }
            return;
        }
        const next = tr.nextElementSibling;
        if (next && next.classList.contains('detail')) { next.remove(); return; }
        document.querySelectorAll('tr.detail').forEach(d => d.remove());
        const d = document.createElement('tr');
        d.className = 'detail';
        d.innerHTML = '<td colspan="9" class="muted">讀取中…</td>';
        tr.after(d);
        const id = tr.dataset.id;
        try {
            const j = await post({ action: 'logs', id });
            const c = j.card, ds = tr.dataset;
            const logs = j.logs.length ? j.logs.map(l => `<div>${esc(l.created_at.slice(0, 16))}　<b class="sc${l.score}">${SCORE[l.score]}</b>　<span class="muted">${STAGE[l.stage] || ''}${+l.is_relearn ? '・同一輪再出' : ''}</span></div>`).join('') : '<div class="muted">還沒有作答紀錄。</div>';
            const canDel = ['manual', 'extend', 'ref'].includes(ds.source);
            d.innerHTML = `<td colspan="9"><div class="dgrid">
                <div>
                    <label>讀音</label><input type="text" id="eR" value="${esc(ds.reading)}">
                    <label>中文意思</label><input type="text" id="eM" value="${esc(ds.meaning)}">
                    <label>例句</label>
                    ${c.ex_plain ? `<div class="ex">${c.ex_html || esc(c.ex_plain)}</div><div class="muted">${esc(c.ex_tw)}</div>` : '<div class="muted">還沒有例句，刷到時會找句庫或請 AI 造。</div>'}
                    <div class="acts">
                        <button class="btn primary sm" data-a="save">儲存讀音和意思</button>
                        ${c.ex_plain ? '<button class="btn sm" data-a="clear_ex">例句不對，清掉重造</button>' : ''}
                        ${+ds.known ? '<button class="btn sm" data-a="unknow">還原（不再斬掉）</button>' : '<button class="btn sm" data-a="known">斬掉（不再出現）</button>'}
                        ${+ds.new ? '' : '<button class="btn sm" data-a="reset">重設進度</button>'}
                        ${canDel ? '<button class="btn sm danger" data-a="delete">刪除</button>' : ''}
                    </div>
                    <div class="msg" id="eMsg"></div>
                </div>
                <div><label>作答紀錄（熟悉度 ${c.ease}、連續答對 ${c.reps} 次）</label><div class="logs">${logs}</div>
                    ${j.ext_on ? '<label>延伸單字</label><div id="extBox"></div>' : ''}</div>
            </div></td>`;
            // 延伸單字：有存過的直接顯示，沒有的按一下請 AI 產生；不在單字卡裡的字可以加入（重複的不會再加）
            let ext = j.ext;
            const drawExt = (msg) => {
                const box = $('extBox'); if (!box) return;
                box.innerHTML = ext ? (VocabExt.html(ext) || '<div class="muted">這個字沒有可以延伸的。</div>')
                    : `<div class="acts" style="margin-top:0"><button class="btn sm" id="extGen">產生延伸單字</button></div>${msg ? `<div class="msg">${msg}</div>` : ''}`;
                const g = $('extGen');
                if (g) g.onclick = async () => {
                    g.disabled = true; g.textContent = '請 AI 整理中…';
                    try { ext = (await post({ action: 'ext', id })).ext; drawExt(); }
                    catch (err) { drawExt(`<span class="err">${esc(err.message)}</span>`); }
                };
                box.querySelectorAll('[data-act=xadd]').forEach(btn => btn.onclick = () => VocabExt.add(btn, ext, post, () => drawExt()));
            };
            drawExt();
            d.querySelectorAll('[data-a]').forEach(b => b.addEventListener('click', async () => {
                const a = b.dataset.a;
                if (a === 'reset' && !confirm('重設後這個字會變回還沒學過的新字（作答紀錄會留著），確定嗎？')) return;
                if (a === 'delete' && !confirm('確定刪除這張單字卡？')) return;
                b.disabled = true;
                try {
                    await post({ action: a, id, reading: $('eR').value, meaning: $('eM').value });
                    if (a === 'save') { $('eMsg').textContent = '已儲存。'; ds.reading = $('eR').value; ds.meaning = $('eM').value; b.disabled = false; }
                    else location.reload();
                } catch (err) { $('eMsg').innerHTML = `<span class="err">${esc(err.message)}</span>`; b.disabled = false; }
            }));
        } catch (err) { d.innerHTML = `<td colspan="9" class="err">${esc(err.message)}</td>`; }
    });

    // 勾選：一起斬掉（封存）或還原（解封）
    const picked = () => [...document.querySelectorAll('.ckr:checked')].map(c => c.value);
    const syncSel = () => {
        const n = picked().length;
        $('selN').textContent = n ? `已勾 ${n} 個` : '';
        document.querySelectorAll('[data-bulk]').forEach(b => b.disabled = !n);
    };
    document.addEventListener('change', e => {
        if (e.target.id === 'ckAll') document.querySelectorAll('.ckr').forEach(c => c.checked = e.target.checked);
        if (e.target.id === 'ckAll' || e.target.classList.contains('ckr')) syncSel();
    });
    document.querySelectorAll('[data-bulk]').forEach(b => b.addEventListener('click', async () => {
        const ids = picked(), op = b.dataset.bulk;
        if (!confirm(op === 'known' ? `把勾選的 ${ids.length} 個字斬掉（封存）？刷單字不會再出現，之後可以解封。` : `把勾選的 ${ids.length} 個字還原（解封）？已斬的字會回到今天的複習。`)) return;
        b.disabled = true;
        try { const j = await post({ action: 'bulk', op, ids: ids.join(',') }); alert(`${op === 'known' ? '已封存' : '已解封'} ${j.n} 個字${j.n < ids.length ? `（另外 ${ids.length - j.n} 個本來就${op === 'known' ? '封存' : '沒封存'}）` : ''}。`); location.reload(); }
        catch (err) { b.disabled = false; alert('失敗：' + err.message); }
    }));

    $('addBtn').addEventListener('click', async () => {
        const word = $('addWord').value.trim();
        if (!word) { $('addMsg').innerHTML = '<span class="err">請輸入單字。</span>'; return; }
        try {
            await post({ action: 'add', word, reading: $('addReading').value, meaning: $('addMeaning').value });
            $('addMsg').textContent = `已把「${word}」加進單字卡，刷單字時會當新字出現。`;
            $('addWord').value = $('addReading').value = $('addMeaning').value = '';
        } catch (err) { $('addMsg').innerHTML = `<span class="err">${esc(err.message)}</span>`; }
    });
    ['addWord', 'addReading', 'addMeaning'].forEach(i => $(i).addEventListener('keydown', e => { if (e.key === 'Enter') $('addBtn').click(); }));
    const imp = $('importBtn');
    if (imp) imp.addEventListener('click', async () => {
        if (!confirm('把解析台單字表的字全部加進單字卡？')) return;
        imp.disabled = true;
        try { const j = await post({ action: 'import_legacy' }); alert(`已加入 ${j.added} 個字${j.skipped ? `，${j.skipped} 個單字卡裡已經有（含不同寫法）沒有重複加` : ''}。`); location.reload(); }
        catch (err) { imp.disabled = false; alert('匯入失敗：' + err.message); }
    });
})();
</script>
<?php endif; ?>
</body>
</html>
