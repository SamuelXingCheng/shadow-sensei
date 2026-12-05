<?php
// listening_lib.php
// 聽解練習共用：四種題型、每種題型底下的訓練目的、答對率統計與聽力程度判斷。
require_once __DIR__ . '/analysis_lib.php';

const LS_SOLID_MIN = 20;     // 一個級數至少答幾題（不含變化題）才判斷（3 選 1 猜對機率高，題數要夠）
const LS_SOLID_RATE = 0.7;   // 最近 20 題「答對而且至少大概聽懂」的比例達到多少算「穩固」
const LS_RECENT = 20;

// 題型：對應 JLPT 聽解的大題
const LS_TYPES = [
    'point'    => ['name' => '抓重點', 'jlpt' => 'ポイント理解', 'desc' => '先知道要問什麼，再從對話裡找答案，不用每個字都聽懂'],
    'task'     => ['name' => '接下來做什麼', 'jlpt' => '課題理解', 'desc' => '對話裡會提到好幾件事，要聽出最後真正要做的那一件'],
    'announce' => ['name' => '廣播', 'jlpt' => 'アナウンス', 'desc' => '車站、店裡、學校的廣播，抓數字、時間、地點和變更'],
    'response' => ['name' => '即時回應', 'jlpt' => '即時応答', 'desc' => '聽到一句話，馬上從三個回答選最自然的，選項只用聽的'],
];

// 訓練目的：每題都屬於其中一個，答對率也照這個分開算
const LS_SKILLS = [
    'point' => [
        'reason'  => '聽出理由：真正的理由常在「でも」「実は」後面，前面講的是干擾',
        'opinion' => '聽出意見與感想：分辨說話的人覺得好還是不好、贊成還是反對',
        'detail'  => '聽出細節：從干擾資訊裡挑出被問的誰、哪一個、什麼東西',
    ],
    'task' => [
        'next'    => '聽出第一件要做的事：排除已經做完、不用做的，找出接下來真正要做的',
        'order'   => '聽出順序：先、然後、最後各做什麼',
        'change'  => '聽出改變的決定：本來要 A，後來改成 B',
    ],
    'announce' => [
        'number'  => '抓數字：價錢、號碼、人數、樓層',
        'time'    => '抓時間：幾點、幾號、星期幾、多久',
        'place'   => '抓地點：月台、出口、教室、集合地點',
        'notice'  => '抓變更與注意事項：取消、延後、改地點、不可以做的事',
    ],
    'response' => [
        'request' => '回應拜託：對方請求或問可不可以時，選可以、不行、請的說法',
        'social'  => '固定應對：打招呼、道謝、道歉、慰問的固定回應',
        'question'=> '回答問句：聽懂在問什麼，選答得上的回答',
        'offer'   => '回應邀請：接受或委婉拒絕邀請與提議',
    ],
];

function lsSkillName($type, $skill) {
    $t = LS_SKILLS[$type][$skill] ?? '';
    return $t === '' ? $skill : explode('：', $t)[0];
}

function lsReady(PDO $pdo) {
    return anTableExists($pdo, 'listening_items') && anTableExists($pdo, 'listening_logs');
}

/**
 * 答對率統計
 * 回傳 levels: [級數 => [n, correct, recentN, recentCorrect, status]]，status = solid|learning|none
 *      types: [題型 => [n, correct]]，skills: ["題型:目的" => [n, correct]]
 *      level: 聽力程度（從最低級往上連續穩固的最高一級），next: 下一個要練的級數
 *      total, correct, pendingVariants（答錯還沒做變化題的題數）
 */
