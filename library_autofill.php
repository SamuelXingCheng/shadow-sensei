<?php
// library_autofill.php
// 句庫健檢「依序全部執行」的一批：請 AI 造句，不經過預覽直接存檔，回傳 JSON。
//   mode=lesson   （預設）存進待歸檔清單後馬上打包進這一課，跟在結果頁按「確認存入這一課」一樣
//   mode=waitlist 只存進待歸檔清單，之後自己到待歸檔清單看過再按「打包歸檔」
// 一次只做一批；要送哪幾批、什麼時候停，由句庫健檢頁面的程式決定。
require_once 'db.php';
require_once 'AiService.php';
require_once 'library_check_lib.php';
require_once 'waitlist_pack.php';

header('Content-Type: application/json; charset=utf-8');
@set_time_limit(240);

function afFail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') afFail('只接受 POST。', 405);

// 課程必須是目前語言、有指定課本的課
$lessonId = (int)($_POST['lesson_id'] ?? 0);
$st = $pdo->prepare("SELECT id FROM lessons WHERE id = ? AND target_lang = ? AND textbook_id IS NOT NULL");
$st->execute([$lessonId, CURRENT_LANG]);
if (!$st->fetchColumn()) afFail('找不到這一課。');
$mode = ($_POST['mode'] ?? '') === 'waitlist' ? 'waitlist' : 'lesson';

// 句型與句數（跟內容解析台的 buildPatternPlan 一樣的限制）
$plan = [];
foreach ((array)($_POST['plan_pattern'] ?? []) as $i => $p) {
    $p = trim((string)$p);
    $c = max(0, min(10, (int)(((array)($_POST['plan_count'] ?? []))[$i] ?? 0)));
    if ($p !== '' && $c > 0) $plan[] = ['pattern' => $p, 'count' => $c];
}
if (array_sum(array_column($plan, 'count')) > 30) afFail('總句數最多 30 句。');
$words = array_values(array_filter(array_map('trim', (array)($_POST['vocab_words'] ?? [])), 'strlen'));
if (!$plan && !$words) afFail('這一批沒有句型也沒有單字。');
$context = mb_substr(trim((string)($_POST['lesson_context'] ?? '')), 0, 200);
$customPrompt = mb_substr(trim((string)($_POST['custom_prompt'] ?? '')), 0, 2000);
$generateCount = $plan ? 0 : max(1, min(30, (int)($_POST['generate_count'] ?? 10)));

// 1. 請 AI 造句
try {
    $ai = new AiService($config);
    $result = $ai->generateFromTextbookPages(null, null, '', implode('、', $words), $context, $generateCount, $customPrompt, $plan);
} catch (Exception $e) {
    afFail('AI 造句失敗：' . $e->getMessage(), 502);
}
$practice = [];
foreach ((array)($result['practice_sentences'] ?? []) as $ps) {
    if (!is_array($ps) || trim((string)($ps['jp_plain'] ?? '')) === '') continue;
    $practice[] = [
        'jp_html' => (string)($ps['jp_html'] ?? ''), 'jp_plain' => (string)$ps['jp_plain'], 'tw' => (string)($ps['tw'] ?? ''),
        'pattern' => is_array($ps['pattern'] ?? null) ? implode(' / ', $ps['pattern']) : (string)($ps['pattern'] ?? ''),
        'words' => array_values(array_filter(array_map('strval', (array)($ps['words'] ?? [])), 'strlen')),
    ];
}
if (!$practice) afFail('AI 沒有回傳句子。', 502);
$toList = function ($v) { return array_values(array_filter(array_map(fn($x) => trim(is_array($x) ? implode(' / ', $x) : (string)$x), (array)$v), 'strlen')); };
$usedWords = $toList($result['usage_analysis']['used_words'] ?? []);
$missedWords = $toList($result['usage_analysis']['missed_words'] ?? []);
// 句子沒有自己的 words 時，跟結果頁一樣記下這一組用到的單字，打包時用來標記
foreach ($practice as &$p) if (!$p['words'] && $usedWords) $p['batch_words'] = $usedWords;
unset($p);

