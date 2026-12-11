<?php
// vocab_ref_lib.php
// 單字覆蓋度：用標準單字表（日文 JLPT N5–N1、英文 CEFR A1–C2，見 data/vocab_ref/README.md）當分母，
// 看每一級有多少字已掌握、學習中、在單字卡裡還沒學、還沒碰過；也可以把某一級還沒碰過的常用字加進單字卡（補強）。
require_once __DIR__ . '/vocab_lib.php';

const VR_DATA_VERSION = 1; // data/vocab_ref/ 的檔案換了就加 1，會重新匯入
const VR_LEVELS = ['ja' => ['N5', 'N4', 'N3', 'N2', 'N1'], 'en' => ['A1', 'A2', 'B1', 'B2', 'C1', 'C2']];
const VR_STATUS = ['mastered' => '已掌握', 'learning' => '學習中', 'card' => '單字卡裡還沒學', 'none' => '還沒碰過'];

function vrReady(PDO $pdo) {
    static $ok = null;
    return $ok ??= vlTableExists($pdo, 'vocab_ref');
}
// 中文翻譯表（migrations/2026-12-10_add_vocab_ref_zh.sql）；沒跑就只顯示英文意思／詞性
function vrZhReady(PDO $pdo) {
    static $ok = null;
    return $ok ??= vlTableExists($pdo, 'vocab_ref_zh');
}

// 從 data/vocab_ref/ 匯入（版本沒變就不動）。同一個字出現在好幾級時留比較簡單的那一級
function vrImport(PDO $pdo) {
    if (!vrReady($pdo)) return false;
    if (vlSettingGet($pdo, 'vocab_ref_version') === (string)VR_DATA_VERSION) {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM vocab_ref")->fetchColumn();
        if ($n > 0) return true;
    }
    @set_time_limit(120);
    $dir = __DIR__ . '/data/vocab_ref/';
    $rows = [];
    // $key：同一個字的判斷（日文用 JMdict 編號，同一個詞在 N3 寫假名、N1 寫漢字也算同一個）
    $put = function ($lang, $level, $word, $reading, $alts, $gloss, $order, $key = '') use (&$rows) {
        $word = trim($word); $reading = trim($reading);
        if ($word === '') return;
        $rank = array_search($level, VR_LEVELS[$lang], true) + 1;
        $k = $key !== '' ? $lang . "\0#" . $key : $lang . "\0" . mb_strtolower($word) . "\0" . $reading;
        if (isset($rows[$k]) && $rows[$k][2] <= $rank) return;
        $rows[$k] = [$lang, $level, $rank, mb_substr($word, 0, 100), mb_substr($reading, 0, 100), mb_substr($alts, 0, 255), mb_substr($gloss, 0, 255), $order];
    };
    $read = function ($file, callable $each) {
        if (!is_file($file) || !($fh = fopen($file, 'r'))) return;
        $head = fgetcsv($fh, 0, ',', '"', '');
        $i = 0;
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count($r) < count($head)) continue;
            $each(array_combine($head, array_slice($r, 0, count($head))), $i++);
        }
        fclose($fh);
    };
    foreach (['N5' => 5, 'N4' => 4, 'N3' => 3, 'N2' => 2, 'N1' => 1] as $lv => $n) {
        $read($dir . "ja_jlpt_n{$n}.csv", function ($r, $i) use ($put, $lv) {
            $kana = trim($r['kana'] ?? '');
            $kanji = trim($r['kanji'] ?? '');
            $put('ja', $lv, $kanji !== '' ? $kanji : $kana, $kana, '', (string)($r['waller_definition'] ?? ''), $i, trim((string)($r['jmdict_seq'] ?? '')));
        });
    }
    foreach (['en_cefrj_1.5.csv', 'en_octanove_c1c2_1.0.csv'] as $f) {
        $read($dir . $f, function ($r, $i) use ($put) {
            $lv = strtoupper(trim($r['CEFR'] ?? ''));
            if (!in_array($lv, VR_LEVELS['en'], true)) return;
            $vars = array_values(array_filter(array_map('trim', explode('/', (string)$r['headword']))));
            if (!$vars) return;
            $put('en', $lv, $vars[0], '', implode('/', array_slice($vars, 1)), trim((string)($r['pos'] ?? '')), $i);
        });
    }
    if (!$rows) return false;
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM vocab_ref");
    foreach (array_chunk(array_values($rows), 500) as $chunk) {
        $sql = "INSERT IGNORE INTO vocab_ref (target_lang, level, level_rank, word, reading, alts, gloss, sort_order) VALUES " . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?)'));
        $pdo->prepare($sql)->execute(array_merge(...$chunk));
    }
    $pdo->commit();
    vlSettingSet($pdo, 'vocab_ref_version', VR_DATA_VERSION);
    return true;
}

