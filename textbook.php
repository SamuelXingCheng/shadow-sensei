<?php
// textbook.php
// 課本資料庫：每一課的單字表、句型表與原始照片
require_once 'db.php';

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

$migrationHint = '讀取課本資料庫失敗。如果是第一次使用，請先在主機執行 migrations/2026-12-02_add_textbook_library.sql。';
$dbError = '';

// 課本清單與課程 (課程的 textbook_id 是 migration 才加的欄位，沒執行 migration 時退回舊查詢)
$textbooks = [];
try {
    $stmtT = $pdo->prepare("SELECT id, title FROM textbooks WHERE target_lang = ? ORDER BY id ASC");
    $stmtT->execute([CURRENT_LANG]);
    $textbooks = $stmtT->fetchAll();
    $stmtL = $pdo->prepare("SELECT id, title, textbook_id FROM lessons WHERE target_lang = ? ORDER BY id ASC");
    $stmtL->execute([CURRENT_LANG]);
    $lessons = $stmtL->fetchAll();
} catch (PDOException $e) {
    $dbError = $migrationHint;
    $stmtL = $pdo->prepare("SELECT id, title, NULL AS textbook_id FROM lessons WHERE target_lang = ? ORDER BY id ASC");
    $stmtL->execute([CURRENT_LANG]);
    $lessons = $stmtL->fetchAll();
}

$lessonId = isset($_GET['lesson_id']) ? (int)$_GET['lesson_id'] : 0;
$currentLesson = null;
foreach ($lessons as $l) {
    if ((int)$l['id'] === $lessonId) $currentLesson = $l;
}

// 目前選的課本：選了課程就跟著課程；否則看網址 ?book=，預設第一本課本 (沒有課本就是「未指定課本」)
if ($currentLesson) {
    $bookId = (int)($currentLesson['textbook_id'] ?? 0);
} elseif (isset($_GET['book'])) {
    $bookId = (int)$_GET['book'];
} else {
    $bookId = $textbooks ? (int)$textbooks[0]['id'] : 0;
}
$bookLessons = array_values(array_filter($lessons, fn($l) => (int)($l['textbook_id'] ?? 0) === $bookId));
$bookTitle = '未指定課本';
foreach ($textbooks as $t) {
    if ((int)$t['id'] === $bookId) $bookTitle = $t['title'];
}

$vocab = $grammar = $pages = [];
// 級數欄位（migrations/2026-12-04_add_vocab_level.sql、2026-12-03_add_grammar_level.sql 跑過才有）
$levelCols = ['vocab' => false, 'grammar' => false];
if (!$dbError) {
    foreach (['vocab' => 'lesson_vocab', 'grammar' => 'lesson_grammar'] as $k => $t) {
        try { $pdo->query("SELECT `level` FROM `{$t}` LIMIT 1"); $levelCols[$k] = true; } catch (Exception $e) {}
    }
}
if ($currentLesson && !$dbError) {
    try {
        $s = $pdo->prepare("SELECT * FROM lesson_vocab WHERE lesson_id = ? ORDER BY sort_order, id");
        $s->execute([$lessonId]);
        $vocab = $s->fetchAll();
        $s = $pdo->prepare("SELECT * FROM lesson_grammar WHERE lesson_id = ? ORDER BY sort_order, id");
        $s->execute([$lessonId]);
        $grammar = $s->fetchAll();
        $s = $pdo->prepare("SELECT * FROM lesson_pages WHERE lesson_id = ? ORDER BY page_type, id");
        $s->execute([$lessonId]);
        $pages = $s->fetchAll();
    } catch (PDOException $e) {
        $dbError = $migrationHint;
    }
}