// 2. 存檔：跟結果頁的「確認存入」一樣——課本一鍵生成的標題不存成句子，第一句練習句當主句
try {
    $pdo->beginTransaction();
    $main = array_shift($practice);
    $ins = $pdo->prepare("INSERT INTO waitlist (target_lang, original_input, translated_jp_html, translated_jp_plain, translated_tw, pattern_formula, grammar_point, practice_sentences) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $ins->execute([
        CURRENT_LANG,
        (string)($result['original_input'] ?? '') ?: "課本一鍵生成：{$context}",
        $main['jp_html'], $main['jp_plain'], $main['tw'],
        is_array($result['pattern_formula'] ?? null) ? implode('／', $result['pattern_formula']) : (string)($result['pattern_formula'] ?? ''),
        is_array($result['grammar_point'] ?? null) ? implode("\n", $result['grammar_point']) : (string)($result['grammar_point'] ?? ''),
        json_encode($practice, JSON_UNESCAPED_UNICODE),
    ]);
    $wid = (int)$pdo->lastInsertId();

    // 單字金庫：用到的加句數，沒用到的只建檔
    $vUsed = $pdo->prepare("INSERT INTO vocabulary (target_lang, word, reading, meaning, sentence_count, last_used_at) VALUES (?, ?, '', '', 1, NOW()) ON DUPLICATE KEY UPDATE sentence_count = sentence_count + 1, last_used_at = NOW()");
    foreach ($usedWords as $w) $vUsed->execute([CURRENT_LANG, $w]);
    $vMiss = $pdo->prepare("INSERT IGNORE INTO vocabulary (target_lang, word, reading, meaning, sentence_count, last_used_at) VALUES (?, ?, '', '', 0, NOW())");
    foreach ($missedWords as $w) $vMiss->execute([CURRENT_LANG, $w]);

    $packed = 0;
    if ($mode === 'lesson') {
        $packed = packWaitlistItems($pdo, [$wid], $lessonId);
        // 打包時主句沒有帶 AI 標的單字；補標上去，覆蓋度才算得到（動詞變化後文字比對常常找不到）
        if ($packed && $main['words']) {
            try {
                $sid = $pdo->prepare("SELECT id FROM sentences WHERE lesson_id = ? AND target_lang = ? AND jp_plain = ? ORDER BY id DESC LIMIT 1");
                $sid->execute([$lessonId, CURRENT_LANG, $main['jp_plain']]);
                $mainId = (int)$sid->fetchColumn();
                $lv = $pdo->prepare("SELECT * FROM lesson_vocab WHERE lesson_id = ?");
                $lv->execute([$lessonId]);
                $lessonVocab = $lv->fetchAll();
                $tag = $pdo->prepare("INSERT IGNORE INTO sentence_vocab_tags (sentence_id, word, lesson_vocab_id, source) VALUES (?, ?, ?, 'generate')");
                if ($mainId) foreach ($main['words'] as $w) {
                    $w = mb_substr(trim($w), 0, 100);
                    if ($w !== '') $tag->execute([$mainId, $w, lcResolveVocabId($w, $lessonVocab)]);
                }
            } catch (PDOException $e) {
                // 還沒建標記表：略過，只靠文字比對
            }
        }
    }
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    afFail('存檔失敗：' . $e->getMessage(), 500);
}

$all = array_merge([$main], $practice);
echo json_encode([
    'success' => true,
    'mode' => $mode,
    'saved' => count($all),
    'packed' => $packed > 0,
    'sentences' => array_map(fn($p) => ['jp' => $p['jp_plain'], 'tw' => $p['tw'], 'pattern' => $p['pattern']], $all),
    'missed_words' => $missedWords,
], JSON_UNESCAPED_UNICODE);
