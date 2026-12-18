<?php
// library_check_lib.php
// 句庫健檢用的比對工具：單字／句型是否出現在句子裡、句子相似度

// 去掉空白和標點，用來比對相似度
function lcNormalize($text) {
    $text = mb_strtolower(strip_tags((string)$text)); // 英文不分大小寫（日文不受影響）
    return preg_replace('/[\s　。、，,\.！!？\?「」『』（）\(\)・…〜~ー\-—"\'：:；;]+/u', '', $text);
}

// trim() 的字元清單是一個位元組一個位元組比，全形空白、〜 會把假名開頭的字切壞，所以用正規表示式
function lcTrim($s) {
    return preg_replace('/^[\s　〜~～]+|[\s　〜~～]+$/u', '', (string)$s);
}

// 動詞的假名語幹：わかります → わかり、わか、わかる…；あります → あり、ある、あっ
function lcVerbKanaKeys($masuStem) {
    $keys = [];
    if (mb_strlen($masuStem) >= 2) $keys[] = $masuStem;
    $base = mb_substr($masuStem, 0, -1);
    if (mb_strlen($base) >= 2) $keys[] = $base;
    elseif ($base !== '') foreach (['る', 'っ', 'ら'] as $end) $keys[] = $base . $end;
    return $keys;
}

// 課本單字欄常有的標記：(間)、[〜から近い]、-時間 的接尾符號、+neg. 這類說明，比對前先拿掉
function lcCleanWord($w) {
    $w = preg_replace('/[（\(][^）\)]*[）\)]/u', '', (string)$w);
    $w = preg_replace('/[\[［【][^\]］】]*[\]］】]/u', '', $w);
    $w = preg_replace('/\+?[A-Za-z][A-Za-z.]*\.?/u', '', $w);
    $w = preg_replace('/^[\-－‐ー…‥・+＋]+|[\-－‐…‥・+＋]+$/u', '', lcTrim($w));
    return lcTrim($w);
}

function lcHasKanji($s) {
    return preg_match('/\p{Han}/u', $s) === 1;
}

// 英文：沒有假名漢字、有拉丁字母
function lcIsLatin($s) {
    return preg_match('/[A-Za-z]/', (string)$s) === 1 && preg_match('/[\p{Hiragana}\p{Katakana}\p{Han}]/u', (string)$s) !== 1;
}

// 句庫健檢用的句子文字：日文照原樣；英文轉小寫、拿掉空白和標點，跟英文比對字的格式一樣
function lcSentenceText($plain) {
    $t = trim((string)$plain);
    return lcIsLatin($t) ? lcNormalize(lcEnExpand($t)) : $t;
}

// 英文縮寫展開，句型寫 I am、句子寫 I'm 也對得到
function lcEnExpand($t) {
    $t = str_replace(['’', '‘'], "'", (string)$t);
    $t = preg_replace(["/\bwon't\b/i", "/\bcan't\b/i", "/\bshan't\b/i"], ['will not', 'can not', 'shall not'], $t);
    $t = preg_replace("/\b(it|that|there|what|he|she|here|who|where|how|this)'s\b/i", '$1 is', $t);
    return preg_replace(["/n't\b/i", "/'m\b/i", "/'re\b/i", "/'ve\b/i", "/'ll\b/i", "/'d\b/i"], [' not', ' am', ' are', ' have', ' will', ' would'], $t);
}

// 英文單字取語幹：studies／studied／studying 都找得到 stud；太短（3 個字母以下）的不比對，交給 AI 標記
function lcEnStem($w) {
    $w = preg_replace('/[^a-z]/', '', mb_strtolower($w));
    if (strlen($w) >= 5 && preg_match('/(e|y|s)$/', $w)) $w = substr($w, 0, -1);
    return strlen($w) >= 4 ? $w : '';
}

