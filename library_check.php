<?php
// library_check.php
// 句庫健檢：
//   1. 總覽：每一課的句數、課本單字／句型的覆蓋度、相似句數量
//   2. 覆蓋度：某一課哪些單字、句型還沒有句子，可以直接送去補句；哪些單字用得太多
//   3. 相似句：幾乎一樣的句子，留一句、刪一句
//   4. 舊課程整理：以前建立的課程（沒有指定課本）裡的句子，依課本單字句型建議搬到第幾課
//   5. 精簡：一課句子太多時，挑出能讓每個單字、句型都留夠句數的最少句子，其他建議刪除
require_once 'db.php';
require_once 'library_check_lib.php';

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';
$message = '';
$error = '';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// ===== 動作：搬課、刪句 =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'apply_moves') {
            $checked = array_map('intval', (array)($_POST['pick'] ?? []));
            $targets = (array)($_POST['target'] ?? []);
            $valid = $pdo->prepare("SELECT id FROM lessons WHERE target_lang = ? AND textbook_id IS NOT NULL");
            $valid->execute([CURRENT_LANG]);
            $validIds = array_map('intval', $valid->fetchAll(PDO::FETCH_COLUMN));
            $upd = $pdo->prepare("UPDATE sentences SET lesson_id = ? WHERE id = ? AND target_lang = ?");
            $moved = 0;
            $pdo->beginTransaction();
            foreach ($checked as $sid) {
                $to = (int)($targets[$sid] ?? 0);
                if ($to && in_array($to, $validIds, true)) { $upd->execute([$to, $sid, CURRENT_LANG]); $moved += $upd->rowCount(); }
            }
            $pdo->commit();
            $message = "已搬移 {$moved} 句。複習進度跟著句子走，不會不見。";
        } elseif ($action === 'ai_check') {
            // 請 AI 逐句判斷這一課的句子用到這一課單字表的哪些單字
            require_once 'AiService.php';
            $lid = (int)($_POST['lesson_id'] ?? 0);
            $vs = $pdo->prepare("SELECT v.id, v.word, v.reading, v.meaning FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE v.lesson_id = ? AND l.target_lang = ?");
            $vs->execute([$lid, CURRENT_LANG]);
            $vmap = [];
            foreach ($vs->fetchAll() as $v) $vmap[(int)$v['id']] = $v['word'] . ($v['reading'] && $v['reading'] !== $v['word'] ? "（{$v['reading']}）" : '') . ' ' . $v['meaning'];
            $ss = $pdo->prepare("SELECT s.id, s.jp_plain, EXISTS (SELECT 1 FROM sentence_vocab_tags t WHERE t.sentence_id = s.id AND t.word = ?) AS checked
                FROM sentences s WHERE s.lesson_id = ? AND s.target_lang = ? AND s.jp_plain <> ''");
            $ss->execute(["__checked__:{$lid}", $lid, CURRENT_LANG]);
            $rows = $ss->fetchAll();
            if (!$vmap) throw new Exception('這一課還沒有單字表。');
            if (!$rows) throw new Exception('這一課還沒有句子。');
            // 只送還沒檢查過的句子；全部都檢查過時才整課重新檢查
            $smap = [];
            foreach ($rows as $r) if (!$r['checked']) $smap[(int)$r['id']] = $r['jp_plain'];
            $recheck = !$smap;
            if ($recheck) foreach ($rows as $r) $smap[(int)$r['id']] = $r['jp_plain'];
            $ai = new AiService($config);
            $wordOf = $pdo->prepare("SELECT word FROM lesson_vocab WHERE id = ?");
            $del = $pdo->prepare("DELETE FROM sentence_vocab_tags WHERE sentence_id = ? AND (source = 'ai_check' OR word = ?)");
            $ins = $pdo->prepare("INSERT IGNORE INTO sentence_vocab_tags (sentence_id, word, lesson_vocab_id, source) VALUES (?, ?, ?, 'ai_check')");
            $words = [];
            foreach ($vmap as $id => $_) { $wordOf->execute([$id]); $words[$id] = $wordOf->fetchColumn(); }
            $save = function ($sid, array $vids) use ($pdo, $del, $ins, $words, $lid) {
                $del->execute([$sid, "__checked__:{$lid}"]);
                $ins->execute([$sid, "__checked__:{$lid}", null]);
                foreach ($vids as $vid) $ins->execute([$sid, $words[$vid], $vid]);
            };
            $done = 0; $empty = 0;
            // 一次 30 句；AI 漏回的句子再單獨問一次，第二次還是沒回，通常是這句沒用到這課的單字，就記成檢查過、沒有單字
            foreach (array_chunk($smap, 30, true) as $chunk) {
                $result = $ai->tagSentenceVocab($chunk, $vmap);
                $missing = array_diff_key($chunk, $result);
                if ($missing) {
                    $retry = $ai->tagSentenceVocab($missing, $vmap);
                    $result += $retry;
                    foreach (array_diff_key($missing, $retry) as $sid => $_) { $result[$sid] = []; $empty++; }
                }
                $pdo->beginTransaction();
                foreach ($chunk as $sid => $_) { $save($sid, $result[$sid] ?? []); $done++; }
                $pdo->commit();
            }
            $message = ($recheck ? '整課重新檢查完成：' : 'AI 檢查完成：') . "{$done} 句已標好用到哪些單字" . ($empty ? "（其中 {$empty} 句 AI 兩次都沒回，當作沒用到這課的單字）" : '') . '。';
        } elseif ($action === 'delete_many') {
            $ids = array_slice(array_filter(array_map('intval', (array)($_POST['sentence_ids'] ?? []))), 0, 200);
            $del = $pdo->prepare("DELETE FROM sentences WHERE id = ? AND target_lang = ?");
            $n = 0;
            $pdo->beginTransaction();
            foreach ($ids as $sid) { $del->execute([$sid, CURRENT_LANG]); $n += $del->rowCount(); }
            $pdo->commit();
            $message = "已刪除 {$n} 句。";
        } elseif ($action === 'delete_sentence') {
            $sid = (int)($_POST['sentence_id'] ?? 0);
            // user_progress、review_logs、封存紀錄、音檔段落都會跟著刪 (ON DELETE CASCADE)
            $del = $pdo->prepare("DELETE FROM sentences WHERE id = ? AND target_lang = ?");
            $del->execute([$sid, CURRENT_LANG]);
            $message = $del->rowCount() ? '已刪除 1 句。' : '找不到這一句，可能已經刪除了。';
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = '處理失敗：' . $e->getMessage();
    }
}

