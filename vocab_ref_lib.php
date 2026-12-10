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
    $st = $pdo->prepare("SELECT id, level, level_rank, word, reading, alts, gloss, sort_order FROM vocab_ref WHERE target_lang = ? ORDER BY level_rank, sort_order");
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
        $out[] = ['id' => (int)$r['id'], 'word' => $r['word'], 'reading' => $r['reading'] !== $r['word'] ? $r['reading'] : '', 'gloss' => $r['gloss'], 'status' => $r['status'], 'card_word' => $r['card_word']];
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
        $res = vlAddCard($pdo, $uid, $lang, $r['word'], $r['reading'] !== $r['word'] ? $r['reading'] : '', $meaning, 'ref');
        if ($res['dup']) { $skipped++; continue; }
        $added[] = $r['word'];
        if (count($added) >= $n) break;
    }
    return ['added' => $added, 'skipped' => $skipped];
}

// 單一個字加進單字卡（熱力圖清單裡按「加入」、快速篩選按「不會」）
// $known = true：「早就會」，加進去直接斬掉（算已掌握，不會出現在刷單字）；單字卡裡已經有但還沒學的，也改成斬掉
function vrAddOne(PDO $pdo, $uid, $lang, $refId, $known = false) {
    $st = $pdo->prepare("SELECT word, reading FROM vocab_ref WHERE id = ? AND target_lang = ?");
    $st->execute([(int)$refId, $lang]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new Exception('找不到這個字');
    $res = vlAddCard($pdo, $uid, $lang, $r['word'], $r['reading'] !== $r['word'] ? $r['reading'] : '', '', 'ref');
    if ($known && $res['status'] === 'card') {
        $pdo->prepare("UPDATE vocab_cards SET next_review_time = ?, interval_days = 36500, introduced_at = COALESCE(introduced_at, NOW()), last_reviewed_at = NOW() WHERE id = ? AND user_id = ? AND next_review_time IS NULL")
            ->execute([VL_KNOWN_AT, $res['id'], $uid]);
        $res['status'] = 'known';
    }
    return $res;
}
