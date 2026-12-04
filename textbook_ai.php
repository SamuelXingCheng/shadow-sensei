<?php
// textbook_ai.php
// AI 課本：沒有紙本課本時（例如英文），讓 AI 依程度和方向排課表，每課產生單字表和句型表（標級數），
// 也可以貼自己的文章、報告抽出單字和句型加進某一課。存進 lesson_vocab / lesson_grammar，
// 之後句庫健檢、產生句子、弱點分析、FSI、輸出模式都跟一般課本一樣使用。
require_once 'db.php';
require_once 'analysis_lib.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$lang = CURRENT_LANG;
$isEn = $lang === 'en';
$langName = $isEn ? '英文' : '日文';
$levels = anLevels($lang);
const TB_TRACKS = ['日常生活與旅遊', '社交與閒聊', '校園與研究', '學術寫作與發表', '工作與職場溝通', '意見表達與討論', '新聞與社會議題'];
const TB_POS = ['名詞', '動詞', 'い形容詞', 'な形容詞', '副詞', '其他'];

function tbClean($v, $max = 0) {
    $t = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', (string)($v ?? ''));
    return $max > 0 ? mb_substr($t, 0, $max) : $t;
}
function tbNull($v, $max = 0) { $t = tbClean($v, $max); return $t === '' ? null : $t; }
function tbLevel($v, array $levels) { $v = strtoupper(tbClean($v, 5)); return in_array($v, $levels, true) ? $v : null; }

// 一課的級數：存在 lessons.description 第一行「程度：B1」
function tbLessonLevel($desc, array $levels) {
    return preg_match('/程度：\s*([A-Z][0-9])/u', (string)$desc, $m) && in_array($m[1], $levels, true) ? $m[1] : null;
}

function tbLesson(PDO $pdo, $id) {
    $st = $pdo->prepare("SELECT id, title, description, textbook_id FROM lessons WHERE id = ? AND target_lang = ?");
    $st->execute([(int)$id, CURRENT_LANG]);
    $l = $st->fetch();
    if (!$l) throw new Exception('找不到這一課。');
    return $l;
}