// ===== 讀資料 =====
$lessons = []; $books = []; $vocab = []; $grammar = []; $sentences = []; $progress = []; $pending = []; $tagsReady = false;
try {
    $s = $pdo->prepare("SELECT id, title FROM textbooks WHERE target_lang = ? ORDER BY id");
    $s->execute([CURRENT_LANG]);
    foreach ($s->fetchAll() as $r) $books[(int)$r['id']] = $r['title'];

    $s = $pdo->prepare("SELECT id, title, textbook_id FROM lessons WHERE target_lang = ? ORDER BY textbook_id IS NULL, textbook_id, id");
    $s->execute([CURRENT_LANG]);
    foreach ($s->fetchAll() as $r) $lessons[(int)$r['id']] = ['id' => (int)$r['id'], 'title' => $r['title'], 'book' => $r['textbook_id'] ? (int)$r['textbook_id'] : null];

    $s = $pdo->prepare("SELECT v.* FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ? AND l.textbook_id IS NOT NULL ORDER BY v.lesson_id, v.sort_order, v.id");
    $s->execute([CURRENT_LANG]);
    foreach ($s->fetchAll() as $r) { $r['keys'] = lcVocabKeys($r); $r['rkeys'] = lcReadingKeys($r); $vocab[(int)$r['lesson_id']][] = $r; }

    $s = $pdo->prepare("SELECT g.* FROM lesson_grammar g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ? AND l.textbook_id IS NOT NULL ORDER BY g.lesson_id, g.sort_order, g.id");
    $s->execute([CURRENT_LANG]);
    foreach ($s->fetchAll() as $r) { $r['keys'] = lcGrammarKeys($r['pattern']); $grammar[(int)$r['lesson_id']][] = $r; }

    $s = $pdo->prepare("SELECT id, lesson_id, jp_plain, jp_html, tw_translation, is_drill, base_sentence FROM sentences WHERE target_lang = ? ORDER BY lesson_id, sort_order, id");
    $s->execute([CURRENT_LANG]);
    foreach ($s->fetchAll() as $r) {
        $r['text'] = lcSentenceText($r['jp_plain']);
        $r['kana'] = lcKanaText($r['jp_html'], $r['text']);
        unset($r['jp_html']);
        if ($r['text'] === '') continue;
        $sentences[(int)$r['id']] = $r;
    }

    // AI 標的「這句用到哪些課本單字」（還沒執行 migration 時略過）
    try {
        foreach ($pdo->query("SELECT sentence_id, word, lesson_vocab_id FROM sentence_vocab_tags")->fetchAll() as $t) {
            $sid = (int)$t['sentence_id'];
            if (!isset($sentences[$sid])) continue;
            if (strpos($t['word'], '__checked__:') === 0) { $sentences[$sid]['checked'][] = (int)substr($t['word'], 12); continue; }
            $sentences[$sid]['tags'][] = ['word' => $t['word'], 'vid' => $t['lesson_vocab_id'] !== null ? (int)$t['lesson_vocab_id'] : null];
        }
        $tagsReady = true;
    } catch (PDOException $e) {
        $tagsReady = false;
    }

    // 待歸檔清單裡還沒打包進課程的句子（補句後要先打包，才會算進課程）
    $s = $pdo->prepare("SELECT original_input, translated_jp_plain, translated_jp_html, practice_sentences FROM waitlist WHERE status = 0 AND target_lang = ?");
    $s->execute([CURRENT_LANG]);
    foreach ($s->fetchAll() as $w) {
        if (strpos((string)$w['original_input'], '單字壓縮特訓') === false && trim((string)$w['translated_jp_plain']) !== '') {
            $pending[] = ['text' => lcSentenceText($w['translated_jp_plain']), 'kana' => lcKanaText($w['translated_jp_html'], $w['translated_jp_plain'])];
        }
        foreach ((array)json_decode((string)$w['practice_sentences'], true) as $ps) {
            if (empty($ps['jp_plain'])) continue;
            $tags = array_map(fn($x) => ['word' => (string)$x, 'vid' => null], (array)($ps['words'] ?? $ps['batch_words'] ?? []));
            $pending[] = ['text' => lcSentenceText($ps['jp_plain']), 'kana' => lcKanaText($ps['jp_html'] ?? '', $ps['jp_plain']), 'tags' => $tags];
        }
    }

    // 兩個人的複習紀錄數，用來決定相似句要留哪一句
    $s = $pdo->query("SELECT sentence_id, COUNT(*) AS n, MAX(repetitions) AS reps FROM user_progress GROUP BY sentence_id");
    foreach ($s->fetchAll() as $r) $progress[(int)$r['sentence_id']] = ['n' => (int)$r['n'], 'reps' => (int)$r['reps']];
} catch (PDOException $e) {
    $error = '讀取資料失敗，請確認已執行 migrations/2026-12-02_add_textbook_library.sql。(' . $e->getMessage() . ')';
}

$bookLessons = array_filter($lessons, fn($l) => $l['book'] !== null);
$oldLessons = array_filter($lessons, fn($l) => $l['book'] === null);
$byLesson = [];
foreach ($sentences as $id => $st) $byLesson[(int)$st['lesson_id']][] = $id;
$lessonName = function ($lid) use ($lessons, $books) {
    $l = $lessons[$lid] ?? null;
    if (!$l) return '（已刪除的課程）';
    return ($l['book'] ? ($books[$l['book']] ?? '') . ' ' : '') . $l['title'];
};

