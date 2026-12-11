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
        $r['card_id'] = isset($hit['id']) ? (int)$hit['id'] : null;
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


// ===== 單字趨勢：用作答紀錄回推每一天每個字的狀態 =====
// 狀態代號：0 還沒碰過、1 單字卡裡還沒學、2 學習中、3 已掌握（間隔 21 天以上）、4 斬掉
// 回推照刷單字的評分規則（vlRate）重算每次作答後的間隔；沒有紀錄的動作（單字管理斬掉、早就會）用卡片上的時間當那天。
// 換日跟刷單字一樣是凌晨 4 點。
const VR_TREND_MAX_DAYS = 366;

// 每張卡的狀態時間線 [card id => [[日期, 狀態], ...]]（日期由舊到新，同一天只留最後的狀態）
function vrCardTimelines(PDO $pdo, $uid, $lang) {
    $st = $pdo->prepare("SELECT id, DATE(created_at - INTERVAL 4 HOUR) AS d0, next_review_time = ? AS known, interval_days,
            DATE(GREATEST(COALESCE(last_reviewed_at, created_at), COALESCE(introduced_at, created_at), created_at) - INTERVAL 4 HOUR) AS dk
        FROM vocab_cards WHERE user_id = ? AND target_lang = ?");
    $st->execute([VL_KNOWN_AT, $uid, $lang]);
    $cards = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) $cards[(int)$c['id']] = $c;
    $logs = [];
    $st = $pdo->prepare("SELECT g.card_id, DATE(g.created_at - INTERVAL 4 HOUR) AS d, g.score, g.is_relearn FROM vocab_logs g
        JOIN vocab_cards c ON c.id = g.card_id WHERE g.user_id = ? AND c.target_lang = ? ORDER BY g.id");
    $st->execute([$uid, $lang]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) $logs[(int)$g['card_id']][] = $g;
    $out = [];
    foreach ($cards as $id => $c) {
        $tl = [];
        $put = function ($d, $s) use (&$tl) {
            $n = count($tl);
            if ($n && $tl[$n - 1][0] === $d) $tl[$n - 1][1] = $s;
            elseif (!$n || $tl[$n - 1][1] !== $s) $tl[] = [$d, $s];
        };
        $put($c['d0'], 1);
        $ease = 2.5; $iv = 0; $reps = 0; $known = false; $started = false;
        foreach ($logs[$id] ?? [] as $g) {
            $sc = (int)$g['score']; $rl = (int)$g['is_relearn'] === 1;
            if ($known) { $known = false; $iv = 0; $reps = 0; } // 斬掉後又有作答＝中間解封過
            if ($sc === 4 && !$rl) { $known = true; $started = true; $put($g['d'], 4); continue; }
            if ($rl) { if ($sc >= 2 && $iv === 0 && $started) $iv = 1; }
            elseif ($sc === 1) { if ($started && $reps > 0) $ease -= 0.2; $reps = 0; $iv = 0; }
            elseif ($sc === 2) { $iv = (!$started || $iv <= 0) ? 1 : max($iv + 1, (int)ceil($iv * 1.2)); if ($started) $ease -= 0.05; $reps = max($reps, 1); }
            else { $iv = $reps === 0 ? 1 : ($reps === 1 ? 3 : (int)ceil($iv * $ease)); $reps++; }
            $ease = max(1.3, min(3.0, $ease)); $iv = min($iv, 180); $started = true;
            $put($g['d'], $iv >= VL_MASTERED_DAYS ? 3 : 2);
        }
        // 現在是斬掉的，但最後一筆紀錄不是斬掉（單字管理斬掉、早就會）：用卡片上的時間
        if ((int)$c['known'] && (!$tl || end($tl)[1] !== 4)) $put(max($c['dk'], end($tl)[0]), 4);
        $out[$id] = $tl;
    }
    return $out;
}

function vrTrend(PDO $pdo, $uid, $lang, $days) {
    $days = max(7, min(VR_TREND_MAX_DAYS, (int)$days));
    $today = $pdo->query("SELECT DATE(NOW() - INTERVAL 4 HOUR)")->fetchColumn();
    $dates = [];
    for ($i = $days - 1; $i >= 0; $i--) $dates[] = date('Y-m-d', strtotime("$today -$i day"));
    $before = date('Y-m-d', strtotime($dates[0] . ' -1 day'));
    $wk = date('Y-m-d', strtotime("$today -7 day"));
    $tls = vrCardTimelines($pdo, $uid, $lang);
    $at = function (array $tl, $d) { $s = 0; foreach ($tl as [$x, $v]) { if ($x > $d) break; $s = $v; } return $s; };

    $lvs = VR_LEVELS[$lang] ?? [];
    $total = array_fill_keys($lvs, 0);
    $cov = []; $chg = []; $week = []; $base = array_fill_keys($lvs, 0);
    foreach ($lvs as $lv) {
        $cov[$lv] = array_fill(0, $days, 0);
        $chg[$lv] = ['added' => 0, 'started' => 0, 'mastered' => 0, 'known' => 0];
        $week[$lv] = ['mastered' => 0, 'learning' => 0, 'card' => 0];
    }
    $seen = [];
    foreach (vrAll($pdo, $uid, $lang) as $r) {
        $lv = $r['level'];
        $total[$lv]++;
        $cid = $r['card_id'];
        if ($cid === null || !isset($tls[$cid])) continue;
        $tl = $tls[$cid];
        // 今天照現在的狀態（跟熱力圖一致）；過去照回推
        $now = ['none' => 0, 'card' => 1, 'learning' => 2, 'mastered' => 3][$r['status']] ?? 0;
        if ($now === 3 && end($tl)[1] === 4) $now = 4;
        $j = 0; $s = 0; $n = count($tl);
        foreach ($dates as $i => $d) {
            while ($j < $n && $tl[$j][0] <= $d) { $s = $tl[$j][1]; $j++; }
            $v = $i === $days - 1 ? $now : $s;
            if ($v >= 2) $cov[$lv][$i]++;
        }
        $a = $at($tl, $before);
        if ($a >= 2) $base[$lv]++;
        $chg[$lv]['added'] += (int)($a === 0 && $now > 0);
        $chg[$lv]['started'] += (int)($a <= 1 && $now >= 2);
        $chg[$lv]['mastered'] += (int)($a < 3 && $now >= 3);
        $chg[$lv]['known'] += (int)($a !== 4 && $now === 4);
        $w = $at($tl, $wk);
        if ($w >= 3) $week[$lv]['mastered']++; elseif ($w === 2) $week[$lv]['learning']++; elseif ($w === 1) $week[$lv]['card']++;
    }
    $cnt = $cov;
    foreach ($lvs as $lv) {
        $t = max(1, $total[$lv]);
        $cov[$lv] = array_map(fn($x) => round($x / $t * 100, 1), $cov[$lv]);
        $week[$lv]['none'] = $total[$lv] - $week[$lv]['mastered'] - $week[$lv]['learning'] - $week[$lv]['card'];
    }
    // 每天練習量：作答幾次（不含同一輪再出）、第一次學幾個字
    $practice = array_fill_keys($dates, ['reviews' => 0, 'new' => 0]);
    $st = $pdo->prepare("SELECT DATE(g.created_at - INTERVAL 4 HOUR) d, COUNT(*) n FROM vocab_logs g JOIN vocab_cards c ON c.id = g.card_id
        WHERE g.user_id = ? AND c.target_lang = ? AND g.is_relearn = 0 AND g.created_at >= ? GROUP BY d");
    $st->execute([$uid, $lang, $dates[0]]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($practice[$r['d']])) $practice[$r['d']]['reviews'] = (int)$r['n'];
    $st = $pdo->prepare("SELECT d, COUNT(*) n FROM (SELECT DATE(MIN(g.created_at) - INTERVAL 4 HOUR) d FROM vocab_logs g JOIN vocab_cards c ON c.id = g.card_id
        WHERE g.user_id = ? AND c.target_lang = ? GROUP BY g.card_id) x WHERE d >= ? GROUP BY d");
    $st->execute([$uid, $lang, $dates[0]]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($practice[$r['d']])) $practice[$r['d']]['new'] = (int)$r['n'];
    $st = $pdo->prepare("SELECT DATE(MIN(g.created_at) - INTERVAL 4 HOUR) FROM vocab_logs g WHERE g.user_id = ?");
    $st->execute([$uid]);
    return ['dates' => $dates, 'total' => $total, 'coverage' => $cov, 'covered' => $cnt, 'covered_before' => $base, 'changes' => $chg, 'week_ago' => $week,
        'practice' => array_values($practice), 'first_log' => $st->fetchColumn() ?: null];
}