// 存單字和句型（同一課已有的更新內容）；回傳 [單字數, 句型數]
function tbSave(PDO $pdo, $lessonId, array $vocab, array $grammar, array $levels) {
    $vLevel = anColumnExists($pdo, 'lesson_vocab', 'level');
    $gLevel = anColumnExists($pdo, 'lesson_grammar', 'level');
    $sort = fn($t) => (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM {$t} WHERE lesson_id = " . (int)$lessonId)->fetchColumn();
    $vs = $sort('lesson_vocab'); $gs = $sort('lesson_grammar');
    $vSql = $vLevel
        ? "INSERT INTO lesson_vocab (lesson_id, word, reading, meaning, part_of_speech, verb_group, dict_form, level, sort_order) VALUES (?,?,?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE meaning = VALUES(meaning), part_of_speech = VALUES(part_of_speech), level = COALESCE(VALUES(level), level)"
        : "INSERT INTO lesson_vocab (lesson_id, word, reading, meaning, part_of_speech, verb_group, dict_form, sort_order) VALUES (?,?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE meaning = VALUES(meaning), part_of_speech = VALUES(part_of_speech)";
    $gSql = $gLevel
        ? "INSERT INTO lesson_grammar (lesson_id, pattern, meaning, connection, example_jp, example_tw, level, sort_order) VALUES (?,?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE meaning = VALUES(meaning), connection = VALUES(connection), example_jp = VALUES(example_jp), example_tw = VALUES(example_tw), level = COALESCE(VALUES(level), level)"
        : "INSERT INTO lesson_grammar (lesson_id, pattern, meaning, connection, example_jp, example_tw, sort_order) VALUES (?,?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE meaning = VALUES(meaning), connection = VALUES(connection), example_jp = VALUES(example_jp), example_tw = VALUES(example_tw)";
    $vst = $pdo->prepare($vSql); $gst = $pdo->prepare($gSql);
    $nv = 0; $ng = 0; $seen = [];
    $pdo->beginTransaction();
    foreach ($vocab as $v) {
        if (!is_array($v)) continue;
        $word = tbClean($v['word'] ?? '', 100);
        if ($word === '' || isset($seen['v' . mb_strtolower($word)])) continue;
        $seen['v' . mb_strtolower($word)] = 1;
        $pos = tbClean($v['part_of_speech'] ?? '', 30);
        $pos = $pos === '' ? null : (in_array($pos, TB_POS, true) ? $pos : '其他');
        $isVerb = $pos === '動詞' && CURRENT_LANG !== 'en';
        $g = (int)($v['verb_group'] ?? 0);
        $row = [$lessonId, $word, tbNull($v['reading'] ?? '', 100), tbNull($v['meaning'] ?? '', 255), $pos, $isVerb && in_array($g, [1, 2, 3], true) ? $g : null, $isVerb ? tbNull($v['dict_form'] ?? '', 100) : null];
        if ($vLevel) $row[] = tbLevel($v['level'] ?? '', $levels);
        $row[] = ++$vs;
        $vst->execute($row); $nv++;
    }
    foreach ($grammar as $g) {
        if (!is_array($g)) continue;
        $pat = tbClean($g['pattern'] ?? '', 150);
        if ($pat === '' || isset($seen['g' . $pat])) continue;
        $seen['g' . $pat] = 1;
        $row = [$lessonId, $pat, tbNull($g['meaning'] ?? ''), tbNull($g['connection'] ?? '', 255), tbNull($g['example_jp'] ?? ''), tbNull($g['example_tw'] ?? '')];
        if ($gLevel) $row[] = tbLevel($g['level'] ?? '', $levels);
        $row[] = ++$gs;
        $gst->execute($row); $ng++;
    }
    $pdo->commit();
    return [$nv, $ng];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(180);
    $action = $_POST['action'] ?? '';
    try {
        $ai = fn() => new AiService($config);

        if ($action === 'syllabus') {
            $from = tbLevel($_POST['from'] ?? '', $levels) ?? $levels[1];
            $to = tbLevel($_POST['to'] ?? '', $levels) ?? $levels[3];
            if (array_search($to, $levels) < array_search($from, $levels)) [$from, $to] = [$to, $from];
            $count = max(6, min(30, (int)($_POST['count'] ?? 16)));
            $tracks = array_values(array_intersect(TB_TRACKS, (array)json_decode($_POST['tracks'] ?? '[]', true)));
            if (!$tracks) throw new Exception('請至少選一個方向。');
            $res = $ai()->generateSyllabus(['from' => $from, 'to' => $to, 'count' => $count, 'tracks' => $tracks, 'notes' => tbClean($_POST['notes'] ?? '', 500)]);
            $lessons = [];
            foreach ((array)$res['lessons'] as $l) {
                if (!is_array($l) || tbClean($l['title'] ?? '') === '') continue;
                $lessons[] = ['title' => tbClean($l['title'], 100), 'level' => tbLevel($l['level'] ?? '', $levels) ?? $from, 'theme' => tbClean($l['theme'] ?? '', 200), 'goals' => tbClean($l['goals'] ?? '', 300)];
            }
            echo json_encode(['success' => true, 'book_title' => tbClean($res['book_title'] ?? '', 100) ?: "{$langName}綜合課程", 'lessons' => $lessons], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'create') {
            $title = tbClean($_POST['book_title'] ?? '', 100);
            $lessons = json_decode($_POST['lessons'] ?? '[]', true);
            if ($title === '') throw new Exception('請輸入課本名稱。');
            if (!is_array($lessons) || !$lessons) throw new Exception('課表是空的。');
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO textbooks (target_lang, title) VALUES (?, ?)")->execute([$lang, $title]);
            $bookId = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare("INSERT INTO lessons (target_lang, textbook_id, title, description) VALUES (?, ?, ?, ?)");
            $n = 0;
            foreach ($lessons as $l) {
                $t = tbClean($l['title'] ?? '', 100);
                if ($t === '') continue;
                $desc = '程度：' . (tbLevel($l['level'] ?? '', $levels) ?? '') . "\n情境：" . tbClean($l['theme'] ?? '', 200) . "\n目標：" . tbClean($l['goals'] ?? '', 300);
                $ins->execute([$lang, $bookId, $t, $desc]); $n++;
            }
            $pdo->commit();
            echo json_encode(['success' => true, 'book' => $bookId, 'lessons' => $n]);
            exit;
        }

        if ($action === 'gen_lesson') {
            $l = tbLesson($pdo, $_POST['lesson_id'] ?? 0);
            $prevP = []; $prevW = [];
            if ($l['textbook_id']) {
                $st = $pdo->prepare("SELECT g.pattern FROM lesson_grammar g JOIN lessons l ON l.id = g.lesson_id WHERE l.textbook_id = ? AND l.id <> ? ORDER BY l.id, g.sort_order");
                $st->execute([$l['textbook_id'], $l['id']]); $prevP = $st->fetchAll(PDO::FETCH_COLUMN);
                $st = $pdo->prepare("SELECT v.word FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.textbook_id = ? AND l.id <> ? ORDER BY l.id, v.sort_order");
                $st->execute([$l['textbook_id'], $l['id']]); $prevW = $st->fetchAll(PDO::FETCH_COLUMN);
            }
            $level = tbLessonLevel($l['description'], $levels) ?? $levels[2];
            $res = $ai()->generateLessonLibrary(['title' => $l['title'], 'level' => $level, 'description' => (string)$l['description']], $prevP, $prevW, tbClean($_POST['notes'] ?? '', 500));
            [$nv, $ng] = tbSave($pdo, (int)$l['id'], (array)($res['vocab'] ?? []), (array)($res['grammar'] ?? []), $levels);
            if (!$nv && !$ng) throw new Exception('AI 沒有回傳單字或句型，請再試一次。');
            echo json_encode(['success' => true, 'vocab' => $nv, 'grammar' => $ng]);
            exit;
        }

        if ($action === 'extract') {
            $l = tbLesson($pdo, $_POST['lesson_id'] ?? 0);
            $text = tbClean($_POST['text'] ?? '');
            if (mb_strlen($text) < 20) throw new Exception('請貼上一段文章或報告（至少幾句話）。');
            $text = mb_substr($text, 0, 12000);
            $level = tbLessonLevel($l['description'], $levels) ?? $levels[2];
            $res = $ai()->extractLibraryFromText($text, $l['title'], $level);
            echo json_encode(['success' => true, 'vocab' => array_values(array_filter((array)($res['vocab'] ?? []), 'is_array')), 'grammar' => array_values(array_filter((array)($res['grammar'] ?? []), 'is_array'))], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'save_items') {
            $l = tbLesson($pdo, $_POST['lesson_id'] ?? 0);
            [$nv, $ng] = tbSave($pdo, (int)$l['id'], (array)json_decode($_POST['vocab'] ?? '[]', true), (array)json_decode($_POST['grammar'] ?? '[]', true), $levels);
            echo json_encode(['success' => true, 'vocab' => $nv, 'grammar' => $ng]);
            exit;
        }
        throw new Exception('未知的動作');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 課本與課程
$st = $pdo->prepare("SELECT id, title FROM textbooks WHERE target_lang = ? ORDER BY id DESC");
$st->execute([$lang]);
$books = $st->fetchAll();
$bookId = isset($_GET['book']) ? (int)$_GET['book'] : (int)($books[0]['id'] ?? 0);
$lessons = [];
if ($bookId) {
    $st = $pdo->prepare("SELECT l.id, l.title, l.description,
            (SELECT COUNT(*) FROM lesson_vocab v WHERE v.lesson_id = l.id) vc,
            (SELECT COUNT(*) FROM lesson_grammar g WHERE g.lesson_id = l.id) gc,
            (SELECT COUNT(*) FROM sentences s WHERE s.lesson_id = l.id) sc
        FROM lessons l WHERE l.textbook_id = ? AND l.target_lang = ? ORDER BY l.id");
    $st->execute([$bookId, $lang]);
    $lessons = $st->fetchAll();
}
$defFrom = $isEn ? 'B1' : 'N4';
$defTo = $isEn ? 'C1' : 'N2';
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI 課本 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        h2 { font-size: 1rem; margin: 0 0 10px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; margin-bottom: 16px; }
        .sub a, .muted a { color: var(--primary-color); }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .btn-sm { padding: 4px 10px; font-size: 0.8rem; }
        .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        select, input[type=text], textarea { padding: 6px 8px; border-radius: 6px; font-size: 0.88rem; font-family: inherit; max-width: 100%; box-sizing: border-box; }
        textarea { width: 100%; min-height: 70px; resize: vertical; }
        .muted { color: var(--text-muted); font-size: 0.82rem; line-height: 1.7; }
        .err { color: var(--danger-color); font-size: 0.85rem; margin-top: 8px; }
        .ok { color: #57d9a3; font-size: 0.85rem; margin-top: 8px; }
        .loading { text-align: center; padding: 20px 10px; color: var(--text-muted); }
        label.chk { font-size: 0.85rem; display: inline-flex; gap: 4px; align-items: center; margin-right: 10px; }
        .field { margin-bottom: 10px; }
        .field > .lab { font-size: 0.8rem; color: var(--text-muted); margin-bottom: 4px; }
        .syl { display: grid; grid-template-columns: 52px 1fr; gap: 6px 10px; align-items: start; margin-top: 10px; }
        .syl .lv { font-size: 0.8rem; color: var(--primary-color); font-weight: 700; padding-top: 7px; }
        .syl input { width: 100%; }
        .syl .goal { grid-column: 2; font-size: 0.8rem; color: var(--text-muted); margin: -2px 0 6px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        th, td { text-align: left; padding: 7px 6px; border-bottom: 1px solid var(--border-color); vertical-align: top; }
        th { color: var(--text-muted); font-weight: 600; font-size: 0.78rem; }
        td.num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .ltitle { font-weight: 600; }
        .lgoal { font-size: 0.78rem; color: var(--text-muted); }
        .pick { display: grid; grid-template-columns: 22px 1fr; gap: 4px 8px; font-size: 0.85rem; margin: 6px 0 10px; }
        .pick small { color: var(--text-muted); }
        .status { font-size: 0.78rem; color: var(--text-muted); }
        .status.done { color: #57d9a3; } .status.fail { color: var(--danger-color); }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>AI 課本</h1>
    <div class="sub">沒有紙本課本時，讓 AI 依你的程度和想練的方向排一套課表，每一課產生單字表和句型表（標上級數），就像拍課本一樣存進課本資料庫。存好之後，到 <a href="library_check.php">句庫健檢</a> 依句型和單字產生練習句，弱點分析、FSI、輸出模式也都會用到這些資料。有自己的文章或報告時，也可以貼進某一課，抽出值得學的單字和句型。</div>

    <div class="card">
        <h2>1. 排一套課表</h2>
        <div class="row field">
            <span class="muted">程度從</span>
            <select id="from"><?php foreach ($levels as $lv): ?><option <?= $lv === $defFrom ? 'selected' : '' ?>><?= $lv ?></option><?php endforeach; ?></select>
            <span class="muted">到</span>
            <select id="to"><?php foreach ($levels as $lv): ?><option <?= $lv === $defTo ? 'selected' : '' ?>><?= $lv ?></option><?php endforeach; ?></select>
            <select id="count"><?php foreach ([12, 16, 20, 24] as $n): ?><option value="<?= $n ?>" <?= $n === 20 ? 'selected' : '' ?>><?= $n ?> 課</option><?php endforeach; ?></select>
        </div>
        <div class="field">
            <div class="lab">方向（會平均分配到各課）</div>
            <?php foreach (TB_TRACKS as $i => $t): ?><label class="chk"><input type="checkbox" class="track" value="<?= $h($t) ?>" <?= $i < 6 ? 'checked' : '' ?>> <?= $h($t) ?></label><?php endforeach; ?>
        </div>
        <div class="field">
            <div class="lab">補充（研究領域、常遇到的場合、想加強的地方，AI 會照這個排）</div>
            <textarea id="notes" placeholder="例如：在日本讀研究所，研究領域是…；要用英文寫報告和在研討會發表；讀沒問題，說和寫比較卡"></textarea>
        </div>
        <button class="btn btn-primary" id="sylBtn">AI 排課表</button>
        <div id="sylOut"></div>
    </div>

    <div class="card">
        <h2 class="row" style="justify-content: space-between;">2. 每課的單字和句型
            <?php if ($books): ?><select id="bookPick" onchange="location.href='?book=' + this.value"><?php foreach ($books as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $bookId ? 'selected' : '' ?>><?= $h($b['title']) ?></option><?php endforeach; ?></select><?php endif; ?>
        </h2>
        <?php if (!$lessons): ?>
            <div class="muted">先在上面排課表並建立課本。已經有的課本也可以在這裡選，幫沒有單字表的課補上。</div>
        <?php else: ?>
            <div class="row" style="margin-bottom: 8px;">
                <button class="btn btn-primary" id="genAllBtn">幫還沒有資料的課全部產生</button>
                <span class="muted" id="genAllMsg">一課大約 15–30 秒，跑的時候不要關掉頁面。</span>
            </div>
            <table>
                <tr><th>課</th><th class="num">單字</th><th class="num">句型</th><th class="num">句子</th><th></th></tr>
                <?php foreach ($lessons as $l): $goal = preg_match('/目標：(.*)/u', (string)$l['description'], $m) ? $m[1] : ''; $lv = tbLessonLevel($l['description'], $levels); ?>
                    <tr data-id="<?= (int)$l['id'] ?>" data-empty="<?= ($l['vc'] + $l['gc']) ? '0' : '1' ?>">
                        <td><div class="ltitle"><?= $lv ? '<span style="color: var(--primary-color);">' . $lv . '</span> ' : '' ?><?= $h($l['title']) ?></div><?php if ($goal): ?><div class="lgoal"><?= $h($goal) ?></div><?php endif; ?><div class="status"></div></td>
                        <td class="num vc"><?= (int)$l['vc'] ?></td><td class="num gc"><?= (int)$l['gc'] ?></td><td class="num"><?= (int)$l['sc'] ?></td>
                        <td class="num">
                            <button class="btn btn-sm gen"><?= ($l['vc'] + $l['gc']) ? '再補一些' : '產生' ?></button>
                            <a class="btn btn-sm" href="textbook.php?lesson_id=<?= (int)$l['id'] ?>">看</a>
                            <?php if ($l['vc'] + $l['gc']): ?><a class="btn btn-sm" href="library_check.php?tab=coverage&lesson=<?= (int)$l['id'] ?>" title="依句型和單字產生練習句">造句</a><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <div class="muted" style="margin-top: 8px;">有了單字和句型之後，按「造句」到句庫健檢產生練習句，練習句會進智能複習。</div>
        <?php endif; ?>
    </div>

    <?php if ($lessons): ?>
    <div class="card">
        <h2>3. 貼自己的材料（選用）</h2>
        <div class="muted" style="margin-bottom: 8px;">報告、論文段落、讀到的文章、收到的信都可以。AI 只挑值得學的單字和句型，你勾選後加進那一課。</div>
        <div class="row field">
            <select id="exLesson"><?php foreach ($lessons as $l): ?><option value="<?= (int)$l['id'] ?>"><?= $h($l['title']) ?></option><?php endforeach; ?></select>
        </div>
        <textarea id="exText" style="min-height: 120px;" placeholder="貼上文章或報告段落"></textarea>
        <div class="row" style="margin-top: 8px;"><button class="btn btn-primary" id="exBtn">抽出單字和句型</button></div>
        <div id="exOut"></div>
    </div>
    <?php endif; ?>
</div>
<script>
(function () {
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    async function post(data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v));
        const r = await fetch('textbook_ai.php', { method: 'POST', body: fd });
        const j = await r.json();
        if (!j.success) throw new Error(j.error || '失敗');
        return j;
    }

    // 1. 排課表 → 預覽可改標題 → 建立
    let syl = null;
    $('sylBtn').onclick = async () => {
        const tracks = [...document.querySelectorAll('.track:checked')].map(x => x.value);
        $('sylBtn').disabled = true;
        $('sylOut').innerHTML = '<div class="loading">AI 正在排課表（大約 20–40 秒）…</div>';
        try {
            syl = await post({ action: 'syllabus', from: $('from').value, to: $('to').value, count: $('count').value, tracks: JSON.stringify(tracks), notes: $('notes').value });
            $('sylOut').innerHTML = `<div class="field" style="margin-top: 12px;"><div class="lab">課本名稱</div><input type="text" id="bookTitle" style="width: 100%;" value="${esc(syl.book_title)}"></div>
                <div class="muted">課名可以直接改，不要的課把標題清空就不會建立。</div>
                <div class="syl">${syl.lessons.map((l, i) => `<div class="lv">${esc(l.level)}</div><input type="text" data-i="${i}" value="${esc(l.title)}"><div class="goal">${esc(l.theme)}${l.theme && l.goals ? '：' : ''}${esc(l.goals)}</div>`).join('')}</div>
                <div class="row" style="margin-top: 10px;"><button class="btn btn-primary" id="createBtn">建立課本（${syl.lessons.length} 課）</button><button class="btn" id="redoBtn">重排</button></div>`;
            $('redoBtn').onclick = () => $('sylBtn').click();
            $('createBtn').onclick = async () => {
                const lessons = syl.lessons.map((l, i) => Object.assign({}, l, { title: document.querySelector(`.syl input[data-i="${i}"]`).value.trim() })).filter(l => l.title);
                $('createBtn').disabled = true;
                try {
                    const j = await post({ action: 'create', book_title: $('bookTitle').value, lessons: JSON.stringify(lessons) });
                    location.href = '?book=' + j.book + '#genAllBtn';
                } catch (e) { $('createBtn').disabled = false; alert(e.message); }
            };
        } catch (e) {
            $('sylOut').innerHTML = `<div class="err">${esc(e.message)}</div>`;
        }
        $('sylBtn').disabled = false;
    };

    // 2. 每課產生單字和句型
    async function genRow(tr) {
        const st = tr.querySelector('.status'), btn = tr.querySelector('.gen');
        btn.disabled = true; st.className = 'status'; st.textContent = 'AI 產生中…';
        try {
            const j = await post({ action: 'gen_lesson', lesson_id: tr.dataset.id, notes: $('notes') ? $('notes').value : '' });
            tr.querySelector('.vc').textContent = +tr.querySelector('.vc').textContent + j.vocab;
            tr.querySelector('.gc').textContent = +tr.querySelector('.gc').textContent + j.grammar;
            st.className = 'status done'; st.textContent = `已加入 ${j.vocab} 個單字、${j.grammar} 個句型，重新整理後可以造句`;
            tr.dataset.empty = '0'; btn.textContent = '再補一些';
            return true;
        } catch (e) {
            st.className = 'status fail'; st.textContent = e.message;
            return false;
        } finally { btn.disabled = false; }
    }
    document.querySelectorAll('tr[data-id] .gen').forEach(b => b.onclick = () => genRow(b.closest('tr')));
    if ($('genAllBtn')) $('genAllBtn').onclick = async () => {
        const rows = [...document.querySelectorAll('tr[data-id][data-empty="1"]')];
        if (!rows.length) { $('genAllMsg').textContent = '每一課都已經有資料了。'; return; }
        $('genAllBtn').disabled = true;
        let ok = 0;
        for (let i = 0; i < rows.length; i++) {
            $('genAllMsg').textContent = `產生中 ${i + 1} / ${rows.length}…`;
            if (await genRow(rows[i])) ok++;
        }
        $('genAllMsg').textContent = `完成 ${ok} / ${rows.length} 課。` + (ok < rows.length ? '失敗的課可以再按一次。' : '重新整理後就可以按「造句」。');
        $('genAllBtn').disabled = false;
    };

    // 3. 貼材料
    if ($('exBtn')) $('exBtn').onclick = async () => {
        $('exBtn').disabled = true;
        $('exOut').innerHTML = '<div class="loading">AI 正在整理…</div>';
        try {
            const j = await post({ action: 'extract', lesson_id: $('exLesson').value, text: $('exText').value });
            const v = j.vocab, g = j.grammar;
            if (!v.length && !g.length) throw new Error('沒有找到值得加的單字或句型。');
            $('exOut').innerHTML = `
                ${v.length ? `<div class="muted" style="margin-top: 10px;">單字</div><div class="pick">${v.map((x, i) => `<input type="checkbox" class="pv" data-i="${i}" checked><span>${esc(x.word)} <small>${esc(x.level || '')} ${esc(x.meaning)}</small></span>`).join('')}</div>` : ''}
                ${g.length ? `<div class="muted">句型</div><div class="pick">${g.map((x, i) => `<input type="checkbox" class="pg" data-i="${i}" checked><span>${esc(x.pattern)} <small>${esc(x.level || '')} ${esc(x.meaning)}</small><br><small>${esc(x.example_jp)}</small></span>`).join('')}</div>` : ''}
                <button class="btn btn-primary" id="exSave">加進這一課</button><div id="exMsg"></div>`;
            $('exSave').onclick = async () => {
                const pv = [...document.querySelectorAll('.pv:checked')].map(c => v[c.dataset.i]);
                const pg = [...document.querySelectorAll('.pg:checked')].map(c => g[c.dataset.i]);
                $('exSave').disabled = true;
                try {
                    const r = await post({ action: 'save_items', lesson_id: $('exLesson').value, vocab: JSON.stringify(pv), grammar: JSON.stringify(pg) });
                    $('exMsg').innerHTML = `<div class="ok">已加入 ${r.vocab} 個單字、${r.grammar} 個句型。</div>`;
                } catch (e) { $('exSave').disabled = false; $('exMsg').innerHTML = `<div class="err">${esc(e.message)}</div>`; }
            };
        } catch (e) {
            $('exOut').innerHTML = `<div class="err">${esc(e.message)}</div>`;
        }
        $('exBtn').disabled = false;
    };
})();
</script>
</body>
</html>
