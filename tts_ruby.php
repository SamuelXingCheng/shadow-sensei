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

// 從 jp_html 取出 $text 這一段 (整句或其中一段) 的 SSML；找不到或沒有讀音時回傳 null
function rubyHtmlToSsml($html, $text) {
    $pieces = parseRubyPieces($html);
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
function buildRubySsml($pdo, $text) {
    $text = trim((string)$text);
    if ($text === '' || mb_strlen($text) > 500) return null;
    $like = '%' . addcslashes($text, '%_\\') . '%';
    $queries = [
        ["SELECT jp_html FROM sentences WHERE jp_plain = ? AND jp_html LIKE '%<ruby%' LIMIT 1", $text],
        ["SELECT jp_html FROM article_sentences WHERE jp_plain = ? AND jp_html LIKE '%<ruby%' LIMIT 1", $text],
        // 段落播放只送句子的一部分，找包含這段文字的句子
        ["SELECT jp_html FROM sentences WHERE jp_plain LIKE ? AND jp_html LIKE '%<ruby%' ORDER BY id DESC LIMIT 5", $like],
        ["SELECT jp_html FROM article_sentences WHERE jp_plain LIKE ? AND jp_html LIKE '%<ruby%' ORDER BY id DESC LIMIT 5", $like],
    ];
    foreach ($queries as [$sql, $param]) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$param]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $html) {
                $ssml = rubyHtmlToSsml($html, $text);
                if ($ssml !== null) return $ssml;
            }
        } catch (PDOException $e) {
            // 資料表不存在等情況就略過，照原文念
        }
    }
    return null;
}
