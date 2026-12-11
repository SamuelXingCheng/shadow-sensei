<?php
// export_lib.php
// 匯出練習紀錄（export.php 用）：只匯出登入的人自己的紀錄，只讀不寫。
// 每張表一個設定：名稱、日期欄位（「從哪天開始」用）、查詢。查詢裡的 :uid 換成登入的人。
// 資料表還沒建（migration 還沒跑）就跳過，不會出錯。

const EXPORT_TABLES = [
    'study_logs' => [
        'label' => '學習時數（每次練習各模式的秒數）',
        'date'  => 'created_at',
        'sql'   => 'SELECT * FROM study_logs WHERE user_id = :uid',
    ],
    'daily_stats' => [
        'label' => '每日達標',
        'date'  => 'stat_date',
        'sql'   => 'SELECT * FROM daily_stats WHERE user_id = :uid',
    ],
    'review_logs' => [
        'label' => '智能複習作答（每次評分、卡在哪、不熟的單字）',
        'date'  => 'r.created_at',
        'sql'   => 'SELECT r.*, s.lesson_id, s.jp_plain AS sentence_jp, s.tw_translation AS sentence_tw
                    FROM review_logs r LEFT JOIN sentences s ON s.id = r.sentence_id WHERE r.user_id = :uid',
        'need'  => ['sentences'],
    ],
    'user_progress' => [
        'label' => '句子複習排程（每句目前的間隔）',
        'date'  => 'p.created_at',
        'sql'   => 'SELECT p.*, s.lesson_id, s.jp_plain AS sentence_jp
                    FROM user_progress p LEFT JOIN sentences s ON s.id = p.sentence_id WHERE p.user_id = :uid',
        'need'  => ['sentences'],
    ],
    'sentence_archives' => [
        'label' => '封存的句子',
        'date'  => 'archived_at',
        'sql'   => 'SELECT * FROM sentence_archives WHERE user_id = :uid',
    ],
    'drill_logs' => [
        'label' => '主題特訓作答',
        'date'  => 'created_at',
        'sql'   => 'SELECT * FROM drill_logs WHERE user_id = :uid',
    ],
    'fsi_logs' => [
        'label' => 'FSI 連續變換作答',
        'date'  => 'created_at',
        'sql'   => 'SELECT * FROM fsi_logs WHERE user_id = :uid',
    ],
    'listening_logs' => [
        'label' => '聽解作答',
        'date'  => 'created_at',
        'sql'   => 'SELECT * FROM listening_logs WHERE user_id = :uid',
    ],
    'speech_logs' => [
        'label' => '一段話口說（AI 評分、逐字稿）',
        'date'  => 'created_at',
        'sql'   => 'SELECT * FROM speech_logs WHERE user_id = :uid',
    ],
    'vocab_cards' => [
        'label' => '單字卡（目前的排程）',
        'date'  => 'created_at',
        'sql'   => 'SELECT * FROM vocab_cards WHERE user_id = :uid',
    ],
    'vocab_logs' => [
        'label' => '刷單字作答',
        'date'  => 'l.created_at',
        'sql'   => 'SELECT l.*, c.word, c.reading, c.target_lang
                    FROM vocab_logs l LEFT JOIN vocab_cards c ON c.id = l.card_id WHERE l.user_id = :uid',
        'need'  => ['vocab_cards'],
    ],
    'mock_results' => [
        'label' => '模擬考成績',
        'date'  => 'completed_at',
        'sql'   => 'SELECT * FROM mock_results WHERE user_id = :uid',
    ],
];

function exportTableExists(PDO $pdo, $table) {
    try { $pdo->query("SELECT 1 FROM `{$table}` LIMIT 1"); return true; } catch (Exception $e) { return false; }
}

// 可以匯出的表（資料表和它 JOIN 的表都在才算）
function exportAvailable(PDO $pdo) {
    $out = [];
    foreach (EXPORT_TABLES as $name => $def) {
        $ok = exportTableExists($pdo, $name);
        foreach ($def['need'] ?? [] as $t) $ok = $ok && exportTableExists($pdo, $t);
        if ($ok) $out[$name] = $def;
    }
    return $out;
}

// 'YYYY-MM-DD' 才收，其他當作沒填
function exportCleanDate($s) {
    $s = trim((string)$s);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return null;
    [$y, $m, $d] = array_map('intval', explode('-', $s));
    return checkdate($m, $d, $y) ? $s : null;
}

function exportQuery(PDO $pdo, $name, $uid, $from = null) {
    $def = EXPORT_TABLES[$name];
    $sql = $def['sql'];
    $params = [':uid' => (int)$uid];
    if ($from !== null) {
        $sql .= " AND {$def['date']} >= :from";
        $params[':from'] = $from;
    }
    $sql .= ' ORDER BY ' . $def['date'];
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st;
}

function exportCount(PDO $pdo, $name, $uid, $from = null) {
    $def = EXPORT_TABLES[$name];
    $sql = 'SELECT COUNT(*) FROM (' . $def['sql'] . ($from !== null ? " AND {$def['date']} >= :from" : '') . ') x';
    $params = [':uid' => (int)$uid];
    if ($from !== null) $params[':from'] = $from;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
}

// 試算表會把 = + - @ 開頭的文字當公式，前面加 ' 讓它保持文字（數字不動）
function exportCsvCell($v) {
    if ($v === null) return '';
    $v = (string)$v;
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) $v = "'" . $v;
    return $v;
}

// 一張表寫成 CSV（UTF-8 加 BOM，Excel 打開不會亂碼）
function exportWriteCsv(PDO $pdo, $name, $uid, $from, $out) {
    fwrite($out, "\xEF\xBB\xBF");
    $st = exportQuery($pdo, $name, $uid, $from);
    $header = false;
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        if (!$header) { fputcsv($out, array_keys($row), ',', '"', ''); $header = true; }
        fputcsv($out, array_map('exportCsvCell', array_values($row)), ',', '"', '');
    }
    if (!$header) {
        // 沒資料也給欄位名稱
        $cols = [];
        for ($i = 0; $i < $st->columnCount(); $i++) $cols[] = $st->getColumnMeta($i)['name'] ?? ('col' . $i);
        if ($cols) fputcsv($out, $cols, ',', '"', '');
    }
}

// 全部的表寫成一個 JSON，一列一列寫出去，不會一次佔滿記憶體
function exportWriteJson(PDO $pdo, array $tables, $uid, $from, $out, array $meta = []) {
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    fwrite($out, '{"meta":' . json_encode($meta + ['from' => $from], $flags) . ',"tables":{');
    $firstTable = true;
    foreach (array_keys($tables) as $name) {
        fwrite($out, ($firstTable ? '' : ',') . json_encode($name) . ':[');
        $firstTable = false;
        $st = exportQuery($pdo, $name, $uid, $from);
        $first = true;
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            fwrite($out, ($first ? '' : ',') . json_encode($row, $flags));
            $first = false;
        }
        $st->closeCursor();
        fwrite($out, ']');
    }
    fwrite($out, '}}');
}
