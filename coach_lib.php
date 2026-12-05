<?php
// coach_lib.php
// 智能複習頁的「現在先做什麼」：整理各模式的狀況，照固定規則排出建議（不用 AI，打開頁面就有）
require_once __DIR__ . '/analysis_lib.php';

function coachCount(PDO $pdo, $sql, array $params) {
    try { $st = $pdo->prepare($sql); $st->execute($params); return (int)$st->fetchColumn(); } catch (PDOException $e) { return 0; }
}

/**
 * $today: ['speaking' => 今天口說句數, 'output' => 今天輸出句數]
 * $minutes: 今天各模式秒數（study_logs）
 */
function coachData(PDO $pdo, $lang, $uid, array $today, array $seconds, $debt = 50) {
    $uid = (int)$uid;
    $arch = fn($m) => " AND NOT EXISTS (SELECT 1 FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = {$uid} AND sa.review_mode = '{$m}')";
    $outReq = " AND (EXISTS (SELECT 1 FROM user_progress q WHERE q.sentence_id = s.id AND q.review_mode = 'speaking' AND q.interval_days >= 3 AND q.user_id = {$uid})"
        . " OR EXISTS (SELECT 1 FROM sentence_archives qa WHERE qa.sentence_id = s.id AND qa.review_mode = 'speaking' AND qa.user_id = {$uid}))";
    $due = fn($m, $extra = '') => coachCount($pdo, "SELECT COUNT(*) FROM sentences s JOIN user_progress u ON u.sentence_id = s.id AND u.review_mode = '{$m}' AND u.user_id = {$uid}
        WHERE s.target_lang = ? AND s.is_drill = 0 AND u.next_review_time <= NOW()" . $arch($m) . $extra, [$lang]);
    $fresh = fn($m, $extra = '') => coachCount($pdo, "SELECT COUNT(*) FROM sentences s LEFT JOIN user_progress u ON u.sentence_id = s.id AND u.review_mode = '{$m}' AND u.user_id = {$uid}
        WHERE s.target_lang = ? AND s.is_drill = 0 AND u.id IS NULL" . $arch($m) . $extra, [$lang]);
    $min = fn($m) => (int)round(($seconds[$m] ?? 0) / 60);

    $d = [
        'speaking' => ['due' => $due('speaking'), 'new' => $fresh('speaking'), 'today' => (int)($today['speaking'] ?? 0), 'min' => $min('speaking')],
        'output' => ['due' => $due('output', $outReq), 'new' => $fresh('output', $outReq), 'today' => (int)($today['output'] ?? 0), 'min' => $min('output')],
        'fsi' => ['today' => coachCount($pdo, "SELECT COUNT(*) FROM fsi_logs WHERE user_id = {$uid} AND target_lang = ? AND DATE(created_at) = CURDATE()", [$lang]), 'min' => $min('fsi'), 'weak' => ''],
        'listening' => ['today' => coachCount($pdo, "SELECT COUNT(*) FROM listening_logs WHERE user_id = {$uid} AND target_lang = ? AND DATE(created_at) = CURDATE()", [$lang]), 'min' => $min('listening'), 'level' => '', 'variants' => 0],
        'drill' => ['min' => $min('drill'), 'weak' => '', 'weakRate' => 0],
        'debt' => $debt,
    ];
    try {
        require_once __DIR__ . '/fsi_lib.php';
        $fs = fsiStats($pdo, $lang, $uid);
        if ($fs['weak']) { $names = fsiTypes($lang); $d['fsi']['weak'] = $names[$fs['weak'][0]][0] ?? ''; }
    } catch (Throwable $e) {}
    try {
        require_once __DIR__ . '/listening_lib.php';
        $ls = lsStats($pdo, $lang, $uid);
        $d['listening']['level'] = (string)($ls['level'] ?? '');
        $d['listening']['variants'] = (int)($ls['pendingVariants'] ?? 0);
    } catch (Throwable $e) {}
    try {
        $st = $pdo->prepare("SELECT topic, COUNT(*) n, AVG(is_correct) r FROM drill_logs WHERE user_id = ? AND created_at >= NOW() - INTERVAL 60 DAY GROUP BY topic HAVING n >= 10 ORDER BY r LIMIT 5");
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) {
            if ((strpos($r['topic'], 'en_') === 0) !== ($lang === 'en') || $r['r'] >= 0.8) continue;
            $d['drill']['weak'] = AN_DRILL_TOPICS[$r['topic']] ?? $r['topic']; $d['drill']['weakRate'] = (int)round($r['r'] * 100);
            break;
        }
    } catch (PDOException $e) {}
    return $d;
}

/**
 * 依狀況排出建議：第一個是「現在先做」，後面是其他提醒。每個 ['title', 'why', 'href', 'btn']
 */
function coachAdvice(array $d) {
    $s = $d['speaking']; $o = $d['output']; $f = $d['fsi']; $l = $d['listening']; $dr = $d['drill'];
    $tips = [];
    // 清理熟悉題做完時頁面會記 cookie，14 天內不再建議清理
    $triaged = !empty($_COOKIE['triaged_speaking']);
    if ($s['due'] >= 100 && !$triaged) $tips[] = ['title' => '先清理熟悉題，再複習口說', 'why' => "口說待複習有 {$s['due']} 句，一句一句複習要很久。先用清理熟悉題把已經會的封存掉，剩下的再照排程複習。", 'href' => 'triage.php?mode=speaking', 'btn' => '清理熟悉題'];
    elseif ($s['due'] > 0) $tips[] = ['title' => "口說複習 {$s['due']} 句", 'why' => '到期的句子今天不複習，記憶會開始流失，這是最划算的時間。' . ($s['due'] > $d['debt'] ? "超過 {$d['debt']} 句時新卡會暫停，先把舊的清掉。" : ''), 'href' => 'review.php?mode=speaking', 'btn' => '去口說'];
    if ($s['due'] >= 100 && $triaged) $tips[0]['why'] = "熟悉題已經清理過了，剩下 {$s['due']} 句是還需要練的。一次不用全部做完，先做 20 句，每天固定清一些就會慢慢降下來。";
    if ($o['due'] > 0) $tips[] = ['title' => "輸出複習 {$o['due']} 句", 'why' => '看中文自己說出來，比跟讀更接近真的開口。到期的先做。', 'href' => 'review.php?mode=output', 'btn' => '去輸出'];
    if ($f['today'] === 0) $tips[] = ['title' => '做一輪 FSI 連續變換', 'why' => '今天還沒做。一輪大約 10 分鐘，練的是把會的句子馬上變形說出來' . ($f['weak'] ? "，你目前最不順的是「{$f['weak']}」" : '') . '。', 'href' => 'fsi.php', 'btn' => '去 FSI'];
    if ($l['today'] === 0) $tips[] = ['title' => '做一組聽解練習', 'why' => '今天還沒聽。一組四題，' . ($l['variants'] ? "另外有 {$l['variants']} 題答錯的變化題等你做" : '練抓重點和即時反應') . '。', 'href' => 'listen.php', 'btn' => '去聽解'];
    if ($s['due'] < $d['debt'] && $s['new'] > 0) $tips[] = ['title' => '口說學新句子', 'why' => "還有 {$s['new']} 句沒練過，會先出還沒練過的句型。", 'href' => 'review.php?mode=speaking', 'btn' => '去口說'];
    if ($o['new'] > 0) $tips[] = ['title' => '輸出練新句子', 'why' => "口說練穩的句子有 {$o['new']} 句還沒在輸出練過。", 'href' => 'review.php?mode=output', 'btn' => '去輸出'];
    if ($dr['weak']) $tips[] = ['title' => "主題特訓：{$dr['weak']}", 'why' => "最近 60 天正確率 {$dr['weakRate']}%，是主題特訓裡最弱的。", 'href' => 'drill.php', 'btn' => '去特訓'];

    // 今天某個模式練太多：提醒換一下
    $mins = ['口說' => $s['min'], '輸出' => $o['min'], 'FSI' => $f['min'], '聽解' => $l['min'], '特訓' => $dr['min']];
    $total = array_sum($mins);
    arsort($mins);
    $top = array_key_first($mins);
    $balance = ($total >= 30 && $mins[$top] >= $total * 0.7) ? "今天 {$total} 分鐘裡有 {$mins[$top]} 分鐘在{$top}，換個模式效果會比較好。" : '';
    if ($balance) {
        // 把今天練最多的模式往後排
        $mapHref = ['口說' => 'mode=speaking', '輸出' => 'mode=output', 'FSI' => 'fsi.php', '聽解' => 'listen.php', '特訓' => 'drill.php'];
        usort($tips, fn($a, $b) => (strpos($a['href'], $mapHref[$top]) !== false) <=> (strpos($b['href'], $mapHref[$top]) !== false));
    }
    if (!$tips) $tips[] = ['title' => '今天的份量都做完了', 'why' => '到期的都複習完，各模式也都練過了。想多練可以挑弱點分析裡的弱點加強。', 'href' => 'analysis.php', 'btn' => '看弱點分析'];
    return ['main' => $tips[0], 'more' => array_slice($tips, 1, 2), 'balance' => $balance, 'total' => $total];
}
