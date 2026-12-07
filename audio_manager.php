<?php
require_once 'db.php';

$successMessage = '';
$errorMessage = '';

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';

// 1. 刪除（單句或勾選的多句）。複習進度、封存、段落等靠 ON DELETE CASCADE 一起刪
if ($action === 'delete' || $action === 'delete_many') {
    $ids = $action === 'delete' ? [intval($_POST['delete_id'] ?? 0)] : array_map('intval', (array)($_POST['sentence_ids'] ?? []));
    $ids = array_values(array_filter($ids, fn($id) => $id > 0));
    if ($ids) {
        try {
            $pdo->beginTransaction();
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("DELETE FROM user_progress WHERE sentence_id IN ($in)")->execute($ids);
            $st = $pdo->prepare("DELETE FROM sentences WHERE id IN ($in) AND target_lang = ?");
            $st->execute(array_merge($ids, [CURRENT_LANG]));
            $pdo->commit();
            $successMessage = "已刪除 " . $st->rowCount() . " 句。如果這些句子練的單字或句型沒有別的句子了，可以到「去補句」重新產生。";
        } catch (Exception $e) {
            $pdo->rollBack();
            $errorMessage = "刪除失敗：" . $e->getMessage();
        }
    } else {
        $errorMessage = "請先勾選要刪除的句子。";
    }
}

// 2. 批次移動課程
if ($action === 'move_lessons') {
    $moveIds = array_values(array_filter(array_map('intval', (array)($_POST['sentence_ids'] ?? [])), fn($id) => $id > 0));
    $targetLessonId = intval($_POST['target_lesson_id'] ?? 0);

    if (!empty($moveIds) && $targetLessonId > 0) {
        try {
            $placeholders = implode(',', array_fill(0, count($moveIds), '?'));
            $stmt = $pdo->prepare("UPDATE sentences SET lesson_id = ? WHERE id IN ($placeholders) AND target_lang = ?");
            $stmt->execute(array_merge([$targetLessonId], $moveIds, [CURRENT_LANG]));
            $successMessage = "已把 " . count($moveIds) . " 句移到新課程。";
        } catch (Exception $e) {
            $errorMessage = "移動失敗：" . $e->getMessage();
        }
    } else {
        $errorMessage = "請選擇要移動的句子與目標課程。";
    }
}

