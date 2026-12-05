<?php
// coverage_lib.php
// 出題時優先出「還沒練過的課本句型」：句子用到哪些句型（照句庫健檢的比對方式），哪些句型已經練過
require_once __DIR__ . '/library_check_lib.php';

/**
 * 每個句子用到該課的哪些句型：[句子id => [句型id...]]
 * $rows 每筆要有 id、lesson_id、jp_plain
 */
function cvSentencePatterns(PDO $pdo, array $rows) {
    $lessonIds = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['lesson_id'] ?? 0), $rows))));
    if (!$lessonIds) return [];
    $grammar = [];
    $in = implode(',', $lessonIds);
    foreach ($pdo->query("SELECT id, lesson_id, pattern FROM lesson_grammar WHERE lesson_id IN ({$in})")->fetchAll() as $g) {
        $keys = lcGrammarKeys($g['pattern']);
        if ($keys) $grammar[(int)$g['lesson_id']][(int)$g['id']] = $keys;
    }
    $out = [];
    foreach ($rows as $r) {
        $text = lcSentenceText($r['jp_plain'] ?? '');
        foreach ($grammar[(int)($r['lesson_id'] ?? 0)] ?? [] as $gid => $keys) if (lcContainsAll($text, $keys)) $out[(int)$r['id']][] = $gid;
    }
    return $out;
}

/**
 * 這個模式已經練過（有進度紀錄）的句子用到的句型：[句型id => 練過幾句]
 */
function cvPracticedPatterns(PDO $pdo, $mode, $userId, $lang) {
    $st = $pdo->prepare("SELECT s.id, s.lesson_id, s.jp_plain FROM sentences s JOIN user_progress u ON u.sentence_id = s.id
        WHERE u.user_id = ? AND u.review_mode = ? AND s.target_lang = ? AND s.lesson_id IS NOT NULL");
    $st->execute([$userId, $mode, $lang]);
    $count = [];
    foreach (cvSentencePatterns($pdo, $st->fetchAll()) as $gids) foreach ($gids as $g) $count[$g] = ($count[$g] ?? 0) + 1;
    return $count;
}

/**
 * 從候選新卡（已照原本順序排好）挑 $need 張：每個還沒練過的句型輪流出一句，挑完再照原本順序補
 */
function cvPickNewCards(PDO $pdo, $mode, $userId, $lang, array $candidates, $need) {
    if ($need <= 0 || !$candidates) return [];
    try {
        $practiced = cvPracticedPatterns($pdo, $mode, $userId, $lang);
        $pats = cvSentencePatterns($pdo, $candidates);
    } catch (PDOException $e) {
        return array_slice($candidates, 0, $need);
    }
    $picked = []; $covered = [];
    foreach ($candidates as $i => $r) {
        if (count($picked) >= $need) break;
        $new = array_filter($pats[(int)$r['id']] ?? [], fn($g) => empty($practiced[$g]) && empty($covered[$g]));
        if (!$new) continue;
        $picked[$i] = $r;
        foreach ($pats[(int)$r['id']] as $g) $covered[$g] = true;
    }
    foreach ($candidates as $i => $r) {
        if (count($picked) >= $need) break;
        if (!isset($picked[$i])) $picked[$i] = $r;
    }
    ksort($picked);
    return array_values($picked);
}
