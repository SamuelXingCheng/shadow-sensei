<?php
// analysis_lib.php
// 弱點分析用的計算：句型掌握度（依級數）、各模式掌握、最近的評分與卡在哪、主題特訓正確率
require_once __DIR__ . '/library_check_lib.php';

const AN_MATURE_DAYS = 21;          // 複習間隔到這個天數算「掌握」
const AN_PATTERN_MIN_MASTERED = 2;  // 一個句型有幾句掌握就算會（句子比這少時，全部掌握才算）
const AN_MODES = ['listening' => '聽力', 'speaking' => '口說', 'output' => '輸出'];
// 畫面與 AI 診斷顯示的句子模式：聽力改看聽解練習（listening_lib.php），句子聽力紀錄只留在計算裡
const AN_SHOW_MODES = ['speaking' => '口說', 'output' => '輸出'];
const AN_REASONS = ['vocab' => '單字不熟', 'listening' => '聽不懂', 'shadowing' => '跟讀卡卡', 'recall' => '想不出來', 'grammar' => '文法／變化不會'];
const AN_DRILL_TOPICS = ['verb' => '動詞變化', 'adj' => '形容詞變化', 'number' => '數字・價錢・量詞', 'date' => '日期・時間', 'family' => '家族稱謂', 'reltime' => '時間詞', 'period' => '期間與頻率', 'kosoado' => 'こそあど・位置詞', 'color' => '顏色', 'adjword' => '形容詞單字',
    'en_irr' => '不規則動詞', 'en_cmp' => '形容詞比較級', 'en_emo' => '-ed／-ing 形容詞', 'en_prep' => '介系詞 in・on・at', 'en_word' => '顏色與形容詞'];

/**
 * 600 小時的能力階段：日文參考舊制 JLPT 學習時數（4級 150h、3級 300h、2級 600h，含上課）；這裡只算系統內練習，所以是保守的參考
 */
function anStages($lang) {
    // 日文時數：有漢字背景的學習者各級累積學習時數（含上課），N5 約 180、N4 約 360、N3 約 660、N2 約 960（2026-12-05 依研究調整）
    return $lang === 'ja' ? [
        ['h' => 0,   'name' => '起步',     'level' => '入門', 'can' => ['聽得出課本句子的每個音', '能跟著慢速音檔跟讀短句', '會用ます形說出背過的句子']],
        ['h' => 90,  'name' => '基礎句型', 'level' => '往 N5', 'can' => ['聽懂自我介紹、數字、時間、價錢', '能用基本句型回答「什麼、哪裡、幾點」', '跟讀不再一個字一個字斷開']],
        ['h' => 180, 'name' => '生活會話', 'level' => '約 N5', 'can' => ['聽懂購物、問路、點餐等慢速對話', '能即時把動詞變成て形、ない形、た形', '能用兩三句話講自己的一天']],
        ['h' => 360, 'name' => '日常溝通', 'level' => '約 N4', 'can' => ['日常話題的對話聽得懂大意', '能說明理由、描述經驗（〜たことがある）', '跟讀接近原速，語調自然']],
        ['h' => 660, 'name' => '自然速度', 'level' => '約 N3', 'can' => ['接近自然速度的會話大多聽得懂', '能比較、提出建議、表達感受', '看到中文能很快說出日文']],
        ['h' => 960, 'name' => '流暢表達', 'level' => '約 N2', 'can' => ['聽懂簡單新聞、校園廣播與課堂說明', '能連續說一段話表達自己的意見', '聽到不會的詞也能從上下文猜意思']],
    ] : [
        // 英文：起點是多益 725（約 B1），目標聽說讀寫都到 C1，再往 C2（非母語人士的高峰）。
        // Cambridge 建議累積學習時數 B1 約 350–400、B2 約 500–600、C1 約 700–800、C2 約 1,000–1,200，
        // 所以從 B1 到 C1 大約還要 400 小時、到 C2 大約 700 小時（2026-12-05 依研究調整）
        ['h' => 0,   'name' => '起點',     'level' => '約 B1（多益 725）', 'can' => ['熟悉的話題聽得懂重點', '能用簡單的句子說明經驗和理由']],
        ['h' => 100, 'name' => '穩固 B1',  'level' => 'B1+', 'can' => ['正常語速的日常對話大多聽得懂', '能比較流暢地描述事情、表達意見']],
        ['h' => 200, 'name' => '進入 B2',  'level' => '約 B2', 'can' => ['聽懂講座、新聞裡的主要論點', '能和母語人士自然對話，不太需要對方放慢']],
        ['h' => 300, 'name' => '穩固 B2',  'level' => 'B2+', 'can' => ['能清楚說明一個議題的優缺點', '研究報告能用正確的時態和連接詞寫成段落']],
        ['h' => 400, 'name' => '進入 C1',  'level' => '約 C1', 'can' => ['聽得懂長篇演講和學術討論，包含隱含的意思', '能流暢、有彈性地在學術和工作場合表達，很少停下來找字']],
        ['h' => 550, 'name' => '穩固 C1',  'level' => 'C1+', 'can' => ['讀寫研究論文不需要查很多字，能寫出結構清楚的長文', '能精準選詞，語氣和正式程度能依場合調整']],
        ['h' => 700, 'name' => '進入 C2',  'level' => '約 C2', 'can' => ['幾乎什麼都聽得懂、讀得懂，包含口音和非正式的說法', '能細膩地表達意思的差別，非母語人士能達到的高峰']],
    ];
}

