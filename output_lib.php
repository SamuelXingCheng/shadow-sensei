<?php
// output_lib.php
// 輸出模式（看中文說日文）：AI 換情境的中文題、計時、作答統計。
require_once __DIR__ . '/analysis_lib.php';

// 幾秒內說出來算「流利」：依答案長短（跟 review.js 的 outputThreshold 一樣）
function ovThreshold($text, $lang) {
    $t = (string)$text;
    $sec = $lang === 'en'
        ? 1.5 + 0.4 * count(preg_split('/\s+/', trim($t), -1, PREG_SPLIT_NO_EMPTY))
        : 1.5 + 0.15 * mb_strlen(preg_replace('/[\s、。，,？！?!「」『』（）()…・〜~ー]/u', '', $t));
    return round(max(2.5, min(12, $sec)), 1);
}
const OUT_VARIANTS_EACH = 3;  // 每句一次出幾題換說法

function ovReady(PDO $pdo) {
    return anTableExists($pdo, 'output_variants');
}

function ovHasSeconds(PDO $pdo) {
    return anTableExists($pdo, 'review_logs') && anColumnExists($pdo, 'review_logs', 'seconds');
}

/**
 * 每句挑一題還沒看過的換說法（最早出的先用）：[句子 id => variant]
 */
function ovPick(PDO $pdo, $userId, array $sentenceIds) {
    $sentenceIds = array_values(array_unique(array_filter(array_map('intval', $sentenceIds))));
    if (!$sentenceIds || !ovReady($pdo)) return [];
    $in = implode(',', $sentenceIds);
    $st = $pdo->prepare("SELECT id, sentence_id, tw, jp_html, jp_plain, focus FROM output_variants
        WHERE user_id = ? AND seen_at IS NULL AND sentence_id IN ({$in}) ORDER BY id");
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $sid = (int)$r['sentence_id'];
        if (isset($out[$sid])) continue;
        $out[$sid] = ['id' => (int)$r['id'], 'tw' => $r['tw'], 'jp_html' => $r['jp_html'], 'jp_plain' => $r['jp_plain'], 'focus' => (string)$r['focus']];
    }
    return $out;
}

/**
 * 最近 30 天評分時標的「不熟的單字」，次數多的在前
 */
function ovWeakWords(PDO $pdo, $userId, $lang, $limit = 15) {
    if (!anTableExists($pdo, 'review_logs')) return [];
    $st = $pdo->prepare("SELECT r.weak_words FROM review_logs r JOIN sentences s ON s.id = r.sentence_id
        WHERE r.user_id = ? AND s.target_lang = ? AND r.weak_words <> '' AND r.created_at >= NOW() - INTERVAL 30 DAY");
    $st->execute([$userId, $lang]);
    $cnt = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ws) foreach (array_filter(array_map('trim', explode('、', $ws))) as $w) $cnt[$w] = ($cnt[$w] ?? 0) + 1;
    arsort($cnt);
    return array_slice(array_keys($cnt), 0, $limit);
}

/**
 * 出題用的原句資料：句子、這句用到的課本句型、同一課的單字（可以換進去的字）
 */
