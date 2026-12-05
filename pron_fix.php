<?php
// pron_fix.php
// 練習時發現語音讀音念錯，當場修正：改這一句的假名（sentences 或 output_variants 的 jp_html），
// 勾「其他句子也這樣念」時另外存進讀音字典 custom_pronunciations，之後所有句子念到這個詞都照這個讀音。
// 改過讀音後 SSML 不同，api.php 的快取 Hash 也跟著變，會重新生成音檔。
require_once 'db.php';
require_once 'tts_ruby.php';

header('Content-Type: application/json; charset=utf-8');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('無效的請求');
    $text = trim((string)($_POST['text'] ?? ''));
    $html = (string)($_POST['html'] ?? '');
    $fixes = json_decode((string)($_POST['fixes'] ?? '[]'), true);
    if ($text === '' || !is_array($fixes) || !$fixes) throw new Exception('沒有要修改的讀音。');

    $local = []; $global = [];
    foreach ($fixes as $f) {
        $w = trim((string)($f['word'] ?? ''));
        $r = preg_replace('/\s+/u', '', (string)($f['reading'] ?? ''));
        if ($w === '' || $r === '' || mb_strlen($w) > 50) continue;
        if (!preg_match('/^[\p{Hiragana}\p{Katakana}ー]+$/u', $r)) throw new Exception("「{$w}」的讀音請只用平假名或片假名。");
        if (mb_strpos($text, $w) === false) continue;
        $local[$w] = $r;
        if (!empty($f['all'])) $global[$w] = $r;
    }
    if (!$local) throw new Exception('沒有要修改的讀音。');

    if ($global) {
        $st = $pdo->prepare("INSERT INTO custom_pronunciations (target_lang, kanji, correct_reading) VALUES ('ja', ?, ?) ON DUPLICATE KEY UPDATE correct_reading = VALUES(correct_reading)");
        foreach ($global as $w => $r) $st->execute([$w, $r]);
    }

    // 這一句的假名照修正改（沒有給 jp_html 時從純文字開始）
    uksort($local, fn($a, $b) => mb_strlen($b) - mb_strlen($a));
    $base = trim($html) !== '' ? $html : htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $newHtml = piecesToRubyHtml(applyPronDict(parseRubyPieces($base), $local));

    $sid = (int)($_POST['sentence_id'] ?? 0);
    $vid = (int)($_POST['variant_id'] ?? 0);
    $saved = 'none';
    if ($vid) {
        $st = $pdo->prepare("UPDATE output_variants SET jp_html = ? WHERE id = ? AND user_id = ? AND jp_plain = ?");
        $st->execute([$newHtml, $vid, (int)CURRENT_USER_ID, $text]);
        if ($st->rowCount()) $saved = 'variant';
    } elseif ($sid) {
        $st = $pdo->prepare("UPDATE sentences SET jp_html = ? WHERE id = ? AND jp_plain = ?");
        $st->execute([$newHtml, $sid, $text]);
        if ($st->rowCount()) $saved = 'sentence';
    }
    echo json_encode(['success' => true, 'html' => $newHtml, 'saved' => $saved, 'global' => array_keys($global)], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