// 「依序全部執行」：回傳這一課現在還缺句子的單字、句型，以及分好的批次（跟畫面上的「送出這一批」同一套分法）。
// 每送完一批就重新問一次，所以已經補到的會自動拿掉。放在相似句比對之前，才不會每次都跑很慢的相似句計算。
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'auto_plan') {
    header('Content-Type: application/json; charset=utf-8');
    $lid = (int)($_POST['lesson_id'] ?? 0);
    if ($error || !isset($bookLessons[$lid])) {
        echo json_encode(['success' => false, 'error' => $error ?: '找不到這一課。'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $c = coverageOf($lid, $vocab, $grammar, $byLesson, $sentences, $pending);
    $mw = array_values(array_filter($c['words'], fn($w) => $w['checkable'] && $w['in'] === 0));
    $mp = array_values(array_filter($c['patterns'], fn($p) => $p['checkable'] && $p['in'] === 0));
    // 存到待歸檔清單、還沒打包時，句型也要把待歸檔的句子算進來，不然補漏時會重送同一個句型
    $pendingPattern = function ($g) use ($pending) { foreach ($pending as $p) if (lcContainsAll($p['text'], $g['keys'])) return true; return false; };
    $bp = ($_POST['mode'] ?? '') === 'waitlist' ? array_values(array_filter($mp, fn($p) => !$pendingPattern($p['row']))) : $mp;
    $out = [];
    foreach (lcPlanBatches(array_map(fn($w) => $w['row'], array_filter($mw, fn($w) => !$w['pending'])), array_map(fn($p) => $p['row'], $bp)) as $b) $out[] = lcBatchFields($b);
    echo json_encode([
        'success' => true,
        'lesson_context' => $lessonName($lid),
        'batches' => $out,
        'missing_words' => array_values(array_map(fn($w) => $w['row']['word'], array_filter($mw, fn($w) => !$w['pending']))),
        'pending_words' => array_values(array_map(fn($w) => $w['row']['word'], array_filter($mw, fn($w) => $w['pending']))),
        'missing_patterns' => array_map(fn($p) => $p['row']['pattern'], $bp),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 每一課的單字、句型分別出現在哪些句子
function coverageOf($lid, $vocab, $grammar, $byLesson, $sentences, $pending = []) {
    $ids = $byLesson[$lid] ?? [];
    $pendingCount = function ($v) use ($pending) { $n = 0; foreach ($pending as $p) if (lcHasVocab($p, $v)) $n++; return $n; };
    $words = []; $patterns = [];
    foreach ($vocab[$lid] ?? [] as $v) {
        $in = 0; $other = 0;
        foreach ($sentences as $sid => $st) {
            if (!lcHasVocab($st, $v)) continue;
            if ((int)$st['lesson_id'] === $lid) $in++; else $other++;
        }
        $words[] = ['row' => $v, 'in' => $in, 'other' => $other, 'checkable' => (bool)($v['keys'] || $v['rkeys'] || $in + $other > 0), 'pending' => $pendingCount($v)];
    }
    foreach ($grammar[$lid] ?? [] as $g) {
        $in = 0;
        foreach ($ids as $sid) if (lcContainsAll($sentences[$sid]['text'], $g['keys'])) $in++;
        $patterns[] = ['row' => $g, 'in' => $in, 'checkable' => (bool)$g['keys']];
    }
    return ['words' => $words, 'patterns' => $patterns, 'count' => count($ids)];
}

// 精簡：先留下必留的句子（FSI 變形題與它們的母句、選擇保留的複習中句子），
// 再一句一句挑「補到最多還不夠的單字／句型」的句子，直到每個單字有 $minW 句、每個句型有 $minP 句（句子本來就不夠的照現有的算）
function trimPlan($lid, $vocab, $grammar, $byLesson, $sentences, $progress, $minW, $minP, $keepReviewed) {
    $ids = $byLesson[$lid] ?? [];
    $items = []; // key => ['label','need','have']
    $covers = []; // sid => [key]
    foreach ($ids as $sid) $covers[$sid] = [];
    foreach ($vocab[$lid] ?? [] as $v) {
        $k = 'v' . $v['id']; $n = 0;
        foreach ($ids as $sid) if (lcHasVocab($sentences[$sid], $v)) { $covers[$sid][] = $k; $n++; }
        if ($n) $items[$k] = ['label' => $v['word'], 'kind' => 'vocab', 'total' => $n, 'need' => min($minW, $n), 'have' => 0];
    }
    foreach ($grammar[$lid] ?? [] as $g) {
        if (!$g['keys']) continue;
        $k = 'g' . $g['id']; $n = 0;
        foreach ($ids as $sid) if (lcContainsAll($sentences[$sid]['text'], $g['keys'])) { $covers[$sid][] = $k; $n++; }
        if ($n) $items[$k] = ['label' => $g['pattern'], 'kind' => 'grammar', 'total' => $n, 'need' => min($minP, $n), 'have' => 0];
    }
    $bases = [];
    foreach ($ids as $sid) if ($sentences[$sid]['is_drill'] && $sentences[$sid]['base_sentence']) $bases[trim($sentences[$sid]['base_sentence'])] = true;
    $keep = []; $why = [];
    foreach ($ids as $sid) {
        $st = $sentences[$sid];
        if ($st['is_drill']) { $keep[$sid] = true; $why[$sid] = 'FSI 變形題'; }
        elseif (isset($bases[$st['text']])) { $keep[$sid] = true; $why[$sid] = 'FSI 母句'; }
        elseif ($keepReviewed && ($progress[$sid]['n'] ?? 0)) { $keep[$sid] = true; $why[$sid] = '複習中'; }
    }
    foreach ($keep as $sid => $_) foreach ($covers[$sid] as $k) $items[$k]['have']++;
    while (true) {
        $best = null; $bestKey = null;
        foreach ($ids as $sid) {
            if (isset($keep[$sid])) continue;
            $gain = 0;
            foreach ($covers[$sid] as $k) if ($items[$k]['have'] < $items[$k]['need']) $gain++;
            if (!$gain) continue;
            // 補得多的優先；一樣多就留複習過的、再留比較早的
            $key = [$gain, ($progress[$sid]['n'] ?? 0) * 100 + ($progress[$sid]['reps'] ?? 0), -$sid];
            if ($bestKey === null || $key > $bestKey) { $best = $sid; $bestKey = $key; }
        }
        if ($best === null) break;
        $keep[$best] = true; $why[$best] = '補單字句型';
        foreach ($covers[$best] as $k) $items[$k]['have']++;
    }
    $drop = [];
    foreach ($ids as $sid) if (!isset($keep[$sid])) $drop[] = $sid;
    // 刪掉後每個單字、句型剩幾句
    $after = [];
    foreach ($items as $k => $it) $after[$k] = 0;
    foreach ($keep as $sid => $_) foreach ($covers[$sid] as $k) $after[$k]++;
    return ['ids' => $ids, 'keep' => $keep, 'why' => $why, 'drop' => $drop, 'items' => $items, 'after' => $after, 'covers' => $covers];
}

// 相似句（全部句子一起比）
$pairs = $sentences ? lcSimilarPairs(array_map(fn($s) => $s['text'], $sentences), 0.7, 5000) : [];
// FSI 變形題本來就是同一句母句的刻意變化：同一個母句家族（母句和它的變形題、同母句的變形題）不算重複，除非幾乎一模一樣
$familyOf = fn($st) => !empty($st['is_drill']) && trim((string)($st['base_sentence'] ?? '')) !== '' ? trim($st['base_sentence']) : trim((string)$st['jp_plain']);
$pairs = array_values(array_filter($pairs, fn($p) => $p[2] >= 0.95 || $familyOf($sentences[$p[0]]) !== $familyOf($sentences[$p[1]])));
$groups = lcGroupPairs($pairs);
// 每一課有幾句「跟別句很像」
$pairCountByLesson = [];
foreach ($groups as $g) foreach ($g['ids'] as $sid) {
    $l = (int)$sentences[$sid]['lesson_id'];
    $pairCountByLesson[$l] = ($pairCountByLesson[$l] ?? 0) + 1;
}
// 建議保留：兩個人複習過比較多的那句，一樣就留最早的
$keepScore = fn($sid) => ($progress[$sid]['n'] ?? 0) * 100 + ($progress[$sid]['reps'] ?? 0);

$tab = $_GET['tab'] ?? 'overview';
if (!in_array($tab, ['overview', 'coverage', 'similar', 'old', 'trim'], true)) $tab = 'overview';
$selLesson = (int)($_GET['lesson'] ?? 0);
if (!isset($bookLessons[$selLesson])) $selLesson = $bookLessons ? array_key_first($bookLessons) : 0;

// 舊課程整理：每一句跟課本每一課比對
$oldRows = [];
if ($tab === 'old') {
    $bookSentenceTexts = [];
    foreach ($sentences as $sid => $st) if (isset($bookLessons[(int)$st['lesson_id']])) $bookSentenceTexts[$sid] = $st['text'];
    $dupOf = [];
    foreach ($pairs as [$a, $b, $sim]) {
        if ($sim < 0.8) continue;
        foreach ([[$a, $b], [$b, $a]] as [$x, $y]) {
            if (isset($oldLessons[(int)$sentences[$x]['lesson_id']]) && isset($bookSentenceTexts[$y]) && !isset($dupOf[$x])) $dupOf[$x] = [$y, $sim];
        }
    }
    foreach ($oldLessons as $lid => $l) {
        foreach ($byLesson[$lid] ?? [] as $sid) {
            $text = $sentences[$sid]['text'];
            $best = null; $bestScore = 0; $bestHits = [];
            foreach ($bookLessons as $blid => $bl) {
                $score = 0; $hits = [];
                foreach ($vocab[$blid] ?? [] as $v) if (lcHasVocab($sentences[$sid], $v)) { $score += 1; $hits[] = $v['word']; }
                foreach ($grammar[$blid] ?? [] as $g) if (lcContainsAll($text, $g['keys'])) { $score += 2; $hits[] = $g['pattern']; }
                if ($score > 0 && $score >= $bestScore) { $best = $blid; $bestScore = $score; $bestHits = $hits; } // 同分選後面的課
            }
            $oldRows[$lid][] = ['id' => $sid, 'best' => $best, 'score' => $bestScore, 'hits' => $bestHits, 'dup' => $dupOf[$sid] ?? null];
        }
    }
}

$trimW = max(1, min(5, (int)($_GET['min_w'] ?? 2)));
$trimP = max(1, min(10, (int)($_GET['min_p'] ?? 4)));
$trimKeepReviewed = ($_GET['keep_reviewed'] ?? '1') === '1';
$trim = ($tab === 'trim' && $selLesson) ? trimPlan($selLesson, $vocab, $grammar, $byLesson, $sentences, $progress, $trimW, $trimP, $trimKeepReviewed) : null;
$cov = ($tab === 'coverage' && $selLesson) ? coverageOf($selLesson, $vocab, $grammar, $byLesson, $sentences, $pending) : null;
$overview = [];
if ($tab === 'overview') {
    foreach ($bookLessons as $lid => $l) {
        $c = coverageOf($lid, $vocab, $grammar, $byLesson, $sentences);
        $wc = array_filter($c['words'], fn($w) => $w['checkable']);
        $pc = array_filter($c['patterns'], fn($p) => $p['checkable']);
        $overview[$lid] = [
            'count' => $c['count'],
            'words' => count($c['words']), 'wordsOk' => count(array_filter($wc, fn($w) => $w['in'] > 0)), 'wordsCheckable' => count($wc),
            'patterns' => count($c['patterns']), 'patternsOk' => count(array_filter($pc, fn($p) => $p['in'] > 0)), 'patternsCheckable' => count($pc),
        ];
    }
}
$oldCount = 0;
foreach ($oldLessons as $lid => $_) $oldCount += count($byLesson[$lid] ?? []);
$pct = fn($a, $b) => $b ? round($a / $b * 100) : null;
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>句庫健檢 - 語言加強中心</title>
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; line-height: 1.5; }
        .container { max-width: 900px; margin: 24px auto; padding: 0 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 20px; margin-bottom: 16px; }
        h1 { font-size: 1.3rem; margin: 0 0 4px; }
        h2 { font-size: 1.05rem; margin: 0 0 10px; }
        .hint { font-size: 0.85rem; color: var(--text-muted); }
        .alert { padding: 12px 14px; border-radius: 6px; margin-bottom: 16px; }
        .alert.ok { background: rgba(54, 179, 126, 0.15); color: #57d9a3; }
        .alert.ng { background: rgba(255, 86, 48, 0.15); color: #ff8f73; }
        .tabs { display: flex; gap: 6px; margin: 16px 0; flex-wrap: wrap; }
        .tabs a { padding: 8px 14px; border: 1px solid var(--border-color); border-radius: 18px; text-decoration: none; color: var(--text-muted); font-size: 0.9rem; background: var(--card-bg); }
        .tabs a.on { color: var(--primary-color); border-color: var(--primary-color); background: var(--badge-bg); font-weight: 600; }
        .tabs .n { font-size: 0.75rem; margin-left: 4px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
        th, td { text-align: left; padding: 8px 6px; border-bottom: 1px solid var(--border-color); vertical-align: top; }
        th { color: var(--text-muted); font-weight: 600; font-size: 0.8rem; }
        .num { text-align: right; white-space: nowrap; }
        .bar { height: 6px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; margin-top: 4px; min-width: 60px; }
        .bar > div { height: 100%; background: var(--success-color); }
        .bar.low > div { background: var(--warn-color); }
        .tag { display: inline-block; font-size: 0.75rem; padding: 1px 8px; border-radius: 10px; background: var(--light-bg-1); color: var(--text-muted); margin: 1px 2px 1px 0; }
        .tag.miss { background: rgba(255, 86, 48, 0.15); color: #ff8f73; }
        .tag.ok { background: rgba(54, 179, 126, 0.15); color: #57d9a3; }
        .tag.warn { background: rgba(255, 171, 0, 0.15); color: #ffc400; }
        .muted { color: var(--text-muted); }
        .jp { font-size: 1rem; }
        .tw { font-size: 0.82rem; color: var(--text-muted); }
        .btn { padding: 9px 16px; border: none; border-radius: 6px; font-weight: 600; font-size: 0.9rem; cursor: pointer; text-decoration: none; display: inline-block; }
        .btn-primary { background: var(--primary-color); color: #121212; }
        .btn-ghost { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); }
        .btn-danger { background: transparent; border: 1px solid var(--danger-color); color: #ff8f73; padding: 5px 10px; font-size: 0.8rem; }
        .row-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 12px; }
        select { padding: 6px 8px; border-radius: 4px; border: 1px solid var(--border-color); font-size: 0.9rem; max-width: 100%; }
        .group { padding: 14px 0; border-bottom: 1px solid var(--border-color); }
        .g-row { display: flex; justify-content: space-between; gap: 10px; align-items: center; background: var(--light-bg-2); border: 1px solid var(--border-color); border-radius: 6px; padding: 8px 12px; margin-top: 6px; }
        .g-row.keep { border-color: var(--success-color); }
        .g-act { flex-shrink: 0; }
        .pair-head { font-size: 0.78rem; color: var(--text-muted); margin-top: 2px; }
        .sim { font-weight: 700; color: var(--warn-color); font-size: 0.85rem; }
        .lesson-block { margin-top: 18px; }
        .lesson-block h3 { font-size: 0.95rem; margin: 0 0 6px; }
        .batch { border: 1px solid var(--border-color); background: var(--light-bg-2); border-radius: 6px; padding: 12px 14px; margin-top: 12px; }
        .batch-head { display: flex; gap: 10px; align-items: baseline; flex-wrap: wrap; margin-bottom: 6px; }
        .autofill { border: 1px solid var(--primary-color); border-radius: 6px; padding: 12px 14px; margin-top: 12px; }
        .af-modes label { display: block; padding: 2px 0; }
        .af-log { margin-top: 8px; max-height: 360px; overflow-y: auto; font-size: 0.9rem; }
        .af-log > div { padding: 4px 0; border-bottom: 1px solid var(--border-color); }
        .af-log .ng { color: var(--danger-color, #ff5630); }
        .af-log details div { padding: 2px 0 2px 12px; }
        .pair-row { margin: 4px 0; line-height: 1.9; }
        .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        @media (max-width: 700px) {
            .two-col { grid-template-columns: 1fr; }
            .hide-m { display: none; }
            .old-table tr:first-child { display: none; }
            .old-table tr { display: grid; grid-template-columns: 28px 1fr; border-bottom: 1px solid var(--border-color); padding: 6px 0; }
            .old-table td { border: none; padding: 3px 4px; }
            .old-table td:nth-child(3) { grid-column: 2; min-width: 0 !important; }
            th, td { padding: 7px 4px; }
        }
    </style>
    <link rel="stylesheet" href="theme.css">
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>句庫健檢</h1>
    <div class="hint">對照課本資料庫的單字和句型，找出還沒有句子的、重複太多的，並把以前建立的課程整理進現在的課本。比對是用文字找，動詞會變化，結果可能不完全準，搬移或刪除前請看一下句子。</div>

    <?php if ($message): ?><div class="alert ok" style="margin-top: 14px;"><?= $h($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert ng" style="margin-top: 14px;"><?= $h($error) ?></div><?php endif; ?>

    <div class="tabs">
        <a href="?tab=overview" class="<?= $tab === 'overview' ? 'on' : '' ?>">總覽</a>
        <a href="?tab=coverage&lesson=<?= $selLesson ?>" class="<?= $tab === 'coverage' ? 'on' : '' ?>">各課覆蓋度</a>
        <a href="?tab=similar" class="<?= $tab === 'similar' ? 'on' : '' ?>">相似句<span class="n"><?= count($groups) ?></span></a>
        <a href="?tab=old" class="<?= $tab === 'old' ? 'on' : '' ?>">舊課程整理<span class="n"><?= $oldCount ?></span></a>
        <a href="?tab=trim&lesson=<?= $selLesson ?>" class="<?= $tab === 'trim' ? 'on' : '' ?>">精簡</a>
    </div>

<?php if (!$bookLessons): ?>
    <div class="card">還沒有課本課程。先到 <a href="textbook.php">課本資料庫</a> 新增課本、拍單字頁和句型頁。</div>

<?php elseif ($tab === 'overview'): ?>
    <div class="card">
        <h2>每一課的狀況</h2>
        <table>
            <tr><th>課程</th><th class="num">句數</th><th>單字有句子</th><th>句型有句子</th><th class="num hide-m">重複的句子</th></tr>
            <?php foreach ($bookLessons as $lid => $l): $o = $overview[$lid]; $wp = $pct($o['wordsOk'], $o['wordsCheckable']); $gp = $pct($o['patternsOk'], $o['patternsCheckable']); ?>
            <tr>
                <td><a href="?tab=coverage&lesson=<?= $lid ?>"><?= $h($lessonName($lid)) ?></a></td>
                <td class="num"><?= $o['count'] ?></td>
                <td><?php if ($o['words']): ?><?= $o['wordsOk'] ?> / <?= $o['wordsCheckable'] ?><div class="bar <?= $wp < 70 ? 'low' : '' ?>"><div style="width: <?= (int)$wp ?>%"></div></div><?php else: ?><span class="muted">還沒拍單字頁</span><?php endif; ?></td>
                <td><?php if ($o['patterns']): ?><?= $o['patternsOk'] ?> / <?= $o['patternsCheckable'] ?><div class="bar <?= $gp < 70 ? 'low' : '' ?>"><div style="width: <?= (int)$gp ?>%"></div></div><?php else: ?><span class="muted">還沒拍句型頁</span><?php endif; ?></td>
                <td class="num hide-m"><?= $pairCountByLesson[$lid] ?? 0 ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <div class="hint" style="margin-top: 10px;">點課程名稱看哪些單字、句型還沒有句子。</div>
    </div>
    <?php if ($oldCount): ?>
    <div class="card">
        <h2>以前建立的課程</h2>
        <div class="hint">還有 <?= $oldCount ?> 句放在沒有指定課本的舊課程裡（<?= $h(implode('、', array_map(fn($l) => $l['title'], $oldLessons))) ?>）。到「舊課程整理」可以依課本單字句型搬到對應的課。</div>
    </div>
    <?php endif; ?>

<?php elseif ($tab === 'coverage'): ?>
    <div class="card">
        <form method="get" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            <input type="hidden" name="tab" value="coverage">
            <select name="lesson" onchange="this.form.submit()">
                <?php foreach ($bookLessons as $lid => $l): ?><option value="<?= $lid ?>" <?= $lid === $selLesson ? 'selected' : '' ?>><?= $h($lessonName($lid)) ?></option><?php endforeach; ?>
            </select>
            <span class="hint">這一課有 <?= $cov['count'] ?> 句<?php if ($cov['count'] > 40): ?>，句子太多可以到 <a href="?tab=trim&lesson=<?= $selLesson ?>">精簡</a> 分頁刪掉多的<?php endif; ?></span>
        </form>
        <?php
        $checkedN = 0;
        foreach ($byLesson[$selLesson] ?? [] as $sid) if (in_array($selLesson, $sentences[$sid]['checked'] ?? [], true)) $checkedN++;
        ?>
        <div style="margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--border-color);">
        <?php if (!$tagsReady): ?>
            <div class="hint">想讓比對更準：到 phpMyAdmin 執行 <code>migrations/2026-12-03_add_sentence_vocab_tags.sql</code>，之後產生的句子會記住 AI 標的單字，也可以請 AI 檢查整課。</div>
        <?php else: ?>
            <form method="post" action="?tab=coverage&lesson=<?= $selLesson ?>" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerText = 'AI 檢查中…';" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                <input type="hidden" name="action" value="ai_check"><input type="hidden" name="lesson_id" value="<?= $selLesson ?>">
                <?php $allChecked = $cov['count'] > 0 && $checkedN >= $cov['count']; ?>
                <button class="btn btn-ghost"<?= $allChecked ? " onclick=\"return confirm('這一課的句子都檢查過了，要整課重新檢查嗎？')\"" : '' ?>><?= $allChecked ? '整課重新檢查' : ($checkedN ? '檢查剩下的 ' . ($cov['count'] - $checkedN) . ' 句' : '請 AI 檢查這一課') ?></button>
                <span class="hint">AI 已檢查 <?= $checkedN ?> / <?= $cov['count'] ?> 句。文字比對會漏掉動詞變化、也會把「去年」算成「年」，AI 檢查過的句子改用 AI 的判斷。新產生的句子會自動帶 AI 標記。</span>
            </form>
        <?php endif; ?>
        </div>
    </div>

    <?php
    $missWords = array_filter($cov['words'], fn($w) => $w['checkable'] && $w['in'] === 0);
    $missPatterns = array_filter($cov['patterns'], fn($p) => $p['checkable'] && $p['in'] === 0);
    // 自動分批：待歸檔裡已經有句子的單字先不排
    $batchWords = array_map(fn($w) => $w['row'], array_filter($missWords, fn($w) => !$w['pending']));
    $batches = lcPlanBatches($batchWords, array_map(fn($p) => $p['row'], $missPatterns));
    // 一次送太多 AI 會卡住：預設只勾 15 個（句型優先，剩下的給單字）
    $PRESELECT = 15;
    $prePatterns = array_slice(array_map(fn($p) => $p['row']['id'], array_values($missPatterns)), 0, $PRESELECT);
    $preLeft = $PRESELECT - count($prePatterns);
    $heavy = array_filter($cov['words'], fn($w) => $cov['count'] >= 5 && $w['in'] >= max(4, $cov['count'] * 0.3));
    usort($heavy, fn($a, $b) => $b['in'] - $a['in']);
    ?>
    <?php if (!empty($_GET['packed'])): ?>
    <div class="alert ok">已把 <?= (int)$_GET['packed'] ?> 句放進這一課，下面是剩下的。</div>
    <?php endif; ?>
    <?php if ($pending): ?>
    <div class="alert ok" style="background: rgba(255, 171, 0, 0.12); color: #ffc400;">待歸檔清單裡還有 <?= count($pending) ?> 句還沒打包進課程。這些句子要到 <a href="waitlist.php" style="color: inherit; font-weight: 700;">待歸檔清單</a> 按「打包歸檔」放進這一課，這裡才會算到。</div>
    <?php endif; ?>
    <div class="card">
        <h2>還沒有句子的（<?= count($missWords) ?> 個單字、<?= count($missPatterns) ?> 個句型）</h2>
        <?php if (!$missWords && !$missPatterns): ?>
            <div class="hint">這一課的單字和句型都至少有一句了。</div>
        <?php elseif (!$batches): ?>
            <div class="hint">缺句子的單字都已經在待歸檔清單裡了，打包歸檔後就會算進來。</div>
        <?php else: ?>
            <div class="hint">系統已經把單字配給適合的句型（動詞配 V 的句型、形容詞配形容詞句型、名詞配 N 的句型），分成 <?= count($batches) ?> 批，每批 15 個以內。一次送一批，產生後勾選要的句子按「確認存入這一課」，句子會直接放進這一課並回到這頁，剩下的重新分批。</div>
            <div class="autofill" id="autofill">
                <div class="batch-head"><b>依序全部執行</b><span class="hint">一批送完、存好，自動送下一批；全部送完再檢查一次，還沒補到的單字句型再補送一輪。</span></div>
                <div class="af-modes">
                    <label><input type="radio" name="afMode" value="lesson" checked> 直接存進這一課（不預覽）</label>
                    <label><input type="radio" name="afMode" value="waitlist"> 先存進待歸檔清單，我看過再打包</label>
                </div>
                <div class="row-actions" style="margin-top: 8px;">
                    <button type="button" class="btn btn-primary" id="afStart" onclick="afStart()">依序全部執行（<?= count($batches) ?> 批）</button>
                    <button type="button" class="btn btn-ghost" id="afStop" onclick="afStopNow()" style="display: none;">停止</button>
                    <span class="hint" id="afStatus"></span>
                </div>
                <div class="bar" id="afBar" style="display: none;"><div style="width: 0%"></div></div>
                <div id="afLog" class="af-log"></div>
            </div>
            <?php foreach ($batches as $bi => $b):
                $bf = lcBatchFields($b);
                $bWords = $bf['words']; $planP = $bf['patterns']; $planC = $bf['counts']; $prompt = $bf['prompt']; $sentenceN = $bf['count'];
            ?>
            <form method="post" action="dashboard.php" class="batch" onsubmit="rememberLesson()">
                <input type="hidden" name="action" value="textbook_combo">
                <input type="hidden" name="lesson_context" value="<?= $h($lessonName($selLesson)) ?>">
                <input type="hidden" name="return_lesson" value="<?= (int)$selLesson ?>">
                <input type="hidden" name="custom_prompt" value="<?= $h($prompt) ?>">
                <input type="hidden" name="generate_count" value="<?= $sentenceN ?>">
                <?php foreach ($planP as $k => $pp): ?><input type="hidden" name="plan_pattern[]" value="<?= $h($pp) ?>"><input type="hidden" name="plan_count[]" value="<?= $planC[$k] ?>"><?php endforeach; ?>
                <?php foreach ($bWords as $bw): ?><input type="hidden" name="vocab_words[]" value="<?= $h($bw) ?>"><?php endforeach; ?>
                <div class="batch-head">
                    <b>第 <?= $bi + 1 ?> 批</b>
                    <span class="hint"><?= count($planP) ?> 個句型、<?= count($bWords) ?> 個單字，約 <?= $sentenceN ?> 句</span>
                </div>
                <?php foreach ($b['patterns'] as [$p, $ws]): ?>
                    <div class="pair-row"><span class="tag ok"><?= $h($p['pattern']) ?></span><?php foreach ($ws as $w): ?><span class="tag"><?= $h($w['word']) ?></span><?php endforeach; ?><?php if (!$ws): ?><span class="hint">只練句型</span><?php endif; ?></div>
                <?php endforeach; ?>
                <?php if ($b['free']): ?>
                    <div class="pair-row"><span class="tag warn">自由造句</span><?php foreach ($b['free'] as $w): ?><span class="tag"><?= $h($w['word']) ?></span><?php endforeach; ?></div>
                <?php endif; ?>
                <button class="btn btn-primary" style="margin-top: 8px;">送出這一批</button>
            </form>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php if ($missWords || $missPatterns): ?>
    <details class="card" id="manualPick">
    <summary style="cursor: pointer; font-weight: 600;">自己勾選要補的單字和句型</summary>
    <form method="post" action="dashboard.php" onsubmit="return checkPicked(this)" style="margin-top: 12px;">

        <?php if (!$missWords && !$missPatterns): ?>
            <div class="hint">這一課的單字和句型都至少有一句了。</div>
        <?php else: ?>
            <div class="hint">預設先勾 15 個（一次送太多 AI 會卡住，送完再回來補下一批）。勾選後按「送去補句」，會用內容解析台產生新句子。在結果頁勾選要的句子按「確認存入資料庫」，句子會先進「待歸檔清單」；到待歸檔清單按「打包歸檔」時，課程會預先選好這一課。</div>
            <input type="hidden" name="action" value="textbook_combo">
            <input type="hidden" name="lesson_context" value="<?= $h($lessonName($selLesson)) ?>">
            <input type="hidden" name="return_lesson" value="<?= (int)$selLesson ?>">
            <input type="hidden" name="generate_count" id="genCount" value="5">
            <div class="two-col" style="margin-top: 10px;">
                <div>
                    <div class="hint" style="font-weight: 600;">單字</div>
                    <?php foreach ($missWords as $w): ?>
                        <label style="display: block; padding: 3px 0;"><input type="checkbox" name="vocab_words[]" value="<?= $h($w['row']['word']) ?>" <?= (!$w['pending'] && $preLeft-- > 0) ? 'checked' : '' ?>> <?= $h($w['row']['word']) ?> <span class="muted"><?= $h($w['row']['reading']) ?>　<?= $h($w['row']['meaning']) ?></span><?php if ($w['pending']): ?> <span class="tag warn">待歸檔有 <?= $w['pending'] ?> 句</span><?php endif; ?><?php if ($w['other']): ?> <span class="tag">別課有 <?= $w['other'] ?> 句</span><?php endif; ?></label>
                    <?php endforeach; ?>
                    <?php if (!$missWords): ?><div class="muted">都有了</div><?php endif; ?>
                </div>
                <div>
                    <div class="hint" style="font-weight: 600;">句型（句數依勾選的單字數自動分配）</div>
                    <?php foreach ($missPatterns as $p): ?>
                        <label style="display: block; padding: 3px 0;"><input type="checkbox" class="pat" data-pattern="<?= $h($p['row']['pattern']) ?>" <?= in_array($p['row']['id'], $prePatterns) ? 'checked' : '' ?>> <?= $h($p['row']['pattern']) ?> <span class="muted"><?= $h($p['row']['meaning']) ?></span></label>
                    <?php endforeach; ?>
                    <?php if (!$missPatterns): ?><div class="muted">都有了</div><?php endif; ?>
                </div>
            </div>
            <div id="planFields"></div>
            <div class="row-actions"><button class="btn btn-primary">送去補句</button><span class="hint" id="pickCount"></span></div>
        <?php endif; ?>
    </form>
    </details>
    <?php endif; ?>

    <?php if ($heavy): ?>
    <div class="card">
        <h2>用得太多的單字</h2>
        <div class="hint">這些單字出現在這一課 30% 以上的句子裡，練起來會覺得句子都很像。可以到「相似句」刪掉重複的，或到 <a href="audio_manager.php">句子管理</a> 調整。</div>
        <div style="margin-top: 8px;"><?php foreach ($heavy as $w): ?><span class="tag warn"><?= $h($w['row']['word']) ?> <?= $w['in'] ?> 句</span><?php endforeach; ?></div>
    </div>
    <?php endif; ?>

    <div class="card">
        <h2>全部單字</h2>
        <table>
            <tr><th>單字</th><th class="hide-m">意思</th><th class="num">這課句數</th><th class="num">別課句數</th></tr>
            <?php foreach ($cov['words'] as $w): ?>
            <tr>
                <td><?= $h($w['row']['word']) ?> <span class="muted"><?= $h($w['row']['reading']) ?></span></td>
                <td class="hide-m muted"><?= $h($w['row']['meaning']) ?></td>
                <td class="num"><?php if (!$w['checkable']): ?><span class="muted" title="字太短（例如とる、おく、に），用文字找會到處誤判，只能靠 AI 檢查標記。按上面的「請 AI 檢查這一課」後，AI 標到的句子就會算進來。">要 AI 檢查</span><?php elseif ($w['in'] === 0): ?><span class="tag miss">0</span><?php if ($w['pending']): ?><div><span class="tag warn">待歸檔 <?= $w['pending'] ?></span></div><?php endif; ?><?php else: ?><?= $w['in'] ?><?php endif; ?></td>
                <td class="num muted"><?= $w['checkable'] ? $w['other'] : '' ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$cov['words']): ?><tr><td colspan="4" class="muted">這一課還沒拍單字頁。</td></tr><?php endif; ?>
        </table>
    </div>
    <div class="card">
        <h2>全部句型</h2>
        <table>
            <tr><th>句型</th><th class="hide-m">意思</th><th class="num">這課句數</th></tr>
            <?php foreach ($cov['patterns'] as $p): ?>
            <tr>
                <td><?= $h($p['row']['pattern']) ?></td>
                <td class="hide-m muted"><?= $h($p['row']['meaning']) ?></td>
                <td class="num"><?php if (!$p['checkable']): ?><span class="muted">無法比對</span><?php elseif ($p['in'] === 0): ?><span class="tag miss">0</span><?php else: ?><?= $p['in'] ?><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$cov['patterns']): ?><tr><td colspan="3" class="muted">這一課還沒拍句型頁。</td></tr><?php endif; ?>
        </table>
    </div>

<?php elseif ($tab === 'similar'): ?>
    <div class="card">
        <h2>相似句（<?= count($groups) ?> 組）</h2>
        <div class="hint">文字有 70% 以上一樣的句子放在同一組。建議每組留下複習紀錄比較多的那一句（已標「建議保留」），其他刪掉。刪除後兩個人在那一句的複習紀錄也會一起刪掉。</div>
        <?php if (!$groups): ?><div style="margin-top: 10px;">沒有找到相似的句子。</div><?php endif; ?>
        <?php foreach (array_slice($groups, 0, 100) as $gi => $g):
            $ids = $g['ids'];
            usort($ids, fn($x, $y) => [$keepScore($y), -$y] <=> [$keepScore($x), -$x]);
            $keep = $ids[0]; ?>
        <div class="group">
            <div class="sim"><?= count($ids) ?> 句很像（最高 <?= (int)round($g['sim'] * 100) ?>%）</div>
            <?php foreach (array_slice($ids, 0, 30) as $sid): $st = $sentences[$sid]; ?>
            <div class="g-row<?= $sid === $keep ? ' keep' : '' ?>">
                <div class="g-text">
                    <div class="jp"><?= $h($st['text']) ?></div>
                    <div class="tw"><?= $h($st['tw_translation']) ?></div>
                    <div class="pair-head"><span><?= $h($lessonName((int)$st['lesson_id'])) ?><?= $st['is_drill'] ? '・FSI' : '' ?>・<?= ($progress[$sid]['n'] ?? 0) ? '複習中' : '未複習' ?></span></div>
                </div>
                <div class="g-act">
                    <?php if ($sid === $keep): ?><span class="tag ok">建議保留</span>
                    <?php else: ?>
                    <form method="post" action="?tab=similar" onsubmit="return confirm('確定刪除這一句？')">
                        <input type="hidden" name="action" value="delete_sentence"><input type="hidden" name="sentence_id" value="<?= $sid ?>">
                        <button class="btn btn-danger">刪除</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <?php if (count($ids) > 30): ?><div class="hint">還有 <?= count($ids) - 30 ?> 句沒列出，刪掉一些後會再出現。</div><?php endif; ?>
            <?php if (count($ids) > 2): ?>
            <form method="post" action="?tab=similar" onsubmit="return confirm('確定刪除這一組除了「建議保留」以外的 <?= count($ids) - 1 ?> 句？')" style="margin-top: 8px;">
                <input type="hidden" name="action" value="delete_many">
                <?php foreach ($ids as $sid) if ($sid !== $keep): ?><input type="hidden" name="sentence_ids[]" value="<?= $sid ?>"><?php endif; ?>
                <button class="btn btn-ghost" style="font-size: 0.8rem; padding: 6px 12px;">這組只留建議保留的那句</button>
            </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

<?php elseif ($tab === 'trim'): $T = $trim; $q = http_build_query(['tab' => 'trim', 'lesson' => $selLesson, 'min_w' => $trimW, 'min_p' => $trimP, 'keep_reviewed' => $trimKeepReviewed ? 1 : 0]); ?>
    <div class="card">
        <h2>精簡這一課</h2>
        <form method="get" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            <input type="hidden" name="tab" value="trim">
            <select name="lesson" onchange="this.form.submit()">
                <?php foreach ($bookLessons as $lid => $l): ?><option value="<?= $lid ?>" <?= $lid === $selLesson ? 'selected' : '' ?>><?= $h($lessonName($lid)) ?></option><?php endforeach; ?>
            </select>
            <select name="min_w" onchange="this.form.submit()"><?php foreach ([1, 2, 3] as $n): ?><option value="<?= $n ?>" <?= $trimW === $n ? 'selected' : '' ?>>每個單字留 <?= $n ?> 句</option><?php endforeach; ?></select>
            <select name="min_p" onchange="this.form.submit()"><?php foreach ([2, 3, 4, 6, 8] as $n): ?><option value="<?= $n ?>" <?= $trimP === $n ? 'selected' : '' ?>>每個句型留 <?= $n ?> 句</option><?php endforeach; ?></select>
            <select name="keep_reviewed" onchange="this.form.submit()">
                <option value="1" <?= $trimKeepReviewed ? 'selected' : '' ?>>複習中的句子一律保留</option>
                <option value="0" <?= !$trimKeepReviewed ? 'selected' : '' ?>>複習中的也可以刪（優先留）</option>
            </select>
        </form>
        <div class="hint" style="margin-top: 10px;">系統用句庫健檢的比對結果，挑出能讓每個單字、句型都留夠句數的最少句子；同樣能補的，先留複習過的、再留比較早的。FSI 變形題和它們的母句不會動。句子本來就不夠的單字句型，現有的句子全部留下。比對不到的單字（例如字太短）不算進來，可以先在「各課覆蓋度」請 AI 檢查這一課，結果會比較準。</div>
        <?php if ($T): $nKeep = count($T['keep']); $nDrop = count($T['drop']); ?>
            <div style="margin-top: 12px; font-size: 0.95rem;">這一課 <b><?= count($T['ids']) ?></b> 句：建議留 <b><?= $nKeep ?></b> 句，可以刪 <b style="color: #ff8f73;"><?= $nDrop ?></b> 句。</div>
        <?php endif; ?>
    </div>
    <?php if ($T): ?>
    <div class="card">
        <h2>刪掉之後每個單字、句型剩幾句</h2>
        <table>
            <tr><th>單字／句型</th><th class="num">現在</th><th class="num">刪掉後</th></tr>
            <?php foreach ($T['items'] as $k => $it): ?>
                <tr><td><?= $h($it['label']) ?> <span class="muted"><?= $it['kind'] === 'grammar' ? '句型' : '' ?></span></td><td class="num"><?= $it['total'] ?></td><td class="num"><?= $T['after'][$k] ?></td></tr>
            <?php endforeach; ?>
        </table>
    </div>
    <form method="post" action="?<?= $h($q) ?>" class="card" onsubmit="const n = this.querySelectorAll('input[name=&quot;sentence_ids[]&quot;]:checked').length; if (!n) { alert('沒有勾選句子。'); return false; } return confirm('確定刪除勾選的 ' + n + ' 句？兩個人在這些句子的複習紀錄也會一起刪掉。');">
        <input type="hidden" name="action" value="delete_many">
        <h2>建議刪除（<?= count($T['drop']) ?> 句）</h2>
        <?php if (!$T['drop']): ?>
            <div class="hint">沒有可以刪的句子，這一課的句數剛好。</div>
        <?php else: ?>
            <div class="hint" style="margin-bottom: 8px;">預設全部勾選。想留的句子取消勾選就好；一次最多刪 200 句。</div>
            <label style="display: block; margin-bottom: 6px; font-size: 0.85rem;"><input type="checkbox" checked onchange="this.closest('form').querySelectorAll('input[name=&quot;sentence_ids[]&quot;]').forEach(c => c.checked = this.checked)"> 全選</label>
            <?php foreach (array_slice($T['drop'], 0, 200) as $sid): $st = $sentences[$sid];
                $labels = array_map(fn($k) => $T['items'][$k]['label'], $T['covers'][$sid]); ?>
                <label class="g-row" style="justify-content: flex-start; cursor: pointer;">
                    <input type="checkbox" name="sentence_ids[]" value="<?= $sid ?>" checked>
                    <div class="g-text">
                        <div class="jp"><?= $h($st['text']) ?></div>
                        <div class="tw"><?= $h($st['tw_translation']) ?></div>
                        <div class="pair-head"><span><?= ($progress[$sid]['n'] ?? 0) ? '複習中' : '未複習' ?>・<?= $labels ? '用到：' . $h(implode('、', $labels)) . '（別句已經夠了）' : '沒用到這課的單字句型' ?></span></div>
                    </div>
                </label>
            <?php endforeach; ?>
            <div style="margin-top: 12px; text-align: right;"><button class="btn btn-danger" style="padding: 8px 16px; font-size: 0.9rem;">刪除勾選的句子</button></div>
        <?php endif; ?>
    </form>
    <div class="card">
        <details>
            <summary>建議保留的 <?= count($T['keep']) ?> 句</summary>
            <?php foreach ($T['ids'] as $sid): if (!isset($T['keep'][$sid])) continue; $st = $sentences[$sid]; ?>
                <div class="g-row keep"><div class="g-text"><div class="jp"><?= $h($st['text']) ?></div><div class="pair-head"><span><?= $h($T['why'][$sid]) ?></span></div></div></div>
            <?php endforeach; ?>
        </details>
    </div>
    <?php endif; ?>

<?php elseif ($tab === 'old'): ?>
    <form method="post" action="?tab=old" class="card" onsubmit="return confirm('確定搬移勾選的句子？')">
        <input type="hidden" name="action" value="apply_moves">
        <h2>舊課程整理（<?= $oldCount ?> 句）</h2>
        <div class="hint">每一句都跟課本各課的單字、句型比對，建議搬到用到最多的那一課（單字 1 分、句型 2 分，同分選後面的課）。已預先勾選比較有把握的（3 分以上）。跟課本裡的句子幾乎一樣的會標「重複」，建議直接刪除。完全對不到的先留在原課程。</div>
        <?php if (!$oldCount): ?><div style="margin-top: 10px;">舊課程都整理完了。</div><?php endif; ?>
        <?php foreach ($oldRows as $lid => $rows): ?>
        <div class="lesson-block">
            <h3><?= $h($lessons[$lid]['title']) ?>（<?= count($rows) ?> 句）</h3>
            <table class="old-table">
                <tr><th style="width: 28px;"></th><th>句子</th><th>建議</th></tr>
                <?php foreach ($rows as $r): $st = $sentences[$r['id']]; ?>
                <tr>
                    <td><input type="checkbox" name="pick[]" value="<?= $r['id'] ?>" <?= ($r['best'] && $r['score'] >= 3 && !$r['dup']) ? 'checked' : '' ?> <?= $r['best'] ? '' : 'disabled' ?>></td>
                    <td>
                        <div class="jp"><?= $h($st['text']) ?></div>
                        <div class="tw"><?= $h($st['tw_translation']) ?></div>
                        <?php if ($r['hits']): ?><div><?php foreach (array_slice($r['hits'], 0, 6) as $hit): ?><span class="tag"><?= $h($hit) ?></span><?php endforeach; ?></div><?php endif; ?>
                    </td>
                    <td style="min-width: 150px;">
                        <?php if ($r['dup']): [$dupId, $dupSim] = $r['dup']; ?>
                            <span class="tag warn">重複</span> <span class="hint">跟「<?= $h($lessonName((int)$sentences[$dupId]['lesson_id'])) ?>」的「<?= $h(mb_strimwidth($sentences[$dupId]['text'], 0, 30, '…')) ?>」<?= (int)round($dupSim * 100) ?>% 相似</span>
                            <div style="margin-top: 6px;"><button type="submit" form="del<?= $r['id'] ?>" class="btn btn-danger">刪除這句</button></div>
                        <?php endif; ?>
                        <?php if ($r['best']): ?>
                            <select name="target[<?= $r['id'] ?>]" style="margin-top: 4px;">
                                <?php foreach ($bookLessons as $blid => $bl): ?><option value="<?= $blid ?>" <?= $blid === $r['best'] ? 'selected' : '' ?>><?= $h($lessonName($blid)) ?></option><?php endforeach; ?>
                            </select>
                            <div class="hint"><?= $r['score'] ?> 分</div>
                        <?php else: ?>
                            <span class="muted">對不到課本，先保留</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php endforeach; ?>
        <?php if ($oldCount): ?><div class="row-actions"><button class="btn btn-primary">搬移勾選的句子</button><span class="hint">複習進度跟著句子走，不會不見。</span></div><?php endif; ?>
    </form>
    <?php foreach ($oldRows as $rows) foreach ($rows as $r) if ($r['dup']): ?>
        <form id="del<?= $r['id'] ?>" method="post" action="?tab=old" onsubmit="return confirm('確定刪除這一句？')" style="display: none;"><input type="hidden" name="action" value="delete_sentence"><input type="hidden" name="sentence_id" value="<?= $r['id'] ?>"></form>
    <?php endif; ?>
<?php endif; ?>
</div>
<script>
// 送去補句：勾選的句型轉成 plan_pattern[] / plan_count[]（每個 2 句）
function rememberLesson() {
    try { localStorage.setItem('waitlistTargetLesson', '<?= (int)$selLesson ?>'); } catch (e) {}
}
function checkPicked(form) {
    // 記住要補哪一課，存進待歸檔清單後歸檔時會預先選好
    try { localStorage.setItem('waitlistTargetLesson', '<?= (int)$selLesson ?>'); } catch (e) {}
    const box = document.getElementById('planFields');
    box.innerHTML = '';
    let n = 0;
    form.querySelectorAll('.pat:checked').forEach(c => {
        n++;
        const p = document.createElement('input'); p.type = 'hidden'; p.name = 'plan_pattern[]'; p.value = c.dataset.pattern; box.appendChild(p);
        const k = document.createElement('input'); k.type = 'hidden'; k.name = 'plan_count[]'; k.className = 'plan-count'; box.appendChild(k);
    });
    const words = form.querySelectorAll('input[name="vocab_words[]"]:checked').length;
    // 有勾句型時，AI 只會產生「句型數 × 每個句型句數」那麼多句；單字多時要加句數，不然單字塞不進去
    // 句子還要套句型，一句放不下太多單字：句數至少 = 單字數 × 0.8，平均分給每個句型（每個至少 2 句，總共最多 30 句）
    if (n) {
        const per = Math.min(Math.floor(30 / n), Math.max(2, Math.ceil(Math.ceil(words * 0.8) / n)));
        box.querySelectorAll('.plan-count').forEach(k => k.value = per);
    }
    document.getElementById('genCount').value = Math.max(3, Math.min(30, Math.ceil(words / 2)));
    if (!n && !words) { alert('請至少勾選一個單字或句型。'); return false; }
    if (n > 15) { alert('句型最多勾 15 個（總句數上限 30 句）。'); return false; }
    return true;
}
// 顯示勾了幾個，超過 15 個提醒可能會卡住
function updatePickCount() {
    const el = document.getElementById('pickCount');
    if (!el) return;
    const n = document.querySelectorAll('input[name="vocab_words[]"]:checked, .pat:checked').length;
    el.innerText = `已勾選 ${n} 個` + (n > 15 ? '（超過 15 個，AI 可能會卡住，建議分批送）' : '（一次 15 個以內比較順）');
    el.style.color = n > 15 ? 'var(--warn-color)' : '';
}
document.querySelectorAll('input[name="vocab_words[]"], .pat').forEach(c => c.addEventListener('change', updatePickCount));
// ===== 依序全部執行 =====
// 每一批：library_autofill.php 請 AI 造句並直接存檔；批次由 auto_plan 依目前資料庫重新算，所以中途停掉、重新整理後再按一次，
// 已經存好的批次會自動跳過，從還沒補到的開始。
const AF = { lesson: <?= (int)$selLesson ?>, running: false, stop: false, lockKey: 'libraryAutofillRunning' };
const afSleep = ms => new Promise(r => setTimeout(r, ms));
function afEl(tag, text, cls) { const e = document.createElement(tag); if (text !== undefined) e.textContent = text; if (cls) e.className = cls; return e; }
function afLog(text, cls) { const d = afEl('div', text, cls); document.getElementById('afLog').appendChild(d); d.scrollIntoView({ block: 'nearest' }); return d; }
function afStatus(text) { const s = document.getElementById('afStatus'); if (s) s.textContent = text; }
function afProgress(done, total) {
    const bar = document.getElementById('afBar');
    bar.style.display = '';
    bar.firstElementChild.style.width = (total ? Math.round(done / total * 100) : 100) + '%';
}
function afLock(on) {
    try { on ? localStorage.setItem(AF.lockKey, JSON.stringify({ lesson: AF.lesson, t: Date.now() })) : localStorage.removeItem(AF.lockKey); } catch (e) {}
}
function afOtherRunning() {
    try { const v = JSON.parse(localStorage.getItem(AF.lockKey) || 'null'); return v && Date.now() - v.t < 5 * 60 * 1000; } catch (e) { return false; }
}
async function afPost(url, fd, timeoutMs) {
    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), timeoutMs);
    try {
        const r = await fetch(url, { method: 'POST', body: fd, signal: ctl.signal, credentials: 'same-origin' });
        let j = null;
        try { j = await r.json(); } catch (e) { j = { success: false, error: '伺服器回應看不懂（HTTP ' + r.status + '）' }; }
        if (r.status === 401) return { success: false, error: '登入已過期，請重新登入後再按一次。', fatal: true };
        if (!j.success && r.status >= 400 && r.status < 500) j.fatal = true; // 資料有問題，重試也一樣
        return j;
    } catch (e) {
        return { success: false, error: e.name === 'AbortError' ? '等太久沒有回應（可能 AI 卡住）' : '連線失敗：' + e.message };
    } finally { clearTimeout(timer); }
}
function afPlan(mode) {
    const fd = new FormData();
    fd.append('action', 'auto_plan'); fd.append('lesson_id', AF.lesson); fd.append('mode', mode);
    return afPost('library_check.php', fd, 60000);
}
function afRunBatch(b, mode, context) {
    const fd = new FormData();
    fd.append('lesson_id', AF.lesson); fd.append('mode', mode);
    fd.append('lesson_context', context); fd.append('custom_prompt', b.prompt); fd.append('generate_count', b.count);
    b.patterns.forEach((p, i) => { fd.append('plan_pattern[]', p); fd.append('plan_count[]', b.counts[i]); });
    b.words.forEach(w => fd.append('vocab_words[]', w));
    return afPost('library_autofill.php', fd, 200000);
}
function afLabel(b) {
    return (b.patterns.length ? b.patterns.join('、') + '，' : '自由造句，') + b.words.length + ' 個單字';
}
function afBeforeUnload(e) { if (AF.running) { e.preventDefault(); e.returnValue = ''; } }
function afStopNow() {
    AF.stop = true;
    const b = document.getElementById('afStop'); b.disabled = true; b.textContent = '這一批做完就停';
}
async function afStart() {
    if (AF.running) return;
    const mode = document.querySelector('input[name="afMode"]:checked').value;
    if (afOtherRunning() && !confirm('另一個分頁好像正在依序執行。同時跑兩個會重複送 AI、重複存句子。還是要開始嗎？')) return;
    const startBtn = document.getElementById('afStart');
    startBtn.disabled = true;
    afStatus('計算批次中…');
    const plan = await afPlan(mode);
    if (!plan.success) { afStatus(''); startBtn.disabled = false; alert('無法計算批次：' + plan.error); return; }
    if (!plan.batches.length) { afStatus('這一課目前沒有要補的批次。'); startBtn.disabled = false; return; }
    const total = plan.batches.reduce((a, b) => a + b.count, 0);
    const where = mode === 'lesson' ? '直接存進這一課，不會先讓你預覽' : '存進待歸檔清單，之後到待歸檔清單看過再打包';
    if (!confirm(`會依序送出 ${plan.batches.length} 批（約 ${total} 句，每批呼叫一次 AI），每批產生後${where}。\n全部送完會再檢查一次，還沒補到的單字句型最多再補一輪。\n\n中途可以按「停止」，已經存好的不會不見。要開始嗎？`)) {
        afStatus(''); startBtn.disabled = false; return;
    }
    rememberLesson();
    AF.running = true; AF.stop = false;
    afLock(true);
    window.addEventListener('beforeunload', afBeforeUnload);
    const stopBtn = document.getElementById('afStop');
    stopBtn.style.display = ''; stopBtn.disabled = false; stopBtn.textContent = '停止';
    document.querySelectorAll('form.batch button').forEach(b => b.disabled = true);
    document.getElementById('afLog').innerHTML = '';

    let saved = 0, failStreak = 0, failed = 0, stoppedForErrors = false;
    let queue = plan.batches.map(b => ({ b, round: 1 }));
    let planned = queue.length, done = 0;
    for (let round = 1; round <= 2 && !AF.stop; round++) {
        if (round === 2) {
            // 補漏：重新看還缺哪些，最多再送跟第一輪一樣多批
            afStatus('第一輪完成，檢查還有沒有沒補到的…');
            const p2 = await afPlan(mode);
            if (!p2.success) { afLog('補漏前檢查失敗：' + p2.error, 'ng'); break; }
            if (!p2.batches.length) break;
            queue = p2.batches.slice(0, plan.batches.length).map(b => ({ b, round: 2 }));
            planned += queue.length;
            afLog(`補漏：還有 ${p2.missing_words.length} 個單字、${p2.missing_patterns.length} 個句型沒有句子，再送 ${queue.length} 批。`);
        }
        for (let i = 0; i < queue.length; i++) {
            if (AF.stop) break;
            const { b } = queue[i];
            const name = (round === 1 ? `第 ${i + 1} / ${queue.length} 批` : `補漏第 ${i + 1} / ${queue.length} 批`);
            afStatus(`${name} AI 造句中…`);
            afProgress(done, planned);
            afLock(true);
            let res = await afRunBatch(b, mode, plan.lesson_context);
            if (!res.success && !res.fatal && !AF.stop) {
                afLog(`${name} 失敗（${res.error}），15 秒後重試一次。`, 'ng');
                afStatus(`${name} 等 15 秒後重試…`);
                await afSleep(15000);
                if (!AF.stop) res = await afRunBatch(b, mode, plan.lesson_context);
            }
            done++;
            afProgress(done, planned);
            if (res.success) {
                failStreak = 0; saved += res.saved;
                const d = afEl('details');
                const sm = afEl('summary', `${name}：存了 ${res.saved} 句（${afLabel(b)}）` + (res.missed_words && res.missed_words.length ? `，AI 說沒用到：${res.missed_words.join('、')}` : ''));
                d.appendChild(sm);
                res.sentences.forEach(s => d.appendChild(afEl('div', s.jp + (s.tw ? '　' + s.tw : ''))));
                const row = afEl('div'); row.appendChild(d);
                document.getElementById('afLog').appendChild(row);
            } else {
                failed++; failStreak++;
                afLog(`${name} 沒有存到（${res.error}）。`, 'ng');
                if (res.fatal || failStreak >= 2) { stoppedForErrors = true; AF.stop = true; afLog(res.fatal ? '先停下來。' : '連續兩批失敗，先停下來，可能是 AI 忙碌或額度用完，等一下再按一次。', 'ng'); break; }
            }
            if (!AF.stop) await afSleep(3000); // 每批之間稍微停一下，避免太快打 AI
        }
    }

    afStatus('最後檢查中…');
    const fin = await afPlan(mode);
    let summary = `完成：共存了 ${saved} 句` + (failed ? `，${failed} 批失敗` : '') + '。';
    if (stoppedForErrors) summary = `先停下來了：共存了 ${saved} 句，${failed} 批沒有存到。等一下再按一次，會從還沒補到的開始。`;
    else if (AF.stop) summary = `已停止：共存了 ${saved} 句。再按一次會從還沒補到的開始。`;
    if (fin.success) {
        const left = [];
        if (fin.missing_words.length) left.push(`單字 ${fin.missing_words.length} 個：${fin.missing_words.join('、')}`);
        if (fin.missing_patterns.length) left.push(`句型 ${fin.missing_patterns.length} 個：${fin.missing_patterns.join('、')}`);
        summary += left.length ? `\n還沒有句子的 ${left.join('；')}。可以用下面的「自己勾選」補，或請 AI 檢查這一課（動詞變化文字比對可能找不到）。` : (mode === 'waitlist' ? '\n要補的單字句型都有句子了（還在待歸檔清單，打包進這一課後才會算到）。' : '\n這一課的單字句型都有句子了。');
        if (fin.pending_words && fin.pending_words.length) summary += `\n待歸檔清單裡有句子、還沒打包的單字 ${fin.pending_words.length} 個。`;
    }
    const sd = afLog(summary); sd.style.whiteSpace = 'pre-line'; sd.style.fontWeight = '600';
    const links = afEl('div');
    const reload = afEl('a', '重新整理看最新覆蓋度'); reload.href = location.pathname + '?tab=coverage&lesson=' + AF.lesson; links.appendChild(reload);
    if (mode === 'waitlist') { links.appendChild(document.createTextNode('　')); const wl = afEl('a', '到待歸檔清單打包'); wl.href = 'waitlist.php'; links.appendChild(wl); }
    document.getElementById('afLog').appendChild(links);
    afStatus('');
    AF.running = false;
    afLock(false);
    window.removeEventListener('beforeunload', afBeforeUnload);
    stopBtn.style.display = 'none';
    startBtn.disabled = false; startBtn.textContent = '再跑一次（重新計算批次）';
}

updatePickCount();
</script>
</body>
</html>