// 英文單字或片語的比對字：單字取語幹；片語取最長那個字的語幹（look forward to → forward）
function lcEnVocabKeys($word) {
    $word = preg_replace('/[（\(][^）\)]*[）\)]|\[[^\]]*\]/u', ' ', (string)$word);
    $keys = [];
    foreach (preg_split('/\s*[\/／,，;]\s*/u', $word) as $alt) {
        $parts = array_filter(preg_split('/[^A-Za-z\'-]+/', $alt), fn($p) => !in_array(strtolower($p), ['sb', 'sth', 'someone', 'something', 'one', "one's"], true));
        if (!$parts) continue;
        usort($parts, fn($a, $b) => strlen($b) - strlen($a));
        $k = lcEnStem($parts[0]);
        if ($k !== '') $keys[] = $k;
    }
    return array_values(array_unique($keys));
}

// 英文句型的比對字：拿掉 S、V、N、sb、sth 這類代號和符號，剩下的固定字詞串起來（It is worth noting that + S + V → itisworthnotingthat）
function lcEnGrammarKeys($pattern) {
    $p = preg_replace('/[（\(][^）\)]*[）\)]|\[[^\]]*\]/u', ' ', (string)$pattern);
    $p = lcEnExpand($p);
    // 過去分詞的寫法：p.p.、pp、past participle、V3
    $p = preg_replace('/\bp\.\s*p\.?|\bpast participle\b|\bbase form\b|\bto-infinitive\b/i', ' ', $p);
    $ph = '/^(s|v|n|o|c|a|adj|adv|np|vp|ving|ved|vpp|pp|v3|v2|inf|ger|v-ing|v-ed|to-v|sb|sth|someone|something|clause|noun|verb|adjective|adverb|subject|object|number|place|time|person|wh|etc)$/i';
    $keys = []; $run = '';
    foreach (preg_split('/\s+/', preg_replace('/[+＋~〜…\.,;:!?"“”]+/u', ' ', $p)) as $tok) {
        $t = trim($tok, "-'");
        if ($t === '' || preg_match($ph, $t) || preg_match('/[A-Z]{2,}|\d/', $t) || (preg_match('/^[A-Z]$/', $t) && $t !== 'I') || !preg_match('/^[A-Za-z\'-]+$/', $t)) {
            if (strlen($run) >= 3) $keys[] = $run;
            $run = '';
            continue;
        }
        $run .= preg_replace('/[^a-z]/', '', strtolower($t));
    }
    if (strlen($run) >= 3) $keys[] = $run;
    return array_values(array_unique($keys));
}