// 每課已存的單字、句型數量 (顯示在課程選單上)
$lessonCounts = [];
try {
    $rows = $pdo->query("
        SELECT l.id,
            (SELECT COUNT(*) FROM lesson_vocab v WHERE v.lesson_id = l.id) AS vc,
            (SELECT COUNT(*) FROM lesson_grammar g WHERE g.lesson_id = l.id) AS gc,
            (SELECT COUNT(*) FROM sentences s WHERE s.lesson_id = l.id) AS sc
        FROM lessons l
    ")->fetchAll();
    foreach ($rows as $r) $lessonCounts[(int)$r['id']] = $r;
} catch (PDOException $e) {
    if ($dbError === '') $dbError = $migrationHint;
}

function h($t) { return htmlspecialchars((string)($t ?? ''), ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $langName ?>課本資料庫 - 語言加強中心</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3; --success-color: #00875a; --success-hover: #006644;
            --danger-color: #de350b; --bg-color: #f4f5f7; --card-bg: #ffffff; --text-main: #172b4d;
            --text-muted: #5e6c84; --border-color: var(--border-color);
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: var(--badge-bg); color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 900px; margin: 32px auto; padding: 0 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 4px; padding: 24px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .card-header { margin: 0 0 14px; font-size: 1.05rem; font-weight: 600; border-bottom: 1px solid var(--border-color); padding-bottom: 10px; display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; }
        .hint { font-size: 0.85rem; color: var(--text-muted); margin-bottom: 12px; }

        .input-control { width: 100%; padding: 8px 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; box-sizing: border-box; outline: none; background: var(--card-bg); font-family: inherit; }
        .input-control:focus { border-color: var(--primary-color); }
        textarea.input-control { resize: vertical; min-height: 60px; }
        .flex-row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }

        .btn { padding: 9px 18px; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: 600; font-size: 0.92rem; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn-primary { background: var(--primary-color); }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-success { background: var(--success-color); }
        .btn-success:hover { background: var(--success-hover); }
        .btn-secondary { background: var(--card-bg); color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-small { padding: 4px 10px; font-size: 0.8rem; font-weight: 500; }
        .btn-danger-text { background: none; color: var(--danger-color); border: none; cursor: pointer; font-size: 0.8rem; padding: 4px 6px; }

        .alert { padding: 14px; border-radius: 4px; margin-bottom: 20px; font-size: 0.95rem; border-left: 4px solid transparent; }
        .alert-error { background: rgba(255, 86, 48, 0.15); color: #ff8f73; border-left-color: var(--danger-color); }

        .type-toggle { display: inline-flex; border: 1px solid var(--border-color); border-radius: 4px; overflow: hidden; }
        .type-toggle label { padding: 7px 16px; cursor: pointer; font-size: 0.9rem; }
        .type-toggle input { display: none; }
        .type-toggle label:has(input:checked) { background: var(--primary-color); color: white; font-weight: 600; }

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
        th { text-align: left; color: var(--text-muted); font-weight: 600; font-size: 0.8rem; padding: 6px; border-bottom: 1px solid var(--border-color); white-space: nowrap; }
        td { padding: 6px; border-bottom: 1px solid #f0f1f3; vertical-align: top; }
        td .input-control { padding: 5px 6px; font-size: 0.88rem; min-width: 70px; }
        tr.exists td { background: rgba(255, 171, 0, 0.15); }
        .word-cell { font-weight: 600; font-size: 1rem; }
        .muted { color: var(--text-muted); }
        .tag { display: inline-block; font-size: 0.75rem; padding: 1px 6px; border-radius: 3px; background: var(--light-bg-1); color: var(--text-muted); white-space: nowrap; }
        .tag-verb { background: rgba(54, 179, 126, 0.15); color: #57d9a3; }

        .grammar-item { border: 1px solid var(--border-color); border-radius: 4px; padding: 12px 14px; margin-bottom: 10px; }
        .grammar-pattern { font-weight: 700; font-size: 1.05rem; color: var(--primary-color); }
        .grammar-line { font-size: 0.9rem; margin-top: 4px; }
        .grammar-note { background: rgba(255, 171, 0, 0.15); padding: 6px 8px; border-radius: 3px; font-size: 0.88rem; margin-top: 6px; white-space: pre-wrap; }
        .grammar-edit label { font-size: 0.78rem; color: var(--text-muted); display: block; margin-top: 8px; }

        .photo-grid { display: flex; flex-wrap: wrap; gap: 10px; }
        .photo { position: relative; width: 110px; }
        .photo img { width: 110px; height: 150px; object-fit: cover; border: 1px solid var(--border-color); border-radius: 4px; display: block; }
        .photo button { position: absolute; top: 2px; right: 2px; background: rgba(30, 30, 30, 0.9); border: 1px solid var(--border-color); border-radius: 50%; width: 22px; height: 22px; cursor: pointer; font-size: 0.75rem; line-height: 1; color: var(--danger-color); }

        #loadingOverlay { display: none; position: fixed; inset: 0; background: rgba(30, 30, 30, 0.9); z-index: 9999; flex-direction: column; justify-content: center; align-items: center; }
        .spinner { width: 40px; height: 40px; border: 4px solid #e9f2ff; border-top: 4px solid var(--primary-color); border-radius: 50%; animation: spin 1s linear infinite; margin-bottom: 16px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; }
            .card { padding: 16px; }
        }
    </style>
    <link rel="stylesheet" href="theme.css">
</head>
<body>
    <div id="loadingOverlay">
        <div class="spinner"></div>
        <div id="loadingText" style="font-size: 1rem; font-weight: 600;">系統處理中，請稍候...</div>
    </div>

    <?php include 'nav.php'; ?>

    <div class="container">
        <?php if ($dbError): ?><div class="alert alert-error"><?= h($dbError) ?></div><?php endif; ?>

        <div class="card">
            <h2 class="card-header" style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">選擇課本與課程 <span><a href="textbook_ai.php" style="font-size: 0.85rem; font-weight: 600; color: var(--primary-color); text-decoration: none; margin-right: 14px;" title="沒有紙本課本時，讓 AI 排課表並產生每課的單字和句型">AI 課本 →</a><a href="library_check.php" style="font-size: 0.85rem; font-weight: 600; color: var(--primary-color); text-decoration: none;">句庫健檢 →</a></span></h2>
            <div class="flex-row" style="margin-bottom: 10px;">
                <select class="input-control" style="flex: 1; min-width: 200px;" onchange="location.href = 'textbook.php?book=' + this.value">
                    <?php foreach ($textbooks as $t): ?>
                        <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $bookId ? 'selected' : '' ?>><?= h($t['title']) ?></option>
                    <?php endforeach; ?>
                    <option value="0" <?= $bookId === 0 ? 'selected' : '' ?>>未指定課本（以前建立的課程）</option>
                </select>
                <?php if ($bookId > 0): ?><button type="button" class="btn btn-secondary" onclick="renameTextbook()">改名</button><button type="button" class="btn btn-secondary" style="color: #ff8f73;" onclick="deleteTextbook()">刪除</button><?php endif; ?>
                <button type="button" class="btn btn-secondary" onclick="createTextbook()">＋ 新增課本</button>
            </div>
            <div class="flex-row">
                <select class="input-control" style="flex: 1; min-width: 200px;" onchange="if (this.value) location.href = 'textbook.php?lesson_id=' + this.value">
                    <option value=""><?= $bookLessons ? '-- 請選擇課程 --' : '-- 這本課本還沒有課程 --' ?></option>
                    <?php foreach ($bookLessons as $l):
                        $c = $lessonCounts[(int)$l['id']] ?? null;
                        $countParts = [];
                        if ($c && $c['vc']) $countParts[] = "單字 {$c['vc']}";
                        if ($c && $c['gc']) $countParts[] = "句型 {$c['gc']}";
                        $countParts[] = '句子 ' . (int)($c['sc'] ?? 0);
                        $countText = '（' . implode('、', $countParts) . '）';
                    ?>
                        <option value="<?= (int)$l['id'] ?>" <?= $currentLesson && (int)$l['id'] === $lessonId ? 'selected' : '' ?>><?= h($l['title']) . $countText ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($currentLesson): ?><button type="button" class="btn btn-secondary" onclick="renameLesson()">改名</button><button type="button" class="btn btn-secondary" style="color: #ff8f73;" onclick="deleteLesson()">刪除</button><?php endif; ?>
                <button type="button" class="btn btn-secondary" onclick="createLesson()">＋ 在這本新增課程</button>
            </div>
            <?php if ($currentLesson): ?>
            <div class="hint" style="margin: 12px 0 0;">這一課有 <?= (int)($lessonCounts[$lessonId]['sc'] ?? 0) ?> 句。<a href="audio_manager.php?lesson=<?= (int)$lessonId ?>&amp;sort=lesson" style="color: var(--primary-color);">在句子管理查看、搬移 →</a></div>
            <?php endif; ?>
            <?php if ($currentLesson && !$dbError): ?>
            <div class="flex-row hint" style="margin: 12px 0 0;">
                <span>這一課屬於：</span>
                <select class="input-control" style="width: auto;" onchange="moveLesson(this.value)">
                    <?php foreach ($textbooks as $t): ?>
                        <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $bookId ? 'selected' : '' ?>><?= h($t['title']) ?></option>
                    <?php endforeach; ?>
                    <option value="0" <?= $bookId === 0 ? 'selected' : '' ?>>未指定課本</option>
                </select>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($currentLesson && !$dbError): ?>

        <div class="card" style="border-left: 4px solid var(--success-color);">
            <h2 class="card-header">拍課本加入「<?= h($currentLesson['title']) ?>」</h2>
            <div class="hint">選照片類型，再選單字頁或文法頁的照片 (一次最多 6 張)。AI 整理後你可以先修改、取消勾選，確認後才會存入。照片本身也會留存在下方。</div>
            <div class="flex-row" style="margin-bottom: 12px;">
                <div class="type-toggle">
                    <label><input type="radio" name="pageType" value="vocab" checked>單字頁</label>
                    <label><input type="radio" name="pageType" value="grammar">文法頁</label>
                </div>
                <input type="file" accept="image/*" multiple id="pageFiles" class="input-control" style="flex: 1; min-width: 200px;" onchange="loadPageImages(this)">
            </div>
            <div id="fileStatus" class="hint"></div>
            <button type="button" class="btn btn-primary" style="width: 100%;" onclick="extractPages()">AI 整理照片</button>

            <div id="previewBox" style="display: none; margin-top: 18px; border-top: 1px solid var(--border-color); padding-top: 14px;">
                <div id="previewSummary" style="font-weight: 600; margin-bottom: 8px;"></div>
                <div class="hint">黃底是這課已經有的項目，預設不勾；勾選的話會用這次的內容更新。</div>
                <div class="table-wrap"><table id="previewTable"></table></div>
                <button type="button" class="btn btn-success" style="width: 100%; margin-top: 12px;" onclick="savePreview()">存入這一課</button>
            </div>
        </div>

        <div class="card">
            <h2 class="card-header">
                <span>單字表（<?= count($vocab) ?>）</span>
                <?php if ($vocab): ?><input type="text" class="input-control" style="max-width: 200px;" placeholder="搜尋單字或意思" oninput="filterVocab(this.value)"><?php endif; ?>
            </h2>
            <?php if (!$vocab): ?>
                <div class="hint">還沒有單字，拍單字頁加進來吧。</div>
            <?php else: ?>
            <div class="table-wrap">
                <table id="vocabTable">
                    <tr><th>單字</th><th>讀音</th><th>意思</th><th>詞性</th><th></th></tr>
                    <?php foreach ($vocab as $v): ?>
                    <tr data-id="<?= (int)$v['id'] ?>" data-row="<?= h(json_encode($v, JSON_UNESCAPED_UNICODE)) ?>">
                        <td class="word-cell"><?= h($v['word']) ?></td>
                        <td class="muted"><?= h($v['reading']) ?></td>
                        <td><?= h($v['meaning']) ?></td>
                        <td>
                            <?php if ($v['part_of_speech'] === '動詞'): ?>
                                <span class="tag tag-verb">動詞<?= $v['verb_group'] ? " {$v['verb_group']}類" : '' ?></span>
                                <?php if ($v['dict_form']): ?><div class="muted" style="font-size: 0.8rem;">辭書形：<?= h($v['dict_form']) ?></div><?php endif; ?>
                            <?php elseif ($v['part_of_speech']): ?>
                                <span class="tag"><?= h($v['part_of_speech']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($v['level'])): ?><span class="tag" title="級數"><?= h($v['level']) ?></span><?php endif; ?>
                        </td>
                        <td style="white-space: nowrap;">
                            <button class="btn btn-secondary btn-small" onclick="editVocab(this)">編輯</button>
                            <button class="btn-danger-text" onclick="deleteItem('vocab', <?= (int)$v['id'] ?>, '<?= h(addslashes($v['word'])) ?>')">刪除</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2 class="card-header">句型表（<?= count($grammar) ?>）</h2>
            <?php if (!$grammar): ?>
                <div class="hint">還沒有句型，拍文法頁加進來吧。</div>
            <?php endif; ?>
            <?php foreach ($grammar as $g): ?>
            <div class="grammar-item" data-id="<?= (int)$g['id'] ?>" data-row="<?= h(json_encode($g, JSON_UNESCAPED_UNICODE)) ?>">
                <div class="flex-row" style="justify-content: space-between;">
                    <div class="grammar-pattern"><?= h($g['pattern']) ?><?php if (!empty($g['level'])): ?> <span class="tag" title="級數"><?= h($g['level']) ?></span><?php endif; ?></div>
                    <div style="white-space: nowrap;">
                        <button class="btn btn-secondary btn-small" onclick="editGrammar(this)">編輯／筆記</button>
                        <button class="btn-danger-text" onclick="deleteItem('grammar', <?= (int)$g['id'] ?>, '<?= h(addslashes($g['pattern'])) ?>')">刪除</button>
                    </div>
                </div>
                <?php if ($g['meaning']): ?><div class="grammar-line"><?= h($g['meaning']) ?></div><?php endif; ?>
                <?php if ($g['connection']): ?><div class="grammar-line muted">接續：<?= h($g['connection']) ?></div><?php endif; ?>
                <?php if ($g['example_jp']): ?><div class="grammar-line">例：<?= h($g['example_jp']) ?> <span class="muted"><?= h($g['example_tw']) ?></span></div><?php endif; ?>
                <?php if ($g['note']): ?><div class="grammar-note"><?= h($g['note']) ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="card">
            <h2 class="card-header">原始照片（<?= count($pages) ?>）</h2>
            <?php if (!$pages): ?>
                <div class="hint">上傳過的課本照片會留在這裡，點一下可以看大圖。</div>
            <?php else: ?>
                <?php foreach (['vocab' => '單字頁', 'grammar' => '文法頁'] as $type => $label):
                    $list = array_filter($pages, fn($p) => $p['page_type'] === $type);
                    if (!$list) continue; ?>
                    <div style="font-weight: 600; font-size: 0.9rem; margin: 6px 0;"><?= $label ?></div>
                    <div class="photo-grid" style="margin-bottom: 12px;">
                        <?php foreach ($list as $p): ?>
                            <div class="photo">
                                <a href="<?= h($p['file_path']) ?>" target="_blank"><img src="<?= h($p['file_path']) ?>" loading="lazy" alt="<?= $label ?>"></a>
                                <button title="刪除照片" onclick="deletePage(<?= (int)$p['id'] ?>)">✕</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <?php endif; ?>
    </div>

<script>
const LESSON_ID = <?= $currentLesson ? (int)$lessonId : 0 ?>;
const BOOK_ID = <?= (int)$bookId ?>;
const BOOK_TITLE = <?= json_encode($bookTitle, JSON_UNESCAPED_UNICODE) ?>;
const LESSON_TITLE = <?= json_encode($currentLesson['title'] ?? '', JSON_UNESCAPED_UNICODE) ?>;
const POS_LIST = ['名詞', '動詞', 'い形容詞', 'な形容詞', '副詞', '其他'];
const LEVELS = <?= json_encode(CURRENT_LANG === 'en' ? ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'] : ['N5', 'N4', 'N3', 'N2', 'N1']) ?>;
const HAS_LEVEL = <?= json_encode($levelCols) ?>;
let pageImages = [];
let previewType = '';
let previewItems = [];

function escapeHtml(t) {
    return String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function showLoading(text) {
    document.getElementById('loadingText').innerText = text || '系統處理中，請稍候...';
    document.getElementById('loadingOverlay').style.display = 'flex';
}
function hideLoading() { document.getElementById('loadingOverlay').style.display = 'none'; }

function post(data) {
    const fd = new FormData();
    Object.entries(data).forEach(([k, v]) => fd.append(k, v ?? ''));
    return fetch('textbook_api.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .catch(() => ({ success: false, error: '通訊失敗，請檢查網路連線。' }));
}

function createTextbook() {
    const title = prompt('課本名稱，例如：大學的日本語 初級');
    if (!title || !title.trim()) return;
    post({ action: 'create_textbook', title: title.trim() }).then(d => {
        if (!d.success) return alert(d.error);
        location.href = 'textbook.php?book=' + d.textbook_id;
    });
}

function renameTextbook() {
    const title = prompt('新的課本名稱', BOOK_TITLE);
    if (!title || !title.trim() || title.trim() === BOOK_TITLE) return;
    post({ action: 'rename_textbook', textbook_id: BOOK_ID, title: title.trim() }).then(d => {
        if (!d.success) return alert(d.error);
        location.reload();
    });
}

function renameLesson() {
    const title = prompt('新的課程名稱', LESSON_TITLE);
    if (!title || !title.trim() || title.trim() === LESSON_TITLE) return;
    post({ action: 'rename_lesson', lesson_id: LESSON_ID, title: title.trim() }).then(d => {
        if (!d.success) return alert(d.error);
        location.reload();
    });
}

function deleteTextbook() {
    if (!confirm(`刪除課本「${BOOK_TITLE}」？\n\n裡面的課程和句子都會保留，課程會移到「未指定課本」。`)) return;
    post({ action: 'delete_textbook', textbook_id: BOOK_ID }).then(d => {
        if (!d.success) return alert(d.error);
        alert(`已刪除課本，${d.lessons} 個課程移到「未指定課本」。`);
        location.href = 'textbook.php?book=0';
    });
}

function deleteLesson() {
    if (!confirm(`刪除課程「${LESSON_TITLE}」？\n\n・這一課的句子不會刪，會搬到「未指定課本」裡的「未分類」課程，複習進度保留\n・這一課的課本單字、句型和照片會一起刪除`)) return;
    post({ action: 'delete_lesson', lesson_id: LESSON_ID }).then(d => {
        if (!d.success) return alert(d.error);
        if (d.moved) alert(`已刪除課程，${d.moved} 句搬到「未分類」。`);
        location.href = 'textbook.php?book=' + BOOK_ID;
    });
}

function moveLesson(bookId) {
    post({ action: 'move_lesson', lesson_id: LESSON_ID, textbook_id: bookId }).then(d => {
        if (!d.success) return alert(d.error);
        location.reload();
    });
}

function createLesson() {
    const title = prompt(`在「${BOOK_TITLE}」新增課程，例如：第5課`);
    if (!title || !title.trim()) return;
    post({ action: 'create_lesson', title: title.trim(), textbook_id: BOOK_ID }).then(d => {
        if (!d.success) return alert(d.error);
        location.href = 'textbook.php?lesson_id=' + d.lesson_id;
    });
}

// 手機照片先縮成最長邊 1600px 的 JPEG，課本小字也還看得清楚
function shrinkImageFile(file) {
    return new Promise(resolve => {
        const reader = new FileReader();
        reader.onload = e => {
            const img = new Image();
            img.onload = () => {
                const maxSide = 1600;
                const scale = Math.min(1, maxSide / Math.max(img.width, img.height));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(img.width * scale);
                canvas.height = Math.round(img.height * scale);
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                resolve(canvas.toDataURL('image/jpeg', 0.85));
            };
            img.onerror = () => resolve(e.target.result);
            img.src = e.target.result;
        };
        reader.onerror = () => resolve(null);
        reader.readAsDataURL(file);
    });
}

let loadingImages = false;
async function loadPageImages(input) {
    const status = document.getElementById('fileStatus');
    pageImages = [];
    if (!input.files || input.files.length === 0) { status.innerText = ''; return; }
    const files = Array.from(input.files).sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
    if (files.length > 6) {
        alert('一次最多 6 張，請分批處理。');
        input.value = ''; status.innerText = ''; return;
    }
    loadingImages = true;
    status.innerText = '處理圖片中...';
    for (const f of files) {
        const d = await shrinkImageFile(f);
        if (d) pageImages.push(d);
    }
    loadingImages = false;
    status.innerText = `已準備好 ${pageImages.length} 張：` + files.map(f => f.name).join('、');
}

function extractPages() {
    if (loadingImages) return alert('照片還在處理中，請稍等一下再按。');
    if (pageImages.length === 0) return alert('請先選擇照片。');
    const type = document.querySelector('input[name="pageType"]:checked').value;
    showLoading('AI 正在整理照片，約需 20～60 秒...');
    post({ action: 'extract', lesson_id: LESSON_ID, page_type: type, images: JSON.stringify(pageImages) }).then(d => {
        hideLoading();
        if (!d.success) return alert('整理失敗：' + (d.error || '未知錯誤'));
        previewType = d.page_type;
        previewItems = d.items || [];
        renderPreview();
        // 照片已經存起來了，清掉選擇避免重複上傳
        pageImages = [];
        document.getElementById('pageFiles').value = '';
        document.getElementById('fileStatus').innerText = '照片已留存，整理結果如下。';
    });
}

function posSelect(value) {
    return `<select class="input-control" data-f="part_of_speech"><option value=""></option>` +
        POS_LIST.map(p => `<option ${p === value ? 'selected' : ''}>${p}</option>`).join('') + `</select>`;
}
function groupSelect(value) {
    const v = value ? String(value) : '';
    return `<select class="input-control" data-f="verb_group"><option value=""></option>` +
        ['1', '2', '3'].map(g => `<option value="${g}" ${g === v ? 'selected' : ''}>${g}類</option>`).join('') + `</select>`;
}
function levelSelect(value) {
    return `<select class="input-control" data-f="level" title="級數"><option value=""></option>` +
        LEVELS.map(l => `<option ${l === value ? 'selected' : ''}>${l}</option>`).join('') + `</select>`;
}
function inp(field, value, placeholder = '') {
    return `<input type="text" class="input-control" data-f="${field}" value="${escapeHtml(value)}" placeholder="${placeholder}">`;
}

function renderPreview() {
    const table = document.getElementById('previewTable');
    const isVocab = previewType === 'vocab';
    const newCount = previewItems.filter(i => !i.exists).length;
    document.getElementById('previewSummary').innerText =
        `讀到 ${previewItems.length} 個${isVocab ? '單字' : '句型'}，其中 ${newCount} 個是新的。`;

    const withLevel = HAS_LEVEL[previewType];
    let html = isVocab
        ? '<tr><th><input type="checkbox" checked onchange="toggleAll(this)"></th><th>單字</th><th>讀音</th><th>意思</th><th>詞性</th><th>動詞類</th><th>辭書形</th>' + (withLevel ? '<th>級數</th>' : '') + '</tr>'
        : '<tr><th><input type="checkbox" checked onchange="toggleAll(this)"></th><th>句型</th><th>說明</th><th>接續</th><th>例句</th><th>例句翻譯</th>' + (withLevel ? '<th>級數</th>' : '') + '</tr>';
    previewItems.forEach((it, i) => {
        html += `<tr class="${it.exists ? 'exists' : ''}" data-i="${i}"><td><input type="checkbox" class="pick" ${it.exists ? '' : 'checked'}></td>`;
        if (isVocab) {
            html += `<td>${inp('word', it.word)}</td><td>${inp('reading', it.reading)}</td><td>${inp('meaning', it.meaning)}</td>` +
                `<td>${posSelect(it.part_of_speech)}</td><td>${groupSelect(it.verb_group)}</td><td>${inp('dict_form', it.dict_form)}</td>`;
        } else {
            html += `<td>${inp('pattern', it.pattern)}</td><td>${inp('meaning', it.meaning)}</td><td>${inp('connection', it.connection)}</td>` +
                `<td>${inp('example_jp', it.example_jp)}</td><td>${inp('example_tw', it.example_tw)}</td>`;
        }
        if (withLevel) html += `<td>${levelSelect(it.level)}</td>`;
        html += '</tr>';
    });
    table.innerHTML = html;
    document.getElementById('previewBox').style.display = 'block';
    document.getElementById('previewBox').scrollIntoView({ behavior: 'smooth' });
}

function toggleAll(box) {
    document.querySelectorAll('#previewTable .pick').forEach(c => c.checked = box.checked);
}

function collectFields(container) {
    const obj = {};
    container.querySelectorAll('[data-f]').forEach(el => obj[el.dataset.f] = el.value.trim());
    return obj;
}

function savePreview() {
    const items = [];
    document.querySelectorAll('#previewTable tr[data-i]').forEach(tr => {
        if (tr.querySelector('.pick').checked) items.push(collectFields(tr));
    });
    if (items.length === 0) return alert('沒有勾選任何項目。');
    showLoading('存檔中...');
    post({ action: 'save', lesson_id: LESSON_ID, page_type: previewType, items: JSON.stringify(items) }).then(d => {
        if (!d.success) { hideLoading(); return alert('存檔失敗：' + d.error); }
        location.reload();
    });
}

function editVocab(btn) {
    const tr = btn.closest('tr');
    const v = JSON.parse(tr.dataset.row);
    tr.innerHTML = `<td>${inp('word', v.word)}</td><td>${inp('reading', v.reading)}</td><td>${inp('meaning', v.meaning)}</td>` +
        `<td>${posSelect(v.part_of_speech)}${groupSelect(v.verb_group)}${inp('dict_form', v.dict_form, '辭書形')}${HAS_LEVEL.vocab ? levelSelect(v.level) : ''}</td>` +
        `<td style="white-space: nowrap;"><button class="btn btn-success btn-small" onclick="saveEdit(this, 'vocab')">存</button> ` +
        `<button class="btn btn-secondary btn-small" onclick="location.reload()">取消</button></td>`;
}

function editGrammar(btn) {
    const box = btn.closest('.grammar-item');
    const g = JSON.parse(box.dataset.row);
    box.innerHTML = `<div class="grammar-edit">
        <label>句型</label>${inp('pattern', g.pattern)}
        <label>說明</label>${inp('meaning', g.meaning)}
        <label>接續</label>${inp('connection', g.connection)}
        <label>課本例句</label>${inp('example_jp', g.example_jp)}
        <label>例句翻譯</label>${inp('example_tw', g.example_tw)}
        ${HAS_LEVEL.grammar ? `<label>級數</label>${levelSelect(g.level)}` : ''}
        <label>我的筆記 (上課重點、容易錯的地方)</label><textarea class="input-control" data-f="note">${escapeHtml(g.note)}</textarea>
        <div class="flex-row" style="margin-top: 10px;">
            <button class="btn btn-success btn-small" onclick="saveEdit(this, 'grammar')">存</button>
            <button class="btn btn-secondary btn-small" onclick="location.reload()">取消</button>
        </div></div>`;
}

function saveEdit(btn, type) {
    const box = btn.closest(type === 'vocab' ? 'tr' : '.grammar-item');
    const data = Object.assign({ action: 'update', page_type: type, id: box.dataset.id }, collectFields(box));
    post(data).then(d => {
        if (!d.success) return alert('存檔失敗：' + d.error);
        location.reload();
    });
}

function deleteItem(type, id, label) {
    if (!confirm(`確定刪除「${label}」？`)) return;
    post({ action: 'delete', page_type: type, id }).then(d => {
        if (!d.success) return alert('刪除失敗：' + d.error);
        location.reload();
    });
}

function deletePage(id) {
    if (!confirm('確定刪除這張照片？(已整理好的單字、句型不受影響)')) return;
    post({ action: 'delete_page', id }).then(d => {
        if (!d.success) return alert('刪除失敗：' + d.error);
        location.reload();
    });
}

function filterVocab(q) {
    q = q.trim().toLowerCase();
    document.querySelectorAll('#vocabTable tr[data-id]').forEach(tr => {
        tr.style.display = !q || tr.innerText.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>
</body>
</html>