// 3. 修改一句的日文或中文（AJAX）。日文改了就沒有原本的假名標注，只存純文字
if ($action === 'edit') {
    header('Content-Type: application/json; charset=utf-8');
    $id = intval($_POST['sentence_id'] ?? 0);
    $jp = trim($_POST['jp_plain'] ?? '');
    $tw = trim($_POST['tw_translation'] ?? '');
    try {
        $st = $pdo->prepare("SELECT jp_plain, jp_html FROM sentences WHERE id = ? AND target_lang = ?");
        $st->execute([$id, CURRENT_LANG]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $jp === '') throw new Exception('找不到這句，或日文是空的');
        $html = ($jp === trim($row['jp_plain'])) ? $row['jp_html'] : htmlspecialchars($jp, ENT_QUOTES, 'UTF-8');
        $pdo->prepare("UPDATE sentences SET jp_plain = ?, jp_html = ?, tw_translation = ? WHERE id = ?")->execute([$jp, $html, $tw, $id]);
        if ($jp !== trim($row['jp_plain'])) amSentenceChanged($pdo, $id);
        echo json_encode(['success' => true, 'jp_html' => $html, 'tw' => $tw, 'ruby_lost' => $html !== $row['jp_html'], 'audio_missing' => amAudioMissing($pdo, $jp, $html)], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 3a. AI 依建議修改一句（只回傳預覽，不存）；apply_fix 把預覽存進去
if ($action === 'ai_fix' || $action === 'apply_fix') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $id = intval($_POST['sentence_id'] ?? 0);
        $st = $pdo->prepare("SELECT s.jp_plain, s.tw_translation, l.title FROM sentences s LEFT JOIN lessons l ON l.id = s.lesson_id WHERE s.id = ? AND s.target_lang = ?");
        $st->execute([$id, CURRENT_LANG]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new Exception('找不到這一句');
        if ($action === 'ai_fix') {
            require_once 'AiService.php';
            $ai = new AiService($config);
            $fix = $ai->fixSentence(trim($row['jp_plain']), trim((string)$row['tw_translation']), trim($_POST['reason'] ?? '日文不自然或中文翻譯不對'), (string)$row['title']);
            echo json_encode(['success' => true] + $fix, JSON_UNESCAPED_UNICODE);
        } else {
            $plain = trim($_POST['jp_plain'] ?? '');
            $html = strip_tags((string)($_POST['jp_html'] ?? ''), '<ruby><rt>');
            $tw = trim($_POST['tw'] ?? '');
            if ($plain === '') throw new Exception('日文是空的');
            if ($html === '') $html = htmlspecialchars($plain, ENT_QUOTES, 'UTF-8');
            $pdo->prepare("UPDATE sentences SET jp_plain = ?, jp_html = ?, tw_translation = ? WHERE id = ?")->execute([$plain, $html, $tw, $id]);
            if ($plain !== trim($row['jp_plain'])) amSentenceChanged($pdo, $id);
            echo json_encode(['success' => true, 'jp_html' => $html, 'tw' => $tw, 'audio_missing' => amAudioMissing($pdo, $plain, $html)], JSON_UNESCAPED_UNICODE);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 3d. 動詞變化形分類：AI 判斷每句練哪種變化，確認後搬到「動詞變化語感」課本的對應課程
$VERB_FORM_BOOK = '動詞變化語感';
$VERB_FORMS = [
    'te_request' => 'て形・〜てください（請求）',
    'te_other'   => 'て形・其他（〜ています、〜てもいい、〜てから…）',
    'dict'       => '辭書形（〜ことができます、〜前に、〜ことです…）',
    'nai'        => 'ない形（〜ないでください、〜なければ…）',
    'ta'         => 'た形（〜たことがあります、〜たほうがいい…）',
    'masu'       => 'ます形（〜ませんか、〜ましょう、〜たいです…）',
    'volitional' => '意向形（〜よう、〜おうと思います…）',
    'potential'  => '可能形（〜られます、〜えます…）',
    'none'       => '不是動詞變化練習（留在原課）',
];
if ($action === 'ai_classify_forms' || $action === 'move_by_forms') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $lid = intval($_POST['lesson_id'] ?? 0);
        $st = $pdo->prepare("SELECT id FROM lessons WHERE id = ? AND target_lang = ?");
        $st->execute([$lid, CURRENT_LANG]);
        if (!$st->fetchColumn()) throw new Exception('找不到這一課');

        if ($action === 'ai_classify_forms') {
            require_once 'AiService.php';
            $ss = $pdo->prepare("SELECT id, jp_plain FROM sentences WHERE lesson_id = ? AND target_lang = ? AND jp_plain <> '' ORDER BY sort_order, id");
            $ss->execute([$lid, CURRENT_LANG]);
            $smap = [];
            foreach ($ss->fetchAll(PDO::FETCH_ASSOC) as $r) $smap[(int)$r['id']] = trim($r['jp_plain']);
            if (!$smap) throw new Exception('這一課還沒有句子');
            $labels = array_map(fn($l) => preg_replace('/（.*$/u', '', $l) . ' ' . (preg_match('/（(.*)）/u', $l, $m) ? $m[1] : ''), $VERB_FORMS);
            $ai = new AiService($config);
            $result = [];
            foreach (array_chunk($smap, 60, true) as $chunk) {
                $result += $ai->classifyVerbForms($chunk, $labels);
                for ($retry = 0; $retry < 2; $retry++) {
                    $missing = array_diff_key($chunk, $result);
                    if (!$missing) break;
                    $result += $ai->classifyVerbForms($missing, $labels);
                }
            }
            echo json_encode(['success' => true, 'lesson' => $lid, 'items' => $result], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // move_by_forms：forms[句子ID] = 類別代號；none 不搬
        $forms = (array)($_POST['forms'] ?? []);
        $pdo->beginTransaction();
        $bk = $pdo->prepare("SELECT id FROM textbooks WHERE title = ? AND target_lang = ? LIMIT 1");
        $bk->execute([$VERB_FORM_BOOK, CURRENT_LANG]);
        $bookId = (int)$bk->fetchColumn();
        if (!$bookId) {
            $pdo->prepare("INSERT INTO textbooks (target_lang, title) VALUES (?, ?)")->execute([CURRENT_LANG, $VERB_FORM_BOOK]);
            $bookId = (int)$pdo->lastInsertId();
        }
        $findLesson = $pdo->prepare("SELECT id FROM lessons WHERE textbook_id = ? AND title = ? AND target_lang = ? LIMIT 1");
        $newLesson = $pdo->prepare("INSERT INTO lessons (target_lang, textbook_id, title, description) VALUES (?, ?, ?, '動詞變化語感練習句')");
        $maxSort = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM sentences WHERE lesson_id = ?");
        $move = $pdo->prepare("UPDATE sentences SET lesson_id = ?, sort_order = ? WHERE id = ? AND lesson_id = ? AND target_lang = ?");
        $lessonOf = [];
        $moved = [];
        foreach ($forms as $sid => $form) {
            $form = (string)$form;
            if (!isset($VERB_FORMS[$form]) || $form === 'none') continue;
            if (!isset($lessonOf[$form])) {
                $title = preg_replace('/（.*$/u', '', $VERB_FORMS[$form]);
                $findLesson->execute([$bookId, $title, CURRENT_LANG]);
                $toId = (int)$findLesson->fetchColumn();
                if (!$toId) { $newLesson->execute([CURRENT_LANG, $bookId, $title]); $toId = (int)$pdo->lastInsertId(); }
                $maxSort->execute([$toId]);
                $lessonOf[$form] = ['id' => $toId, 'title' => $title, 'sort' => (int)$maxSort->fetchColumn()];
            }
            $lessonOf[$form]['sort'] += 10;
            $move->execute([$lessonOf[$form]['id'], $lessonOf[$form]['sort'], (int)$sid, $lid, CURRENT_LANG]);
            if ($move->rowCount()) $moved[$lessonOf[$form]['title']] = ($moved[$lessonOf[$form]['title']] ?? 0) + 1;
        }
        $pdo->commit();
        $parts = [];
        foreach ($moved as $t => $n) $parts[] = "{$t} {$n} 句";
        echo json_encode(['success' => true, 'total' => array_sum($moved), 'message' => $moved ? '已搬到「' . $VERB_FORM_BOOK . '」：' . implode('、', $parts) . '。' : '沒有搬任何句子。'], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 3b. 請 AI 評估一課的句子值不值得練（AJAX）
if ($action === 'ai_evaluate') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        require_once 'AiService.php';
        $lid = intval($_POST['lesson_id'] ?? 0);
        $st = $pdo->prepare("SELECT title FROM lessons WHERE id = ? AND target_lang = ?");
        $st->execute([$lid, CURRENT_LANG]);
        $title = $st->fetchColumn();
        if ($title === false) throw new Exception('找不到這一課');

        // 已複習次數：有作答紀錄表就用它，沒有就用 user_progress 的連續答對次數
        $reviewSql = "(SELECT COUNT(*) FROM review_logs rl WHERE rl.sentence_id = s.id AND rl.user_id = ?)";
        try { $pdo->query("SELECT 1 FROM review_logs LIMIT 1"); }
        catch (PDOException $e) { $reviewSql = "(SELECT COALESCE(SUM(up.repetitions), 0) FROM user_progress up WHERE up.sentence_id = s.id AND up.user_id = ?)"; }
        $ss = $pdo->prepare("SELECT s.id, s.jp_plain, s.tw_translation, s.is_drill, s.base_sentence, s.drill_cue, {$reviewSql} AS reviews
            FROM sentences s WHERE s.lesson_id = ? AND s.target_lang = ? AND s.jp_plain <> '' ORDER BY s.sort_order, s.id");
        $ss->execute([CURRENT_USER_ID, $lid, CURRENT_LANG]);
        $smap = [];
        foreach ($ss->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $smap[(int)$r['id']] = ['jp' => trim($r['jp_plain']), 'tw' => trim((string)$r['tw_translation']), 'reviews' => (int)$r['reviews'],
                'drill' => (int)$r['is_drill'] === 1, 'base' => trim((string)$r['base_sentence']), 'cue' => trim((string)$r['drill_cue'])];
        }
        if (!$smap) throw new Exception('這一課還沒有句子');

        // 課本單字和句型（沒有課本資料表就略過）
        $info = '';
        try {
            $vs = $pdo->prepare("SELECT word FROM lesson_vocab WHERE lesson_id = ?");
            $vs->execute([$lid]);
            $gs = $pdo->prepare("SELECT pattern FROM lesson_grammar WHERE lesson_id = ?");
            $gs->execute([$lid]);
            $words = $vs->fetchAll(PDO::FETCH_COLUMN);
            $patterns = $gs->fetchAll(PDO::FETCH_COLUMN);
            if ($words) $info .= '單字：' . implode('、', $words) . "\n";
            if ($patterns) $info .= '句型：' . implode('／', $patterns);
        } catch (PDOException $e) {}

        $focus = mb_substr(trim((string)($_POST['focus'] ?? '')), 0, 300);
        $ai = new AiService($config);
        $result = [];
        // 句子多時分批，每批 40 句（重複只會在同一批裡比對）。AI 有時會漏回幾句，漏掉的再問一次，最多補 2 次
        foreach (array_chunk($smap, 40, true) as $chunk) {
            $result += $ai->evaluateLessonSentences($chunk, $title, trim($info), $focus);
            for ($retry = 0; $retry < 2; $retry++) {
                $missing = array_diff_key($chunk, $result);
                if (!$missing) break;
                $result += $ai->evaluateLessonSentences($missing, $title, trim($info), $focus);
            }
        }
        echo json_encode(['success' => true, 'lesson' => $lid, 'total' => count($smap), 'items' => $result, 'focus' => $focus, 'at' => date('Y-m-d H:i')], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 3c. 請 AI 評估整個句庫（AJAX）
if ($action === 'ai_overall') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        require_once 'AiService.php';
        try {
            $ls = $pdo->prepare("SELECT l.id, l.title, t.title AS book FROM lessons l LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? ORDER BY l.textbook_id IS NULL, l.textbook_id, l.id");
            $ls->execute([CURRENT_LANG]);
        } catch (PDOException $e) {
            $ls = $pdo->prepare("SELECT id, title, NULL AS book FROM lessons WHERE target_lang = ? ORDER BY id");
            $ls->execute([CURRENT_LANG]);
        }
        $lessonRows = $ls->fetchAll(PDO::FETCH_ASSOC);

        // 每句的複習次數與平均評分（有作答紀錄表才有）
        $stats = [];
        try {
            $rs = $pdo->prepare("SELECT rl.sentence_id, COUNT(*) AS n, AVG(rl.score) AS avg FROM review_logs rl JOIN sentences s ON s.id = rl.sentence_id WHERE rl.user_id = ? AND s.target_lang = ? GROUP BY rl.sentence_id");
            $rs->execute([CURRENT_USER_ID, CURRENT_LANG]);
            foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) $stats[(int)$r['sentence_id']] = $r;
        } catch (PDOException $e) {}

        $ss = $pdo->prepare("SELECT id, lesson_id, jp_plain, is_drill FROM sentences WHERE target_lang = ? AND jp_plain <> '' ORDER BY lesson_id, sort_order, id");
        $ss->execute([CURRENT_LANG]);
        $byLesson = [];
        foreach ($ss->fetchAll(PDO::FETCH_ASSOC) as $r) $byLesson[(int)$r['lesson_id']][] = $r;
        if (!$byLesson) throw new Exception('句庫裡還沒有句子');

        $vocabOf = $grammarOf = null;
        try {
            $vocabOf = $pdo->prepare("SELECT word FROM lesson_vocab WHERE lesson_id = ?");
            $grammarOf = $pdo->prepare("SELECT pattern FROM lesson_grammar WHERE lesson_id = ?");
            $pdo->query("SELECT 1 FROM lesson_vocab LIMIT 1");
        } catch (PDOException $e) { $vocabOf = $grammarOf = null; }

        $MAX_PER_LESSON = 80; // 一課太多句時只給 AI 看前 80 句，另外告訴它總數
        $parts = [];
        $ids = [];
        foreach ($lessonRows as $l) {
            $lid = (int)$l['id'];
            $rows = $byLesson[$lid] ?? [];
            if (!$rows) continue;
            $ids[] = $lid;
            $head = "## 課程 {$lid}：" . ($l['book'] ? "{$l['book']} " : '未指定課本 ') . $l['title'] . "（共 " . count($rows) . " 句";
            $practiced = count(array_filter($rows, fn($r) => isset($stats[(int)$r['id']])));
            $head .= "，練過 {$practiced} 句）";
            $lines = [$head];
            if ($vocabOf) {
                $vocabOf->execute([$lid]); $grammarOf->execute([$lid]);
                $w = $vocabOf->fetchAll(PDO::FETCH_COLUMN); $g = $grammarOf->fetchAll(PDO::FETCH_COLUMN);
                if ($w) $lines[] = '課本單字：' . implode('、', $w);
                if ($g) $lines[] = '課本句型：' . implode('／', $g);
            }
            foreach (array_slice($rows, 0, $MAX_PER_LESSON) as $r) {
                $st = $stats[(int)$r['id']] ?? null;
                $lines[] = '- ' . ($r['is_drill'] ? '[FSI] ' : '') . trim($r['jp_plain']) . '｜' . ($st ? (int)$st['n'] : 0) . '｜' . ($st ? number_format((float)$st['avg'], 1) : '-');
            }
            if (count($rows) > $MAX_PER_LESSON) $lines[] = '（其餘 ' . (count($rows) - $MAX_PER_LESSON) . ' 句省略）';
            $parts[] = implode("\n", $lines);
        }

        $ai = new AiService($config);
        $report = $ai->evaluateWholeLibrary(implode("\n\n", $parts), $ids);
        $titles = [];
        foreach ($lessonRows as $l) $titles[(int)$l['id']] = ($l['book'] ? $l['book'] . ' ' : '') . $l['title'];
        foreach ($report['lessons'] as &$lr) { $lr['title'] = $titles[$lr['lesson_id']] ?? ''; $lr['count'] = count($byLesson[$lr['lesson_id']] ?? []); }
        unset($lr);
        foreach ($report['tasks'] as &$tk) $tk['lesson_title'] = $titles[$tk['lesson_id']] ?? '';
        unset($tk);
        $report['total'] = array_sum(array_map('count', $byLesson));
        $report['at'] = date('Y-m-d H:i');
        echo json_encode(['success' => true, 'report' => $report], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 刪除、移動完導回同一頁（GET），重新整理時才不會重送表單（例如變成「已刪除 0 句」）
if (in_array($action, ['delete', 'delete_many', 'move_lessons'], true)) {
    $back = $_SERVER['HTTP_REFERER'] ?? '';
    $q = parse_url($back, PHP_URL_QUERY) ?: '';
    parse_str($q, $params);
    unset($params['msg'], $params['err']);
    if ($successMessage) $params['msg'] = $successMessage;
    if ($errorMessage) $params['err'] = $errorMessage;
    header('Location: audio_manager.php?' . http_build_query($params));
    exit;
}
if (!$successMessage && isset($_GET['msg'])) $successMessage = mb_substr((string)$_GET['msg'], 0, 200);
if (!$errorMessage && isset($_GET['err'])) $errorMessage = mb_substr((string)$_GET['err'], 0, 200);

// 4. 目前語言的課程（有課本的依課本分組）
try {
    try {
        $stmtL = $pdo->prepare("SELECT l.*, t.title AS book_title FROM lessons l LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ? ORDER BY l.textbook_id IS NULL, l.textbook_id, l.id");
        $stmtL->execute([CURRENT_LANG]);
    } catch (PDOException $e) { // 還沒建課本資料表
        $stmtL = $pdo->prepare("SELECT *, NULL AS book_title FROM lessons WHERE target_lang = ? ORDER BY id ASC");
        $stmtL->execute([CURRENT_LANG]);
    }
    $lessons = $stmtL->fetchAll(PDO::FETCH_ASSOC);
    $lessonMap = [];
    $lessonGroups = [];
    foreach ($lessons as $l) {
        $lessonMap[$l['id']] = $l['title'];
        $lessonGroups[$l['book_title'] ?? '未指定課本'][] = $l;
    }
} catch (Exception $e) {
    die("課程讀取失敗：" . $e->getMessage());
}

// 5. 篩選條件（改了下拉選單就自動套用）
$filterLesson = intval($_GET['lesson'] ?? 0);
// 舊網址用 lesson_ids[]，取第一個
if (!$filterLesson && !empty($_GET['lesson_ids'])) {
    $old = array_filter(array_map('intval', (array)$_GET['lesson_ids']));
    $filterLesson = $old ? (int)reset($old) : 0;
}
if (!isset($lessonMap[$filterLesson])) $filterLesson = 0;
$lessonFilterSql = $filterLesson ? " AND s.lesson_id = {$filterLesson} " : "";

$fsiFilter = $_GET['fsi_filter'] ?? 'all';
$fsiFilterSql = $fsiFilter === 'base' ? " AND s.is_drill = 0 " : ($fsiFilter === 'drill' ? " AND s.is_drill = 1 " : "");

// 封存是每個使用者、每個模式各自的
$archiveModeNames = ['listening' => '聽力', 'speaking' => '口說', 'output' => '輸出', 'fsi' => 'FSI'];
$archiveFilter = $_GET['archive_filter'] ?? 'all';
if ($archiveFilter !== 'all' && $archiveFilter !== 'any' && !isset($archiveModeNames[$archiveFilter])) $archiveFilter = 'all';
$archiveUid = (int)CURRENT_USER_ID;
$archiveFilterSql = "";
if ($archiveFilter === 'any') {
    $archiveFilterSql = " AND EXISTS (SELECT 1 FROM sentence_archives sa2 WHERE sa2.sentence_id = s.id AND sa2.user_id = {$archiveUid}) ";
} elseif ($archiveFilter !== 'all') {
    $archiveFilterSql = " AND EXISTS (SELECT 1 FROM sentence_archives sa2 WHERE sa2.sentence_id = s.id AND sa2.user_id = {$archiveUid} AND sa2.review_mode = '{$archiveFilter}') ";
}

$audioFilter = $_GET['audio'] ?? 'all';
if (!in_array($audioFilter, ['all', 'missing', 'ready'], true)) $audioFilter = 'all';

$sortOption = $_GET['sort'] ?? 'id_desc';
$orderBySql = "ORDER BY s.id DESC";
if ($sortOption === 'score_desc') $orderBySql = "ORDER BY speak_score DESC, s.id DESC";
elseif ($sortOption === 'score_asc') $orderBySql = "ORDER BY speak_score IS NULL, speak_score ASC, s.id DESC";
elseif ($sortOption === 'lesson') $orderBySql = "ORDER BY s.lesson_id ASC, s.sort_order ASC, s.id ASC";
else $sortOption = 'id_desc';

// 6. 取得資料
try {
    $sql = "
        SELECT s.*,
        (SELECT MAX(ease_factor) FROM user_progress WHERE sentence_id = s.id AND review_mode = 'speaking' AND user_id = ?) as speak_score,
        (SELECT COUNT(*) FROM sentences WHERE base_sentence = s.jp_plain AND target_lang = ?) as has_fsi_drills,
        (SELECT GROUP_CONCAT(sa.review_mode) FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = ?) as archived_modes
        FROM sentences s
        WHERE s.target_lang = ?
        {$lessonFilterSql} {$fsiFilterSql} {$archiveFilterSql}
        {$orderBySql}
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([CURRENT_USER_ID, CURRENT_LANG, CURRENT_USER_ID, CURRENT_LANG]);
    $sentences = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $cachedRecords = $pdo->query("SELECT text_hash FROM audio_cache")->fetchAll(PDO::FETCH_COLUMN);
    $cachedHashes = array_flip($cachedRecords);

    // 實際綁定的切割段落 (如果有)
    $sentenceIds = array_column($sentences, 'id');
    $segmentsGrouped = [];
    if (!empty($sentenceIds)) {
        $inIds = implode(',', array_map('intval', $sentenceIds));
        $stmtSeg = $pdo->query("SELECT * FROM sentence_segments WHERE sentence_id IN ($inIds) ORDER BY sentence_id, segment_order ASC");
        while ($seg = $stmtSeg->fetch(PDO::FETCH_ASSOC)) {
            $segmentsGrouped[$seg['sentence_id']][] = $seg;
        }
    }
} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}

// 7. 動態切分演算法 (用來檢測未綁定音檔的預設狀態)
function getChunks($text, $lang) {
    if ($lang === 'en') {
        $rawChunks = preg_split('/(?<=[.,?!;:]\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $rawChunks = array_values(array_filter(array_map('trim', $rawChunks), fn($c) => mb_strlen($c, 'UTF-8') > 0));

        $chunks = [];
        foreach ($rawChunks as $rawChunk) {
            $wordCount = str_word_count($rawChunk);
            if ($wordCount > 4) {
                $subChunks = preg_split('/(?=\b(?:and|but|or|because|so|that|which|who|where|when|if|although|while|to|for|with|in|on|at|about|as)\b)/ui', $rawChunk, -1, PREG_SPLIT_NO_EMPTY);
                $currentStr = "";
                foreach ($subChunks as $i => $piece) {
                    $piece = trim($piece);
                    $currentStr .= ($currentStr === "" ? "" : " ") . $piece;
                    $currentWordCount = str_word_count($currentStr);
                    if ($i === count($subChunks) - 1 || $currentWordCount >= 3) {
                        $chunks[] = trim($currentStr);
                        $currentStr = "";
                    }
                }
            } else {
                $chunks[] = $rawChunk;
            }
        }
        return array_values(array_filter($chunks, fn($c) => mb_strlen($c, 'UTF-8') > 0));
    } else {
        $rawChunks = preg_split('/(?<=[、。？！\s　])/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $rawChunks = array_values(array_filter(array_map('trim', $rawChunks), fn($c) => mb_strlen($c, 'UTF-8') > 0));

        if (count($rawChunks) === 1 && mb_strlen($text, 'UTF-8') > 10) {
            $subChunks = preg_split('/(?<=[はがをにでて])/u', $text, -1, PREG_SPLIT_NO_EMPTY);
            $chunks = [];
            $currentStr = "";
            $subCount = count($subChunks);
            for ($i = 0; $i < $subCount; $i++) {
                $currentStr .= $subChunks[$i];
                if ($i === $subCount - 1 || mb_strlen($currentStr, 'UTF-8') >= 3) {
                    $chunks[] = trim($currentStr);
                    $currentStr = "";
                }
            }
            return array_values(array_filter($chunks, fn($c) => mb_strlen($c, 'UTF-8') > 0));
        }
        return $rawChunks;
    }
}

// 一句要準備的音檔：整句，句子長的話再加上每一段。hash 跟 api.php 用同一套算法（日文有標假名時是 SSML）
function amAudioPieces(PDO $pdo, $text, $html) {
    require_once __DIR__ . '/tts_ruby.php';
    $pieces = [];
    $texts = [$text];
    $chunks = getChunks($text, CURRENT_LANG);
    if (count($chunks) > 1) $texts = array_merge($texts, $chunks);
    foreach ($texts as $t) {
        $pieces[] = ['text' => $t, 'html' => $html, 'hash' => ttsCacheKey($pdo, $t, TTS_LANG_CODE, $html, '', true)[1]];
    }
    return $pieces;
}

// 還沒生成的音檔（看快取表或實體檔案）
function amAudioMissing(PDO $pdo, $text, $html) {
    $out = [];
    $st = $pdo->prepare("SELECT 1 FROM audio_cache WHERE text_hash = ?");
    foreach (amAudioPieces($pdo, $text, $html) as $p) {
        $st->execute([$p['hash']]);
        if (!$st->fetchColumn() && !file_exists(__DIR__ . '/audio/' . $p['hash'] . '.mp3')) $out[] = ['text' => $p['text'], 'html' => $p['html']];
    }
    return $out;
}

// 句子內容改了：舊的換情境題（還沒看過的）和深度解析快取都是照舊句子做的，清掉讓它重新產生
function amSentenceChanged(PDO $pdo, $id) {
    try { $pdo->prepare("DELETE FROM output_variants WHERE sentence_id = ? AND seen_at IS NULL")->execute([$id]); } catch (PDOException $e) {}
    try { $pdo->prepare("UPDATE sentences SET ai_grammar_analysis = NULL WHERE id = ?")->execute([$id]); } catch (PDOException $e) {}
}

// 8. 數據分析與狀態盤點
$allUniqueTexts = [];
$tableData = [];
$localCacheCount = 0;

foreach ($sentences as $s) {
    $text = trim($s['jp_plain']);
    if (empty($text)) continue;
    
    $isReady = true;
    $missingCount = 0;

    foreach (amAudioPieces($pdo, $text, (string)$s['jp_html']) as $piece) {
        if (!isset($cachedHashes[$piece['hash']])) {
            $allUniqueTexts[$piece['hash']] = ['text' => $piece['text'], 'html' => $piece['html']];
            $isReady = false;
            $missingCount++;
        } else {
            $localCacheCount++;
        }
    }

    $tableData[] = [
        'id' => $s['id'],
        'lesson_id' => $s['lesson_id'],
        'jp_html' => $s['jp_html'],
        'jp_plain' => $text,
        'tw_translation' => $s['tw_translation'],
        'is_ready' => $isReady,
        'missing_count' => $missingCount,
        // 新增：將 FSI 提示詞也納入搜尋範圍
        'search_text' => strtolower(strip_tags($s['jp_html']) . ' ' . $s['tw_translation'] . ' ' . ($s['drill_cue'] ?? '')),
        'speak_score' => $s['speak_score'], 
        'segments' => $segmentsGrouped[$s['id']] ?? [],
        'is_drill' => $s['is_drill'],
        'drill_cue' => $s['drill_cue'],
        'has_fsi_drills' => $s['has_fsi_drills'],
        'archived_modes' => array_values(array_intersect(array_keys($archiveModeNames), explode(',', (string)$s['archived_modes'])))
    ];
}

$missingTasks = array_values($allUniqueTexts);
$readyCount = count(array_filter($tableData, fn($t) => $t['is_ready']));
$totalCount = count($tableData);
// 語音狀態篩選（要先算過語音才知道）
if ($audioFilter !== 'all') {
    $tableData = array_values(array_filter($tableData, fn($t) => $audioFilter === 'ready' ? $t['is_ready'] : !$t['is_ready']));
}
$PAGE = 50; // 一次先顯示 50 句，其餘按「再顯示」
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $langName ?>句子管理 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; line-height: 1.5; padding-bottom: 90px; }
        .container { max-width: 1000px; margin: 24px auto; padding: 0 16px; }
        .alert { padding: 10px 14px; border-radius: 4px; margin-bottom: 14px; font-size: 0.92rem; font-weight: 600; border-left: 4px solid transparent; }
        .alert-success { background: rgba(54, 179, 126, 0.15); color: #57d9a3; border-left-color: var(--success-color); }
        .alert-error { background: rgba(255, 86, 48, 0.15); color: #ff8f73; border-left-color: var(--danger-color); }
        .page-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; flex-wrap: wrap; margin-bottom: 12px; }
        .page-head h1 { font-size: 1.3rem; margin: 0; }
        .page-head a { font-size: 0.88rem; color: var(--primary-color); text-decoration: none; }
        .panel { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 12px 16px; margin-bottom: 12px; }
        .audio-bar { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 0.9rem; color: var(--text-muted); }
        .audio-bar b { color: var(--text-main); }
        .audio-bar .miss { color: #ff8f73; }
        .btn { padding: 7px 14px; border-radius: 4px; font-weight: 600; cursor: pointer; border: 1px solid transparent; font-size: 0.88rem; font-family: inherit; background: var(--light-bg-1); color: var(--text-main); }
        .btn:disabled { opacity: 0.5; cursor: not-allowed; }
        .btn-primary { background: var(--primary-color); color: #121212; }
        .btn-fsi { background: var(--btn-hard); color: #121212; }
        .btn-danger { background: transparent; color: #ff8f73; border-color: var(--border-color); }
        .btn-ghost { background: transparent; color: var(--text-muted); border-color: var(--border-color); }
        .filters { display: grid; grid-template-columns: 2fr 1fr 1fr 1fr 1fr; gap: 8px; }
        .filters label { display: block; font-size: 0.75rem; color: var(--text-muted); font-weight: 600; margin-bottom: 3px; }
        .filters .search { grid-column: 1 / -1; }
        .input-control { width: 100%; box-sizing: border-box; padding: 7px 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.9rem; font-family: inherit; }
        .list-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 0.88rem; color: var(--text-muted); margin: 14px 2px 6px; }
        .list-head label { display: inline-flex; align-items: center; gap: 6px; cursor: pointer; color: var(--text-main); font-weight: 600; }
        .linkish { background: none; border: none; color: var(--primary-color); cursor: pointer; font-size: 0.85rem; padding: 0; font-family: inherit; }
        .row { display: grid; grid-template-columns: 24px 1fr auto; gap: 10px; align-items: start; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 10px 12px; margin-bottom: 6px; }
        .row.checked { border-color: var(--primary-color); background: rgba(76, 154, 255, 0.06); }
        .row input[type=checkbox] { width: 16px; height: 16px; margin-top: 4px; cursor: pointer; }
        .jp { font-size: 1.08rem; font-weight: 500; }
        .tw { font-size: 0.88rem; color: var(--text-muted); }
        .chips { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 5px; }
        .chip { font-size: 0.72rem; font-weight: 600; padding: 1px 7px; border-radius: 10px; background: var(--light-bg-1); color: var(--text-muted); white-space: nowrap; border: 1px solid transparent; font-family: inherit; }
        .chip.lesson { background: var(--badge-bg); color: var(--primary-color); }
        .chip.good { background: rgba(54, 179, 126, 0.15); color: #57d9a3; }
        .chip.mid { background: rgba(255, 171, 0, 0.15); color: #ffc400; }
        .chip.bad { background: rgba(255, 86, 48, 0.15); color: #ff8f73; }
        .chip.archived { border: 1px dashed var(--text-muted); cursor: pointer; background: transparent; }
        .chip.archived:hover { color: #ff8f73; border-color: #ff8f73; }
        .actions { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; }
        .actions .btn { padding: 4px 9px; font-size: 0.8rem; }
        .edit-box { display: none; margin-top: 6px; }
        .row.editing .edit-box { display: block; }
        .row.editing .view { display: none; }
        .edit-box textarea, .edit-box input { margin-bottom: 6px; }
        .edit-note { font-size: 0.75rem; color: var(--text-muted); margin-bottom: 6px; }
        .segs { font-size: 0.8rem; color: var(--text-muted); margin-top: 4px; }
        .segs summary { cursor: pointer; }
        .chip.ai { border: 1px solid currentColor; }
        .fix-box { margin-top: 8px; padding: 8px 10px; border: 1px dashed var(--btn-hard); border-radius: 6px; background: rgba(255, 171, 0, 0.06); }
        .fix-box .label { font-size: 0.75rem; color: #ffc400; font-weight: 700; margin-bottom: 2px; }
        .fix-box .btns { margin-top: 6px; display: flex; gap: 6px; }
        .fix-box .btn { padding: 4px 10px; font-size: 0.8rem; }
        .report { margin-top: 10px; font-size: 0.92rem; }
        .report summary { margin-bottom: 6px; }
        .report .score { font-size: 1.6rem; font-weight: 700; color: var(--primary-color); margin-right: 8px; }
        .report h3 { font-size: 0.95rem; margin: 14px 0 4px; }
        .report ul, .report ol { margin: 0; padding-left: 20px; }
        .report li { margin-bottom: 2px; }
        .report table { width: 100%; border-collapse: collapse; margin-top: 4px; font-size: 0.88rem; }
        .report td { padding: 6px 4px; border-top: 1px solid var(--border-color); vertical-align: top; }
        .report td a { color: var(--primary-color); text-decoration: none; white-space: nowrap; }
        .form-pick { margin-top: 6px; font-size: 0.8rem; color: var(--text-muted); display: flex; align-items: center; gap: 6px; }
        .form-pick select { width: auto; max-width: 100%; padding: 3px 6px; font-size: 0.8rem; }
        .form-pick select.none { opacity: 0.6; }
        .tasks { display: grid; gap: 8px; margin-top: 6px; }
        .task { border: 1px solid var(--border-color); border-radius: 6px; padding: 10px 12px; background: var(--light-bg-2); }
        .task.done { opacity: 0.55; }
        .task-head { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; font-weight: 600; }
        .task form { margin-top: 8px; display: grid; grid-template-columns: 2fr 70px auto; gap: 6px; }
        .task form .extra { grid-column: 1 / -1; }
        .task .row-btns { margin-top: 8px; display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
        .task .btn { padding: 5px 10px; font-size: 0.82rem; }
        @media (max-width: 720px) { .task form { grid-template-columns: 1fr 70px; } .task form button { grid-column: 1 / -1; } }
        .empty { text-align: center; color: var(--text-muted); padding: 30px; border: 1px dashed var(--border-color); border-radius: 6px; }
        .more { display: block; margin: 10px auto; }
        .progress-container { display: none; margin-top: 10px; }
        .progress-meta { display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 6px; }
        .progress-bar { height: 8px; background: var(--light-bg-1); border-radius: 4px; overflow: hidden; }
        .progress-fill { height: 100%; background: var(--success-color); width: 0%; transition: width 0.3s ease; }
        .log-box { margin-top: 10px; background: var(--light-bg-2); color: #57d9a3; font-family: monospace; font-size: 0.8rem; padding: 10px; border-radius: 4px; height: 110px; overflow-y: auto; }
        .bulk-bar { position: fixed; left: 0; right: 0; bottom: 0; background: var(--card-bg); border-top: 1px solid var(--border-color); box-shadow: 0 -2px 10px rgba(0,0,0,0.4); padding: 10px 16px; display: none; z-index: 100; }
        .bulk-bar.show { display: block; }
        .bulk-inner { max-width: 1000px; margin: 0 auto; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .bulk-inner .count { font-weight: 700; margin-right: auto; }
        .bulk-inner select { width: auto; max-width: 180px; }
        ruby { ruby-position: over; }
        rt { font-size: 0.6em; color: var(--primary-color); }
        @media (max-width: 720px) {
            .filters { grid-template-columns: 1fr 1fr; }
            .filters .lesson { grid-column: 1 / -1; }
            .row { grid-template-columns: 22px 1fr; }
            .actions { grid-column: 2; justify-content: flex-start; }
            .bulk-inner .count { width: 100%; }
            .bulk-inner select { flex: 1; max-width: none; }
        }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="container">
        <?php if ($successMessage): ?><div class="alert alert-success"><?= $h($successMessage) ?></div><?php endif; ?>
        <?php if ($errorMessage): ?><div class="alert alert-error"><?= $h($errorMessage) ?></div><?php endif; ?>

        <div class="page-head">
            <h1><?= $langName ?>句子管理</h1>
            <?php if ($filterLesson): ?>
                <a href="library_check.php?tab=coverage&amp;lesson=<?= $filterLesson ?>">這一課還缺哪些單字、句型？去補句</a>
            <?php else: ?>
                <a href="library_check.php">句庫健檢：找重複、缺漏</a>
            <?php endif; ?>
        </div>

        <div class="panel">
            <div class="audio-bar">
                <span>語音：<b><?= $readyCount ?></b> / <?= $totalCount ?> 句完整<?php if ($missingTasks): ?>，<span class="miss">缺 <?= count($missingTasks) ?> 段</span><?php endif; ?></span>
                <?php if ($missingTasks): ?>
                    <button id="btn-start" class="btn btn-primary" onclick="startBatchProcessing()">補齊語音（<?= count($missingTasks) ?> 段）</button>
                <?php else: ?>
                    <span>全部就緒</span>
                <?php endif; ?>
            </div>
            <div id="progress-area" class="progress-container">
                <div class="progress-meta"><span id="progress-text">準備啟動中...</span><span id="progress-percent">0%</span></div>
                <div class="progress-bar"><div id="progress-fill" class="progress-fill"></div></div>
                <div id="log-box" class="log-box"></div>
            </div>
        </div>

        <form method="GET" class="panel" id="filterForm">
            <div class="filters">
                <div class="lesson">
                    <label>課程</label>
                    <select name="lesson" class="input-control" onchange="this.form.submit()">
                        <option value="0">全部課程</option>
                        <?php foreach ($lessonGroups as $bookTitle => $group): ?>
                            <optgroup label="<?= $h($bookTitle) ?>">
                                <?php foreach ($group as $lesson): ?>
                                    <option value="<?= (int)$lesson['id'] ?>" <?= $filterLesson === (int)$lesson['id'] ? 'selected' : '' ?>><?= $h($lesson['title']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>排序</label>
                    <select name="sort" class="input-control" onchange="this.form.submit()">
                        <option value="id_desc" <?= $sortOption === 'id_desc' ? 'selected' : '' ?>>最新加入</option>
                        <option value="lesson" <?= $sortOption === 'lesson' ? 'selected' : '' ?>>依課程順序</option>
                        <option value="score_asc" <?= $sortOption === 'score_asc' ? 'selected' : '' ?>>口說最不熟</option>
                        <option value="score_desc" <?= $sortOption === 'score_desc' ? 'selected' : '' ?>>口說最熟</option>
                    </select>
                </div>
                <div>
                    <label>類型</label>
                    <select name="fsi_filter" class="input-control" onchange="this.form.submit()">
                        <option value="all" <?= $fsiFilter === 'all' ? 'selected' : '' ?>>全部</option>
                        <option value="base" <?= $fsiFilter === 'base' ? 'selected' : '' ?>>一般句子</option>
                        <option value="drill" <?= $fsiFilter === 'drill' ? 'selected' : '' ?>>舊 FSI 變形題</option>
                    </select>
                </div>
                <div>
                    <label>封存</label>
                    <select name="archive_filter" class="input-control" onchange="this.form.submit()">
                        <option value="all" <?= $archiveFilter === 'all' ? 'selected' : '' ?>>全部</option>
                        <option value="any" <?= $archiveFilter === 'any' ? 'selected' : '' ?>>有封存</option>
                        <?php foreach ($archiveModeNames as $modeKey => $modeLabel): ?>
                            <option value="<?= $modeKey ?>" <?= $archiveFilter === $modeKey ? 'selected' : '' ?>><?= $modeLabel ?>封存</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>語音</label>
                    <select name="audio" class="input-control" onchange="this.form.submit()">
                        <option value="all" <?= $audioFilter === 'all' ? 'selected' : '' ?>>全部</option>
                        <option value="missing" <?= $audioFilter === 'missing' ? 'selected' : '' ?>>缺語音</option>
                        <option value="ready" <?= $audioFilter === 'ready' ? 'selected' : '' ?>>語音完整</option>
                    </select>
                </div>
                <div class="search">
                    <input type="search" id="searchInput" class="input-control" placeholder="搜尋<?= $langName ?>、中文或 FSI 提示…" oninput="applyView()">
                </div>
            </div>
        </form>

        <?php if (!$filterLesson): ?>
        <div class="panel" id="overallPanel">
            <div class="audio-bar">
                <span id="overallIntro">讓 AI 看過整個句庫（各課句子和你的複習狀況），寫一份整體評估：哪些課要精簡、哪些要補、還缺什麼。</span>
                <button type="button" id="overallBtn" class="btn btn-primary" onclick="runOverall()">請 AI 評估整個句庫</button>
            </div>
            <div id="overallReport" style="display: none;"></div>
            <template id="lessonOptions">
                <option value="">選要放進哪一課…</option>
                <?php foreach ($lessonGroups as $bookTitle => $group): ?>
                    <optgroup label="<?= $h($bookTitle) ?>">
                        <?php foreach ($group as $lesson): ?>
                            <option value="<?= (int)$lesson['id'] ?>"><?= $h(($bookTitle !== '未指定課本' ? $bookTitle . ' ' : '') . $lesson['title']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </template>
        </div>
        <?php endif; ?>
        <?php if ($filterLesson): ?>
        <div class="panel" id="aiPanel">
            <div class="audio-bar">
                <span id="aiSummary">讓 AI 看過這一課的句子，挑出太簡單、不自然、離題或跟別句重複，練了效益不高的句子。</span>
                <button type="button" id="aiBtn" class="btn btn-primary" onclick="runAiEval()">請 AI 評估這一課</button>
            </div>
            <div id="aiActions" style="display: none; margin-top: 8px; gap: 8px; flex-wrap: wrap;">
                <button type="button" class="btn btn-danger" onclick="checkAiDelete()">勾選建議刪除的句子</button>
                <button type="button" class="btn btn-ghost" id="fixAllBtn" onclick="fixAll()">AI 修改所有建議修改的句子</button>
                <button type="button" class="btn btn-ghost" id="aiOnlyBtn" onclick="aiOnly = !aiOnly; this.innerText = aiOnly ? '顯示全部句子' : '只看有建議的句子'; applyView()">只看有建議的句子</button>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($filterLesson && CURRENT_LANG === 'ja'): ?>
        <div class="panel" id="formPanel">
            <div class="audio-bar">
                <span id="formSummary">這一課有練動詞變化的句子（〜てください、〜ことができます…）？讓 AI 判斷每句練哪種變化，確認後搬到「<?= $h($VERB_FORM_BOOK) ?>」課本的對應課程。</span>
                <button type="button" id="formBtn" class="btn btn-ghost" onclick="runClassify()">AI 依動詞變化形分類</button>
            </div>
            <div id="formActions" style="display: none; margin-top: 8px;">
                <div class="tw" style="margin-bottom: 6px;">每句下面的選單可以改分類；選「留在原課」的不會搬。複習進度會跟著句子走，不會不見。</div>
                <button type="button" class="btn btn-primary" id="moveFormsBtn" onclick="moveByForms()">依分類搬移</button>
                <button type="button" class="btn btn-ghost" onclick="clearForms()">取消分類</button>
            </div>
        </div>
        <?php endif; ?>

        <div id="fsi-progress-area" class="panel progress-container">
            <div class="progress-meta"><span id="fsi-progress-text" style="color: var(--btn-hard);">FSI 變形題產生中...</span><span id="fsi-progress-percent">0%</span></div>
            <div class="progress-bar"><div id="fsi-progress-fill" class="progress-fill" style="background: var(--btn-hard);"></div></div>
            <div id="fsi-log-box" class="log-box"></div>
        </div>

        <form method="POST" id="mainTableForm">
            <input type="hidden" name="action" id="bulkActionInput" value="move_lessons">
            <input type="hidden" name="target_lesson_id" id="bulkTargetLesson" value="">

            <div class="list-head">
                <label><input type="checkbox" id="selectAll"> 全選</label>
                <span id="countText"></span>
            </div>

            <div id="list">
            <?php foreach ($tableData as $row): ?>
                <?php
                    $score = $row['speak_score'] !== null ? (float)$row['speak_score'] : null;
                    if ($score === null) { $scoreClass = ''; $scoreText = '口說未練'; }
                    elseif ($score >= 2.5) { $scoreClass = 'good'; $scoreText = '口說熟練 ' . number_format($score, 1); }
                    elseif ($score >= 1.5) { $scoreClass = 'mid'; $scoreText = '口說普通 ' . number_format($score, 1); }
                    else { $scoreClass = 'bad'; $scoreText = '口說困難 ' . number_format($score, 1); }
                    $isDrill = (int)$row['is_drill'] === 1;
                    $hasFsi = (int)$row['has_fsi_drills'] > 0;
                    $fsiCandidate = $score !== null && $score >= 2.5 && !$hasFsi && !$isDrill;
                ?>
                <div class="row" data-id="<?= (int)$row['id'] ?>" data-search="<?= $h($row['search_text']) ?>">
                    <input type="checkbox" name="sentence_ids[]" value="<?= (int)$row['id'] ?>" class="item-checkbox" data-has-fsi="<?= ($hasFsi || $isDrill) ? '1' : '0' ?>" data-fsi-candidate="<?= $fsiCandidate ? '1' : '0' ?>">
                    <div>
                        <div class="view">
                            <div class="jp"><?= $row['jp_html'] ?></div>
                            <div class="tw"><?= $h($row['tw_translation']) ?></div>
                        </div>
                        <div class="edit-box">
                            <textarea class="input-control e-jp" rows="2"><?= $h($row['jp_plain']) ?></textarea>
                            <input type="text" class="input-control e-tw" value="<?= $h($row['tw_translation']) ?>" placeholder="中文翻譯">
                            <div class="edit-note"><?= CURRENT_LANG === 'en' ? '改了英文，儲存後會自動生成新語音。' : '只改中文不影響假名；改了日文會拿掉原本的假名標注，儲存後會自動生成新語音。' ?></div>
                            <button type="button" class="btn btn-primary" onclick="saveEdit(this)">儲存</button>
                            <button type="button" class="btn btn-ghost" onclick="toggleEdit(this, false)">取消</button>
                        </div>
                        <div class="chips">
                            <?php if (!$filterLesson): ?><span class="chip lesson"><?= $h($lessonMap[$row['lesson_id']] ?? '未知課程') ?></span><?php endif; ?>
                            <span class="chip <?= $scoreClass ?>"><?= $scoreText ?></span>
                            <?php if (!$row['is_ready']): ?><span class="chip bad audio-chip">缺語音 <?= (int)$row['missing_count'] ?> 段</span><?php endif; ?>
                            <?php if ($isDrill): ?><span class="chip lesson">舊 FSI 變形題：<?= $h($row['drill_cue']) ?></span><?php endif; ?>
                            <?php if ($hasFsi): ?><span class="chip">已做 FSI</span><?php endif; ?>
                            <?php foreach ($row['archived_modes'] as $am): ?>
                                <button type="button" class="chip archived" title="點一下取消這個模式的封存" onclick="unarchiveMode(<?= (int)$row['id'] ?>, '<?= $am ?>', this)">已封存：<?= $archiveModeNames[$am] ?> ✕</button>
                            <?php endforeach; ?>
                        </div>
                        <?php if (!empty($row['segments'])): ?>
                            <details class="segs"><summary>切割段落 <?= count($row['segments']) ?> 段</summary>
                                <?php foreach ($row['segments'] as $idx => $seg): ?>
                                    <div><?= $idx + 1 ?>. <?= $h($seg['jp_text']) ?> <?= !empty($seg['audio_path']) ? '✓' : '（無音檔）' ?></div>
                                <?php endforeach; ?>
                            </details>
                        <?php endif; ?>
                    </div>
                    <div class="actions">
                        <button type="button" class="btn btn-ghost" onclick="toggleEdit(this, true)">編輯</button>
                        <button type="button" class="btn btn-danger" onclick="deleteSentence(<?= (int)$row['id'] ?>)">刪除</button>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
            <div id="noResults" class="empty" style="display: none;">找不到符合條件的句子。</div>
            <button type="button" id="moreBtn" class="btn btn-ghost more" onclick="shown += PAGE; applyView()">再顯示 <?= $PAGE ?> 句</button>
        </form>

        <form method="POST" id="singleDeleteForm" style="display: none;">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="delete_id" id="singleDeleteId" value="">
        </form>
    </div>

    <div class="bulk-bar" id="bulkBar">
        <div class="bulk-inner">
            <span class="count" id="bulkCount">已選 0 句</span>
            <select id="targetLessonSelect" class="input-control">
                <option value="">移到課程…</option>
                <?php foreach ($lessonGroups as $bookTitle => $group): ?>
                    <optgroup label="<?= $h($bookTitle) ?>">
                        <?php foreach ($group as $lesson): ?>
                            <option value="<?= (int)$lesson['id'] ?>"><?= $h($lesson['title']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <button type="button" class="btn btn-primary" onclick="submitBulkMove()">移動</button>
            <button type="button" class="btn btn-danger" onclick="submitBulkDelete()">刪除</button>
            <button type="button" class="btn btn-ghost" onclick="clearSelection()">取消</button>
        </div>
    </div>

    <script>
        const PAGE = <?= $PAGE ?>;
        let shown = PAGE;
        let aiOnly = false;
        const LESSON = <?= (int)$filterLesson ?>;
        const rows = Array.from(document.querySelectorAll('#list .row'));

        // 搜尋＋分頁：符合搜尋的前 shown 句才顯示
        function applyView() {
            const kw = document.getElementById('searchInput').value.trim().toLowerCase();
            let match = 0;
            rows.forEach(row => {
                const hit = (!kw || row.dataset.search.includes(kw)) && (!aiOnly || row.dataset.ai === 'delete' || row.dataset.ai === 'fix');
                if (hit) match++;
                const visible = hit && match <= shown;
                row.style.display = visible ? '' : 'none';
                if (!hit) { const cb = row.querySelector('.item-checkbox'); if (cb.checked) { cb.checked = false; row.classList.remove('checked'); } }
            });
            document.getElementById('countText').innerText = `共 ${match} 句` + (match > shown ? `，顯示前 ${shown} 句` : '');
            document.getElementById('moreBtn').style.display = match > shown ? '' : 'none';
            document.getElementById('noResults').style.display = match === 0 ? '' : 'none';
            updateBulk();
        }

        function checkedBoxes() { return Array.from(document.querySelectorAll('.item-checkbox:checked')); }
        function updateBulk() {
            const n = checkedBoxes().length;
            document.getElementById('bulkCount').innerText = `已選 ${n} 句`;
            document.getElementById('bulkBar').classList.toggle('show', n > 0);
        }
        document.getElementById('list').addEventListener('change', e => {
            if (!e.target.classList.contains('item-checkbox')) return;
            e.target.closest('.row').classList.toggle('checked', e.target.checked);
            updateBulk();
        });
        document.getElementById('selectAll').addEventListener('change', e => {
            rows.forEach(row => {
                if (row.style.display === 'none') return;
                const cb = row.querySelector('.item-checkbox');
                cb.checked = e.target.checked;
                row.classList.toggle('checked', cb.checked);
            });
            updateBulk();
        });
        function clearSelection() {
            checkedBoxes().forEach(cb => { cb.checked = false; cb.closest('.row').classList.remove('checked'); });
            document.getElementById('selectAll').checked = false;
            updateBulk();
        }
        function checkFsiCandidates() {
            let n = 0;
            rows.forEach(row => {
                const cb = row.querySelector('.item-checkbox');
                if (row.style.display !== 'none' && cb.dataset.fsiCandidate === '1') { cb.checked = true; row.classList.add('checked'); n++; }
            });
            updateBulk();
            if (!n) alert('目前畫面上沒有口說熟練（2.5 以上）又還沒做過 FSI 的句子。');
        }

        function submitBulkMove() {
            const target = document.getElementById('targetLessonSelect').value;
            if (!target) { alert('請先選要移到哪一課。'); return; }
            if (!confirm(`確定把 ${checkedBoxes().length} 句移到「${document.getElementById('targetLessonSelect').selectedOptions[0].text}」嗎？`)) return;
            document.getElementById('bulkActionInput').value = 'move_lessons';
            document.getElementById('bulkTargetLesson').value = target;
            document.getElementById('mainTableForm').submit();
        }
        function submitBulkDelete() {
            if (!confirm(`確定刪除勾選的 ${checkedBoxes().length} 句嗎？複習紀錄也會一起刪除，無法復原。`)) return;
            document.getElementById('bulkActionInput').value = 'delete_many';
            document.getElementById('mainTableForm').submit();
        }

        function toggleEdit(btn, on) {
            const row = btn.closest('.row');
            row.classList.toggle('editing', on);
            if (on) row.querySelector('.e-jp').focus();
        }
        async function saveEdit(btn) {
            const row = btn.closest('.row');
            const fd = new FormData();
            fd.append('action', 'edit');
            fd.append('sentence_id', row.dataset.id);
            fd.append('jp_plain', row.querySelector('.e-jp').value);
            fd.append('tw_translation', row.querySelector('.e-tw').value);
            btn.disabled = true;
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                row.querySelector('.jp').innerHTML = data.jp_html;
                row.querySelector('.tw').innerText = data.tw;
                row.dataset.search = (row.querySelector('.jp').innerText + ' ' + data.tw).toLowerCase();
                row.classList.remove('editing');
                refreshRowAudio(row, data.audio_missing);
            } catch (err) {
                alert('儲存失敗：' + err.message);
            }
            btn.disabled = false;
        }

        // 句子改過後，馬上把新句子的語音生成好，「缺語音」標籤跟著更新
        async function refreshRowAudio(row, missing) {
            let chip = row.querySelector('.audio-chip');
            if (!missing || !missing.length) { if (chip) chip.remove(); return; }
            if (!chip) {
                chip = document.createElement('span');
                chip.className = 'chip bad audio-chip';
                row.querySelector('.chips')?.appendChild(chip);
            }
            let left = missing.length;
            chip.innerText = '生成語音中…';
            for (const m of missing) {
                const fd = new FormData();
                fd.append('text', m.text);
                fd.append('html', m.html || '');
                fd.append('lang', '<?= TTS_LANG_CODE ?>');
                try {
                    const r = await (await fetch('api.php', { method: 'POST', body: fd })).json();
                    if (r.success) left--;
                } catch (e) {}
            }
            if (left === 0) chip.remove();
            else chip.innerText = `缺語音 ${left} 段`;
        }

        function deleteSentence(id) {
            if (confirm('確定要刪除這句嗎？複習紀錄也會一起刪除，無法復原。')) {
                document.getElementById('singleDeleteId').value = id;
                document.getElementById('singleDeleteForm').submit();
            }
        }

        // 取消某個模式的封存 (點「已封存：聽力 ✕」標籤，不重新整理頁面)
        async function unarchiveMode(id, mode, badge) {
            const formData = new FormData();
            formData.append('action', 'unarchive');
            formData.append('sentence_id', id);
            formData.append('mode', mode);
            badge.disabled = true;
            try {
                const res = await fetch('archive_api.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                badge.remove();
            } catch (err) {
                alert('操作失敗：' + err.message);
                badge.disabled = false;
            }
        }

        // 1. 單句閃電 FSI 生成按鈕邏輯 (無表情符號純淨版)
        // 單句閃電 FSI 生成按鈕邏輯
        async function generateSingleFSI(sentenceId, btn) {
            const originalText = btn.innerText;
            btn.disabled = true;
            btn.innerText = "生成中...";

            try {
                const formData = new FormData();
                formData.append('sentence_id', sentenceId);

                const response = await fetch('api_fsi_generate.php', { method: 'POST', body: formData });
                const rawText = await response.text(); 

                try {
                    const result = JSON.parse(rawText); 
                    if (result.status === 'success') {
                        // 組裝 HTML 塞入彈出視窗
                        let resultHtml = '';
                        if (result.items && result.items.length > 0) {
                            result.items.forEach(item => {
                                resultHtml += `
                                    <div style="background: var(--light-bg-2); padding: 12px; border-radius: 6px; border: 1px dashed var(--border-color);">
                                        <div style="font-size: 0.8rem; font-weight: 600; color: var(--primary-color); margin-bottom: 4px;">[變形提示] ${item.drill_cue}</div>
                                        <div style="font-size: 1.1rem; font-weight: 600; color: var(--text-main); margin-bottom: 4px;">${item.jp_html}</div>
                                        <div style="font-size: 0.9rem; color: var(--text-muted);">${item.tw}</div>
                                    </div>
                                `;
                            });
                        }
                        
                        document.getElementById('fsiResultContent').innerHTML = resultHtml;
                        document.getElementById('fsiResultModal').style.display = 'flex';
                    } else {
                        alert(`失敗：${result.message}`);
                        btn.disabled = false;
                        btn.innerText = originalText;
                    }
                } catch (parseError) {
                    console.error("後端原始錯誤內容:", rawText);
                    alert(`PHP 後端發生錯誤！\n\n系統回傳了以下訊息：\n${rawText.substring(0, 150)}...`);
                    btn.disabled = false;
                    btn.innerText = originalText;
                }
            } catch (error) {
                alert('網路連線完全中斷，請檢查網路或伺服器狀態。');
                btn.disabled = false;
                btn.innerText = originalText;
            }
        }

        // 關閉 Modal 並重整畫面
        function closeFsiResultModal() {
            document.getElementById('fsiResultModal').style.display = 'none';
            window.location.reload();
        }

        // 2. 勾選多句的 JS 佇列排隊異步生成邏輯 (無表情符號純淨版)
        async function submitFSIBatch() {
            // 抓取所有打勾的選項，過濾掉 data-has-fsi="1" 的元素，進行雙重防護
            const allChecked = Array.from(document.querySelectorAll('.item-checkbox:checked'));
            const checkboxes = allChecked.filter(cb => cb.getAttribute('data-has-fsi') !== '1');
            
            if (checkboxes.length === 0) {
                alert('您目前的勾選項中，沒有任何「尚未生成過 FSI」的母句。');
                return;
            }

            if (!confirm(`過濾已生成的句子後，確定要將 ${checkboxes.length} 個句子送入 FSI 引擎排隊生成嗎？\n(這可能需要一點時間，請勿關閉網頁)`)) {
                return;
            }

            const progressArea = document.getElementById('fsi-progress-area');
            const progressFill = document.getElementById('fsi-progress-fill');
            const progressText = document.getElementById('fsi-progress-text');
            const progressPercent = document.getElementById('fsi-progress-percent');
            const logBox = document.getElementById('fsi-log-box');

            logBox.innerHTML = '';
            progressArea.style.display = 'block';
            
            function addFsiLog(msg) {
                const line = document.createElement('div');
                line.innerText = `[${new Date().toLocaleTimeString()}] ${msg}`;
                logBox.appendChild(line);
                logBox.scrollTop = logBox.scrollHeight;
            }

            addFsiLog(`啟動 FSI 批次佇列，總計有 ${checkboxes.length} 個句子等待排隊。`);

            for (let i = 0; i < checkboxes.length; i++) {
                const id = checkboxes[i].value;
                const percent = Math.round((i / checkboxes.length) * 100);

                progressFill.style.width = percent + '%';
                progressPercent.innerText = percent + '%';
                progressText.innerText = `正在進行第 (${i + 1}/${checkboxes.length}) 句的變形設計...`;

                try {
                    const formData = new FormData();
                    formData.append('sentence_id', id);

                    const response = await fetch('api_fsi_generate.php', { method: 'POST', body: formData });
                    const result = await response.json();

                    if (result.status === 'success') {
                        addFsiLog(`成功 (ID: ${id}) -> ${result.message}`);
                    } else {
                        addFsiLog(`錯誤 (ID: ${id}) -> ${result.message}`);
                    }
                } catch (error) {
                    addFsiLog(`網路中斷或連線超時 (ID: ${id})`);
                }

                await new Promise(resolve => setTimeout(resolve, 500));
            }

            progressFill.style.width = '100%';
            progressPercent.innerText = '100%';
            progressText.innerText = "FSI 題庫批量淬鍊完成！";
            addFsiLog("批次排隊作業已全部安全結束。即將刷新頁面更新資料...");

            setTimeout(() => { window.location.reload(); }, 2000);
        }

        // 語音批次生成邏輯 (保留原功能)
        const tasks = <?= json_encode($missingTasks) ?>;
        const btnStart = document.getElementById('btn-start');
        const progressArea = document.getElementById('progress-area');
        const progressFill = document.getElementById('progress-fill');
        const progressText = document.getElementById('progress-text');
        const progressPercent = document.getElementById('progress-percent');
        const logBox = document.getElementById('log-box');

        function addLog(msg) {
            const line = document.createElement('div');
            line.innerText = `[${new Date().toLocaleTimeString()}] ${msg}`;
            logBox.appendChild(line);
            logBox.scrollTop = logBox.scrollHeight;
        }

        async function startBatchProcessing() {
            if (tasks.length === 0) return;
            
            btnStart.disabled = true;
            btnStart.innerText = "生成作業進行中...";
            progressArea.style.display = 'block';
            addLog(`啟動批次作業，共計 ${tasks.length} 項缺漏任務。`);

            for (let i = 0; i < tasks.length; i++) {
                const text = tasks[i].text;
                const percent = Math.round(((i) / tasks.length) * 100);
                
                progressFill.style.width = percent + '%';
                progressPercent.innerText = percent + '%';
                progressText.innerText = `處理中 (${i + 1}/${tasks.length})...`;

                try {
                    const formData = new FormData();
                    formData.append('text', text);
                    formData.append('html', tasks[i].html || '');
                    formData.append('lang', '<?= TTS_LANG_CODE ?>');

                    const response = await fetch('api.php', { method: 'POST', body: formData });
                    const result = await response.json();

                    if (result.error) addLog(`錯誤: ${text.substring(0, 10)}... -> ${result.error}`);
                    else addLog(`成功: ${text.substring(0, 15)}${text.length > 15 ? '...' : ''}`);
                } catch (error) {
                    addLog(`連線異常: ${text.substring(0, 10)}...`);
                }

                await new Promise(resolve => setTimeout(resolve, 800));
            }

            progressFill.style.width = '100%';
            progressPercent.innerText = '100%';
            progressText.innerText = "生成完畢！";
            btnStart.innerText = "作業完成，即將重新整理...";
            addLog("批次生成作業已全部完成！");
            
            setTimeout(() => { window.location.reload(); }, 1500);
        }

        // ===== AI 評估這一課 =====
        const aiKey = () => 'aiEval:<?= (int)CURRENT_USER_ID ?>:' + LESSON;
        let aiData = null;
        function renderAi(data) {
            if (!data || !data.items) return;
            aiData = data;
            let del = 0, fix = 0, keep = 0;
            rows.forEach(row => {
                row.querySelectorAll('.chip.ai').forEach(c => c.remove());
                delete row.dataset.ai;
                const it = data.items[row.dataset.id];
                if (!it) return;
                row.dataset.ai = it.verdict;
                const chip = document.createElement('span');
                chip.className = 'chip ai';
                let text;
                if (it.verdict === 'delete') { del++; chip.classList.add('bad'); text = 'AI 建議刪除：' + it.reason; }
                else if (it.verdict === 'fix') { fix++; chip.classList.add('mid'); text = 'AI 建議修改：' + it.reason; }
                else { keep++; if (it.score >= 4) chip.classList.add('good'); text = 'AI ' + '★'.repeat(it.score) + (it.reason ? '　' + it.reason : ''); }
                if (it.dup_of) {
                    const other = rows.find(r => r.dataset.id == it.dup_of);
                    if (other) text += '（跟「' + other.querySelector('.jp').innerText.slice(0, 14) + '」重複）';
                }
                chip.innerText = text;
                chip.title = text;
                row.querySelector('.chips').prepend(chip);
                if (it.verdict === 'fix' && !row.querySelector('.fix-btn')) {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'btn btn-fsi fix-btn';
                    b.innerText = 'AI 修改';
                    b.onclick = () => aiFix(row);
                    row.querySelector('.actions').prepend(b);
                }
            });
            const missing = rows.filter(r => !data.items[r.dataset.id]).length;
            document.getElementById('aiSummary').innerText = (data.focus ? `針對「${data.focus}」` : '') + `AI 評估（${data.at}）：建議刪除 ${del} 句、建議修改 ${fix} 句、${keep} 句可以留著。` + (missing ? `另有 ${missing} 句沒有評估結果（評估後才新增的句子，或 AI 漏掉），按「重新評估」補上。` : '');
            document.getElementById('aiBtn').innerText = '重新評估';
            document.getElementById('aiActions').style.display = (del || fix) ? 'flex' : 'none';
        }
        async function runAiEval(focus = '') {
            const btn = document.getElementById('aiBtn');
            btn.disabled = true;
            btn.innerText = 'AI 評估中…（句子多要等一下）';
            const fd = new FormData();
            fd.append('action', 'ai_evaluate');
            fd.append('lesson_id', LESSON);
            if (focus) fd.append('focus', focus);
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                try { localStorage.setItem(aiKey(), JSON.stringify(data)); } catch (e) {}
                renderAi(data);
            } catch (err) {
                alert('AI 評估失敗：' + err.message);
                btn.innerText = '請 AI 評估這一課';
            }
            btn.disabled = false;
        }

        // ===== AI 依建議修改：先預覽，按「套用」才存 =====
        async function aiFix(row) {
            const it = (aiData && aiData.items[row.dataset.id]) || {};
            const btn = row.querySelector('.fix-btn');
            if (btn) { btn.disabled = true; btn.innerText = '修改中…'; }
            row.querySelector('.fix-box')?.remove();
            const fd = new FormData();
            fd.append('action', 'ai_fix');
            fd.append('sentence_id', row.dataset.id);
            fd.append('reason', it.reason || '');
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                const box = document.createElement('div');
                box.className = 'fix-box';
                box.innerHTML = `<div class="label">AI 修改建議${data.note ? '：' + esc(data.note) : ''}</div>
                    ${data.problem ? `<div class="tw">問題：${esc(data.problem)}</div>` : ''}
                    ${data.ruby_ok === false ? '<div class="tw" style="color:#ff8f73">AI 的假名標注對不上，套用的話這句會沒有假名，可以按「AI 修改」再試一次。</div>' : ''}
                    <div class="jp">${data.jp_html}</div><div class="tw">${esc(data.tw)}</div>
                    <div class="btns"><button type="button" class="btn btn-primary">套用</button><button type="button" class="btn btn-ghost">不要</button></div>`;
                box.fix = data;
                box.querySelector('.btn-primary').onclick = () => applyFix(row, box);
                box.querySelector('.btn-ghost').onclick = () => box.remove();
                row.querySelector('.view').after(box);
            } catch (err) {
                alert('AI 修改失敗：' + err.message);
            }
            if (btn) { btn.disabled = false; btn.innerText = 'AI 修改'; }
        }
        async function applyFix(row, box) {
            const fd = new FormData();
            fd.append('action', 'apply_fix');
            fd.append('sentence_id', row.dataset.id);
            fd.append('jp_html', box.fix.jp_html);
            fd.append('jp_plain', box.fix.jp_plain);
            fd.append('tw', box.fix.tw);
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                row.querySelector('.jp').innerHTML = data.jp_html;
                row.querySelector('.tw').innerText = data.tw;
                row.querySelector('.e-jp').value = box.fix.jp_plain;
                row.querySelector('.e-tw').value = data.tw;
                row.dataset.search = (box.fix.jp_plain + ' ' + data.tw).toLowerCase();
                box.remove();
                refreshRowAudio(row, data.audio_missing);
                // 改好了：標籤換成「已修改」，從建議清單拿掉
                if (aiData && aiData.items[row.dataset.id]) {
                    aiData.items[row.dataset.id] = { ...aiData.items[row.dataset.id], verdict: 'keep', reason: '已依建議修改' };
                    try { localStorage.setItem(aiKey(), JSON.stringify(aiData)); } catch (e) {}
                }
                row.querySelector('.fix-btn')?.remove();
                renderAi(aiData);
            } catch (err) {
                alert('套用失敗：' + err.message);
            }
        }
        async function fixAll() {
            const targets = rows.filter(r => r.dataset.ai === 'fix');
            if (!targets.length) return;
            if (!confirm(`讓 AI 一句一句修改 ${targets.length} 句？改好會先顯示預覽，你逐句按「套用」才會存。`)) return;
            const btn = document.getElementById('fixAllBtn');
            btn.disabled = true;
            shown = rows.length; aiOnly = true;
            document.getElementById('aiOnlyBtn').innerText = '顯示全部句子';
            applyView();
            for (let i = 0; i < targets.length; i++) {
                btn.innerText = `修改中 ${i + 1}/${targets.length}…`;
                await aiFix(targets[i]);
            }
            btn.disabled = false;
            btn.innerText = 'AI 修改所有建議修改的句子';
        }

        function checkAiDelete() {
            shown = rows.length;
            let n = 0;
            rows.forEach(row => {
                if (row.dataset.ai !== 'delete') return;
                row.querySelector('.item-checkbox').checked = true;
                row.classList.add('checked');
                n++;
            });
            applyView();
            if (n) alert(`已勾選 ${n} 句建議刪除的句子。看過一遍、取消想留的，再按底下的「刪除」。`);
        }
        if (LESSON) {
            try { renderAi(JSON.parse(localStorage.getItem(aiKey()) || 'null')); } catch (e) {}
            // 從 AI 報告的任務卡點進來：自動依任務的指示跑逐句評估，跑完勾好建議刪除的句子
            const url = new URL(location.href);
            if (url.searchParams.get('auto_eval') && document.getElementById('aiBtn')) {
                const focus = url.searchParams.get('ai_focus') || '';
                url.searchParams.delete('auto_eval'); url.searchParams.delete('ai_focus');
                history.replaceState(null, '', url.toString());
                runAiEval(focus).then(() => {
                    if (aiData && Object.values(aiData.items).some(it => it.verdict === 'delete' || it.verdict === 'fix')) {
                        aiOnly = true;
                        document.getElementById('aiOnlyBtn').innerText = '顯示全部句子';
                        applyView();
                    }
                });
            }
        }


        // ===== AI 評估整個句庫 =====
        const overallKey = 'aiOverall:<?= (int)CURRENT_USER_ID ?>:<?= CURRENT_LANG ?>';
        const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
        const VERDICT = { good: ['good', '狀況好'], trim: ['bad', '要精簡'], add: ['mid', '要補句'], fix: ['mid', '要修正'] };
        function renderOverall(r, open = false) {
            const box = document.getElementById('overallReport');
            if (!box || !r) return;
            const list = (title, arr, tag = 'ul') => arr && arr.length ? `<h3>${title}</h3><${tag}>${arr.map(x => `<li>${esc(x)}</li>`).join('')}</${tag}>` : '';
            const order = { trim: 0, fix: 1, add: 2, good: 3 };
            const lessons = (r.lessons || []).slice().sort((a, b) => order[a.verdict] - order[b.verdict]);
            const rowsHtml = lessons.map(l => {
                const v = VERDICT[l.verdict] || VERDICT.good;
                const trim = l.verdict === 'trim' && l.trim_estimate ? `，約刪 ${l.trim_estimate} 句` : '';
                return `<tr><td>${esc(l.title)}<div class="tw">${l.count} 句</div></td><td><span class="chip ${v[0]}">${v[1]}</span></td><td>${esc(l.note)}${trim}</td><td><a href="audio_manager.php?lesson=${l.lesson_id}&sort=lesson">逐句評估</a></td></tr>`;
            }).join('');
            const tasks = r.tasks || [];
            const left = tasks.filter(t => !t.done).length;
            box.innerHTML = `<details class="report"${open || left ? ' open' : ''}><summary class="linkish">${open ? '報告' : '展開報告'}</summary>
                <div><span class="score">${r.overall_score}/10</span>${esc(r.summary)}</div>
                ${tasks.length ? `<h3>任務（還有 ${left} 項）</h3><div class="tasks" id="taskList"></div>` : ''}
                ${list('接下來要做的事', r.actions, 'ol')}
                ${list('主要問題', r.problems)}
                ${list('還缺的', r.gaps)}
                ${list('做得好的', r.strengths)}
                ${rowsHtml ? `<h3>各課狀況</h3><table>${rowsHtml}</table>` : ''}
            </details>`;
            renderTasks(r);
            box.style.display = '';
            document.getElementById('overallIntro').innerText = `AI 整體評估（${r.at}，共 ${r.total} 句）`;
            document.getElementById('overallBtn').innerText = '重新評估';
        }
        async function runOverall() {
            const btn = document.getElementById('overallBtn');
            btn.disabled = true;
            btn.innerText = 'AI 評估中…（大約要一分鐘）';
            const fd = new FormData();
            fd.append('action', 'ai_overall');
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                try { localStorage.setItem(overallKey, JSON.stringify(data.report)); } catch (e) {}
                renderOverall(data.report, true);
            } catch (err) {
                alert('AI 評估失敗：' + err.message);
                btn.innerText = '請 AI 評估整個句庫';
            }
            btn.disabled = false;
        }

        // ===== 報告任務卡：帶好條件送去內容解析台生成，存入後回到這裡並標成完成 =====
        const TASK_TYPE = { gap: ['mid', '補缺口'], reinforce: ['bad', '補強'], trim: ['', '精簡'], fix: ['', '修正'] };
        function saveReport(r) { try { localStorage.setItem(overallKey, JSON.stringify(r)); } catch (e) {} }
        function renderTasks(r) {
            const list = document.getElementById('taskList');
            if (!list) return;
            list.innerHTML = '';
            (r.tasks || []).forEach((t, i) => {
                const ty = TASK_TYPE[t.type] || TASK_TYPE.gap;
                const card = document.createElement('div');
                card.className = 'task' + (t.done ? ' done' : '');
                const detail = [];
                if (t.patterns && t.patterns.length) detail.push('句型：' + t.patterns.map(esc).join('／'));
                if (t.words && t.words.length) detail.push('單字：' + t.words.map(esc).join('、'));
                if (t.instruction) detail.push('指示：' + esc(t.instruction));
                card.innerHTML = `<div class="task-head">${t.done ? '✓ ' : ''}<span class="chip ${ty[0]}">${ty[1]}</span>${esc(t.title)}${t.lesson_title ? `<span class="chip lesson">${esc(t.lesson_title)}</span>` : ''}</div>
                    ${t.why ? `<div class="tw">${esc(t.why)}</div>` : ''}
                    ${detail.length ? `<div class="tw" style="margin-top: 2px;">${detail.join('<br>')}</div>` : ''}`;
                if (t.type === 'gap' || t.type === 'reinforce') {
                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = 'dashboard.php';
                    form.innerHTML = `<select class="input-control" name="return_lesson">${document.getElementById('lessonOptions').innerHTML}</select>
                        <input type="number" class="input-control" name="task_count" min="1" max="10" value="${t.count}" title="句數">
                        <button type="submit" class="btn btn-primary">生成句子</button>
                        <input type="text" class="input-control extra" name="task_extra" placeholder="補充指示（可空白），例如：天氣主題、句子短一點">`;
                    form.querySelector('select').value = t.lesson_id || '';
                    form.onsubmit = e => submitTask(e, form, t, i);
                    card.appendChild(form);
                }
                const btns = document.createElement('div');
                btns.className = 'row-btns';
                if ((t.type === 'trim' || t.type === 'fix') && t.lesson_id) {
                    const focus = encodeURIComponent([t.title, t.why, t.instruction].filter(Boolean).join('。'));
                    btns.innerHTML = `<a class="btn btn-primary" style="text-decoration: none;" href="audio_manager.php?lesson=${t.lesson_id}&sort=lesson&auto_eval=1&ai_focus=${focus}">去逐句評估${t.type === 'trim' && t.count ? `（約刪 ${t.count} 句）` : ''}</a>`;
                }
                const doneBtn = document.createElement('button');
                doneBtn.type = 'button';
                doneBtn.className = 'btn btn-ghost';
                doneBtn.innerText = t.done ? '標成未完成' : '標成完成';
                doneBtn.onclick = () => { t.done = !t.done; saveReport(r); renderOverall(r, true); };
                btns.appendChild(doneBtn);
                card.appendChild(btns);
                list.appendChild(card);
            });
        }
        function submitTask(e, form, t, i) {
            const sel = form.querySelector('select');
            if (!sel.value) { e.preventDefault(); alert('先選要把句子放進哪一課。'); return; }
            const count = Math.max(1, Math.min(10, parseInt(form.task_count.value, 10) || t.count));
            const add = (name, value) => { const inp = document.createElement('input'); inp.type = 'hidden'; inp.name = name; inp.value = value; form.appendChild(inp); };
            add('action', 'textbook_combo');
            add('lesson_context', sel.selectedOptions[0].text);
            add('return_to', 'manager');
            add('return_task', String(i));
            const pats = t.patterns || [];
            if (pats.length) {
                const per = Math.max(1, Math.ceil(count / pats.length));
                pats.forEach(p => { add('plan_pattern[]', p); add('plan_count[]', per); });
            } else {
                add('generate_count', count);
            }
            (t.words || []).forEach(w => add('vocab_words[]', w));
            const extra = form.task_extra.value.trim();
            add('custom_prompt', [t.why ? '目的：' + t.why : '', t.instruction, extra].filter(Boolean).join('\n'));
        }
        // 從內容解析台存完回來：把那張任務卡標成完成
        (function () {
            const url = new URL(location.href);
            const k = url.searchParams.get('task_done');
            if (k === null) return;
            try {
                const r = JSON.parse(localStorage.getItem(overallKey) || 'null');
                if (r && r.tasks && r.tasks[k]) { r.tasks[k].done = true; saveReport(r); }
            } catch (e) {}
            url.searchParams.delete('task_done');
            history.replaceState(null, '', url.toString());
        })();

        if (!LESSON) {
            try { renderOverall(JSON.parse(localStorage.getItem(overallKey) || 'null')); } catch (e) {}
        }


        // ===== 動詞變化形分類 =====
        const VERB_FORMS = <?= json_encode($VERB_FORMS, JSON_UNESCAPED_UNICODE) ?>;
        const formKey = () => 'verbForms:' + LESSON;
        function renderForms(items) {
            if (!items) return;
            rows.forEach(row => {
                row.querySelector('.form-pick')?.remove();
                const f = items[row.dataset.id];
                if (!f) return;
                const wrap = document.createElement('div');
                wrap.className = 'form-pick';
                const sel = document.createElement('select');
                sel.className = 'input-control';
                for (const [k, label] of Object.entries(VERB_FORMS)) {
                    const o = document.createElement('option');
                    o.value = k; o.textContent = label; if (k === f) o.selected = true;
                    sel.appendChild(o);
                }
                sel.onchange = () => { items[row.dataset.id] = sel.value; saveForms(items); updateFormSummary(items); };
                wrap.append('變化形：', sel);
                row.querySelector('.chips').after(wrap);
            });
            updateFormSummary(items);
            document.getElementById('formActions').style.display = '';
            document.getElementById('formBtn').innerText = '重新分類';
        }
        function saveForms(items) { try { localStorage.setItem(formKey(), JSON.stringify(items)); } catch (e) {} }
        function updateFormSummary(items) {
            const count = {};
            rows.forEach(row => {
                const f = items[row.dataset.id];
                if (f) count[f] = (count[f] || 0) + 1;
                row.querySelector('.form-pick select')?.classList.toggle('none', f === 'none');
            });
            const move = Object.entries(count).filter(([k]) => k !== 'none');
            const total = move.reduce((a, [, n]) => a + n, 0);
            const short = k => VERB_FORMS[k].replace(/（.*$/, '');
            document.getElementById('formSummary').innerText = move.length
                ? `分類結果：${move.map(([k, n]) => `${short(k)} ${n} 句`).join('、')}` + (count.none ? `；留在原課 ${count.none} 句` : '')
                : '沒有要搬的句子（全部留在原課）。';
            const btn = document.getElementById('moveFormsBtn');
            btn.innerText = `依分類搬移（${total} 句）`;
            btn.disabled = total === 0;
        }
        async function runClassify() {
            const btn = document.getElementById('formBtn');
            btn.disabled = true;
            btn.innerText = 'AI 分類中…';
            const fd = new FormData();
            fd.append('action', 'ai_classify_forms');
            fd.append('lesson_id', LESSON);
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                saveForms(data.items);
                shown = rows.length;
                applyView();
                renderForms(data.items);
            } catch (err) {
                alert('AI 分類失敗：' + err.message);
                btn.innerText = 'AI 依動詞變化形分類';
            }
            btn.disabled = false;
        }
        async function moveByForms() {
            let items;
            try { items = JSON.parse(localStorage.getItem(formKey()) || 'null'); } catch (e) {}
            if (!items) return;
            const fd = new FormData();
            fd.append('action', 'move_by_forms');
            fd.append('lesson_id', LESSON);
            let n = 0;
            rows.forEach(row => {
                const sel = row.querySelector('.form-pick select');
                if (sel && sel.value !== 'none') { fd.append(`forms[${row.dataset.id}]`, sel.value); n++; }
            });
            if (!n || !confirm(`把 ${n} 句搬到「<?= $h($VERB_FORM_BOOK) ?>」課本的對應課程？（沒有的課本和課程會自動建立）`)) return;
            const btn = document.getElementById('moveFormsBtn');
            btn.disabled = true;
            try {
                const res = await fetch('audio_manager.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || '未知錯誤');
                try { localStorage.removeItem(formKey()); } catch (e) {}
                const url = new URL(location.href);
                url.searchParams.set('msg', data.message);
                location.href = url.toString();
            } catch (err) {
                alert('搬移失敗：' + err.message);
                btn.disabled = false;
            }
        }
        function clearForms() {
            try { localStorage.removeItem(formKey()); } catch (e) {}
            rows.forEach(row => row.querySelector('.form-pick')?.remove());
            document.getElementById('formActions').style.display = 'none';
            document.getElementById('formBtn').innerText = 'AI 依動詞變化形分類';
        }
        if (LESSON && document.getElementById('formPanel')) {
            try { const saved = JSON.parse(localStorage.getItem(formKey()) || 'null'); if (saved) { shown = rows.length; renderForms(saved); } } catch (e) {}
        }

        applyView();
    </script>

    <div id="fsiResultModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; justify-content:center; align-items:center;">
        <div style="background:var(--card-bg); padding:24px; border-radius:8px; max-width:550px; width:90%; box-shadow:0 4px 12px rgba(0,0,0,0.15);">
            <h3 style="margin-top:0; color:var(--text-main);">生成成功！</h3>
            <div style="font-size:0.9rem; color:var(--text-muted); margin-bottom:16px;">系統已為您產生以下 FSI 變形題並存入資料庫：</div>
            
            <div id="fsiResultContent" style="margin-bottom:24px; max-height:50vh; overflow-y:auto; display:flex; flex-direction:column; gap:12px; border-top: 1px solid var(--border-color); padding-top: 12px;">
                </div>
            
            <button type="button" class="btn btn-primary" onclick="closeFsiResultModal()">確認並重新整理列表</button>
        </div>
    </div>

</body>
</html>