// 單字在句子裡可能出現的寫法（動詞、形容詞會變化，所以取語幹）
function lcVocabKeys(array $v) {
    if (lcIsLatin($v['word'] ?? '')) return lcEnVocabKeys($v['word']);
    $keys = [];
    $raw = lcCleanWord($v['word']); // 去掉 (な)、[例句]、-時間 的連字號這類標記
    $pos = (string)($v['part_of_speech'] ?? '');
    foreach (preg_split('/[・／\/、,\s]+/u', $raw) as $w) {
        $w = lcCleanWord($w);
        if ($w === '') continue;
        $ok = fn($k) => $k !== '' && (lcHasKanji($k) ? mb_strlen($k) >= 1 : mb_strlen($k) >= 2);
        if (mb_strpos($pos, '動詞') !== false) {
            $stem = mb_substr($w, -2) === 'ます' ? mb_substr($w, 0, -2) : mb_substr($w, 0, -1);
            if (lcHasKanji($stem)) {
                $keys[] = $stem;
                // 漢字開頭的動詞用前面的漢字比對，て形、た形（書いて、飲んだ）也找得到
                if (preg_match('/^\p{Han}+/u', $w, $m)) $keys[] = $m[0];
            } else {
                $keys = array_merge($keys, lcVerbKanaKeys($stem));
            }
            $dict = trim((string)($v['dict_form'] ?? ''));
            if ($dict !== '') {
                $dstem = mb_substr($dict, 0, -1);
                if (lcHasKanji($dstem) || mb_strlen($dstem) >= 3) $keys[] = $dstem;
            }
        } elseif ($w === 'いい' || $w === '良い') {
            $keys = array_merge($keys, ['いい', 'よく', 'よかっ', '良く', '良かっ']);
        } elseif (mb_strpos($pos, 'い形容詞') !== false && mb_substr($w, -1) === 'い') {
            $stem = mb_substr($w, 0, -1);
            if (lcHasKanji($stem) || mb_strlen($stem) >= 2) $keys[] = $stem;
        } elseif (mb_strpos($pos, 'な形容詞') !== false) {
            $w = preg_replace('/な$/u', '', $w);
            if ($ok($w)) $keys[] = $w;
        } else {
            if ($ok($w)) $keys[] = $w;
            // 詞性沒標好時：「大丈夫な」也要找得到「大丈夫です」，「おくれる」也要找得到「おくれて」
            if (mb_substr($w, -1) === 'な' && $ok(mb_substr($w, 0, -1))) $keys[] = mb_substr($w, 0, -1);
            if (mb_substr($w, -1) === 'る' && mb_strlen($w) >= 3) $keys[] = mb_substr($w, 0, -1);
        }
    }
    // 有漢字的名詞也可能寫成假名（私 → わたし）
    foreach (preg_split('/[\/／・、,]+/u', lcCleanWord($v['reading'] ?? '')) as $reading) {
        $reading = lcCleanWord($reading);
        if ($reading !== '' && lcHasKanji($raw) && mb_strpos($pos, '動詞') === false && mb_strpos($pos, '形容詞') === false && mb_strlen($reading) >= 3) {
            $keys[] = $reading;
        }
    }
    // か月 也常寫成 ヶ月、カ月、ヵ月
    foreach ($keys as $k) if (mb_strpos($k, 'か月') !== false) array_push($keys, str_replace('か月', 'ヶ月', $k), str_replace('か月', 'カ月', $k), str_replace('か月', 'ヵ月', $k), str_replace('か月', 'ケ月', $k));
    return array_values(array_unique($keys));
}

// 句型裡能拿來比對的日文片段，例如「V-てください」→ ["てください"]
// 句型裡有「/」時是「其中一個」：例如「[Person] に N を 教えます / 習います」，有教えます或習います就算
// 這時回傳 ['alt' => [[關鍵字...], [關鍵字...]]]，lcContainsAll 會判斷任一組符合
function lcGrammarKeys($pattern) {
    $pieces = preg_split('/\s*[\/／]\s*/u', (string)$pattern);
    if (count($pieces) < 2) return lcGrammarKeysOne($pattern);
    $groups = [];
    foreach ($pieces as $piece) {
        $k = lcGrammarKeysOne($piece);
        if ($k && !in_array($k, $groups, true)) $groups[] = $k;
    }
    if (!$groups) return [];
    return count($groups) === 1 ? $groups[0] : ['alt' => $groups];
}

function lcGrammarKeysOne($pattern) {
    if (lcIsLatin($pattern)) return lcEnGrammarKeys($pattern);
    // 、。在 \p{Han} 範圍裡，不先拿掉會變成「とき、」這種關鍵字，句子沒有逗號就對不到
    $p = preg_replace('/[、。，,！？!?「」]/u', ' ', (string)$pattern);
    // 先拿掉常見的說明用詞
    $labels = ['動詞', '名詞', '形容詞', 'い形容詞', 'な形容詞', 'い形', 'な形', 'ます形', 'て形', 'た形', 'ない形', '辞書形', '辭書形', '普通形', '數字', '数字', '場所', '時間', '人', '語幹'];
    usort($labels, fn($a, $b) => mb_strlen($b) - mb_strlen($a));
    $p = str_replace($labels, ' ', $p);
    $parts = preg_split('/[^\p{Hiragana}\p{Katakana}\p{Han}ー]+/u', $p);
    $keys = [];
    foreach ($parts as $part) {
        // 「Vます方」「Vます行きます」「Vますながら」：ます是表示ます形語幹，句子裡不會出現（迎え方、迎えに行きます）
        // （「ますか」「ますね」這種剩一個假名的是句尾，照原樣比對）
        if (mb_substr($part, 0, 2) === 'ます' && (mb_strlen($part) > 3 || preg_match('/^\p{Han}/u', mb_substr($part, 2)))) {
            $part = mb_substr($part, 2);
            // 剩下只有漢字（方）：要求前面緊接假名，避免「夕方」這類誤判
            if (!preg_match('/[\p{Hiragana}\p{Katakana}]/u', $part)) { $keys[] = LC_AFTER_KANA . $part; continue; }
        }
        if (mb_strlen($part) >= 2 && preg_match('/[\p{Hiragana}\p{Katakana}]/u', $part)) {
            // 「教えます」也要找得到「教えました」「教えません」：結尾的ます改成ま
            if (mb_substr($part, -2) === 'ます' && mb_strlen($part) > 2 && mb_substr($part, 0, 2) !== 'ます') $part = mb_substr($part, 0, -1);
            $keys[] = $part;
        }
    }
    return array_values(array_unique($keys));
}