function anLevels($lang) {
    return $lang === 'en' ? ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'] : ['N5', 'N4', 'N3', 'N2', 'N1'];
}

function anTableExists(PDO $pdo, $table) {
    try { $pdo->query("SELECT 1 FROM `{$table}` LIMIT 1"); return true; } catch (Exception $e) { return false; }
}

function anColumnExists(PDO $pdo, $table, $col) {
    try { $pdo->query("SELECT `{$col}` FROM `{$table}` LIMIT 1"); return true; } catch (Exception $e) { return false; }
}

/**
 * 算出弱點分析頁要的所有數據
 */
function anCompute(PDO $pdo, $lang, $userId, $withVocab = false) {
    $out = [
        'levels' => anLevels($lang),
        'hasLevel' => anColumnExists($pdo, 'lesson_grammar', 'level'),
        'hasLogs' => anTableExists($pdo, 'review_logs'),
        'hasDrill' => anTableExists($pdo, 'drill_logs'),
    ];

    // 句子（同語言）
    $s = $pdo->prepare("SELECT id, lesson_id, jp_plain, jp_html FROM sentences WHERE target_lang = ?");
    $s->execute([$lang]);
    $sentences = [];
    $byLesson = [];
    foreach ($s->fetchAll() as $r) {
        $sentences[(int)$r['id']] = ['lesson' => (int)$r['lesson_id'], 'text' => lcIsLatin($r['jp_plain']) ? lcSentenceText($r['jp_plain']) : lcNormalize($r['jp_plain'])];
        if ($withVocab) {
            $sentences[(int)$r['id']]['raw'] = trim((string)$r['jp_plain']);
            $sentences[(int)$r['id']]['kana'] = lcKanaText($r['jp_html'], $r['jp_plain']);
        }
        $byLesson[(int)$r['lesson_id']][] = (int)$r['id'];
    }

    // 每句每模式的複習間隔
    $s = $pdo->prepare("SELECT u.sentence_id, u.review_mode, u.interval_days FROM user_progress u JOIN sentences s ON s.id = u.sentence_id WHERE u.user_id = ? AND s.target_lang = ?");
    $s->execute([$userId, $lang]);
    $prog = [];
    $modeCards = [];
    foreach (['listening', 'speaking', 'output', 'fsi'] as $m) $modeCards[$m] = ['learned' => 0, 'mature' => 0];
    foreach ($s->fetchAll() as $r) {
        $m = $r['review_mode'];
        $iv = (int)$r['interval_days'];
        $prog[(int)$r['sentence_id']][$m] = $iv;
        if (!isset($modeCards[$m])) continue;
        $modeCards[$m]['learned']++;
        if ($iv >= AN_MATURE_DAYS) $modeCards[$m]['mature']++;
    }
    $out['modeCards'] = $modeCards;
    $out['totalSentences'] = count($sentences);

    // 課程名稱
    $s = $pdo->prepare("SELECT l.id, l.title, t.title book FROM lessons l LEFT JOIN textbooks t ON t.id = l.textbook_id WHERE l.target_lang = ?");
    $s->execute([$lang]);
    $lessons = [];
    foreach ($s->fetchAll() as $r) $lessons[(int)$r['id']] = $r['book'] ? "{$r['book']}・{$r['title']}" : $r['title'];
    $out['lessons'] = $lessons;

    // 句型 → 句子 → 掌握
    $levelCol = $out['hasLevel'] ? 'g.level' : 'NULL';
    $s = $pdo->prepare("SELECT g.id, g.lesson_id, g.pattern, g.meaning, {$levelCol} AS level FROM lesson_grammar g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ? ORDER BY g.lesson_id, g.sort_order, g.id");
    $s->execute([$lang]);
    $patterns = [];
    $sentPatterns = []; // 句子 id => [句型 id]
    foreach ($s->fetchAll() as $g) {
        $keys = lcGrammarKeys($g['pattern']);
        $ids = [];
        if ($keys) {
            foreach ($sentences as $sid => $st) if (lcContainsAll($st['text'], $keys)) $ids[] = $sid;
        } else {
            $ids = $byLesson[(int)$g['lesson_id']] ?? [];
        }
        $p = [
            'id' => (int)$g['id'], 'lesson' => (int)$g['lesson_id'], 'pattern' => $g['pattern'], 'meaning' => (string)$g['meaning'],
            'level' => $g['level'] ?: null, 'sentences' => count($ids), 'mastered' => [], 'learning' => [],
        ];
        foreach (AN_MODES as $m => $_) {
            $mat = 0; $seen = 0;
            foreach ($ids as $sid) {
                if (!isset($prog[$sid][$m])) continue;
                $seen++;
                if ($prog[$sid][$m] >= AN_MATURE_DAYS) $mat++;
            }
            $need = min(AN_PATTERN_MIN_MASTERED, count($ids));
            $p['mastered'][$m] = $need > 0 && $mat >= $need;
            $p['learning'][$m] = !$p['mastered'][$m] && $seen > 0;
        }
        $patterns[$p['id']] = $p;
        foreach ($ids as $sid) $sentPatterns[$sid][] = $p['id'];
    }
    $out['patterns'] = $patterns;

    // 依級數統計：每個模式 掌握／學習中／未開始（沒有句子的句型另外算）
    $byLevel = [];
    $untagged = 0;
    foreach ($out['levels'] as $lv) $byLevel[$lv] = ['total' => 0, 'noSentence' => 0, 'modes' => []];
    foreach ($patterns as $p) {
        if (!$p['level'] || !isset($byLevel[$p['level']])) { $untagged++; continue; }
        $b = &$byLevel[$p['level']];
        if ($p['sentences'] === 0) { $b['noSentence']++; unset($b); continue; }
        $b['total']++;
        foreach (AN_MODES as $m => $_) {
            $b['modes'][$m]['mastered'] = ($b['modes'][$m]['mastered'] ?? 0) + ($p['mastered'][$m] ? 1 : 0);
            $b['modes'][$m]['learning'] = ($b['modes'][$m]['learning'] ?? 0) + ($p['learning'][$m] ? 1 : 0);
        }
        unset($b);
    }
    $out['byLevel'] = $byLevel;
    $out['untagged'] = $untagged;
    // 聽力：有聽解練習紀錄的級數，改看聽解答對率（句子聽力模式已退場）
    require_once __DIR__ . '/listening_lib.php';
    $out['listening'] = lsStats($pdo, $lang, $userId);
    require_once __DIR__ . '/fsi_lib.php';
    $out['fsi'] = fsiStats($pdo, $lang, $userId);
    require_once __DIR__ . '/output_lib.php';
    $out['output'] = ovStats($pdo, $lang, $userId, $patterns, $sentPatterns);
    $out['lang'] = $lang;
    $out['estimate'] = anEstimate($byLevel, $out['levels'], $out['listening']['levels']);

    // 單字掌握（只有弱點分析頁要，智能複習不算，省時間）
    $sentVocab = [];
    $vocabRows = [];
    if ($withVocab) {
        try {
            foreach ($pdo->query("SELECT sentence_id, word, lesson_vocab_id FROM sentence_vocab_tags")->fetchAll() as $t) {
                $sid = (int)$t['sentence_id'];
                if (!isset($sentences[$sid])) continue;
                if (strpos($t['word'], '__checked__:') === 0) { $sentences[$sid]['checked'][] = (int)substr($t['word'], 12); continue; }
                $sentences[$sid]['tags'][] = ['word' => $t['word'], 'vid' => $t['lesson_vocab_id'] !== null ? (int)$t['lesson_vocab_id'] : null];
            }
        } catch (PDOException $e) {}
        $s = $pdo->prepare("SELECT v.* FROM lesson_vocab v JOIN lessons l ON l.id = v.lesson_id WHERE l.target_lang = ? AND l.textbook_id IS NOT NULL ORDER BY v.lesson_id, v.sort_order, v.id");
        $s->execute([$lang]);
        $vocab = [];
        $vByLesson = [];
        $vByLevel = [];
        foreach ($out['levels'] as $lv) $vByLevel[$lv] = [];
        $vUntagged = 0;
        foreach ($s->fetchAll() as $v) {
            $v['keys'] = lcVocabKeys($v);
            $v['rkeys'] = lcReadingKeys($v);
            $vocabRows[] = $v;
            $ids = [];
            foreach ($sentences as $sid => $st) {
                if (lcHasVocab(['text' => $st['raw'], 'kana' => $st['kana'], 'tags' => $st['tags'] ?? [], 'checked' => $st['checked'] ?? []], $v)) $ids[] = $sid;
            }
            $w = ['id' => (int)$v['id'], 'lesson' => (int)$v['lesson_id'], 'word' => $v['word'], 'reading' => (string)$v['reading'], 'meaning' => (string)$v['meaning'], 'level' => ($v['level'] ?? null) ?: null,
                  'sentences' => count($ids), 'mastered' => [], 'learning' => []];
            foreach (AN_MODES as $m => $_) {
                $mat = 0; $seen = 0;
                foreach ($ids as $sid) {
                    if (!isset($prog[$sid][$m])) continue;
                    $seen++;
                    if ($prog[$sid][$m] >= AN_MATURE_DAYS) $mat++;
                }
                $need = min(AN_PATTERN_MIN_MASTERED, count($ids));
                $w['mastered'][$m] = $need > 0 && $mat >= $need;
                $w['learning'][$m] = !$w['mastered'][$m] && $seen > 0;
            }
            $vocab[$w['id']] = $w;
            foreach ($ids as $sid) $sentVocab[$sid][] = $w['id'];
            if (!$w['level']) $vUntagged++;
            $groups = [&$vByLesson[$w['lesson']]];
            if ($w['level'] && in_array($w['level'], $out['levels'], true)) $groups[] = &$vByLevel[$w['level']];
            foreach ($groups as &$b) {
                $b['words'] = ($b['words'] ?? 0) + 1;
                if (!$w['sentences']) { $b['noSentence'] = ($b['noSentence'] ?? 0) + 1; continue; }
                $b['total'] = ($b['total'] ?? 0) + 1;
                foreach (AN_MODES as $m => $_) {
                    $b['modes'][$m]['mastered'] = ($b['modes'][$m]['mastered'] ?? 0) + ($w['mastered'][$m] ? 1 : 0);
                    $b['modes'][$m]['learning'] = ($b['modes'][$m]['learning'] ?? 0) + ($w['learning'][$m] ? 1 : 0);
                }
            }
            unset($b, $groups);
        }
        $totals = ['total' => 0, 'noSentence' => 0, 'modes' => []];
        foreach ($vByLesson as $b) {
            $totals['total'] += $b['total'] ?? 0;
            $totals['noSentence'] += $b['noSentence'] ?? 0;
            foreach (AN_MODES as $m => $_) $totals['modes'][$m] = ($totals['modes'][$m] ?? 0) + ($b['modes'][$m]['mastered'] ?? 0);
        }
        $out['vocab'] = ['words' => $vocab, 'byLesson' => $vByLesson, 'byLevel' => $vByLevel, 'untagged' => $vUntagged, 'hasLevel' => anColumnExists($pdo, 'lesson_vocab', 'level'), 'totals' => $totals, 'weak' => []];
    }

    // 最近 30 天評分
    $out['recent'] = ['modes' => [], 'reasons' => [], 'words' => [], 'lessons' => [], 'patterns' => [], 'total' => 0];
    if ($out['hasLogs']) {
        $s = $pdo->prepare("SELECT r.sentence_id, r.review_mode, r.score, r.reasons, r.weak_words FROM review_logs r JOIN sentences s ON s.id = r.sentence_id WHERE r.user_id = ? AND s.target_lang = ? AND r.created_at >= NOW() - INTERVAL 30 DAY AND r.is_relearn = 0");
        $s->execute([$userId, $lang]);
        $modes = []; $reasons = []; $words = []; $lessonStat = []; $patStat = []; $vocabStat = []; $wordToVid = [];
        foreach ($s->fetchAll() as $r) {
            $out['recent']['total']++;
            $m = $r['review_mode'];
            $sc = (int)$r['score'];
            $hard = $sc <= 2;
            $modes[$m]['n'] = ($modes[$m]['n'] ?? 0) + 1;
            $modes[$m]['s' . $sc] = ($modes[$m]['s' . $sc] ?? 0) + 1;
            foreach (array_filter(explode(',', (string)$r['reasons'])) as $rs) {
                $reasons[$rs][$m] = ($reasons[$rs][$m] ?? 0) + 1;
            }
            $sid = (int)$r['sentence_id'];
            foreach (array_filter(array_map('trim', explode('、', (string)$r['weak_words']))) as $w) {
                $words[$w] = ($words[$w] ?? 0) + 1;
                if ($vocabRows) {
                    // 標記的單字對到課本單字：先找這句用到的課本單字，再找全部
                    if (!array_key_exists($w, $wordToVid)) {
                        $cand = array_values(array_filter($vocabRows, fn($v) => in_array((int)$v['id'], $sentVocab[$sid] ?? [], true)));
                        $wordToVid[$w] = lcResolveVocabId($w, $cand) ?? lcResolveVocabId($w, $vocabRows);
                    }
                    if ($wordToVid[$w]) $vocabStat[$wordToVid[$w]]['marks'] = ($vocabStat[$wordToVid[$w]]['marks'] ?? 0) + 1;
                }
            }
            $lid = $sentences[$sid]['lesson'] ?? 0;
            $lessonStat[$lid]['n'] = ($lessonStat[$lid]['n'] ?? 0) + 1;
            $lessonStat[$lid]['hard'] = ($lessonStat[$lid]['hard'] ?? 0) + ($hard ? 1 : 0);
            $lessonStat[$lid]['modes'][$m] = ($lessonStat[$lid]['modes'][$m] ?? 0) + ($hard ? 1 : 0);
            foreach ($sentVocab[$sid] ?? [] as $vid) {
                $vocabStat[$vid]['n'] = ($vocabStat[$vid]['n'] ?? 0) + 1;
                $vocabStat[$vid]['hard'] = ($vocabStat[$vid]['hard'] ?? 0) + ($hard ? 1 : 0);
            }
            foreach ($sentPatterns[$sid] ?? [] as $pid) {
                $patStat[$pid]['n'] = ($patStat[$pid]['n'] ?? 0) + 1;
                $patStat[$pid]['hard'] = ($patStat[$pid]['hard'] ?? 0) + ($hard ? 1 : 0);
            }
        }
        $out['recent']['modes'] = $modes;
        uasort($reasons, fn($a, $b) => array_sum($b) - array_sum($a));
        $out['recent']['reasons'] = $reasons;
        arsort($words);
        $out['recent']['words'] = array_slice($words, 0, 15, true);

        // 比較弱的單字：自己標不熟 ≥2 次，或含這個字的句子 ≥3 次評分裡有 40% 以上困難／勉強
        if (!empty($out['vocab'])) {
            $wv = [];
            foreach ($vocabStat as $vid => $st) {
                $marks = $st['marks'] ?? 0; $n = $st['n'] ?? 0; $hardN = $st['hard'] ?? 0;
                if ($marks < 2 && !($n >= 3 && $hardN / $n >= 0.4)) continue;
                $w = $out['vocab']['words'][$vid];
                $wv[] = $w + ['marks' => $marks, 'n' => $n, 'hard' => $hardN, 'rate' => $n ? $hardN / $n : 0, 'score' => $marks * 2 + $hardN, 'title' => $lessons[$w['lesson']] ?? ''];
            }
            usort($wv, fn($a, $b) => $b['score'] - $a['score']);
            $out['vocab']['weak'] = array_slice($wv, 0, 12);
        }

        $wl = [];
        foreach ($lessonStat as $lid => $st) {
            if ($st['n'] < 5 || $st['hard'] / $st['n'] < 0.25) continue;
            arsort($st['modes']);
            $wl[] = ['lesson' => $lid, 'title' => $lessons[$lid] ?? '未分類', 'n' => $st['n'], 'hard' => $st['hard'], 'rate' => $st['hard'] / $st['n'], 'mode' => array_key_first($st['modes'])];
        }
        usort($wl, fn($a, $b) => $b['rate'] <=> $a['rate'] ?: $b['hard'] - $a['hard']);
        $out['recent']['lessons'] = array_slice($wl, 0, 6);

        $wp = [];
        foreach ($patStat as $pid => $st) {
            if ($st['n'] < 3 || $st['hard'] / $st['n'] < 0.3) continue;
            $p = $patterns[$pid];
            $wp[] = ['id' => $pid, 'pattern' => $p['pattern'], 'meaning' => $p['meaning'], 'level' => $p['level'], 'lesson' => $p['lesson'], 'title' => $lessons[$p['lesson']] ?? '', 'n' => $st['n'], 'hard' => $st['hard'], 'rate' => $st['hard'] / $st['n'], 'sentences' => $p['sentences']];
        }
        usort($wp, fn($a, $b) => $b['rate'] <=> $a['rate'] ?: $b['hard'] - $a['hard']);
        $out['recent']['patterns'] = array_slice($wp, 0, 8);
    }

    // 主題特訓（最近 60 天）
    $out['drill'] = [];
    if ($out['hasDrill']) {
        $s = $pdo->prepare("SELECT topic, COUNT(*) n, SUM(is_correct) ok FROM drill_logs WHERE user_id = ? AND created_at >= NOW() - INTERVAL 60 DAY GROUP BY topic");
        $s->execute([$userId]);
        foreach ($s->fetchAll() as $r) {
            // 英文主題是 en_ 開頭，日文、英文的弱點分析各看各的
            if ((strpos($r['topic'], 'en_') === 0) !== ($lang === 'en')) continue;
            $miss = $pdo->prepare("SELECT prompt, answer, COUNT(*) c FROM drill_logs WHERE user_id = ? AND topic = ? AND is_correct = 0 AND created_at >= NOW() - INTERVAL 60 DAY GROUP BY prompt, answer ORDER BY c DESC LIMIT 3");
            $miss->execute([$userId, $r['topic']]);
            $out['drill'][$r['topic']] = ['n' => (int)$r['n'], 'ok' => (int)$r['ok'], 'rate' => $r['n'] ? $r['ok'] / $r['n'] : 0, 'misses' => $miss->fetchAll()];
        }
        uasort($out['drill'], fn($a, $b) => $a['rate'] <=> $b['rate']);
    }
    return $out;
}

