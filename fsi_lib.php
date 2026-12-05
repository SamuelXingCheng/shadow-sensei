<?php
// fsi_lib.php
// FSI 連續變換共用：變換種類、作答統計、出題要優先練哪些變換。
require_once __DIR__ . '/analysis_lib.php';

// 「順」的秒數門檻依答案長短，在 fsi.php 的 fastFor() 計算（跟輸出模式 ovThreshold 同一個公式）
const FSI_STEPS = 5;        // 一個母句連續幾個提示

// 變換種類（日文）：代號 => [名稱, 給 AI 的說明]
const FSI_TYPES_JA = [
    'past'       => ['過去式', '改成過去式（〜ました）'],
    'negative'   => ['否定', '改成否定（〜ません）'],
    'past_neg'   => ['過去否定', '改成過去否定（〜ませんでした）'],
    'plain'      => ['普通形', '改成普通形（辭書形、た形、ない形等，對朋友說的說法）'],
    'te_request' => ['て形請求', '改成請求（〜てください）'],
    'naide'      => ['ないで請求', '改成請不要（〜ないでください）'],
    'te_iru'     => ['ている', '改成正在／狀態（〜ています）'],
    'want'       => ['たい', '改成想要做（〜たいです）'],
    'invite'     => ['邀請', '改成邀請（〜ませんか／〜ましょう）'],
    'potential'  => ['可能形', '改成能夠（可能形、〜ことができます）'],
    'question'   => ['疑問句', '改成問句，或換一個疑問詞來問'],
    'substitute' => ['換單字', '把句子裡的一個名詞、地點、時間或人換成提示的詞，其他照舊'],
    'pattern'    => ['套用句型', '套用指定的課本句型'],
];
const FSI_TYPES_EN = [
    'past'       => ['Past', 'change the main verb to past tense; cue names the verb, e.g. "finish → past"'],
    'negative'   => ['Negative', 'make it negative'],
    'question'   => ['Question', 'turn it into a question, or ask with a different question word'],
    'future'     => ['Future', 'change the main verb to future; answer must use will or be going to'],
    'progressive'=> ['Progressive', 'change the main verb to progressive (be + -ing)'],
    'perfect'    => ['Perfect', 'change the main verb to present perfect; cue gives the target form, e.g. "hasn\'t been able to"'],
    'modal'      => ['Modal', 'add a modal that keeps the meaning natural; cue names it, e.g. "use should" (must not = prohibition, not a guess)'],
    'third'      => ['Subject change', 'change the subject (I -> she / they), adjust the verb'],
    'substitute' => ['Substitution', 'replace one noun, place, time or person with the cue word'],
    'pattern'    => ['Textbook pattern', 'use the given textbook pattern'],
];

// 主題特訓的動詞變化形 → FSI 變換種類（常錯的變化形，FSI 就多出這種）
const FSI_FROM_VERB_FORM = ['te' => 'te_request', 'ta' => 'plain', 'nai' => 'naide', 'nakatta' => 'plain', 'dict' => 'plain', 'potential' => 'potential', 'volitional' => 'invite', 'masu' => 'past'];

function fsiTypes($lang) {
    return $lang === 'en' ? FSI_TYPES_EN : FSI_TYPES_JA;
}

function fsiReady(PDO $pdo) {
    return anTableExists($pdo, 'fsi_logs');
}

/**
 * 學生按「還沒學過」的變換與課本句型：['type' => [代號...], 'grammar' => [id => 句型]]
 */