// 句型關鍵字開頭是這個記號時，表示「前面要緊接假名」（動詞ます形語幹 + 方）
const LC_AFTER_KANA = "\x01";

function lcKeyIn($text, $k) {
    if ($k === '') return false;
    if ($k[0] === LC_AFTER_KANA) return preg_match('/[\p{Hiragana}\p{Katakana}]' . preg_quote(substr($k, 1), '/') . '/u', $text) === 1;
    return mb_strpos($text, $k) !== false;
}

function lcContainsAny($text, array $keys) {
    foreach ($keys as $k) if (lcKeyIn($text, $k)) return true;
    return false;
}

function lcContainsAll($text, array $keys) {
    if (!$keys) return false;
    if (isset($keys['alt'])) {
        foreach ($keys['alt'] as $group) if (lcContainsAll($text, $group)) return true;
        return false;
    }
    foreach ($keys as $k) if (!lcKeyIn($text, $k)) return false;
    return true;
}

function lcBigrams($norm) {
    $set = [];
    $len = mb_strlen($norm);
    if ($len === 1) $set[$norm] = true;
    for ($i = 0; $i < $len - 1; $i++) $set[mb_substr($norm, $i, 2)] = true;
    return $set;
}

// 找出相似的句子組合。$sentences: [id => 文字]。回傳 [[id1, id2, 相似度], ...]，相似度由高到低
function lcSimilarPairs(array $sentences, $threshold = 0.7, $limit = 300) {
    $grams = [];
    $index = [];
    foreach ($sentences as $id => $text) {
        $g = lcBigrams(lcNormalize($text));
        if (!$g) continue;
        $grams[$id] = $g;
        foreach ($g as $bg => $_) $index[$bg][] = $id;
    }
    $n = count($grams);
    $maxDf = max(40, (int)($n * 0.05)); // 太常見的組合（です、ます）不拿來找候選
    $pairs = [];
    foreach ($grams as $id => $g) {
        $shared = [];
        foreach ($g as $bg => $_) {
            $list = $index[$bg];
            if (count($list) > $maxDf) continue;
            foreach ($list as $other) if ($other > $id) $shared[$other] = ($shared[$other] ?? 0) + 1;
        }
        foreach ($shared as $other => $cnt) {
            $og = $grams[$other];
            // 精確計算（包含常見組合）
            $common = count(array_intersect_key($g, $og));
            $sim = 2 * $common / (count($g) + count($og));
            if ($sim >= $threshold) $pairs[] = [$id, $other, round($sim, 2)];
        }
    }
    usort($pairs, fn($a, $b) => $b[2] <=> $a[2]);
    return array_slice($pairs, 0, $limit);
}