// 每個標準單字在我的單字卡裡的狀態
//   mastered 已掌握（間隔 21 天以上，或斬掉）、learning 學習中、card 在單字卡裡還沒學、none 還沒碰過
// 比對用刷單字的同字判斷（ます形／辭書形、括號、英文大小寫）；標準表用漢字寫、卡片只寫假名的也算
function vrStatusOf(array $idx, array $ref) {
    $hit = vlFindSame($idx, $ref['word'], $ref['reading']);
    if (!$hit && $ref['reading'] !== '' && $ref['reading'] !== $ref['word']) $hit = vlFindSame($idx, $ref['reading'], '', false);
    if (!$hit && $ref['alts'] !== '') foreach (explode('/', $ref['alts']) as $a) if ($hit = vlFindSame($idx, $a, '')) break;
    if (!$hit) return ['none', null];
    if ($hit['status'] === 'known' || ($hit['status'] === 'learned' && $hit['iv'] >= VL_MASTERED_DAYS)) return ['mastered', $hit];
    return [$hit['status'] === 'learned' ? 'learning' : 'card', $hit];
}

// 全部標準單字＋狀態（一次請求只算一次）
function vrAll(PDO $pdo, $uid, $lang) {
    static $cache = [];
    if (isset($cache["$uid|$lang"])) return $cache["$uid|$lang"];
    $st = $pdo->prepare(vrZhReady($pdo)
        ? "SELECT r.id, r.level, r.level_rank, r.word, r.reading, r.alts, r.gloss, r.sort_order, z.zh FROM vocab_ref r LEFT JOIN vocab_ref_zh z ON z.target_lang = r.target_lang AND z.word = r.word AND z.reading = r.reading WHERE r.target_lang = ? ORDER BY r.level_rank, r.sort_order"
        : "SELECT id, level, level_rank, word, reading, alts, gloss, sort_order, NULL AS zh FROM vocab_ref WHERE target_lang = ? ORDER BY level_rank, sort_order");
    $st->execute([$lang]);
    $idx = vlCardIndex($pdo, $uid, $lang);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        [$s, $hit] = vrStatusOf($idx, $r);
        $r['status'] = $s;
        $r['card_word'] = $hit['word'] ?? null;
        $out[] = $r;
    }
    return $cache["$uid|$lang"] = $out;
}

// 每張單字卡的級數 [card id => 級數]：先看標準單字表（同字判斷），對不到再看課本單字標的級數
function vrCardLevels(PDO $pdo, $uid, $lang) {
    static $cache = [];
    if (isset($cache["$uid|$lang"])) return $cache["$uid|$lang"];
    $out = [];
    if (vrReady($pdo)) {
        vrImport($pdo);
        $idx = vlCardIndex($pdo, $uid, $lang);
        $st = $pdo->prepare("SELECT level, word, reading, alts FROM vocab_ref WHERE target_lang = ? ORDER BY level_rank, sort_order");
        $st->execute([$lang]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            [, $hit] = vrStatusOf($idx, $r);
            if ($hit && !isset($out[(int)$hit['id']])) $out[(int)$hit['id']] = $r['level'];
        }
    }
    try {
        $st = $pdo->prepare("SELECT c.id, v.level FROM vocab_cards c JOIN lesson_vocab v ON v.id = c.lesson_vocab_id WHERE c.user_id = ? AND c.target_lang = ? AND v.level IS NOT NULL AND v.level <> ''");
        $st->execute([$uid, $lang]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($out[(int)$r['id']]) && in_array($r['level'], VR_LEVELS[$lang] ?? [], true)) $out[(int)$r['id']] = $r['level'];
    } catch (PDOException $e) { /* lesson_vocab 沒有 level 欄位：只用標準表 */ }
    return $cache["$uid|$lang"] = $out;
}

