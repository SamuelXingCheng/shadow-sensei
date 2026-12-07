<?php
// vocab_lib.php
// 刷單字模式：單字卡的來源整理、出題順序、例句、評分排程。
// 單字來源：課本單字（lesson_vocab）、複習時「卡在哪」標的不熟單字（review_logs.weak_words）、
//          聽解點的不懂單字和一段話想講但不會的字（listening_words）。
require_once __DIR__ . '/library_check_lib.php';

const VL_SOURCES = ['marked' => '複習時標不熟', 'listening' => '聽解不懂', 'speech' => '一段話想講', 'lesson' => '課本單字'];

function vlReady(PDO $pdo) {
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $pdo->query("SELECT 1 FROM vocab_cards LIMIT 1"); $pdo->query("SELECT 1 FROM vocab_logs LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; }
    return $ok;
}

function vlTableExists(PDO $pdo, $t) {
    try { $pdo->query("SELECT 1 FROM `$t` LIMIT 1"); return true; } catch (PDOException $e) { return false; }
}

// 課本單字表（比對不熟單字是哪個課本單字用）
function vlLessonVocab(PDO $pdo, $lang) {
    $st = $pdo->prepare("SELECT v.id, v.lesson_id, v.word, v.reading, v.meaning, v.part_of_speech, v.dict_form FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ? ORDER BY v.lesson_id, v.sort_order, v.id");
    $st->execute([$lang]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// 把各來源的單字整理成卡片（新增沒有的；不熟的次數重新計算）。每次打開單字頁跑一次
function vlSync(PDO $pdo, $uid, $lang) {
    // 1. 課本單字
    if (vlTableExists($pdo, 'lesson_vocab')) {
        $pdo->prepare("INSERT IGNORE INTO vocab_cards (user_id, target_lang, word, reading, meaning, source, lesson_vocab_id)
            SELECT ?, ?, v.word, v.reading, v.meaning, 'lesson', v.id FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ?")
            ->execute([$uid, $lang, $lang]);
    }
    $vocabRows = vlTableExists($pdo, 'lesson_vocab') ? vlLessonVocab($pdo, $lang) : [];
    $byId = [];
    foreach ($vocabRows as $v) $byId[(int)$v['id']] = $v;

    $weak = []; // word => ['n' => 次數, 'source' => , 'ex' => [plain, html, tw], 'vid' => ]
    // 2. 聽解、一段話的不懂單字
    if (vlTableExists($pdo, 'listening_words')) {
        $st = $pdo->prepare("SELECT word, context, context_tw FROM listening_words WHERE user_id = ? AND target_lang = ?");
        $st->execute([$uid, $lang]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $w = trim($r['word']);
            if ($w === '') continue;
            $isSpeech = mb_strpos((string)$r['context'], '一段話口說') === 0;
            $item = ['n' => 1, 'source' => $isSpeech ? 'speech' : 'listening', 'ex' => null, 'meaning' => null];
            if ($isSpeech) {
                $item['meaning'] = mb_substr(trim(explode('。', (string)$r['context_tw'])[0]), 0, 255);
            } else {
                $ctx = trim((string)$r['context']);
                if ($ctx !== '' && mb_strlen($ctx) <= 160 && mb_strpos($ctx, $w) !== false) $item['ex'] = [$ctx, htmlspecialchars($ctx, ENT_QUOTES, 'UTF-8'), trim((string)$r['context_tw'])];
            }
            $weak[$w] = $item;
        }
    }
    // 3. 複習時「卡在哪」勾的不熟單字（最近 120 天）
    if (vlTableExists($pdo, 'review_logs')) {
        $st = $pdo->prepare("SELECT r.weak_words, s.jp_plain, s.jp_html, s.tw_translation FROM review_logs r JOIN sentences s ON s.id = r.sentence_id
            WHERE r.user_id = ? AND s.target_lang = ? AND r.weak_words IS NOT NULL AND r.weak_words <> '' AND r.created_at >= NOW() - INTERVAL 120 DAY ORDER BY r.id");
        $st->execute([$uid, $lang]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach (array_filter(array_map('trim', explode('、', (string)$r['weak_words']))) as $w) {
                if (!isset($weak[$w])) $weak[$w] = ['n' => 0, 'source' => 'marked', 'ex' => null, 'meaning' => null];
                $weak[$w]['n']++;
                // 例句用標這個字的那一句（句子後來被改過、已經沒有這個字就不用）
                if (($weak[$w]['source'] === 'marked' || !$weak[$w]['ex']) && mb_stripos((string)$r['jp_plain'], $w) !== false)
                    $weak[$w]['ex'] = [trim($r['jp_plain']), (string)$r['jp_html'], (string)$r['tw_translation']];
            }
        }
    }
    if (!$weak) return;

    // 不熟單字能對到課本單字的，算在那張課本卡上（「行き」→ 課本的「行きます」）
    $resolved = [];
    foreach ($weak as $w => $item) {
        $vid = $vocabRows ? lcResolveVocabId($w, $vocabRows) : null;
        $key = $vid ? 'v' . $vid : 'w' . $w;
        if (!isset($resolved[$key])) $resolved[$key] = $item + ['word' => $vid ? $byId[$vid]['word'] : $w, 'vid' => $vid];
        else {
            $resolved[$key]['n'] += $item['n'];
            if (!$resolved[$key]['ex'] && $item['ex']) $resolved[$key]['ex'] = $item['ex'];
        }
    }
    $pdo->prepare("UPDATE vocab_cards SET weak_count = 0 WHERE user_id = ? AND target_lang = ? AND weak_count > 0")->execute([$uid, $lang]);
    $ins = $pdo->prepare("INSERT INTO vocab_cards (user_id, target_lang, word, reading, meaning, source, lesson_vocab_id, weak_count, ex_plain, ex_html, ex_tw, ex_source)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE weak_count = VALUES(weak_count), source = IF(source = 'lesson', VALUES(source), source),
            meaning = COALESCE(meaning, VALUES(meaning)),
            ex_html = IF(ex_plain IS NULL, VALUES(ex_html), ex_html), ex_tw = IF(ex_plain IS NULL, VALUES(ex_tw), ex_tw),
            ex_source = IF(ex_plain IS NULL, VALUES(ex_source), ex_source),
            ex_plain = IF(ex_plain IS NULL, VALUES(ex_plain), ex_plain)"); // ex_plain 放最後：MySQL 依序更新，先改它後面的判斷就會看到新值
    foreach ($resolved as $r) {
        $v = $r['vid'] ? $byId[$r['vid']] : null;
        $ex = $r['ex'];
        $ins->execute([$uid, $lang, mb_substr($r['word'], 0, 100), $v['reading'] ?? null, $v['meaning'] ?? $r['meaning'], $r['source'], $r['vid'],
            max(1, $r['n']), $ex ? mb_substr($ex[0], 0, 500) : null, $ex[1] ?? null, $ex ? mb_substr($ex[2], 0, 500) : null, $ex ? 'context' : null]);
    }
}

// 句庫裡找一句用到這個單字的句子（先看 AI 標記，再用文字比對），找不到回傳 null
function vlFindExample(PDO $pdo, $lang, array $card, array $vocabRow = null) {
    if (!empty($card['lesson_vocab_id']) && vlTableExists($pdo, 'sentence_vocab_tags')) {
        $st = $pdo->prepare("SELECT s.jp_plain, s.jp_html, s.tw_translation FROM sentence_vocab_tags t JOIN sentences s ON s.id = t.sentence_id
            WHERE t.lesson_vocab_id = ? AND s.target_lang = ? AND s.jp_plain <> '' AND s.tw_translation <> '' ORDER BY CHAR_LENGTH(s.jp_plain) LIMIT 1");
        $st->execute([(int)$card['lesson_vocab_id'], $lang]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) return $r;
    }
    $v = $vocabRow ?: ['id' => 0, 'word' => $card['word'], 'reading' => $card['reading'], 'part_of_speech' => '', 'dict_form' => ''];
    $keys = array_values(array_filter(lcVocabKeys($v), fn($k) => lcIsLatin($k) || (lcHasKanji($k) ? mb_strlen($k) >= 1 : mb_strlen($k) >= 2)));
    if (!$keys) return null;
    usort($keys, fn($a, $b) => mb_strlen($b) - mb_strlen($a));
    $st = $pdo->prepare("SELECT jp_plain, jp_html, tw_translation FROM sentences WHERE target_lang = ? AND jp_plain LIKE ? AND tw_translation <> '' AND CHAR_LENGTH(jp_plain) BETWEEN 4 AND 80 ORDER BY CHAR_LENGTH(jp_plain) LIMIT 20");
    $st->execute([$lang, '%' . addcslashes($keys[0], '%_\\') . '%']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = ['text' => lcSentenceText($r['jp_plain']), 'kana' => lcKanaText($r['jp_html'], $r['jp_plain'])];
        if (lcHasVocab($s, $v + ['keys' => lcVocabKeys($v), 'rkeys' => lcReadingKeys($v)])) return $r;
    }
    return null;
}

// 這一輪要刷的卡：到期的（越不熟越前面）＋今天還能加的新單字（不熟的來源優先）
// $scope：'all' 全部、'weak' 只刷不熟的、'L{lesson_id}' 某一課的課本單字
function vlQueue(PDO $pdo, $uid, $lang, $scope = 'all', $newLimit = 20) {
    $where = "c.user_id = ? AND c.target_lang = ?";
    $params = [$uid, $lang];
    $join = "LEFT JOIN lesson_vocab v ON v.id = c.lesson_vocab_id";
    if ($scope === 'weak') $where .= " AND (c.weak_count > 0 OR c.lapses > 0 OR c.source <> 'lesson')";
    elseif (preg_match('/^L(\d+)$/', $scope, $m)) { $where .= " AND v.lesson_id = ?"; $params[] = (int)$m[1]; }
    $cols = "c.*, v.lesson_id, v.part_of_speech, v.dict_form, v.level";
    try { $pdo->query("SELECT level FROM lesson_vocab LIMIT 1"); } catch (PDOException $e) { $cols = "c.*, v.lesson_id, v.part_of_speech, v.dict_form, NULL AS level"; }

    $st = $pdo->prepare("SELECT $cols FROM vocab_cards c $join WHERE $where AND c.next_review_time IS NOT NULL AND c.next_review_time <= NOW()
        ORDER BY (c.lapses * 2 + c.weak_count) DESC, c.ease_factor ASC, c.next_review_time ASC LIMIT 150");
    $st->execute($params);
    $due = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $pdo->prepare("SELECT COUNT(*) FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND introduced_at >= CURDATE()");
    $st->execute([$uid, $lang]);
    $introduced = (int)$st->fetchColumn();
    // 選了某一課就不限新單字數量（跟句子複習一樣）
    $room = preg_match('/^L\d+$/', $scope) ? 200 : max(0, $newLimit - $introduced);
    $new = [];
    if ($room > 0) {
        $st = $pdo->prepare("SELECT $cols FROM vocab_cards c $join WHERE $where AND c.next_review_time IS NULL
            ORDER BY c.weak_count DESC, FIELD(c.source, 'marked', 'listening', 'speech', 'lesson'), v.lesson_id, v.sort_order, c.id LIMIT " . (int)$room);
        $st->execute($params);
        $new = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    $st = $pdo->prepare("SELECT COUNT(*) AS total, SUM(next_review_time IS NOT NULL) AS started, SUM(weak_count > 0 OR lapses > 0 OR source <> 'lesson') AS weak,
        SUM(next_review_time IS NOT NULL AND next_review_time <= NOW()) AS due, SUM(next_review_time IS NULL) AS fresh FROM vocab_cards WHERE user_id = ? AND target_lang = ?");
    $st->execute([$uid, $lang]);
    $stats = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
    $stats['introduced_today'] = $introduced;
    $stats['new_room'] = $room;
    return ['cards' => array_merge($due, $new), 'due' => count($due), 'new' => count($new), 'stats' => $stats];
}

// 給前端的卡片資料（沒有例句的先去句庫找，找到就存起來）
function vlCardOut(PDO $pdo, $lang, array $c, array $vocabById) {
    if (empty($c['ex_plain'])) {
        $ex = vlFindExample($pdo, $lang, $c, $c['lesson_vocab_id'] ? ($vocabById[(int)$c['lesson_vocab_id']] ?? null) : null);
        if ($ex) {
            $c['ex_plain'] = trim($ex['jp_plain']); $c['ex_html'] = $ex['jp_html']; $c['ex_tw'] = $ex['tw_translation']; $c['ex_source'] = 'library';
            $pdo->prepare("UPDATE vocab_cards SET ex_plain = ?, ex_html = ?, ex_tw = ?, ex_source = 'library' WHERE id = ?")
                ->execute([mb_substr($c['ex_plain'], 0, 500), $c['ex_html'], mb_substr((string)$c['ex_tw'], 0, 500), $c['id']]);
        }
    }
    return [
        'id' => (int)$c['id'], 'word' => $c['word'], 'reading' => (string)$c['reading'], 'meaning' => (string)$c['meaning'],
        'source' => $c['source'], 'weak' => (int)$c['weak_count'], 'lapses' => (int)$c['lapses'], 'isNew' => $c['next_review_time'] === null,
        'level' => (string)($c['level'] ?? ''), 'pos' => (string)($c['part_of_speech'] ?? ''),
        'ex_html' => (string)$c['ex_html'], 'ex_plain' => (string)$c['ex_plain'], 'ex_tw' => (string)$c['ex_tw'], 'ex_source' => (string)$c['ex_source'],
        'interval' => (int)$c['interval_days'],
    ];
}

// 評分：跟句子複習同一套 SM-2（困難當天再來、勉強小幅拉長、流利照係數、太簡單拉更長）
function vlRate(PDO $pdo, $uid, $cardId, $score, $stage = 0, $isRelearn = false) {
    $st = $pdo->prepare("SELECT * FROM vocab_cards WHERE id = ? AND user_id = ?");
    $st->execute([$cardId, $uid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new Exception('找不到這張單字卡');
    $ease = (float)$c['ease_factor']; $iv = (int)$c['interval_days']; $reps = (int)$c['repetitions']; $lapses = (int)$c['lapses'];
    // 同一輪重考只記紀錄，不再動排程（第一次評分已經排好了）
    if (!$isRelearn) {
        if ($score === 1) { $reps = 0; $iv = 0; $ease -= 0.2; $lapses++; }
        elseif ($score === 2) { $iv = $iv > 0 ? (int)ceil($iv * 1.2) : 1; $ease -= 0.05; }
        elseif ($score === 3) { $iv = $reps === 0 ? 1 : ($reps === 1 ? 3 : (int)ceil($iv * $ease)); $reps++; }
        else { $iv = $reps === 0 ? 4 : (int)ceil($iv * $ease * 1.3); $reps++; $ease += 0.15; }
        $ease = max(1.3, $ease);
        $iv = min($iv, 180);
        $next = date('Y-m-d H:i:s', strtotime("+{$iv} days"));
        $pdo->prepare("UPDATE vocab_cards SET ease_factor = ?, interval_days = ?, repetitions = ?, lapses = ?, next_review_time = ?, last_reviewed_at = NOW(),
            introduced_at = COALESCE(introduced_at, NOW()) WHERE id = ?")->execute([$ease, $iv, $reps, $lapses, $next, $cardId]);
    }
    $pdo->prepare("INSERT INTO vocab_logs (user_id, card_id, score, stage, is_relearn) VALUES (?,?,?,?,?)")->execute([$uid, $cardId, $score, max(0, min(2, (int)$stage)), $isRelearn ? 1 : 0]);
    return ['interval' => $iv];
}