function lsStats(PDO $pdo, $lang, $userId) {
    $levels = anLevels($lang);
    $out = ['levels' => [], 'types' => [], 'skills' => [], 'level' => null, 'next' => $levels[0], 'total' => 0, 'correct' => 0, 'pendingVariants' => 0, 'hasComp' => false];
    foreach ($levels as $lv) $out['levels'][$lv] = ['n' => 0, 'correct' => 0, 'recentN' => 0, 'recentCorrect' => 0, 'recentUnderstood' => 0, 'recentKeyOnly' => 0, 'status' => 'none'];
    foreach (LS_TYPES as $t => $_) $out['types'][$t] = ['n' => 0, 'correct' => 0];
    if (!lsReady($pdo)) return $out;

    $out['hasComp'] = anColumnExists($pdo, 'listening_logs', 'comprehension');
    $comp = $out['hasComp'] ? 'comprehension' : 'NULL comprehension';
    $st = $pdo->prepare("SELECT type, skill, level, is_correct, is_variant, {$comp} FROM listening_logs WHERE user_id = ? AND target_lang = ? ORDER BY created_at DESC, id DESC");
    $st->execute([$userId, $lang]);
    foreach ($st->fetchAll() as $r) {
        $ok = (int)$r['is_correct'];
        $out['total']++; $out['correct'] += $ok;
        if (isset($out['types'][$r['type']])) { $out['types'][$r['type']]['n']++; $out['types'][$r['type']]['correct'] += $ok; }
        $k = $r['type'] . ':' . $r['skill'];
        $out['skills'][$k] = $out['skills'][$k] ?? ['n' => 0, 'correct' => 0];
        $out['skills'][$k]['n']++; $out['skills'][$k]['correct'] += $ok;
        if ((int)$r['is_variant'] || !isset($out['levels'][$r['level']])) continue;
        $L = &$out['levels'][$r['level']];
        $L['n']++; $L['correct'] += $ok;
        if ($L['recentN'] < LS_RECENT) {
            $L['recentN']++; $L['recentCorrect'] += $ok;
            // 只抓到關鍵句答對：練到技巧，但不算真的聽懂（還沒有自評的舊紀錄照答對算）
            $c = $r['comprehension'] === null ? null : (int)$r['comprehension'];
            if ($ok && ($c === null || $c >= 2)) $L['recentUnderstood']++;
            if ($ok && $c === 1) $L['recentKeyOnly']++;
        }
        unset($L);
    }
    foreach ($out['levels'] as $lv => &$L) {
        if ($L['recentN'] >= LS_SOLID_MIN && $L['recentUnderstood'] / $L['recentN'] >= LS_SOLID_RATE) $L['status'] = 'solid';
        elseif ($L['n'] > 0) $L['status'] = 'learning';
    }
    unset($L);
    // 程度＝穩固的最高級數（低級數題目做得少不會擋住）；下一個要練的是它的上一級。
    // 但比它低的級數如果已經答夠題目、答對率卻不到門檻，先回去補那一級
    $top = -1;
    foreach ($levels as $i => $lv) if ($out['levels'][$lv]['status'] === 'solid') $top = $i;
    if ($top >= 0) {
        $out['level'] = $levels[$top];
        $out['next'] = $levels[$top + 1] ?? $levels[$top];
    }
    foreach ($levels as $i => $lv) {
        if ($i >= $top) break;
        $L = $out['levels'][$lv];
        if ($L['status'] !== 'solid' && $L['recentN'] >= LS_SOLID_MIN) { $out['next'] = $lv; break; }
    }

    // 實際聽音檔的總秒數（2026-12-05 起才有記）
    $out['audioSec'] = 0; $out['audioN'] = 0;
    if (anColumnExists($pdo, 'listening_logs', 'audio_sec')) {
        $st = $pdo->prepare("SELECT COALESCE(SUM(audio_sec), 0), SUM(audio_sec > 0) FROM listening_logs WHERE user_id = ? AND target_lang = ?");
        $st->execute([$userId, $lang]);
        [$out['audioSec'], $out['audioN']] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM listening_logs g WHERE g.user_id = ? AND g.target_lang = ? AND g.is_correct = 0
        AND NOT EXISTS (SELECT 1 FROM listening_items v WHERE v.variant_of = g.item_id AND v.user_id = g.user_id)");
    $st->execute([$userId, $lang]);
    $out['pendingVariants'] = (int)$st->fetchColumn();
    return $out;
}

/**
 * 每種題型選一個訓練目的：沒做過的優先，其次答對率最低的（加一點隨機，避免一直同一個）
 */
function lsPickSkills(array $stats) {
    $pick = [];
    foreach (LS_SKILLS as $type => $skills) {
        $best = null; $bestScore = INF;
        foreach ($skills as $sk => $_) {
            $s = $stats['skills']["{$type}:{$sk}"] ?? ['n' => 0, 'correct' => 0];
            $score = ($s['n'] === 0 ? -1 : $s['correct'] / $s['n']) + mt_rand(0, 30) / 100;
            if ($score < $bestScore) { $bestScore = $score; $best = $sk; }
        }
        $pick[$type] = $best;
    }
    return $pick;
}

/**
 * 出題提示：這個級數以下學過的課本單字與句型、最近用過的情境（避免重複）
 */
function lsHints(PDO $pdo, $lang, $userId, $level) {
    $levels = anLevels($lang);
    $upTo = array_slice($levels, 0, array_search($level, $levels) + 1);
    $in = implode(',', array_map(fn($l) => $pdo->quote($l), $upTo));
    $vocab = $grammar = $scenes = [];
    try {
        $lvSql = anColumnExists($pdo, 'lesson_vocab', 'level') ? " AND (v.level IS NULL OR v.level IN ({$in}))" : '';
        $st = $pdo->prepare("SELECT v.word, v.meaning FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ? {$lvSql} ORDER BY RAND() LIMIT 30");
        $st->execute([$lang]);
        foreach ($st->fetchAll() as $r) $vocab[] = $r['word'] . ($r['meaning'] ? "（{$r['meaning']}）" : '');
        $lvSql = anColumnExists($pdo, 'lesson_grammar', 'level') ? " AND (g.level IS NULL OR g.level IN ({$in}))" : '';
        $st = $pdo->prepare("SELECT g.pattern FROM lesson_grammar g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ? {$lvSql} ORDER BY RAND() LIMIT 10");
        $st->execute([$lang]);
        $grammar = $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {}
    if (lsReady($pdo)) {
        $st = $pdo->prepare("SELECT scene FROM listening_items WHERE user_id = ? AND target_lang = ? AND scene IS NOT NULL AND scene <> '' GROUP BY scene ORDER BY MAX(id) DESC LIMIT 30");
        $st->execute([$userId, $lang]);
        $scenes = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    return ['vocab' => $vocab, 'grammar' => $grammar, 'scenes' => $scenes];
}

/**
 * 把 AI 回來的一題整理成固定格式；格式不對回傳 null
 */
function lsNormalizeItem($it, $type, $skill) {
    if (!is_array($it)) return null;
    $script = [];
    foreach ((array)($it['script'] ?? []) as $ln) {
        if (!is_array($ln) || trim((string)($ln['text'] ?? '')) === '') continue;
        $sp = strtoupper((string)($ln['speaker'] ?? 'N'));
        $script[] = ['speaker' => in_array($sp, ['M', 'F', 'N']) ? $sp : 'N', 'text' => trim($ln['text']), 'tw' => trim((string)($ln['tw'] ?? ''))];
    }
    $q = (array)($it['question'] ?? []);
    $opts = [];
    foreach ((array)($q['options'] ?? []) as $o) {
        if (is_array($o) && trim((string)($o['text'] ?? '')) !== '') $opts[] = ['text' => trim($o['text']), 'tw' => trim((string)($o['tw'] ?? ''))];
    }
    $need = $type === 'response' ? 3 : 4;
    $ans = (int)($q['answer'] ?? -1);
    if (!$script || count($opts) !== $need || $ans < 0 || $ans >= $need) return null;
    if ($type !== 'response' && trim((string)($q['prompt'] ?? '')) === '') return null;
    // AI 常把正解放前面：打亂選項順序
    $order = range(0, $need - 1);
    shuffle($order);
    $opts = array_map(fn($i) => $opts[$i], $order);
    $ans = array_search($ans, $order);
    return [
        'type' => $type, 'skill' => $skill, 'scene' => mb_substr(trim((string)($it['scene'] ?? '')), 0, 100),
        'script' => $script,
        'question' => [
            'prompt' => trim((string)($q['prompt'] ?? '')), 'prompt_tw' => trim((string)($q['prompt_tw'] ?? '')),
            'options' => $opts, 'answer' => $ans,
            'explain_tw' => trim((string)($q['explain_tw'] ?? '')),
            'key_line' => max(0, min(count($script) - 1, (int)($q['key_line'] ?? 0))),
        ],
    ];
}