// 熱力圖：每一級各狀態的字數
function vrCoverage(PDO $pdo, $uid, $lang) {
    $levels = [];
    foreach (VR_LEVELS[$lang] ?? [] as $lv) $levels[$lv] = ['level' => $lv, 'total' => 0] + array_fill_keys(array_keys(VR_STATUS), 0);
    foreach (vrAll($pdo, $uid, $lang) as $r) { $levels[$r['level']]['total']++; $levels[$r['level']][$r['status']]++; }
    // 我的單字卡裡不在標準表的字（課本、錄音／文件的專業單字等）
    $st = $pdo->prepare("SELECT COUNT(*) FROM vocab_cards WHERE user_id = ? AND target_lang = ?");
    $st->execute([$uid, $lang]);
    $cards = (int)$st->fetchColumn();
    $matched = [];
    foreach (vrAll($pdo, $uid, $lang) as $r) if ($r['card_word'] !== null) $matched[$r['card_word']] = true;
    return ['levels' => array_values($levels), 'cards' => $cards, 'outside' => max(0, $cards - count($matched))];
}

// 點格子：這一級這個狀態的字
function vrList(PDO $pdo, $uid, $lang, $level, $status, $limit = 300) {
    $out = [];
    foreach (vrAll($pdo, $uid, $lang) as $r) {
        if ($r['level'] !== $level || ($status !== '' && $r['status'] !== $status)) continue;
        $out[] = ['id' => (int)$r['id'], 'word' => $r['word'], 'reading' => $r['reading'] !== $r['word'] ? $r['reading'] : '', 'gloss' => $r['gloss'], 'zh' => (string)$r['zh'], 'status' => $r['status'], 'card_word' => $r['card_word']];
        if (count($out) >= $limit) break;
    }
    return $out;
}

// 補強：從這一級「還沒碰過」的字裡，請 AI 挑最常用的 $n 個（順便給中文意思），加進單字卡（來源「標準單字表」）
function vrFill(PDO $pdo, array $config, $uid, $lang, $level, $n) {
    $cands = array_values(array_filter(vrAll($pdo, $uid, $lang), fn($r) => $r['level'] === $level && $r['status'] === 'none'));
    if (!$cands) return ['added' => [], 'skipped' => 0];
    $n = max(1, min(50, (int)$n));
    $pool = array_slice($cands, 0, 400); // 一次給 AI 挑的範圍
    $byId = [];
    foreach ($pool as $r) $byId[(int)$r['id']] = $r;
    require_once __DIR__ . '/AiService.php';
    $ai = new AiService($config);
    $picked = $ai->pickUsefulVocab(array_map(fn($r) => ['word' => $r['word'], 'reading' => $r['reading'], 'gloss' => $r['gloss']], $byId), $n, $level);
    if (!$picked) { // AI 沒回：照表的順序拿前面的
        foreach (array_slice($pool, 0, $n) as $r) $picked[(int)$r['id']] = '';
    }
    $added = []; $skipped = 0;
    foreach ($picked as $id => $meaning) {
        if (!isset($byId[$id])) continue;
        $r = $byId[$id];
        if ($meaning !== '') vrZhSave($pdo, $lang, $r, $meaning);
        $res = vlAddCard($pdo, $uid, $lang, $r['word'], $r['reading'] !== $r['word'] ? $r['reading'] : '', $meaning !== '' ? $meaning : (string)$r['zh'], 'ref');
        if ($res['dup']) { $skipped++; continue; }
        $added[] = $r['word'];
        if (count($added) >= $n) break;
    }
    return ['added' => $added, 'skipped' => $skipped];
}

// 單一個字加進單字卡（熱力圖清單裡按「加入」、快速篩選按「不會」）
// $known = true：「早就會」，加進去直接斬掉（算已掌握，不會出現在刷單字）；單字卡裡已經有但還沒學的，也改成斬掉
// 回傳 undo：快速篩選按「上一個」時怎麼還原（new＝這次新建的卡、known＝原本就有的卡被改成斬掉、空＝沒動到）
function vrAddOne(PDO $pdo, $uid, $lang, $refId, $known = false) {
    $r = vrRef($pdo, $lang, $refId);
    $zh = vrZhReady($pdo) ? vrZhGet($pdo, $lang, [$r])[(int)$r['id']] ?? '' : '';
    $res = vlAddCard($pdo, $uid, $lang, $r['word'], $r['reading'] !== $r['word'] ? $r['reading'] : '', $zh, 'ref');
    $res['undo'] = $res['dup'] === null ? 'new' : '';
    if ($known && $res['status'] === 'card') {
        $st = $pdo->prepare("UPDATE vocab_cards SET next_review_time = ?, interval_days = 36500, introduced_at = COALESCE(introduced_at, NOW()), last_reviewed_at = NOW() WHERE id = ? AND user_id = ? AND next_review_time IS NULL");
        $st->execute([VL_KNOWN_AT, $res['id'], $uid]);
        if ($res['undo'] === '' && $st->rowCount()) $res['undo'] = 'known';
        $res['status'] = 'known';
    }
    return $res;
}