// 把相似的句子組合併成群組（A 像 B、B 像 C → 同一組）。回傳 [['ids' => [...], 'sim' => 最高相似度], ...]，大組在前
function lcGroupPairs(array $pairs) {
    $parent = [];
    $find = function ($x) use (&$parent, &$find) {
        if (!isset($parent[$x])) $parent[$x] = $x;
        return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
    };
    foreach ($pairs as [$a, $b, $sim]) {
        $ra = $find($a); $rb = $find($b);
        if ($ra !== $rb) $parent[$ra] = $rb;
    }
    $groups = [];
    foreach ($pairs as [$a, $b, $sim]) {
        $r = $find($a);
        $groups[$r]['ids'][$a] = true;
        $groups[$r]['ids'][$b] = true;
        $groups[$r]['sim'] = max($groups[$r]['sim'] ?? 0, $sim);
    }
    $out = [];
    foreach ($groups as $g) {
        $ids = array_keys($g['ids']);
        sort($ids);
        $out[] = ['ids' => $ids, 'sim' => $g['sim']];
    }
    usort($out, fn($x, $y) => [count($y['ids']), $y['sim']] <=> [count($x['ids']), $x['sim']]);
    return $out;
}

// 把 jp_html 的振假名換成讀音，得到整句的假名版本（例：<ruby>名<rt>な</rt></ruby><ruby>前<rt>まえ</rt></ruby> → なまえ）
function lcKanaText($html, $plain = '') {
    $html = (string)$html;
    if ($html === '' || stripos($html, '<rt') === false) return (string)$plain;
    $kana = preg_replace('/<ruby[^>]*>(?:(?!<rt).)*<rt[^>]*>(.*?)<\/rt>\s*<\/ruby>/us', '$1', $html);
    return strip_tags($kana);
}

// 用讀音比對的關鍵字（課本寫漢字、句子寫假名，或反過來）
function lcReadingKeys(array $v) {
    $all = preg_split('/[\/／・、,]+/u', lcCleanWord($v['reading'] ?? ''));
    if (count($all) > 1) {
        $keys = [];
        foreach ($all as $one) $keys = array_merge($keys, lcReadingKeys(array_merge($v, ['reading' => $one])));
        return array_values(array_unique($keys));
    }
    $r = lcCleanWord($v['reading'] ?? '');
    if ($r === '') return [];
    $pos = (string)($v['part_of_speech'] ?? '');
    if (mb_strpos($pos, '動詞') !== false) {
        $stem = mb_substr($r, -2) === 'ます' ? mb_substr($r, 0, -2) : mb_substr($r, 0, -1);
        // 漢字動詞的讀音語幹太短容易誤判（行く → いき），只用三個字以上的
        if (lcHasKanji((string)$v['word'])) return mb_strlen($stem) >= 3 ? [$stem] : [];
        return lcVerbKanaKeys($stem);
    } elseif ($r === 'いい') {
        return ['いい', 'よく', 'よかっ'];
    } elseif (mb_strpos($pos, 'い形容詞') !== false && mb_substr($r, -1) === 'い') {
        $r = mb_substr($r, 0, -1);
    } elseif (mb_strpos($pos, 'な形容詞') !== false) {
        $r = preg_replace('/な$/u', '', $r);
    }
    if (mb_strlen($r) < 2) return [];
    // 詞性沒標好的假名動詞（おくれる）：也用去掉る的語幹找（おくれて、おくれ方）
    return (mb_substr($r, -1) === 'る' && mb_strlen($r) >= 4 && !lcHasKanji((string)$v['word'])) ? [$r, mb_substr($r, 0, -1)] : [$r];
}

