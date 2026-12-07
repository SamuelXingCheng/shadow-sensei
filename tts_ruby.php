<?php
// tts_ruby.php
// 讓 Google TTS 照句子上標好的假名念：把 jp_html 的 <ruby> 讀音轉成 SSML 的 <sub alias="讀音">漢字</sub>
// 例如「<ruby>今<rt>きょう</rt></ruby><ruby>日<rt></rt></ruby>」→ <sub alias="きょう">今日</sub>

// 把 jp_html 拆成 [['text' => 原文, 'reading' => 讀音或 null], ...]，相鄰的 ruby 合併成一個詞
function parseRubyPieces($html) {
    $pieces = [];
    $parts = preg_split('/(<ruby\b[^>]*>.*?<\/ruby>)/su', (string)$html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    foreach ($parts as $part) {
        if (preg_match('/^<ruby\b[^>]*>(.*?)<\/ruby>$/su', $part, $m)) {
            $inner = $m[1];
            $reading = '';
            if (preg_match_all('/<rt\b[^>]*>(.*?)<\/rt>/su', $inner, $rts)) {
                $reading = implode('', array_map(fn($r) => trim(strip_tags($r)), $rts[1]));
            }
            $base = preg_replace(['/<rt\b[^>]*>.*?<\/rt>/su', '/<rp\b[^>]*>.*?<\/rp>/su'], '', $inner);
            $base = html_entity_decode(strip_tags($base), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($base === '') continue;
            $last = count($pieces) - 1;
            if ($reading !== '' && $last >= 0 && $pieces[$last]['reading'] !== null) {
                $pieces[$last]['text'] .= $base;
                $pieces[$last]['reading'] .= $reading;
            } elseif ($reading !== '') {
                $pieces[] = ['text' => $base, 'reading' => $reading];
            } else {
                // 沒有讀音的 ruby (例如「今日」的第二個字留空) 併進前一個詞的原文
                if ($last >= 0 && $pieces[$last]['reading'] !== null) $pieces[$last]['text'] .= $base;
                else $pieces[] = ['text' => $base, 'reading' => null];
            }
        } else {
            $text = html_entity_decode(strip_tags($part), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($text !== '') $pieces[] = ['text' => $text, 'reading' => null];
        }
    }
    return $pieces;
}

// 讀音字典（custom_pronunciations）：練習時按「讀音不對」改過的詞，所有句子念到都照這個讀音
function ttsDict(PDO $pdo, $lang = 'ja') {
    static $cache = [];
    if (isset($cache[$lang])) return $cache[$lang];
    $d = [];
    try {
        $st = $pdo->prepare("SELECT kanji, correct_reading FROM custom_pronunciations WHERE target_lang = ?");
        $st->execute([$lang]);
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $r) if (trim($k) !== '' && trim($r) !== '') $d[trim($k)] = trim($r);
    } catch (PDOException $e) {}
    uksort($d, fn($a, $b) => mb_strlen($b) - mb_strlen($a));
    return $cache[$lang] = $d;
}

// 把字典套到拆好的詞上：整個詞在字典裡就換讀音；沒有讀音的文字裡出現字典的詞，就切出來加上讀音
function applyPronDict(array $pieces, array $dict) {
    if (!$dict) return $pieces;
    $out = [];
    foreach ($pieces as $p) {
        if (isset($dict[$p['text']])) { $out[] = ['text' => $p['text'], 'reading' => $dict[$p['text']]]; continue; }
        if ($p['reading'] !== null) { $out[] = $p; continue; }
        $rest = $p['text'];
        while ($rest !== '') {
            $best = null; $bestPos = null;
            foreach ($dict as $k => $_) {
                $pos = mb_strpos($rest, $k);
                if ($pos !== false && ($bestPos === null || $pos < $bestPos)) { $best = $k; $bestPos = $pos; }
            }
            if ($best === null) { $out[] = ['text' => $rest, 'reading' => null]; break; }
            if ($bestPos > 0) $out[] = ['text' => mb_substr($rest, 0, $bestPos), 'reading' => null];
            $out[] = ['text' => $best, 'reading' => $dict[$best]];
            $rest = mb_substr($rest, $bestPos + mb_strlen($best));
        }
    }
    return $out;
}

// 拆好的詞組回 jp_html（有讀音的詞包成一個 ruby）
function piecesToRubyHtml(array $pieces) {
    $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $out = '';
    foreach ($pieces as $p) $out .= $p['reading'] !== null && $p['reading'] !== '' ? '<ruby>' . $h($p['text']) . '<rt>' . $h($p['reading']) . '</rt></ruby>' : $h($p['text']);
    return $out;
}

// 從 jp_html 取出 $text 這一段 (整句或其中一段) 的 SSML；找不到或沒有讀音時回傳 null
function rubyHtmlToSsml($html, $text, array $dict = []) {
    $pieces = applyPronDict(parseRubyPieces($html), $dict);
    $plain = implode('', array_column($pieces, 'text'));
    $start = mb_strpos($plain, $text);
    if ($start === false) return null;
    $end = $start + mb_strlen($text);

    $out = '';
    $hasSub = false;
    $pos = 0;
    foreach ($pieces as $p) {
        $len = mb_strlen($p['text']);
        $pStart = $pos;
        $pEnd = $pos + $len;
        $pos = $pEnd;
        if ($pEnd <= $start || $pStart >= $end) continue;
        $from = max($start, $pStart) - $pStart;
        $to = min($end, $pEnd) - $pStart;
        $slice = mb_substr($p['text'], $from, $to - $from);
        $esc = htmlspecialchars($slice, ENT_QUOTES | ENT_XML1, 'UTF-8');
        if ($p['reading'] !== null && $from === 0 && $to === $len) {
            $out .= '<sub alias="' . htmlspecialchars($p['reading'], ENT_QUOTES | ENT_XML1, 'UTF-8') . '">' . $esc . '</sub>';
            $hasSub = true;
        } else {
            // 段落剛好切在詞的中間，這一小段就照原文念
            $out .= $esc;
        }
    }
    return $hasSub ? "<speak>{$out}</speak>" : null;
}

// 依要念的文字，到句子庫與閱讀文章裡找有標讀音的 jp_html，轉成 SSML
function buildRubySsml($pdo, $text, $html = '') {
    $text = trim((string)$text);
    if ($text === '' || mb_strlen($text) > 500) return null;
    $dict = ttsDict($pdo, 'ja');
    // 前端直接給了這句的 jp_html（FSI、輸出模式換情境題目不在句子庫裡）
    if ($html !== '' && strpos($html, '<ruby') !== false) {
        $ssml = rubyHtmlToSsml($html, $text, $dict);
        if ($ssml !== null) return $ssml;
    }
    $like = '%' . addcslashes($text, '%_\\') . '%';
    $queries = [
        ["SELECT jp_html FROM sentences WHERE jp_plain = ? AND jp_html LIKE '%<ruby%' LIMIT 1", $text],
        ["SELECT jp_html FROM article_sentences WHERE jp_plain = ? AND jp_html LIKE '%<ruby%' LIMIT 1", $text],
        ["SELECT jp_html FROM output_variants WHERE jp_plain = ? AND jp_html LIKE '%<ruby%' ORDER BY id DESC LIMIT 1", $text],
        // 段落播放只送句子的一部分，找包含這段文字的句子
        ["SELECT jp_html FROM sentences WHERE jp_plain LIKE ? AND jp_html LIKE '%<ruby%' ORDER BY id DESC LIMIT 5", $like],
        ["SELECT jp_html FROM article_sentences WHERE jp_plain LIKE ? AND jp_html LIKE '%<ruby%' ORDER BY id DESC LIMIT 5", $like],
    ];
    foreach ($queries as [$sql, $param]) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$param]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $html) {
                $ssml = rubyHtmlToSsml($html, $text, $dict);
                if ($ssml !== null) return $ssml;
            }
        } catch (PDOException $e) {
            // 資料表不存在等情況就略過，照原文念
        }
    }
    // 沒有標讀音的句子：只套字典
    return $dict ? rubyHtmlToSsml(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), $text, $dict) : null;
}

// 實際送給 TTS 的內容和快取用的 hash（api.php 生成、句子管理檢查有沒有音檔都用這個，兩邊才對得上）
// 日文有標假名時送 SSML，hash 也跟著 SSML 算，所以改了句子或讀音就會是新的音檔
// $quick：句子本身沒標假名時不去資料庫找別句（句子管理一次檢查上千句用，結果幾乎都一樣）
function ttsCacheKey($pdo, $text, $lang, $html = '', $voiceKey = '', $quick = false) {
    $ttsText = $text;
    if ($lang === 'ja-JP' && strpos($text, '<speak>') !== 0) {
        if ($quick && strpos((string)$html, '<ruby') === false) {
            $dict = ttsDict($pdo, 'ja');
            $ssml = $dict ? rubyHtmlToSsml(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), $text, $dict) : null;
        } else {
            $ssml = buildRubySsml($pdo, $text, (string)$html);
        }
        if ($ssml !== null) $ttsText = $ssml;
    }
    return [$ttsText, md5($ttsText . $lang . $voiceKey)];
}