function fsiSkips(PDO $pdo, $lang, $userId) {
    $out = ['type' => [], 'grammar' => []];
    if (!anTableExists($pdo, 'fsi_skips')) return $out;
    $st = $pdo->prepare("SELECT k.kind, k.skip_key, g.pattern FROM fsi_skips k LEFT JOIN lesson_grammar g ON k.kind = 'grammar' AND g.id = k.skip_key
        WHERE k.user_id = ? AND k.target_lang = ? ORDER BY k.created_at");
    $st->execute([$userId, $lang]);
    foreach ($st->fetchAll() as $r) {
        if ($r['kind'] === 'grammar') $out['grammar'][(int)$r['skip_key']] = (string)$r['pattern'];
        else $out['type'][] = $r['skip_key'];
    }
    return $out;
}

/**
 * 作答統計：types[代號] = [n, smooth(順的次數), wrong, sec(平均秒數)]，patterns[句型id] = 同上＋pattern 名稱
 * weak = 比較弱的變換（至少 3 次），依「不順比例＋秒數」排序
 */
function fsiStats(PDO $pdo, $lang, $userId, $days = 60) {
    $out = ['types' => [], 'patterns' => [], 'weak' => [], 'total' => 0, 'smooth' => 0, 'sessions' => 0];
    if (!fsiReady($pdo)) return $out;
    $st = $pdo->prepare("SELECT cue_type, grammar_id, COUNT(*) n, SUM(score = 3) smooth, SUM(score = 1) wrong, AVG(seconds) sec
        FROM fsi_logs WHERE user_id = ? AND target_lang = ? AND created_at >= NOW() - INTERVAL {$days} DAY GROUP BY cue_type, grammar_id");
    $st->execute([$userId, $lang]);
    $gids = [];
    foreach ($st->fetchAll() as $r) {
        $t = $r['cue_type'];
        $T = &$out['types'][$t];
        $T = $T ?? ['n' => 0, 'smooth' => 0, 'wrong' => 0, 'secSum' => 0];
        $T['n'] += (int)$r['n']; $T['smooth'] += (int)$r['smooth']; $T['wrong'] += (int)$r['wrong']; $T['secSum'] += (float)$r['sec'] * (int)$r['n'];
        unset($T);
        $out['total'] += (int)$r['n']; $out['smooth'] += (int)$r['smooth'];
        if ($t === 'pattern' && $r['grammar_id']) {
            $gid = (int)$r['grammar_id'];
            $out['patterns'][$gid] = ['n' => (int)$r['n'], 'smooth' => (int)$r['smooth'], 'wrong' => (int)$r['wrong'], 'sec' => round((float)$r['sec'], 1), 'pattern' => ''];
            $gids[] = $gid;
        }
    }
    foreach ($out['types'] as &$T) { $T['sec'] = $T['n'] ? round($T['secSum'] / $T['n'], 1) : 0; unset($T['secSum']); }
    unset($T);
    if ($gids) {
        $in = implode(',', array_map('intval', $gids));
        foreach ($pdo->query("SELECT id, pattern FROM lesson_grammar WHERE id IN ({$in})")->fetchAll() as $g) $out['patterns'][(int)$g['id']]['pattern'] = $g['pattern'];
    }
    $st = $pdo->prepare("SELECT COUNT(DISTINCT session_id) FROM fsi_logs WHERE user_id = ? AND target_lang = ? AND created_at >= NOW() - INTERVAL {$days} DAY");
    $st->execute([$userId, $lang]);
    $out['sessions'] = (int)$st->fetchColumn();
    // 比較弱：不順比例 + 每慢 1 秒加 0.1
    $weak = [];
    foreach ($out['types'] as $t => $T) if ($T['n'] >= 3) $weak[$t] = (1 - $T['smooth'] / $T['n']) + $T['sec'] / 10;
    $weak = array_diff_key($weak, array_flip(fsiSkips($pdo, $lang, $userId)['type']));
    arsort($weak);
    $out['weak'] = array_slice(array_keys($weak), 0, 3);
    return $out;
}

/**
 * 主題特訓最近 60 天動詞變化常錯的形（錯誤率 ≥30%，至少 4 題）
 */
function fsiWeakVerbForms(PDO $pdo, $userId) {
    if (!anTableExists($pdo, 'drill_logs')) return [];
    $st = $pdo->prepare("SELECT SUBSTRING_INDEX(item_key, ':', -1) form, COUNT(*) n, SUM(is_correct = 0) miss FROM drill_logs
        WHERE user_id = ? AND topic = 'verb' AND created_at >= NOW() - INTERVAL 60 DAY GROUP BY form");
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll() as $r) if ((int)$r['n'] >= 4 && $r['miss'] / $r['n'] >= 0.3) $out[] = $r['form'];
    return $out;
}

/**
 * 這一輪要優先出的變換：弱的變換、特訓常錯的變化形；其他交給 AI 依句子挑
 */
function fsiFocusTypes(array $stats, array $weakForms, $lang) {
    $types = fsiTypes($lang);
    $focus = $stats['weak'];
    if ($lang !== 'en') foreach ($weakForms as $f) if (isset(FSI_FROM_VERB_FORM[$f])) $focus[] = FSI_FROM_VERB_FORM[$f];
    // 還沒練過的變換也排進來，讓每種都有資料
    foreach ($types as $t => $_) if (!isset($stats['types'][$t]) && $t !== 'pattern') $focus[] = $t;
    return array_values(array_unique(array_filter($focus, fn($t) => isset($types[$t]))));
}
