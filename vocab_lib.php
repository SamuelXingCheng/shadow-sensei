<?php
// vocab_lib.php
// 刷單字模式：單字卡的來源整理、出題順序、例句、評分排程。
// 單字來源：課本單字（lesson_vocab）、複習時「卡在哪」標的不熟單字（review_logs.weak_words）、
//          聽解點的不懂單字和一段話想講但不會的字（listening_words）、錄音／文件擷取的專業單字（material_words）。
require_once __DIR__ . '/library_check_lib.php';

const VL_SOURCES = ['marked' => '複習時標不熟', 'listening' => '聽解不懂', 'speech' => '一段話想講', 'material' => '錄音／文件', 'manual' => '自己加的', 'extend' => '延伸單字', 'ref' => '標準單字表', 'lesson' => '課本單字'];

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
    $st = $pdo->prepare("SELECT v.id, v.lesson_id, v.word, v.reading, v.meaning, v.part_of_speech, v.dict_form, v.verb_group FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ? ORDER BY v.lesson_id, v.sort_order, v.id");
    $st->execute([$lang]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// 把各來源的單字整理成卡片（新增沒有的；不熟的次數重新計算）。每次打開單字頁跑一次
// 便宜的「資料有沒有變」檢查：只算課本單字、複習標記、聽解不懂單字的筆數和最大編號（幾個 COUNT，毫秒等級）。
// 跟上次同步時一樣就完全不用整理（整理要把每個標記跟課本單字比對，主機上要好幾秒）
function vlSourceSig(PDO $pdo, $uid, $lang) {
    $parts = [];
    try {
        $st = $pdo->prepare("SELECT COUNT(*), MAX(v.id) FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ?");
        $st->execute([$lang]); $parts[] = implode('/', $st->fetch(PDO::FETCH_NUM));
    } catch (PDOException $e) { $parts[] = '-'; }
    try {
        $st = $pdo->prepare("SELECT COUNT(*), MAX(id) FROM review_logs WHERE user_id = ? AND created_at >= NOW() - INTERVAL 120 DAY AND weak_words IS NOT NULL AND weak_words <> ''");
        $st->execute([$uid]); $parts[] = implode('/', $st->fetch(PDO::FETCH_NUM));
    } catch (PDOException $e) { $parts[] = '-'; }
    try {
        $st = $pdo->prepare("SELECT COUNT(*), MAX(id) FROM listening_words WHERE user_id = ? AND target_lang = ?");
        $st->execute([$uid, $lang]); $parts[] = implode('/', $st->fetch(PDO::FETCH_NUM));
    } catch (PDOException $e) { $parts[] = '-'; }
    try {
        $st = $pdo->prepare("SELECT COUNT(*), MAX(id) FROM material_words WHERE user_id = ? AND target_lang = ?");
        $st->execute([$uid, $lang]); $parts[] = implode('/', $st->fetch(PDO::FETCH_NUM));
    } catch (PDOException $e) { $parts[] = '-'; }
    return md5(VL_SYNC_VERSION . '|' . implode('|', $parts));
}
const VL_SYNC_VERSION = 4; // 同步規則改了就加 1，讓大家重新整理一次（4：課本單字連回已經有的同字卡）

function vlSettingGet(PDO $pdo, $k) {
    try { $st = $pdo->prepare("SELECT v FROM app_settings WHERE k = ?"); $st->execute([$k]); $v = $st->fetchColumn(); return $v === false ? null : $v; }
    catch (PDOException $e) { return null; }
}
function vlSettingSet(PDO $pdo, $k, $v) {
    try { $pdo->prepare("INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$k, (string)$v]); return true; }
    catch (PDOException $e) { return false; }
}

// 需不需要整理：資料變了，或還沒有 app_settings 表（記不住上次的結果，只好每次整理）
function vlSyncNeeded(PDO $pdo, $uid, $lang) {
    $last = vlSettingGet($pdo, "vocab_src_{$uid}_{$lang}");
    return $last === null || $last !== vlSourceSig($pdo, $uid, $lang);
}

function vlSync(PDO $pdo, $uid, $lang) {
    $srcSig = vlSourceSig($pdo, $uid, $lang);
    vlSyncWork($pdo, $uid, $lang);
    vlSettingSet($pdo, "vocab_src_{$uid}_{$lang}", $srcSig);
}

function vlSyncWork(PDO $pdo, $uid, $lang) {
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
    // 2b. 錄音／文件擷取的專業單字：例句用錄音裡的原句（同一個字出現在好幾份，用最新的那句）
    if (vlTableExists($pdo, 'material_words')) {
        $st = $pdo->prepare("SELECT word, reading, meaning, context, context_html, context_tw FROM material_words WHERE user_id = ? AND target_lang = ? ORDER BY id");
        $st->execute([$uid, $lang]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $w = trim($r['word']);
            if ($w === '' || (isset($weak[$w]) && $weak[$w]['source'] !== 'material')) continue;
            $ctx = trim((string)$r['context']);
            $ex = $ctx !== '' ? [$ctx, (string)$r['context_html'] ?: htmlspecialchars($ctx, ENT_QUOTES, 'UTF-8'), trim((string)$r['context_tw'])] : null;
            $weak[$w] = ['n' => 0, 'source' => 'material', 'ex' => $ex, 'meaning' => mb_substr(trim((string)$r['meaning']), 0, 255) ?: null, 'reading' => trim((string)$r['reading'])];
        }
    }
    // 3. 複習時「卡在哪」勾的不熟單字（最近 120 天）：每次標記和標的那一句一起記，下面要用句子確認是哪個字
    $marks = [];
    if (vlTableExists($pdo, 'review_logs')) {
        $st = $pdo->prepare("SELECT r.weak_words, s.jp_plain, s.jp_html, s.tw_translation FROM review_logs r JOIN sentences s ON s.id = r.sentence_id
            WHERE r.user_id = ? AND s.target_lang = ? AND r.weak_words IS NOT NULL AND r.weak_words <> '' AND r.created_at >= NOW() - INTERVAL 120 DAY ORDER BY r.id");
        $st->execute([$uid, $lang]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach (array_filter(array_map('trim', explode('、', (string)$r['weak_words']))) as $w) $marks[] = [$w, $r];
        }
    }

    // 不熟單字能對到課本單字的，算在那張課本卡上（「行き」→ 課本的「行きます」）。
    // 一定要那一句真的有這個課本單字才算：斷詞常切出「出」「見」這種片段，以前會被對到「出します」「見せます」，
    // 例句卻是「出かける」「見つけました」。對不到課本單字的片段（一個字、或兩個假名以內）直接略過。
    $vocabCache = [];
    $withKeys = function ($v) use (&$vocabCache) {
        $id = (int)$v['id'];
        return $vocabCache[$id] ??= $v + ['keys' => lcVocabKeys($v), 'rkeys' => lcReadingKeys($v)];
    };
    $inSentence = function ($vid, $plain, $html) use ($byId, $withKeys) {
        if (!$vid || !isset($byId[$vid])) return false;
        return vlVocabInSentence($withKeys($byId[$vid]), $plain, $html);
    };
    $tooShort = fn($w) => !lcIsLatin($w) && (mb_strlen($w) < 2 || (!lcHasKanji($w) && mb_strlen($w) <= 2));
    // 比對很花時間（每個標記都要跟全部課本單字比、每次重算語幹），先把每個課本單字比對要用的東西算好，同一個字的結果也記下來
    $prep = [];
    foreach ($vocabRows as $v) {
        $prep[] = ['id' => (int)$v['id'], 'v' => $v, 'latin' => lcIsLatin($v['word'] ?? ''), 'lw' => mb_strtolower(trim((string)$v['word'])),
            'cw' => lcCleanWord($v['word']), 'cr' => lcCleanWord($v['reading'] ?? ''), 'cd' => !empty($v['dict_form']) ? lcCleanWord($v['dict_form']) : null,
            'keys' => array_values(array_filter($withKeys($v)['keys'], fn($k) => mb_strlen($k) >= 2 || lcHasKanji($k)))];
    }
    $matchCache = [];
    // 跟 lcTagMatches 同一套規則，回傳對得到的課本單字 id（照課本順序）；英文照舊用 lcTagMatches
    $matches = function ($w) use (&$matchCache, $prep) {
        if (isset($matchCache[$w])) return $matchCache[$w];
        $out = [];
        $latin = lcIsLatin($w);
        $t = $latin ? '' : lcCleanWord($w);
        foreach ($prep as $p) {
            if ($latin || $p['latin']) { if (lcTagMatches($w, $p['v'])) $out[] = $p['id']; continue; }
            if ($t === '') break;
            $ok = $t === $p['cw'] || ($p['cr'] !== '' && $t === $p['cr']) || $t === (string)$p['v']['word'] || ($p['cd'] !== null && $t === $p['cd']);
            if (!$ok) foreach ($p['keys'] as $k) if (mb_strpos($t, $k) === 0) { $ok = true; break; }
            if ($ok) $out[] = $p['id'];
        }
        return $matchCache[$w] = $out;
    };
    $resolveCache = [];
    $resolve = function ($w) use (&$resolveCache, $vocabRows) {
        return array_key_exists($w, $resolveCache) ? $resolveCache[$w] : ($resolveCache[$w] = $vocabRows ? lcResolveVocabId($w, $vocabRows) : null);
    };
    $resolved = [];
    $add = function ($key, $word, $vid, $source, $n, $ex, $meaning, $reading = null) use (&$resolved) {
        if (!isset($resolved[$key])) { $resolved[$key] = ['word' => $word, 'vid' => $vid, 'source' => $source, 'n' => 0, 'ex' => null, 'meaning' => $meaning, 'reading' => $reading]; }
        $resolved[$key]['n'] += $n;
        if ($ex && !$resolved[$key]['ex']) $resolved[$key]['ex'] = $ex;
        if ($source !== 'marked' && $resolved[$key]['source'] === 'marked') $resolved[$key]['source'] = $source;
    };
    foreach ($weak as $w => $item) { // 聽解、一段話
        $vid = $resolve($w);
        if ($vid && $item['ex'] && !$inSentence($vid, $item['ex'][0], $item['ex'][1])) $vid = null;
        if (!$vid && $tooShort($w)) continue;
        // 課本單字用課本的意思，例句另外找（當時那句的意思可能不同，例如「かけます」課本是打電話、句子是鎖門）
        $add($vid ? 'v' . $vid : 'w' . $w, $vid ? $byId[$vid]['word'] : $w, $vid, $item['source'], $item['n'], $vid ? null : $item['ex'], $item['meaning'], ($item['reading'] ?? '') !== '' ? $item['reading'] : null);
    }
    foreach ($marks as [$w, $r]) {
        $vid = $resolve($w);
        if ($vid && !$inSentence($vid, $r['jp_plain'], $r['jp_html'])) {
            // 第一個對到的不在句子裡：在這一句裡用到的課本單字中再找一次
            $vid = null;
            foreach ($matches($w) as $cand) {
                if ($inSentence($cand, $r['jp_plain'], $r['jp_html'])) { $vid = $cand; break; }
            }
        }
        if (!$vid && $tooShort($w)) continue;
        $ex = (!$vid && mb_stripos((string)$r['jp_plain'], $w) !== false) ? [trim($r['jp_plain']), (string)$r['jp_html'], (string)$r['tw_translation']] : null;
        $add($vid ? 'v' . $vid : 'w' . $w, $vid ? $byId[$vid]['word'] : $w, $vid, 'marked', 1, $ex, null);
    }
    // 跟上次同步比：課本單字和不熟單字都沒變就不用再寫資料庫（每次幾百筆寫入，主機上會花好幾秒）
    $sig = md5(json_encode([VL_SYNC_VERSION, count($vocabRows), $vocabRows ? max(array_keys($byId)) : 0, $resolved], JSON_UNESCAPED_UNICODE));
    $sigKey = "vocab_sync_{$uid}_{$lang}";
    $hasSettings = vlTableExists($pdo, 'app_settings');
    if ($hasSettings) {
        $st = $pdo->prepare("SELECT v FROM app_settings WHERE k = ?");
        $st->execute([$sigKey]);
        if ($st->fetchColumn() === $sig) return;
    }
    // 1. 課本單字：已經有同一個字的卡就連回課本單字，沒有才建新卡
    $cardOfVid = $vocabRows ? vlLinkLessonCards($pdo, $uid, $lang, $vocabRows) : [];
    // 課本單字卡不用「當時那句」當例句（意思可能跟課本不同），以前存的清掉，改用句庫或 AI 照課本意思造的
    $pdo->prepare("UPDATE vocab_cards SET ex_plain = NULL, ex_html = NULL, ex_tw = NULL, ex_source = NULL
        WHERE user_id = ? AND target_lang = ? AND lesson_vocab_id IS NOT NULL AND ex_source IN ('context', 'library')")->execute([$uid, $lang]);
    $saveSig = function () use ($pdo, $hasSettings, $sigKey, $sig) {
        if ($hasSettings) $pdo->prepare("INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$sigKey, $sig]);
    };
    if (!$resolved) { $saveSig(); return; }
    $pdo->beginTransaction(); // 幾百筆寫入包成一次，比一筆一筆提交快很多

    // 不熟的來源每次重算：課本卡先改回「課本單字」，下面有標記的再改成標記來源
    $pdo->prepare("UPDATE vocab_cards SET source = 'lesson' WHERE user_id = ? AND target_lang = ? AND lesson_vocab_id IS NOT NULL AND source <> 'lesson'")->execute([$uid, $lang]);
    $pdo->prepare("UPDATE vocab_cards SET weak_count = 0 WHERE user_id = ? AND target_lang = ? AND weak_count > 0")->execute([$uid, $lang]);
    $ins = $pdo->prepare("INSERT INTO vocab_cards (user_id, target_lang, word, reading, meaning, source, lesson_vocab_id, weak_count, ex_plain, ex_html, ex_tw, ex_source)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE weak_count = VALUES(weak_count), source = IF(source = 'lesson', VALUES(source), source),
            meaning = COALESCE(meaning, VALUES(meaning)), reading = COALESCE(reading, VALUES(reading)),
            ex_html = IF(ex_plain IS NULL, VALUES(ex_html), ex_html), ex_tw = IF(ex_plain IS NULL, VALUES(ex_tw), ex_tw),
            ex_source = IF(ex_plain IS NULL, VALUES(ex_source), ex_source),
            ex_plain = IF(ex_plain IS NULL, VALUES(ex_plain), ex_plain)"); // ex_plain 放最後：MySQL 依序更新，先改它後面的判斷就會看到新值
    // 對到課本單字、而且那個課本單字已經有卡的：記在那張卡上（卡片的字可能是辭書形，課本是ます形，用字去對會多建一張）。
    // 不同課的同一個字（或ます形／辭書形）會是同一張卡，不熟次數加起來
    $onCard = [];
    foreach ($resolved as $key => $r) {
        $cid = $r['vid'] ? ($cardOfVid[$r['vid']] ?? null) : null;
        if (!$cid) continue;
        unset($resolved[$key]);
        $v = $byId[$r['vid']];
        if (!isset($onCard[$cid])) { $onCard[$cid] = $r + ['reading' => null]; $onCard[$cid]['n'] = 0; $onCard[$cid]['reading'] = $v['reading'] ?? ($r['reading'] ?? null); $onCard[$cid]['meaning'] = $v['meaning'] ?? $r['meaning']; }
        $onCard[$cid]['n'] += $r['n'];
        if ($r['ex'] && !$onCard[$cid]['ex']) $onCard[$cid]['ex'] = $r['ex'];
        if ($r['source'] !== 'marked' && $onCard[$cid]['source'] === 'marked') $onCard[$cid]['source'] = $r['source'];
    }
    $updCard = $pdo->prepare("UPDATE vocab_cards SET weak_count = ?, source = IF(source = 'lesson', ?, source),
            meaning = COALESCE(meaning, ?), reading = COALESCE(reading, ?),
            ex_html = IF(ex_plain IS NULL, ?, ex_html), ex_tw = IF(ex_plain IS NULL, ?, ex_tw),
            ex_source = IF(ex_plain IS NULL, ?, ex_source),
            ex_plain = IF(ex_plain IS NULL, ?, ex_plain)
        WHERE id = ? AND user_id = ?"); // 跟下面的 ON DUPLICATE KEY UPDATE 同一套規則，ex_plain 一樣放最後
    foreach ($onCard as $cid => $r) {
        $ex = $r['ex'];
        $updCard->execute([(int)$r['n'], $r['source'], $r['meaning'], $r['reading'],
            $ex[1] ?? null, $ex ? mb_substr($ex[2], 0, 500) : null, $ex ? 'context' : null, $ex ? mb_substr($ex[0], 0, 500) : null, $cid, $uid]);
    }
    foreach ($resolved as $r) {
        $v = $r['vid'] ? $byId[$r['vid']] : null;
        $ex = $r['ex'];
        $ins->execute([$uid, $lang, mb_substr($r['word'], 0, 100), $v['reading'] ?? ($r['reading'] ?? null), $v['meaning'] ?? $r['meaning'], $r['source'], $r['vid'],
            (int)$r['n'], $ex ? mb_substr($ex[0], 0, 500) : null, $ex[1] ?? null, $ex ? mb_substr($ex[2], 0, 500) : null, $ex ? 'context' : null]);
    }
    // 以前斷詞片段建的卡（現在已經對不到任何標記、也還沒練過）刪掉
    // 錄音／文件的字被移除（或整份刪掉）、還沒練過的，也一起刪
    $pdo->prepare("DELETE FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND lesson_vocab_id IS NULL AND source = 'marked' AND weak_count = 0 AND next_review_time IS NULL")
        ->execute([$uid, $lang]);
    // 錄音／文件的字現在不算不熟（weak_count = 0），改成看還在不在錄音／文件的單字裡
    $keepMaterial = [];
    foreach ($resolved as $r) if ($r['source'] === 'material' && !$r['vid']) $keepMaterial[mb_substr($r['word'], 0, 100)] = true;
    $st = $pdo->prepare("SELECT id, word FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND lesson_vocab_id IS NULL AND source = 'material' AND next_review_time IS NULL");
    $st->execute([$uid, $lang]);
    $del = $pdo->prepare("DELETE FROM vocab_cards WHERE id = ?");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($keepMaterial[$r['word']])) $del->execute([$r['id']]);
    $pdo->commit();
    $saveSig();
}

// 課本單字 → 單字卡（vlSyncWork 第 1 步）。回傳 [課本單字 id => 卡片 id]。
// 同一個字已經有卡（例如從標準單字表加的、複習時標不熟的、另一課也有這個字）就不再建一張：
//   - 那張卡還沒連到課本單字的，連到這個課本單字（之後照課本練、級數也能用課本標的）
//   - 已經連到別課的，維持原樣
// 「同一個字」：字完全一樣（括號拿掉後）、課本的辭書形跟卡片一樣、或動詞ます形／辭書形的語幹一樣（書きます ↔ 書く）。
// 語幹只在有漢字時才比（只寫假名的「きます」可能是来ます也可能是着ます，「はる」可能是春也可能是貼る），也不拿讀音去對（橋／箸）。
// 對不到的才建新卡；資料庫的唯一鍵把平假名／片假名、濁音當成一樣（はは＝ぱぱ），撞到時跟以前一樣不建。
function vlLinkLessonCards(PDO $pdo, $uid, $lang, array $vocabRows) {
    $vocabIds = [];
    foreach ($vocabRows as $v) $vocabIds[(int)$v['id']] = true;
    $st = $pdo->prepare("SELECT c.id, c.word, c.reading, c.lesson_vocab_id, v.dict_form FROM vocab_cards c
        LEFT JOIN lesson_vocab v ON v.id = c.lesson_vocab_id WHERE c.user_id = ? AND c.target_lang = ? ORDER BY c.id");
    $st->execute([$uid, $lang]);
    $idx = [];   // key => card id（同一個 key 先建的卡優先）
    $link = [];  // card id => 連到的課本單字 id（null = 還沒連，或連到已經刪掉的課本單字）
    $addKeys = function ($cid, $word, $dictForm) use (&$idx) {
        foreach (vlNormKeys($word, '', $dictForm) as $k) {
            if (strpos($k, 'S:') === 0 && !lcHasKanji(substr($k, 2))) continue;
            $idx[$k] ??= $cid;
        }
    };
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cid = (int)$c['id'];
        $lv = $c['lesson_vocab_id'] !== null ? (int)$c['lesson_vocab_id'] : null;
        $link[$cid] = ($lv !== null && isset($vocabIds[$lv])) ? $lv : null;
        $addKeys($cid, $c['word'], $c['dict_form']);
    }
    // 先比字本身（W:），都對不到才比語幹（S:），所以「食べます」「食べる」兩張卡都在時會對到寫法一樣的那張
    $find = function ($word, $dictForm) use (&$idx) {
        $keys = vlNormKeys($word, '', $dictForm);
        foreach (['W:', 'S:'] as $pre) foreach ($keys as $k) {
            if (strpos($k, $pre) !== 0) continue;
            if ($pre === 'S:' && !lcHasKanji(substr($k, 2))) continue;
            if (isset($idx[$k])) return $idx[$k];
        }
        return null;
    };
    $out = [];
    $setLink = $pdo->prepare("UPDATE vocab_cards SET lesson_vocab_id = ?, source = IF(source IN ('ref', 'manual', 'extend'), 'lesson', source) WHERE id = ? AND user_id = ?");
    $insCard = $pdo->prepare("INSERT IGNORE INTO vocab_cards (user_id, target_lang, word, reading, meaning, source, lesson_vocab_id) VALUES (?, ?, ?, ?, ?, 'lesson', ?)");
    $pdo->beginTransaction();
    try {
        foreach ($vocabRows as $v) { // 照課本順序：同一個字在好幾課時連到最前面那課
            $vid = (int)$v['id'];
            $word = mb_substr(trim((string)$v['word']), 0, 100);
            if ($word === '') continue;
            $dictForm = trim((string)($v['dict_form'] ?? ''));
            $cid = $find($word, $dictForm);
            if ($cid) {
                if ($link[$cid] === null) { $setLink->execute([$vid, $cid, $uid]); $link[$cid] = $vid; }
                $out[$vid] = $cid;
                continue;
            }
            $insCard->execute([$uid, $lang, $word, $v['reading'] ?? null, $v['meaning'] ?? null, $vid]);
            if ($insCard->rowCount() > 0) {
                $cid = (int)$pdo->lastInsertId();
                $link[$cid] = $vid;
                $addKeys($cid, $word, $dictForm);
                $out[$vid] = $cid;
            }
        }
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $out;
}

// 單字有沒有出現在這一句（比 lcHasVocab 嚴格）：只靠一個漢字對到的（「出します」的「出」對到「出かける」），
// 要再看句子標的假名讀音對不對得上（で≠だ），沒標假名的就不算
function vlVocabInSentence(array $v, $plain, $html) {
    $text = lcSentenceText($plain);
    $kana = lcKanaText($html, $plain);
    $v += ['keys' => lcVocabKeys($v), 'rkeys' => lcReadingKeys($v)];
    if (lcIsLatin($v['word'])) return lcHasVocab(['text' => $text, 'kana' => $kana], $v);
    $long = array_filter($v['keys'], fn($k) => mb_strlen($k) >= 2);
    if (lcContainsAny($text, $long) || lcContainsAny($kana, array_filter($v['rkeys'], fn($k) => mb_strlen($k) >= 2))) return true;
    $short = array_filter($v['keys'], fn($k) => mb_strlen($k) === 1);
    if (!$short || !lcContainsAny($text, $short)) return false;
    if ($kana === $plain) return false; // 沒有假名標注，判斷不了
    $r = lcCleanWord((string)($v['reading'] ?? ''));
    if ($r === '') return false;
    $isVerb = mb_strpos((string)($v['part_of_speech'] ?? ''), '動詞') !== false;
    if ($isVerb) {
        $stem = mb_substr($r, -2) === 'ます' ? mb_substr($r, 0, -2) : mb_substr($r, 0, -1);
        // 1 類動詞語尾會變（だし→ださ、だせ），只比語尾前面；其他用整個語幹
        if ((int)($v['verb_group'] ?? 0) === 1 && mb_strlen($stem) >= 2) $stem = mb_substr($stem, 0, -1);
        $r = $stem;
    } else {
        $r = preg_replace('/(い|な)$/u', '', $r);
    }
    return $r !== '' && mb_strpos($kana, $r) !== false;
}

// 句庫裡找一句用到這個單字的句子（先看 AI 標記，再用文字比對），找不到回傳 null
function vlFindExample(PDO $pdo, $lang, array $card, array $vocabRow = null) {
    if (!empty($card['lesson_vocab_id']) && vlTableExists($pdo, 'sentence_vocab_tags')) {
        $st = $pdo->prepare("SELECT s.jp_plain, s.jp_html, s.tw_translation FROM sentence_vocab_tags t JOIN sentences s ON s.id = t.sentence_id
            WHERE t.lesson_vocab_id = ? AND s.target_lang = ? AND s.jp_plain <> '' AND s.tw_translation <> '' ORDER BY CHAR_LENGTH(s.jp_plain) LIMIT 20");
        $st->execute([(int)$card['lesson_vocab_id'], $lang]);
        // AI 標記偶爾會標錯（しお、はし被標到「本当に大丈夫ですか」），句子裡要真的有這個字才用
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!$vocabRow || vlVocabInSentence($vocabRow, $r['jp_plain'], $r['jp_html'])) return $r + ['src' => 'tag'];
        }
    }
    // 課本單字只用 AI 標過的句子：文字比對分不出同一個字的不同意思（課本「かけます」是打電話，句庫裡的可能是鎖門），找不到就照課本意思請 AI 造
    if (!empty($card['lesson_vocab_id'])) return null;
    $v = $vocabRow ?: ['id' => 0, 'word' => $card['word'], 'reading' => $card['reading'], 'part_of_speech' => '', 'dict_form' => ''];
    $keys = array_values(array_filter(lcVocabKeys($v), fn($k) => lcIsLatin($k) || (lcHasKanji($k) ? mb_strlen($k) >= 1 : mb_strlen($k) >= 2)));
    if (!$keys) return null;
    usort($keys, fn($a, $b) => mb_strlen($b) - mb_strlen($a));
    $st = $pdo->prepare("SELECT jp_plain, jp_html, tw_translation FROM sentences WHERE target_lang = ? AND jp_plain LIKE ? AND tw_translation <> '' AND CHAR_LENGTH(jp_plain) BETWEEN 4 AND 80 ORDER BY CHAR_LENGTH(jp_plain) LIMIT 20");
    $st->execute([$lang, '%' . addcslashes($keys[0], '%_\\') . '%']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (vlVocabInSentence($v, $r['jp_plain'], $r['jp_html'])) return $r;
    }
    return null;
}

// 刷單字的範圍：all、weak、L{課}、D:{錄音／文件的領域}（例如 D:安全分析用語）
function vlScopeOk(PDO $pdo, $uid, $lang, $scope) {
    if (in_array($scope, ['all', 'weak'], true) || preg_match('/^L\d+$/', $scope)) return true;
    return strpos($scope, 'D:') === 0 && in_array(substr($scope, 2), array_keys(vlDomains($pdo, $uid, $lang)), true);
}
// 錄音／文件的領域 => 單字數
function vlDomains(PDO $pdo, $uid, $lang) {
    try {
        $st = $pdo->prepare("SELECT m.domain, COUNT(DISTINCT w.word) FROM material_words w JOIN materials m ON m.id = w.material_id
            WHERE w.user_id = ? AND w.target_lang = ? AND m.domain IS NOT NULL AND m.domain <> '' GROUP BY m.domain ORDER BY MAX(m.id) DESC");
        $st->execute([$uid, $lang]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) { return []; }
}
// 這個領域的錄音／文件擷取的字（卡片用課本寫法的也算：對到課本單字時卡片的字是課本的寫法）
function vlDomainWhere() {
    return " AND EXISTS (SELECT 1 FROM material_words w JOIN materials m ON m.id = w.material_id
        WHERE w.user_id = c.user_id AND w.target_lang = c.target_lang AND m.domain = ? AND (w.word = c.word OR (c.reading IS NOT NULL AND w.reading = c.reading AND c.lesson_vocab_id IS NOT NULL)))";
}

// 範圍條件（vlQueue、vlExtra 共用）：回傳 [where, params]
function vlScopeWhere($uid, $lang, $scope) {
    $where = "c.user_id = ? AND c.target_lang = ?";
    $params = [$uid, $lang];
    if ($scope === 'weak') $where .= " AND " . VL_WEAK_SQL;
    elseif (preg_match('/^L(\d+)$/', $scope, $m)) { $where .= " AND v.lesson_id = ?"; $params[] = (int)$m[1]; }
    elseif (strpos($scope, 'D:') === 0) { $where .= vlDomainWhere(); $params[] = substr($scope, 2); }
    return [$where, $params];
}
function vlCols(PDO $pdo) {
    try { $pdo->query("SELECT level FROM lesson_vocab LIMIT 1"); return "c.*, v.lesson_id, v.part_of_speech, v.dict_form, v.level"; }
    catch (PDOException $e) { return "c.*, v.lesson_id, v.part_of_speech, v.dict_form, NULL AS level"; }
}

// 每天新單字上限：記在 app_settings（以前只放在網址，下次直接打開又變回 20）
function vlNewLimit(PDO $pdo, $uid, $lang, $fromGet = null) {
    $allowed = [0, 5, 10, 20, 30, 50];
    $key = "vocab_newlimit_{$uid}_{$lang}";
    if ($fromGet !== null && in_array((int)$fromGet, $allowed, true)) { vlSettingSet($pdo, $key, (int)$fromGet); return (int)$fromGet; }
    $v = vlSettingGet($pdo, $key);
    return ($v !== null && in_array((int)$v, $allowed, true)) ? (int)$v : 20;
}

// 這一輪要刷的卡：到期的（越不熟越前面）＋今天還能加的新單字（不熟的來源優先）
// $scope：'all' 全部、'weak' 只刷不熟的、'L{lesson_id}' 某一課、'D:{領域}' 錄音／文件的某個領域
function vlQueue(PDO $pdo, $uid, $lang, $scope = 'all', $newLimit = 20) {
    [$where, $params] = vlScopeWhere($uid, $lang, $scope);
    $join = "LEFT JOIN lesson_vocab v ON v.id = c.lesson_vocab_id";
    $cols = vlCols($pdo);
    $day = VL_DAY_START_SQL;

    $st = $pdo->prepare("SELECT $cols FROM vocab_cards c $join WHERE $where AND c.next_review_time IS NOT NULL AND c.next_review_time <= NOW()
        ORDER BY (c.lapses * 2 + c.weak_count) DESC, c.ease_factor ASC, c.next_review_time ASC LIMIT 150");
    $st->execute($params);
    $due = $st->fetchAll(PDO::FETCH_ASSOC);

    // 今天已經開始學的新單字（所有範圍一起算每天上限）
    $st = $pdo->prepare("SELECT COUNT(*) FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND introduced_at >= $day");
    $st->execute([$uid, $lang]);
    $introduced = (int)$st->fetchColumn();
    // 選了某一課或某個領域就不限新單字數量（跟句子複習一樣）
    $unlimited = preg_match('/^L\d+$/', $scope) || strpos($scope, 'D:') === 0;
    $room = $unlimited ? 200 : max(0, $newLimit - $introduced);
    $new = [];
    if ($room > 0) {
        $st = $pdo->prepare("SELECT $cols FROM vocab_cards c $join WHERE $where AND c.next_review_time IS NULL
            ORDER BY c.weak_count DESC, FIELD(c.source, 'marked', 'listening', 'speech', 'material', 'manual', 'extend', 'ref', 'lesson'), v.lesson_id, v.sort_order, c.id LIMIT " . (int)$room);
        $st->execute($params);
        $new = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // 數字都照目前選的範圍算
    $weak = VL_WEAK_SQL; $md = VL_MASTERED_DAYS;
    $st = $pdo->prepare("SELECT COUNT(*) AS total, SUM(c.next_review_time IS NOT NULL) AS started, SUM($weak) AS weak,
        SUM(c.next_review_time IS NOT NULL AND c.interval_days >= $md AND c.next_review_time < '9999-01-01') AS mastered,
        SUM(c.next_review_time >= '9999-01-01') AS known,
        SUM(c.next_review_time IS NOT NULL AND c.next_review_time <= NOW()) AS due, SUM(c.next_review_time IS NULL) AS fresh,
        SUM(c.introduced_at >= $day) AS new_today,
        SUM(c.last_reviewed_at >= $day AND c.next_review_time > NOW() AND (c.introduced_at IS NULL OR c.introduced_at < $day)) AS reviewed_today
        FROM vocab_cards c $join WHERE $where");
    $st->execute($params);
    $stats = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
    $stats['introduced_today'] = $introduced;
    $stats['new_room'] = $room;
    $stats['new_limit'] = $unlimited ? null : (int)$newLimit;
    return ['cards' => array_merge($due, $new), 'due' => count($due), 'new' => count($new), 'stats' => $stats];
}

// 今天的份刷完後「繼續刷」：還沒到期的卡和超過每天上限的新卡，越不熟越前面；$exclude 是這次已經出過的卡
function vlExtra(PDO $pdo, $uid, $lang, $scope, array $exclude, $limit = 20) {
    [$where, $params] = vlScopeWhere($uid, $lang, $scope);
    $exclude = array_values(array_filter(array_map('intval', $exclude)));
    if ($exclude) $where .= " AND c.id NOT IN (" . implode(',', $exclude) . ")";
    $where .= " AND NOT (c.next_review_time <=> '" . VL_KNOWN_AT . "')";
    $cols = vlCols($pdo);
    // 不熟程度：忘記次數、標記次數；同樣不熟的，練過但係數低、快到期的先出，沒練過的新卡排後面
    $st = $pdo->prepare("SELECT $cols FROM vocab_cards c LEFT JOIN lesson_vocab v ON v.id = c.lesson_vocab_id WHERE $where
        ORDER BY (c.lapses * 2 + c.weak_count) DESC, (c.next_review_time IS NULL), c.ease_factor ASC, c.next_review_time ASC, v.lesson_id, v.sort_order, c.id
        LIMIT " . (int)$limit);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// 給前端的卡片資料（沒有例句的先去句庫找，找到就存起來）
// 課本單字表裡有些是整句說法（すみません、ちょっと時間を貸してください），不是單字：不找例句，翻開直接看中文
function vlIsPhrase($word) {
    $w = trim((string)$word);
    if ($w === '') return false;
    if (lcIsLatin($w)) return preg_match('/[.?!,;]/', $w) === 1 || count(preg_split('/\s+/', $w)) >= 4;
    $w = lcCleanWord($w) ?: $w;
    return preg_match('/[、。？！?!，,]/u', $w) === 1 || preg_match('/\S[ 　]+\S/u', $w) === 1 || mb_strlen($w) >= 12;
}

function vlCardOut(PDO $pdo, $lang, array $c, array $vocabById) {
    $phrase = vlIsPhrase($c['word']);
    $vrow = $c['lesson_vocab_id'] ? ($vocabById[(int)$c['lesson_vocab_id']] ?? null) : null;
    // 之前存下來、從標錯的句子拿的例句：句子裡沒有這個字就丟掉重找
    if ($vrow && ($c['ex_source'] ?? '') === 'tag' && !empty($c['ex_plain']) && !vlVocabInSentence($vrow, $c['ex_plain'], (string)$c['ex_html'])) {
        $c['ex_plain'] = $c['ex_html'] = $c['ex_tw'] = $c['ex_source'] = '';
        $pdo->prepare("UPDATE vocab_cards SET ex_plain = NULL, ex_html = NULL, ex_tw = NULL, ex_source = NULL WHERE id = ?")->execute([$c['id']]);
    }
    if (!$phrase && empty($c['ex_plain'])) {
        $ex = vlFindExample($pdo, $lang, $c, $vrow);
        if ($ex) {
            $c['ex_plain'] = trim($ex['jp_plain']); $c['ex_html'] = $ex['jp_html']; $c['ex_tw'] = $ex['tw_translation']; $c['ex_source'] = $ex['src'] ?? 'library';
            $pdo->prepare("UPDATE vocab_cards SET ex_plain = ?, ex_html = ?, ex_tw = ?, ex_source = ? WHERE id = ?")
                ->execute([mb_substr($c['ex_plain'], 0, 500), $c['ex_html'], mb_substr((string)$c['ex_tw'], 0, 500), $c['ex_source'], $c['id']]);
        }
    }
    return [
        'id' => (int)$c['id'], 'word' => $c['word'], 'reading' => (string)$c['reading'], 'meaning' => (string)$c['meaning'],
        'source' => $c['source'], 'weak' => (int)$c['weak_count'], 'lapses' => (int)$c['lapses'], 'isNew' => $c['next_review_time'] === null,
        'level' => (string)($c['level'] ?? ''), 'pos' => (string)($c['part_of_speech'] ?? ''),
        'ex_html' => (string)$c['ex_html'], 'ex_plain' => (string)$c['ex_plain'], 'ex_tw' => (string)$c['ex_tw'], 'ex_source' => (string)$c['ex_source'],
        'interval' => (int)$c['interval_days'], 'phrase' => $phrase,
        // 「とる [コピーをとる]」：方括號裡是用法提示，分開顯示
        'main' => trim(preg_replace('/\s*[\[［【][^\]］】]*[\]］】]\s*/u', ' ', $c['word'])) ?: $c['word'],
        'note' => preg_match_all('/[\[［【]([^\]］】]*)[\]］】]/u', $c['word'], $m) ? implode('、', array_map('trim', $m[1])) : '',
    ];
}

// 一天從凌晨 4 點開始（半夜還在刷算前一天）。排程以「天」為單位：排到 N 天後，就是 N 天後凌晨 4 點起都會出現，
// 晚上刷的字隔天早上就到期，不用等滿 24 小時。全部用資料庫的時間算，不會因為 PHP 和 MySQL 時區不同而偏掉
const VL_DAY_START_SQL = "(TIMESTAMP(DATE(NOW() - INTERVAL 4 HOUR)) + INTERVAL 4 HOUR)";

// 「不熟」的定義：在這裡按過困難（學會後又忘記），或在其他練習被標不熟（複習卡在哪、聽解不懂、一段話想講）。
// 錄音／文件擷取的專業單字只是新字，不算不熟
// 按「太簡單」＝斬掉：不再出現。不加欄位，用一個很遠的到期時間標記（還原時改回到期）
const VL_KNOWN_AT = '9999-12-31 00:00:00';
const VL_KNOWN_SQL = "(c.next_review_time >= '9999-01-01')";
const VL_WEAK_SQL = "((c.lapses > 0 OR c.weak_count > 0) AND NOT (c.next_review_time <=> '9999-12-31 00:00:00'))";
const VL_MASTERED_DAYS = 21; // 間隔 21 天以上算「已掌握」

// 四個評分對單字的意思（太簡單＝斬掉，Samuel 2026-12-10 選的）（頁面說明和排程共用）
const VL_RATINGS = [
    1 => ['困難', '看到單字想不起意思或讀音，要看例句或中文才知道'],
    2 => ['勉強', '想得起來但要想一下，或讀音、意思只有一半確定'],
    3 => ['流利', '看到單字一兩秒內就知道讀音和意思'],
    4 => ['太簡單', '本來就會，不需要再練（斬掉，不再出現）'],
];

// 評分（SM-2 改成單字用）：
//   困難：今天還沒過，這一輪隔幾張再出直到流利；學會過的字才記一次「忘記」（lapses），熟悉度 -0.2
//   勉強：新字明天、舊字間隔 ×1.2，熟悉度 -0.05，這一輪後面再出一次
//   流利：1 天 → 3 天 → 之後 × 熟悉度
//   太簡單：斬掉，以後不再出現（可以在頁面上還原）
// $isRelearn：同一輪再出的那一次。困難之後再出時答得出來（勉強以上）就排到明天，其他不動排程
// $isExtra：今天的份刷完後「繼續刷」的還沒到期的字，答得出來不把間隔拉長，按困難一樣重新排
function vlRate(PDO $pdo, $uid, $cardId, $score, $stage = 0, $isRelearn = false, $isExtra = false) {
    $st = $pdo->prepare("SELECT * FROM vocab_cards WHERE id = ? AND user_id = ?");
    $st->execute([$cardId, $uid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new Exception('找不到這張單字卡');
    $isNew = $c['next_review_time'] === null;
    // 太簡單：斬掉（同一輪困難後再出時按的不算，那是「這次會了」）
    if ($score === 4 && (!$isRelearn || $isExtra)) {
        $pdo->prepare("UPDATE vocab_cards SET next_review_time = ?, interval_days = 36500, repetitions = repetitions + 1, last_reviewed_at = NOW(),
            introduced_at = COALESCE(introduced_at, NOW()) WHERE id = ?")->execute([VL_KNOWN_AT, $cardId]);
        $pdo->prepare("INSERT INTO vocab_logs (user_id, card_id, score, stage, is_relearn) VALUES (?,?,?,?,?)")->execute([$uid, $cardId, 4, max(0, min(2, (int)$stage)), 0]);
        return ['interval' => null, 'known' => true, 'lapses' => (int)$c['lapses']];
    }
    if ($isExtra && !$isNew && $score > 1) $isRelearn = true;
    $ease = (float)$c['ease_factor']; $iv = (int)$c['interval_days']; $reps = (int)$c['repetitions']; $lapses = (int)$c['lapses'];
    $set = null;
    if ($isRelearn) {
        // 困難的字（今天到期、間隔 0）再出時過了：排到明天
        if ($score >= 2 && $iv === 0 && $c['next_review_time'] !== null && strtotime($c['next_review_time']) <= time() + 60) { $iv = 1; $set = true; }
    } else {
        if ($score === 1) {
            if (!$isNew && $reps > 0) { $lapses++; $ease -= 0.2; } // 學會過又忘記才算
            $reps = 0; $iv = 0;
        } elseif ($score === 2) {
            $iv = ($isNew || $iv <= 0) ? 1 : max($iv + 1, (int)ceil($iv * 1.2));
            if (!$isNew) $ease -= 0.05;
            $reps = max($reps, 1);
        } elseif ($score === 3) {
            $iv = $reps === 0 ? 1 : ($reps === 1 ? 3 : (int)ceil($iv * $ease)); $reps++;
        } else { // 困難之後再出時按太簡單：當流利算
            $iv = $reps === 0 ? 1 : ($reps === 1 ? 3 : (int)ceil($iv * $ease)); $reps++;
        }
        $ease = max(1.3, min(3.0, $ease));
        $iv = min($iv, 180);
        $set = true;
    }
    if ($set) {
        $next = $iv <= 0 ? "NOW()" : VL_DAY_START_SQL . " + INTERVAL " . (int)$iv . " DAY";
        $pdo->prepare("UPDATE vocab_cards SET ease_factor = ?, interval_days = ?, repetitions = ?, lapses = ?, next_review_time = $next, last_reviewed_at = NOW(),
            introduced_at = COALESCE(introduced_at, NOW()) WHERE id = ?")->execute([$ease, $iv, $reps, $lapses, $cardId]);
    } else {
        $pdo->prepare("UPDATE vocab_cards SET last_reviewed_at = NOW() WHERE id = ?")->execute([$cardId]);
    }
    $pdo->prepare("INSERT INTO vocab_logs (user_id, card_id, score, stage, is_relearn) VALUES (?,?,?,?,?)")->execute([$uid, $cardId, $score, max(0, min(2, (int)$stage)), $isRelearn ? 1 : 0]);
    return ['interval' => $iv, 'lapses' => $lapses];
}

// 斬掉的單字（最近斬的在前）和還原：還原後當成到期的字，馬上會出
function vlKnownList(PDO $pdo, $uid, $lang, $limit = 300) {
    $st = $pdo->prepare("SELECT id, word, reading, meaning FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND next_review_time = ? ORDER BY last_reviewed_at DESC, id DESC LIMIT " . (int)$limit);
    $st->execute([$uid, $lang, VL_KNOWN_AT]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function vlUnknow(PDO $pdo, $uid, $cardId) {
    $st = $pdo->prepare("UPDATE vocab_cards SET next_review_time = NOW(), interval_days = 0, repetitions = 0 WHERE id = ? AND user_id = ? AND next_review_time = ?");
    $st->execute([$cardId, $uid, VL_KNOWN_AT]);
    return $st->rowCount() > 0;
}

// ===== 延伸單字（英文字根、日文漢字詞群／自他動詞／中文意思不同）=====
const VL_EXT_VERSION = 3;
function vlExtReady(PDO $pdo) {
    static $ok = null;
    return $ok ??= vlTableExists($pdo, 'vocab_extensions');
}
function vlExtKey(array $c) { return [mb_substr((string)$c['word'], 0, 100), mb_substr(trim((string)($c['reading'] ?? '')), 0, 100)]; }

// 卡片 => 已存的延伸資料（[卡片 id => data]），沒有的不在結果裡
function vlExtGet(PDO $pdo, $lang, array $cards) {
    if (!$cards || !vlExtReady($pdo)) return [];
    $want = [];
    foreach ($cards as $c) { [$w, $r] = vlExtKey($c); $want[$w . "\0" . $r][] = (int)$c['id']; }
    $words = array_values(array_unique(array_map(fn($k) => explode("\0", $k)[0], array_keys($want))));
    $out = [];
    foreach (array_chunk($words, 200) as $chunk) {
        $st = $pdo->prepare("SELECT word, reading, data FROM vocab_extensions WHERE target_lang = ? AND word IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
        $st->execute(array_merge([$lang], $chunk));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode($r['data'], true);
            if (!is_array($d) || (int)($d['v'] ?? 1) < VL_EXT_VERSION) continue; // 舊版（沒有程度、實用程度）當成還沒產生，重新整理一次
            foreach ($want[$r['word'] . "\0" . $r['reading']] ?? [] as $id) $out[$id] = $d;
        }
    }
    return $out;
}
function vlExtSave(PDO $pdo, $lang, array $card, array $data) {
    [$w, $r] = vlExtKey($card);
    $pdo->prepare("INSERT INTO vocab_extensions (target_lang, word, reading, data) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE data = VALUES(data)")
        ->execute([$lang, $w, $r, json_encode($data, JSON_UNESCAPED_UNICODE)]);
}
// 延伸資料裡出現的字
function vlExtWords(array $d) {
    $ws = [];
    foreach (['family', 'forms', 'related'] as $k) foreach ($d[$k] ?? [] as $x) $ws[] = $x['word'];
    foreach ($d['kanji'] ?? [] as $k) foreach ($k['words'] ?? [] as $x) $ws[] = $x['word'];
    if (!empty($d['pair']['word'])) $ws[] = $d['pair']['word'];
    return array_values(array_unique(array_filter(array_map('trim', $ws))));
}
// ===== 重複判斷 =====
// 同一個字的不同寫法都算同一張卡：
//   完全一樣（英文不分大小寫）、括號／方括號拿掉後一樣、課本的辭書形（開けます ↔ 開ける）、
//   動詞ます形和辭書形（書きます ↔ 書く、勉強します ↔ 勉強する）、只寫假名的字跟卡片讀音一樣（かいぎ ↔ 会議）
function vlNormKeys($word, $reading = '', $dictForm = '') {
    $keys = [];
    $add = function ($w) use (&$keys) {
        $w = trim((string)$w);
        if ($w === '') return;
        if (lcIsLatin($w)) { $keys['W:' . mb_strtolower(preg_replace('/\s+/', ' ', $w))] = true; return; }
        $c = lcCleanWord($w) ?: $w;
        $keys['W:' . $c] = true;
        foreach (vlVerbStems($c) as $st) $keys['S:' . $st] = true;
    };
    $add($word);
    $add($dictForm);
    $r = lcCleanWord((string)$reading);
    if ($r !== '' && !lcIsLatin($r)) {
        $keys['R:' . $r] = true;
        foreach (vlVerbStems($r) as $st) $keys['RS:' . $st] = true;
    }
    // 只有假名的字：字本身就是讀音
    $w = lcCleanWord((string)$word) ?: (string)$word;
    if (!lcIsLatin($w) && !lcHasKanji($w) && preg_match('/^[\p{Hiragana}\p{Katakana}ー]+$/u', $w)) {
        $keys['R:' . $w] = true;
        foreach (vlVerbStems($w) as $st) $keys['RS:' . $st] = true;
    }
    return array_keys($keys);
}
// 動詞可能的ます形語幹：書きます→書き、書く→書き、開ける→開け／開けり、する→し、来る→来
function vlVerbStems($w) {
    if (mb_substr($w, -2) === 'ます' && mb_strlen($w) > 2) return [mb_substr($w, 0, -2)];
    $last = mb_substr($w, -1);
    $head = mb_substr($w, 0, -1);
    if ($head === '') return [];
    if (mb_substr($w, -2) === 'する') return [mb_substr($w, 0, -2) . 'し'];
    if ($w === '来る' || $w === 'くる') return [$w === '来る' ? '来' : 'き'];
    $iRow = ['う' => 'い', 'く' => 'き', 'ぐ' => 'ぎ', 'す' => 'し', 'つ' => 'ち', 'ぬ' => 'に', 'ぶ' => 'び', 'む' => 'み', 'る' => 'り'];
    if (!isset($iRow[$last])) return [];
    $out = [$head . $iRow[$last]];
    if ($last === 'る') $out[] = $head; // 一段動詞
    return $out;
}
// 我的單字卡的索引：key => [id, word, status]（status：learned 學過、card 在單字卡裡還沒學、known 斬掉了）
function vlCardIndex(PDO $pdo, $uid, $lang) {
    $hasLv = vlTableExists($pdo, 'lesson_vocab');
    $st = $pdo->prepare("SELECT c.id, c.word, c.reading, c.next_review_time, c.interval_days" . ($hasLv ? ", v.dict_form" : ", NULL AS dict_form") . " FROM vocab_cards c"
        . ($hasLv ? " LEFT JOIN lesson_vocab v ON v.id = c.lesson_vocab_id" : "") . " WHERE c.user_id = ? AND c.target_lang = ?");
    $st->execute([$uid, $lang]);
    $idx = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $status = $r['next_review_time'] === null ? 'card' : ($r['next_review_time'] === VL_KNOWN_AT ? 'known' : 'learned');
        foreach (vlNormKeys($r['word'], $r['reading'], $r['dict_form']) as $k) $idx[$k] ??= ['id' => (int)$r['id'], 'word' => $r['word'], 'status' => $status, 'iv' => (int)$r['interval_days']];
    }
    return $idx;
}
// 這個字在不在單字卡裡（含不同寫法），在的話回傳那張卡
// $allowReading = false：只比字本身（不拿讀音去對）
function vlFindSame(array $idx, $word, $reading = '', $allowReading = true) {
    $keys = vlNormKeys($word, $reading);
    $hasKanji = lcHasKanji((string)$word);
    foreach ($keys as $k) {
        if (strpos($k, 'W:') === 0 || strpos($k, 'S:') === 0) { if (isset($idx[$k])) return $idx[$k]; }
    }
    // 讀音比對：有漢字的字不靠讀音判斷（橋／箸同音不同字）；只寫假名的字才拿讀音去對
    if (!$hasKanji && $allowReading) foreach ($keys as $k) {
        if ((strpos($k, 'R:') === 0 || strpos($k, 'RS:') === 0) && isset($idx[$k])) return $idx[$k];
    }
    return null;
}
// 延伸資料裡的字在我的單字卡裡的狀態：[字 => status]，不在的不列
function vlExtStatus(PDO $pdo, $uid, $lang, array $words, array $readings = []) {
    $words = array_values(array_unique(array_filter($words)));
    if (!$words) return [];
    static $cache = [];
    $idx = $cache["$uid|$lang"] ??= vlCardIndex($pdo, $uid, $lang);
    $out = [];
    foreach ($words as $w) { $hit = vlFindSame($idx, $w, $readings[$w] ?? ''); if ($hit) $out[$w] = $hit['status']; }
    return $out;
}
// 延伸資料裡字的讀音（判斷只寫假名的字用）
function vlExtReadings(array $d) {
    $out = [];
    foreach (['family', 'forms', 'related'] as $k) foreach ($d[$k] ?? [] as $x) if (!empty($x['reading'])) $out[$x['word']] = $x['reading'];
    foreach ($d['kanji'] ?? [] as $k) foreach ($k['words'] ?? [] as $x) if (!empty($x['reading'])) $out[$x['word']] = $x['reading'];
    if (!empty($d['pair']['word'])) $out[$d['pair']['word']] = $d['pair']['reading'] ?? '';
    return $out;
}
// 自己加字、延伸單字加進單字卡。已經有（含不同寫法）就不加，回傳 ['id' =>, 'dup' => 已經有的字或 null]
function vlAddCard(PDO $pdo, $uid, $lang, $word, $reading, $meaning, $source = 'manual') {
    $word = trim(preg_replace('/\s+/u', ' ', (string)$word));
    if ($word === '') throw new Exception('單字不能空白');
    $hit = vlFindSame(vlCardIndex($pdo, $uid, $lang), $word, $reading);
    if ($hit) return ['id' => $hit['id'], 'dup' => $hit['word'], 'status' => $hit['status']];
    $pdo->prepare("INSERT IGNORE INTO vocab_cards (user_id, target_lang, word, reading, meaning, source) VALUES (?,?,?,?,?,?)")
        ->execute([$uid, $lang, mb_substr($word, 0, 100), trim((string)$reading) !== '' ? mb_substr(trim($reading), 0, 100) : null, trim((string)$meaning) !== '' ? mb_substr(trim($meaning), 0, 255) : null, $source]);
    $st = $pdo->prepare("SELECT id FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND word = ?");
    $st->execute([$uid, $lang, mb_substr($word, 0, 100)]);
    return ['id' => (int)$st->fetchColumn(), 'dup' => null, 'status' => 'card'];
}

// 延伸單字：拿這幾張卡（最多 6 張）的延伸資料，沒有的請 AI 產生後存起來；每筆附上裡面的字在單字卡裡的狀態
function vlExtFetch(PDO $pdo, array $config, $uid, $lang, array $ids) {
    if (!vlExtReady($pdo)) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-10_add_vocab_extensions.sql。');
    $ids = array_slice(array_values(array_filter(array_map('intval', $ids))), 0, 6);
    if (!$ids) throw new Exception('沒有要延伸的單字');
    $st = $pdo->prepare("SELECT id, word, reading, meaning FROM vocab_cards WHERE user_id = ? AND target_lang = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute(array_merge([$uid, $lang], $ids));
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (!vlIsPhrase($r['word'])) $rows[(int)$r['id']] = $r;
    $have = vlExtGet($pdo, $lang, array_values($rows));
    $need = array_diff_key($rows, $have);
    if ($need) {
        require_once __DIR__ . '/AiService.php';
        $ai = new AiService($config);
        $res = $ai->generateVocabExtensions(array_map(fn($r) => ['word' => $r['word'], 'reading' => (string)$r['reading'], 'meaning' => (string)$r['meaning']], $need));
        foreach ($res as $id => $d) { vlExtSave($pdo, $lang, $rows[$id], $d); $have[$id] = $d; }
    }
    return vlExtAnnotate($pdo, $uid, $lang, $have);
}
// 每筆延伸資料加上 st：裡面的字在單字卡裡的狀態；也拿掉跟卡片本身是同一個字的
function vlExtAnnotate(PDO $pdo, $uid, $lang, array $exts) {
    $words = []; $readings = [];
    foreach ($exts as $d) { $words = array_merge($words, vlExtWords($d)); $readings += vlExtReadings($d); }
    $map = vlExtStatus($pdo, $uid, $lang, $words, $readings);
    foreach ($exts as $id => $d) $exts[$id]['st'] = (object)array_intersect_key($map, array_flip(vlExtWords($d)));
    return $exts;
}