/**
 * 依句型掌握度估程度：聽力掌握 ≥60% 且口說 ≥40% 的最高連續級數算「穩固」，下一級有開始學的算「正在學」
 */
function anEstimate(array $byLevel, array $levels, array $lsLevels = []) {
    $solid = null; $learning = null;
    foreach ($levels as $lv) {
        $b = $byLevel[$lv];
        if ($b['total'] < 3) break;
        $pct = fn($m) => ($b['modes'][$m]['mastered'] ?? 0) / $b['total'];
        // 依句子只看口說；聽力另外看聽解答對率（lsStats）
        if ($pct('speaking') >= 0.4) { $solid = $lv; continue; }
        break;
    }
    foreach ($levels as $lv) {
        if ($solid !== null && array_search($lv, $levels) <= array_search($solid, $levels)) continue;
        $b = $byLevel[$lv];
        $started = 0;
        foreach (AN_SHOW_MODES as $m => $_) $started += ($b['modes'][$m]['mastered'] ?? 0) + ($b['modes'][$m]['learning'] ?? 0);
        if ($started > 0) { $learning = $lv; break; }
    }
    return ['solid' => $solid, 'learning' => $learning];
}

/**
 * 把數據整理成文字給 AI 診斷
 */
function anDataText(array $a, array $extra = []) {
    $lines = [];
    foreach ($extra as $k => $v) $lines[] = "{$k}：{$v}";
    $lines[] = '';
    $lines[] = '【各模式】學過的句子／已掌握';
    foreach (AN_SHOW_MODES as $m => $name) {
        $c = $a['modeCards'][$m] ?? ['learned' => 0, 'mature' => 0];
        $lines[] = "{$name}：學過 {$c['learned']} 句，掌握 {$c['mature']} 句";
    }
    $lines[] = '';
    $lines[] = '【句型掌握（依級數）】';
    foreach ($a['byLevel'] as $lv => $b) {
        if (!$b['total'] && !$b['noSentence']) continue;
        $parts = [];
        foreach (AN_SHOW_MODES as $m => $name) $parts[] = "{$name} " . ($b['modes'][$m]['mastered'] ?? 0) . '/' . $b['total'];
        $lines[] = "{$lv}：" . implode('，', $parts) . ($b['noSentence'] ? "（另有 {$b['noSentence']} 個句型還沒有練習句）" : '');
    }
    if (!empty($a['vocab'])) {
        $t = $a['vocab']['totals'];
        $parts = [];
        foreach (AN_SHOW_MODES as $m => $name) $parts[] = "{$name} " . ($t['modes'][$m] ?? 0) . '/' . $t['total'];
        $lines[] = '';
        $lines[] = '【課本單字掌握】' . implode('，', $parts) . ($t['noSentence'] ? "（另有 {$t['noSentence']} 個單字還沒有練習句）" : '');
        foreach ($a['vocab']['byLevel'] ?? [] as $lv => $bl) {
            if (empty($bl['total'])) continue;
            $lp = [];
            foreach (AN_SHOW_MODES as $m => $name) $lp[] = "{$name} " . ($bl['modes'][$m]['mastered'] ?? 0) . '/' . $bl['total'];
            $lines[] = "{$lv} 單字：" . implode('，', $lp);
        }
        foreach ($a['vocab']['weak'] as $w) {
            $lines[] = "比較弱的單字：{$w['word']}（{$w['meaning']}），自己標不熟 {$w['marks']} 次，含這個字的句子 {$w['n']} 次評分中 {$w['hard']} 次困難或勉強";
        }
    }
    $lines[] = '';
    $lines[] = '【最近 30 天評分】共 ' . $a['recent']['total'] . ' 次';
    foreach ($a['recent']['modes'] as $m => $st) {
        $name = (AN_MODES + ['fsi' => 'FSI'])[$m] ?? $m;
        $lines[] = "{$name}：{$st['n']} 次，困難 " . ($st['s1'] ?? 0) . '，勉強 ' . ($st['s2'] ?? 0) . '，流利 ' . ($st['s3'] ?? 0) . '，太簡單 ' . ($st['s4'] ?? 0);
    }
    if ($a['recent']['reasons']) {
        $parts = [];
        foreach ($a['recent']['reasons'] as $r => $ms) $parts[] = (AN_REASONS[$r] ?? $r) . ' ' . array_sum($ms) . ' 次';
        $lines[] = '卡在哪：' . implode('，', $parts);
    }
    if ($a['recent']['words']) {
        $parts = [];
        foreach ($a['recent']['words'] as $w => $c) $parts[] = "{$w}({$c})";
        $lines[] = '常卡的單字：' . implode('、', $parts);
    }
    foreach ($a['recent']['lessons'] as $l) {
        $lines[] = "比較難的課：{$l['title']}，{$l['n']} 次中 {$l['hard']} 次困難或勉強，最常卡在" . ((AN_MODES + ['fsi' => 'FSI'])[$l['mode']] ?? $l['mode']);
    }
    foreach ($a['recent']['patterns'] as $p) {
        $lines[] = "比較難的句型：{$p['pattern']}（{$p['title']}），{$p['n']} 次中 {$p['hard']} 次困難或勉強";
    }
    if ($a['drill']) {
        $lines[] = '';
        $lines[] = '【主題特訓（最近 60 天）】';
        foreach ($a['drill'] as $t => $d) {
            $miss = array_map(fn($x) => "{$x['prompt']}→{$x['answer']}", $d['misses']);
            $lines[] = (AN_DRILL_TOPICS[$t] ?? $t) . "：{$d['n']} 題，正確率 " . round($d['rate'] * 100) . '%' . ($miss ? '，常錯：' . implode('、', $miss) : '');
        }
    }
    $fs = $a['fsi'] ?? null;
    if ($fs && $fs['total']) {
        $lines[] = '';
        $lines[] = '【FSI 連續變換（最近 60 天，看到提示馬上變換說出來）】共 ' . $fs['total'] . ' 個提示，順 ' . round($fs['smooth'] / $fs['total'] * 100) . '%';
        $names = fsiTypes($a['lang'] ?? 'ja');
        foreach ($fs['types'] as $t => $T) $lines[] = ($names[$t][0] ?? $t) . "：{$T['n']} 次，順 " . round($T['smooth'] / $T['n'] * 100) . "%，說錯 {$T['wrong']} 次，平均 {$T['sec']} 秒";
        foreach ($fs['patterns'] as $p) $lines[] = "套用句型 {$p['pattern']}：{$p['n']} 次，順 {$p['smooth']} 次，平均 {$p['sec']} 秒";
    }
    $ov = $a['output'] ?? null;
    if ($ov && $ov['total']) {
        $lines[] = '';
        $lines[] = '【輸出模式秒數（最近 60 天，看中文到說出來）】共 ' . $ov['total'] . " 題，平均 {$ov['sec']} 秒，在流利門檻內（依句長）" . round($ov['fast'] / $ov['total'] * 100) . "%，其中 {$ov['variant']} 題是 AI 換情境的新題";
        foreach ($ov['slow'] as $p) $lines[] = "說得慢的句型 {$p['pattern']}：{$p['n']} 題，平均 {$p['sec']} 秒（門檻 {$p['thr']} 秒）";
    }
    $ls = $a['listening'] ?? null;
    if ($ls && $ls['total']) {
        $lines[] = '';
        $lines[] = '【聽解練習（AI 出的會話與廣播題，四選一）】共 ' . $ls['total'] . ' 題，答對 ' . round($ls['correct'] / $ls['total'] * 100) . '%；聽力程度：' . ($ls['level'] ? "{$ls['level']} 穩固" : '還沒有穩固的級數') . "，正在練 {$ls['next']}";
        foreach ($ls['levels'] as $lv => $L) {
            if ($L['n']) $lines[] = "{$lv}：{$L['n']} 題，最近 {$L['recentN']} 題答對 " . round($L['recentCorrect'] / $L['recentN'] * 100) . '%，其中聽懂答對 ' . round($L['recentUnderstood'] / $L['recentN'] * 100) . '%' . ($L['recentKeyOnly'] ? "，只抓到關鍵句答對 {$L['recentKeyOnly']} 題" : '');
        }
        foreach ($ls['skills'] as $k => $sk) {
            [$t, $code] = explode(':', $k);
            $lines[] = (LS_TYPES[$t]['name'] ?? $t) . '・' . lsSkillName($t, $code) . "：{$sk['n']} 題，答對 " . round($sk['correct'] / $sk['n'] * 100) . '%';
        }
    }
    return implode("\n", $lines);
}