// 快速篩選按「上一個」：把剛剛那一下還原。新建的卡刪掉（還沒練過才刪），原本就有被改成斬掉的改回還沒學
function vrUndo(PDO $pdo, $uid, $lang, $cardId, $how) {
    if ($how === 'new') {
        $pdo->prepare("DELETE FROM vocab_cards WHERE id = ? AND user_id = ? AND target_lang = ? AND source = 'ref' AND repetitions = 0 AND (next_review_time IS NULL OR next_review_time = ?)")
            ->execute([(int)$cardId, $uid, $lang, VL_KNOWN_AT]);
    } elseif ($how === 'known') {
        $pdo->prepare("UPDATE vocab_cards SET next_review_time = NULL, interval_days = 0, introduced_at = NULL, last_reviewed_at = NULL WHERE id = ? AND user_id = ? AND target_lang = ? AND next_review_time = ? AND repetitions = 0")
            ->execute([(int)$cardId, $uid, $lang, VL_KNOWN_AT]);
    }
}

function vrRef(PDO $pdo, $lang, $refId) {
    $st = $pdo->prepare("SELECT id, word, reading, gloss FROM vocab_ref WHERE id = ? AND target_lang = ?");
    $st->execute([(int)$refId, $lang]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new Exception('找不到這個字');
    return $r;
}

// ===== 中文翻譯（標準表只有英文意思或詞性；請 AI 翻，存起來兩人共用） =====
function vrZhGet(PDO $pdo, $lang, array $refs) {
    if (!$refs) return [];
    $conds = []; $args = [$lang];
    foreach ($refs as $r) { $conds[] = '(word = ? AND reading = ?)'; $args[] = $r['word']; $args[] = $r['reading']; }
    $st = $pdo->prepare("SELECT word, reading, zh FROM vocab_ref_zh WHERE target_lang = ? AND (" . implode(' OR ', $conds) . ")");
    $st->execute($args);
    $have = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $z) $have[$z['word'] . "\0" . $z['reading']] = $z['zh'];
    $out = [];
    foreach ($refs as $r) if (isset($have[$r['word'] . "\0" . $r['reading']])) $out[(int)$r['id']] = $have[$r['word'] . "\0" . $r['reading']];
    return $out;
}
function vrZhSave(PDO $pdo, $lang, array $r, $zh) {
    if (!vrZhReady($pdo) || trim($zh) === '') return;
    $pdo->prepare("INSERT INTO vocab_ref_zh (target_lang, word, reading, zh) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE zh = VALUES(zh)")
        ->execute([$lang, $r['word'], $r['reading'], mb_substr(trim($zh), 0, 255)]);
}
// 這幾個字（最多 40 個）的中文，沒有的請 AI 翻；回 [ref id => 中文]
function vrZhFetch(PDO $pdo, array $config, $lang, array $ids) {
    if (!vrZhReady($pdo)) throw new Exception('要看中文翻譯，請先在 phpMyAdmin 執行 migrations/2026-12-10_add_vocab_ref_zh.sql。');
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 40);
    if (!$ids) return [];
    $st = $pdo->prepare("SELECT id, word, reading, gloss FROM vocab_ref WHERE target_lang = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute(array_merge([$lang], $ids));
    $refs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $refs[(int)$r['id']] = $r;
    $have = vrZhGet($pdo, $lang, array_values($refs));
    $need = array_diff_key($refs, $have);
    if ($need) {
        require_once __DIR__ . '/AiService.php';
        $ai = new AiService($config);
        $got = $ai->translateRefVocab(array_map(fn($r) => ['word' => $r['word'], 'reading' => $r['reading'] !== $r['word'] ? $r['reading'] : '', 'gloss' => $r['gloss']], $need));
        foreach ($got as $id => $zh) { vrZhSave($pdo, $lang, $need[$id], $zh); $have[$id] = $zh; }
    }
    return $have;
}