// 單字有沒有出現在這一句：$s 需要 text（jp_plain）與 kana（假名版本）
// 有 AI 標記時：AI 用某一課單字表檢查過的句子，那一課的單字只看標記；其他情況標記和文字比對任一個有就算
function lcHasVocab(array $s, array $v) {
    foreach ($s['tags'] ?? [] as $tag) {
        if ($tag['vid'] !== null && (int)$tag['vid'] === (int)($v['id'] ?? 0)) return true;
        if ($tag['vid'] === null && $tag['word'] !== '' && lcTagMatches($tag['word'], $v)) return true;
    }
    // AI 檢查過「這個單字所屬的那一課」的單字表，就只信 AI（避免「去年」被算成「年」）
    // 但 AI 偶爾會漏標，比對字夠長（漢字 2 字以上、假名 3 字以上）的文字比對還是算
    if (!empty($s['checked']) && in_array((int)($v['lesson_id'] ?? 0), $s['checked'], true)) {
        $long = fn($k) => lcHasKanji($k) ? mb_strlen($k) >= 2 : mb_strlen($k) >= 3;
        return lcContainsAny($s['text'], array_filter($v['keys'], $long)) || lcContainsAny($s['kana'] ?? '', array_filter($v['rkeys'] ?? [], $long));
    }
    return lcContainsAny($s['text'], $v['keys']) || lcContainsAny($s['kana'] ?? '', $v['rkeys'] ?? []);
}

// AI 標的單字（照課本寫法，有時是辭書形）是不是這個課本單字
function lcTagMatches($tagWord, array $v) {
    if (lcIsLatin($tagWord) || lcIsLatin($v['word'] ?? '')) {
        $t = mb_strtolower(trim((string)$tagWord)); $w = mb_strtolower(trim((string)$v['word']));
        if ($t === '' || $w === '') return false;
        if ($t === $w) return true;
        foreach (lcEnVocabKeys($v['word']) as $k) if (strpos(preg_replace('/[^a-z]/', '', $t), $k) !== false) return true;
        return false;
    }
    $t = lcCleanWord($tagWord);
    if ($t === '') return false;
    $w = lcCleanWord($v['word']);
    $r = lcCleanWord($v['reading'] ?? '');
    if ($t === $w || ($r !== '' && $t === $r) || $t === (string)$v['word']) return true;
    if (!empty($v['dict_form']) && $t === lcCleanWord($v['dict_form'])) return true;
    // 例如課本「書きます」、AI 寫「書く」：比對動詞、形容詞的語幹
    foreach (lcVocabKeys($v) as $k) if (mb_strlen($k) >= 2 || lcHasKanji($k)) { if (mb_strpos($t, $k) === 0) return true; }
    return false;
}

// 在一組課本單字裡找 AI 標的單字是哪一個，找不到回傳 null
function lcResolveVocabId($tagWord, array $vocabRows) {
    if (lcIsLatin($tagWord)) foreach ($vocabRows as $v) if (mb_strtolower(trim($tagWord)) === mb_strtolower(trim((string)$v['word']))) return (int)$v['id'];
    foreach ($vocabRows as $v) if (lcCleanWord($tagWord) === lcCleanWord($v['word'])) return (int)$v['id'];
    foreach ($vocabRows as $v) if (lcTagMatches($tagWord, $v)) return (int)$v['id'];
    return null;
}

// ===== 補句自動分批：把缺句子的單字配給適合的句型 =====
// 句型適合哪一類單字：verb / adj / noun；看不出來的當 any（什麼單字都可以）
function lcPatternTypes($pattern) {
    $p = (string)$pattern;
    $types = [];
    if (preg_match('/V|動詞|ます形|て形|た形|ない形|辞書形|辭書形/u', $p)) $types[] = 'verb';
    if (preg_match('/A|い形|な形|形容詞|Aい|Aな/u', $p)) $types[] = 'adj';
    if (preg_match('/N|名詞|場所|人|もの|時間|數字|数字/u', $p)) $types[] = 'noun';
    return $types ?: ['any'];
}

function lcWordType(array $v) {
    $pos = (string)($v['part_of_speech'] ?? '');
    if (mb_strpos($pos, '動詞') !== false) return 'verb';
    if (mb_strpos($pos, '形容詞') !== false) return 'adj';
    if ($pos === '' || mb_strpos($pos, '名詞') !== false || mb_strpos($pos, '代名詞') !== false) return 'noun';
    return 'other'; // 副詞、助詞、感嘆詞…放進哪個句型都可以
}