function ovBases(PDO $pdo, array $sentenceIds) {
    $sentenceIds = array_values(array_unique(array_filter(array_map('intval', $sentenceIds))));
    if (!$sentenceIds) return [];
    $in = implode(',', $sentenceIds);
    $rows = $pdo->query("SELECT id, lesson_id, jp_plain, tw_translation FROM sentences WHERE id IN ({$in}) AND is_drill = 0")->fetchAll();
    $lessonIds = array_unique(array_map(fn($r) => (int)$r['lesson_id'], $rows));
    $grammar = []; $vocab = [];
    if ($lessonIds) {
        $lin = implode(',', $lessonIds);
        foreach ($pdo->query("SELECT lesson_id, pattern FROM lesson_grammar WHERE lesson_id IN ({$lin}) ORDER BY sort_order, id")->fetchAll() as $g) $grammar[(int)$g['lesson_id']][] = $g['pattern'];
        foreach ($pdo->query("SELECT lesson_id, word, meaning FROM lesson_vocab WHERE lesson_id IN ({$lin}) ORDER BY sort_order, id")->fetchAll() as $v) $vocab[(int)$v['lesson_id']][] = $v['word'] . ($v['meaning'] ? "（{$v['meaning']}）" : '');
    }
    $out = [];
    foreach ($rows as $r) {
        $lid = (int)$r['lesson_id'];
        $text = lcIsLatin($r['jp_plain']) ? lcSentenceText($r['jp_plain']) : lcNormalize($r['jp_plain']);
        $pats = [];
        foreach ($grammar[$lid] ?? [] as $pt) {
            $keys = lcGrammarKeys($pt);
            if ($keys && lcContainsAll($text, $keys)) $pats[] = $pt;
        }
        $out[(int)$r['id']] = ['jp' => trim($r['jp_plain']), 'tw' => (string)$r['tw_translation'], 'patterns' => $pats, 'vocab' => array_slice($vocab[$lid] ?? [], 0, 40)];
    }
    return $out;
}

/**
 * 弱點分析用：最近 60 天輸出模式的秒數
 * total, fast(在依句長的門檻內), sec(平均), slow = 比門檻慢的句型 [pattern, n, sec, thr]
 */
function ovStats(PDO $pdo, $lang, $userId, array $patterns = [], array $sentPatterns = []) {
    $out = ['total' => 0, 'fast' => 0, 'sec' => 0, 'variant' => 0, 'slow' => [], 'ready' => ovHasSeconds($pdo)];
    if (!$out['ready']) return $out;
    $vj = ovReady($pdo) ? 'LEFT JOIN output_variants v ON v.id = r.variant_id' : '';
    $vt = ovReady($pdo) ? 'COALESCE(v.jp_plain, s.jp_plain)' : 's.jp_plain';
    $st = $pdo->prepare("SELECT r.sentence_id, r.seconds, r.variant_id, {$vt} answer FROM review_logs r JOIN sentences s ON s.id = r.sentence_id {$vj}
        WHERE r.user_id = ? AND s.target_lang = ? AND r.review_mode = 'output' AND r.seconds IS NOT NULL AND r.is_relearn = 0 AND r.created_at >= NOW() - INTERVAL 60 DAY");
    $st->execute([$userId, $lang]);
    $sum = 0; $byPat = [];
    foreach ($st->fetchAll() as $r) {
        $sec = (float)$r['seconds'];
        $thr = ovThreshold($r['answer'], $lang);
        $out['total']++; $sum += $sec;
        if ($sec <= $thr) $out['fast']++;
        if ($r['variant_id']) $out['variant']++;
        foreach ($sentPatterns[(int)$r['sentence_id']] ?? [] as $pid) {
            $byPat[$pid]['n'] = ($byPat[$pid]['n'] ?? 0) + 1; $byPat[$pid]['sum'] = ($byPat[$pid]['sum'] ?? 0) + $sec; $byPat[$pid]['thr'] = ($byPat[$pid]['thr'] ?? 0) + $thr;
        }
    }
    $out['sec'] = $out['total'] ? round($sum / $out['total'], 1) : 0;
    $slow = [];
    // 慢的句型：平均秒數超過平均門檻，依超過的比例排序
    foreach ($byPat as $pid => $b) if ($b['n'] >= 2 && isset($patterns[$pid]) && $b['sum'] > $b['thr']) $slow[] = ['pattern' => $patterns[$pid]['pattern'], 'n' => $b['n'], 'sec' => round($b['sum'] / $b['n'], 1), 'thr' => round($b['thr'] / $b['n'], 1), 'ratio' => $b['sum'] / $b['thr']];
    usort($slow, fn($a, $b) => $b['ratio'] <=> $a['ratio']);
    $out['slow'] = array_slice($slow, 0, 5);
    return $out;
}