// $words / $patterns：lesson_vocab / lesson_grammar 的列。回傳 [['patterns' => [[pattern列, [單字列...]], ...], 'free' => [單字列...]], ...]
// 每批最多 $max 個（句型＋單字），每個句型先分 4 個適合的單字，剩下的再補進還有空位、句型適合的批次，最後沒地方放的單字自己成一批
function lcPlanBatches(array $words, array $patterns, $max = 15, $patternsPerBatch = 3, $wordsPerPattern = 4) {
    $left = array_values($words);
    $fits = function ($w, $types) { $t = lcWordType($w); return $t === 'other' || in_array('any', $types, true) || in_array($t, $types, true); };
    // 先拿詞性剛好對上的單字，不夠再拿副詞之類放哪都可以的
    $take = function ($types, $n) use (&$left, $fits) {
        $got = [];
        foreach ([true, false] as $exact) {
            foreach ($left as $i => $w) {
                if (count($got) >= $n) break 2;
                $ok = $exact ? in_array(lcWordType($w), $types, true) : $fits($w, $types);
                if ($ok) { $got[] = $w; unset($left[$i]); }
            }
        }
        $left = array_values($left);
        return $got;
    };
    $batches = [];
    $cur = null;
    $size = fn($b) => count($b['patterns']) + array_sum(array_map(fn($x) => count($x[1]), $b['patterns'])) + count($b['free']);
    // 先處理看得出要配哪類單字的句型，「什麼都可以」的句型最後才分，才不會把動詞先搶走
    $patterns = array_values($patterns);
    usort($patterns, fn($a, $b) => (lcPatternTypes($a['pattern']) === ['any']) <=> (lcPatternTypes($b['pattern']) === ['any']));
    foreach ($patterns as $p) {
        if (!$cur || count($cur['patterns']) >= $patternsPerBatch || $size($cur) + 1 > $max) {
            if ($cur) $batches[] = $cur;
            $cur = ['patterns' => [], 'free' => []];
        }
        $room = $max - $size($cur) - 1;
        $cur['patterns'][] = [$p, $take(lcPatternTypes($p['pattern']), min($wordsPerPattern, max(0, $room)))];
    }
    if ($cur) $batches[] = $cur;
    // 第二輪：剩下的單字輪流補進同批各句型（一次一個，避免全塞給同一個句型）
    foreach ($batches as &$b) {
        do {
            $added = false;
            foreach ($b['patterns'] as &$pair) {
                if ($max - $size($b) <= 0) break 2;
                $got = $take(lcPatternTypes($pair[0]['pattern']), 1);
                if ($got) { $pair[1][] = $got[0]; $added = true; }
            }
            unset($pair);
        } while ($added);
    }
    unset($b, $pair);
    // 最後：沒有適合句型的單字，每 $max 個一批，讓 AI 自由造句
    foreach (array_chunk($left, $max) as $chunk) $batches[] = ['patterns' => [], 'free' => $chunk];
    return $batches;
}

// 一批（lcPlanBatches 的一個元素）要送去 AI 造句的欄位：句型、每個句型幾句、單字、搭配說明、總句數。
// 「送出這一批」表單和「依序全部執行」都用這一份，兩邊送出的內容才會一樣。
function lcBatchFields(array $b) {
    $words = []; $patterns = []; $counts = []; $pairLines = [];
    foreach ($b['patterns'] as [$p, $ws]) {
        $patterns[] = $p['pattern'];
        $counts[] = max(2, (int)ceil(count($ws) * 0.8));
        foreach ($ws as $w) $words[] = $w['word'];
        if ($ws) $pairLines[] = "- {$p['pattern']}：" . implode('、', array_map(fn($w) => $w['word'], $ws));
    }
    foreach ($b['free'] as $w) $words[] = $w['word'];
    $prompt = $pairLines ? "單字與句型的搭配（請照這個分配，把每個單字用在它搭配的句型句子裡）：\n" . implode("\n", $pairLines) : '';
    $count = $counts ? array_sum($counts) : max(3, (int)ceil(count($b['free']) / 2));
    return ['patterns' => $patterns, 'counts' => $counts, 'words' => $words, 'prompt' => $prompt, 'count' => $count];
}
