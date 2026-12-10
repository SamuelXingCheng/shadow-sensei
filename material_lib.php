<?php
// material_lib.php
// 錄音／文件（materials.php）共用：檔案存放、課本句型清單、存 AI 擷取結果、加進句庫。
// 沒學過的句型只放「待學句型」清單（不進任何刷題）；同一個句型在錄音／文件裡出現 MT_PROMOTE_HITS 次以上會提醒，
// 自己按「開始學」才把例句加進句庫進複習。課本之後加了這個句型，會自動變成學過的。
require_once __DIR__ . '/analysis_lib.php';

const MT_PROMOTE_HITS = 3;     // 待學句型出現幾次以上提醒「建議開始學」
const MT_WINDOW_SEC = 600;     // 錄音每次轉幾秒（一次轉太長 AI 會回覆太長被截斷）
const MT_MAX_TEXT = 60000;     // 擷取時最多給 AI 看幾個字
const MT_DIR = __DIR__ . '/material_files';

function mtReady(PDO $pdo) {
    return anTableExists($pdo, 'materials') && anTableExists($pdo, 'material_words') && anTableExists($pdo, 'material_patterns') && anTableExists($pdo, 'material_pattern_hits');
}

// 原始檔放在 material_files/（.htaccess 擋掉直接連結，只能透過 materials.php?file= 登入後讀）
function mtDir() {
    if (!is_dir(MT_DIR)) @mkdir(MT_DIR, 0775, true);
    if (!is_file(MT_DIR . '/.htaccess')) @file_put_contents(MT_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!is_dir(MT_DIR) || !is_writable(MT_DIR)) throw new Exception('伺服器上沒辦法建立 material_files 資料夾，請手動建立並設成可寫入。');
    return MT_DIR;
}

function mtGet(PDO $pdo, $id, $uid) {
    $st = $pdo->prepare("SELECT * FROM materials WHERE id = ? AND user_id = ?");
    $st->execute([(int)$id, (int)$uid]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) throw new Exception('找不到這份錄音／文件。');
    return $m;
}

// 副檔名 → 給 Gemini 的 MIME；不支援的回傳 null
function mtMime($name, $browserMime = '') {
    $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
    $map = [
        'mp3' => 'audio/mp3', 'm4a' => 'audio/m4a', 'aac' => 'audio/aac', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg',
        'opus' => 'audio/opus', 'flac' => 'audio/flac', 'webm' => 'audio/webm', 'aiff' => 'audio/aiff', 'aif' => 'audio/aiff', 'mp4' => 'video/mp4',
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'heic' => 'image/heic',
    ];
    return $map[$ext] ?? null;
}
function mtIsAudio($mime) { return strpos((string)$mime, 'audio/') === 0 || strpos((string)$mime, 'video/') === 0; }

// 學生學過的課本句型：[id => "句型（意思）"]
function mtLessonGrammar(PDO $pdo, $lang) {
    $st = $pdo->prepare("SELECT g.id, g.pattern, g.meaning FROM lesson_grammar g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ? ORDER BY g.lesson_id, g.sort_order, g.id");
    $st->execute([$lang]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $out[(int)$g['id']] = mb_substr(trim($g['pattern']), 0, 80) . (trim((string)$g['meaning']) !== '' ? '（' . mb_substr(trim($g['meaning']), 0, 40) . '）' : '');
    }
    return $out;
}

// 課本句型有沒有變（變了就把待學句型再跟課本比一次）
function mtGrammarSig(PDO $pdo, $lang) {
    $st = $pdo->prepare("SELECT COUNT(*), MAX(g.id) FROM lesson_grammar g JOIN lessons l ON l.id = g.lesson_id WHERE l.target_lang = ?");
    $st->execute([$lang]);
    return implode('/', $st->fetch(PDO::FETCH_NUM));
}
function mtSettingGet(PDO $pdo, $k) {
    try { $st = $pdo->prepare("SELECT v FROM app_settings WHERE k = ?"); $st->execute([$k]); $v = $st->fetchColumn(); return $v === false ? null : $v; }
    catch (PDOException $e) { return null; }
}
function mtSettingSet(PDO $pdo, $k, $v) {
    try { $pdo->prepare("INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$k, (string)$v]); } catch (PDOException $e) {}
}

// 同一個句型 AI 每次寫法可能差一點（～ / 〜 / ~、空白），統一一下才合得起來
function mtNormPattern($p) {
    $p = str_replace(['～', '~', '〰'], '〜', trim((string)$p));
    $p = preg_replace('/\s+/u', ' ', $p);
    return mb_substr($p, 0, 150);
}

// 逐字稿 JSON → 給 AI 看的純文字（有時間的標 [mm:ss]）
function mtTranscriptText(array $segs, $max = MT_MAX_TEXT) {
    $lines = [];
    foreach ($segs as $s) {
        if (!empty($s['skip'])) continue; // 被安全過濾擋下、沒轉出來的段落
        $t = isset($s['t']) && $s['t'] !== null ? sprintf('[%02d:%02d] ', intdiv((int)$s['t'], 60), (int)$s['t'] % 60) : '';
        $lines[] = $t . (($s['sp'] ?? '') !== '' ? $s['sp'] . '：' : '') . $s['text'];
    }
    $text = implode("\n", $lines);
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . "\n（後面太長省略）" : $text;
}

// 貼上的文字或 Word／txt 檔 → 逐字稿段落
function mtTextToSegments($text) {
    $out = [];
    foreach (preg_split('/\R+/u', (string)$text) as $line) {
        $line = trim(preg_replace('/[\pZ\pC]+/u', ' ', $line));
        if ($line !== '') $out[] = ['t' => null, 'sp' => '', 'text' => mb_substr($line, 0, 1000)];
    }
    return $out;
}

function mtDocxText($path) {
    if (!class_exists('ZipArchive')) throw new Exception('伺服器沒有 ZipArchive，讀不了 Word 檔，請把文字複製貼上。');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new Exception('打不開這個 Word 檔。');
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if ($xml === false) throw new Exception('這個 Word 檔裡找不到內容。');
    $xml = preg_replace('/<w:tab\/>/', ' ', $xml);
    $xml = preg_replace('/<\/w:p>|<w:br\/>/', "\n", $xml);
    return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

// 存 AI 擷取的結果：單字 → material_words（刷單字會併進單字卡）；句型 → material_patterns＋這份的例句
function mtSaveExtraction(PDO $pdo, array $m, array $res) {
    $uid = (int)$m['user_id']; $lang = $m['target_lang']; $mid = (int)$m['id'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM material_words WHERE material_id = ?")->execute([$mid]);
        $pdo->prepare("DELETE FROM material_pattern_hits WHERE material_id = ? AND sentence_id IS NULL")->execute([$mid]);
        $insW = $pdo->prepare("INSERT INTO material_words (user_id, target_lang, material_id, word, reading, meaning, context, context_html, context_tw) VALUES (?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE reading = VALUES(reading), meaning = VALUES(meaning), context = VALUES(context), context_html = VALUES(context_html), context_tw = VALUES(context_tw)");
        foreach ($res['vocab'] as $v) {
            $insW->execute([$uid, $lang, $mid, $v['word'], $v['reading'] ?: null, $v['meaning'] ?: null, $v['context'] ?: null, $v['context_html'] ?: null, $v['context_tw'] ?: null]);
        }
        $findP = $pdo->prepare("SELECT id, lesson_grammar_id FROM material_patterns WHERE user_id = ? AND target_lang = ? AND pattern = ?");
        $insP = $pdo->prepare("INSERT INTO material_patterns (user_id, target_lang, pattern, meaning, explain_text, level, lesson_grammar_id) VALUES (?,?,?,?,?,?,?)");
        $updP = $pdo->prepare("UPDATE material_patterns SET lesson_grammar_id = COALESCE(lesson_grammar_id, ?), meaning = COALESCE(NULLIF(meaning, ''), ?), explain_text = COALESCE(NULLIF(explain_text, ''), ?), level = COALESCE(level, ?) WHERE id = ?");
        $insH = $pdo->prepare("INSERT INTO material_pattern_hits (pattern_id, material_id, jp, jp_html, tw, short_jp, short_html, short_tw) VALUES (?,?,?,?,?,?,?,?)");
        foreach ($res['patterns'] as $p) {
            $pat = mtNormPattern($p['pattern']);
            $findP->execute([$uid, $lang, $pat]);
            $row = $findP->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $pid = (int)$row['id'];
                $updP->execute([$p['lesson_grammar_id'], $p['meaning'], $p['explain'], $p['level'] ?: null, $pid]);
            } else {
                $insP->execute([$uid, $lang, $pat, $p['meaning'], $p['explain'], $p['level'] ?: null, $p['lesson_grammar_id']]);
                $pid = (int)$pdo->lastInsertId();
            }
            foreach ($p['examples'] as $e) {
                $insH->execute([$pid, $mid, $e['jp'], $e['html'], $e['tw'] ?: null, $e['short_jp'] ?: null, $e['short_html'] ?: null, $e['short_tw'] ?: null]);
            }
        }
        // 已經沒有任何例句的句型（重新擷取或刪掉錄音後）也刪掉
        $pdo->prepare("DELETE p FROM material_patterns p LEFT JOIN material_pattern_hits h ON h.pattern_id = p.id WHERE p.user_id = ? AND p.target_lang = ? AND h.id IS NULL")->execute([$uid, $lang]);
        $pdo->prepare("UPDATE materials SET summary = ?, status = 'done', error = NULL WHERE id = ?")->execute([$res['summary'] ?: null, $mid]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// materials 有沒有 domain 欄位（2026-12-10_add_material_domain.sql）
function mtHasDomain(PDO $pdo) {
    static $ok = null;
    return $ok ??= anColumnExists($pdo, 'materials', 'domain');
}
function mtCleanDomain($v) {
    $v = trim(preg_replace('/[\pZ\pC]+/u', ' ', (string)$v));
    return mb_substr($v, 0, 50);
}
// 這個人用過的領域（照最近使用排）
function mtDomains(PDO $pdo, $uid, $lang) {
    if (!mtHasDomain($pdo)) return [];
    $st = $pdo->prepare("SELECT domain, COUNT(*) FROM materials WHERE user_id = ? AND target_lang = ? AND domain IS NOT NULL AND domain <> '' GROUP BY domain ORDER BY MAX(id) DESC");
    $st->execute([$uid, $lang]);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

// 同一個領域的句子在句庫放同一課（課名「領域：教會用語」），用課程說明裡的「material_domain=使用者:領域」找回來（兩個人分開）
function mtLessonFor(PDO $pdo, $lang, $uid, $domain) {
    $domain = mtCleanDomain($domain) ?: '未分類';
    $mark = "material_domain={$uid}:{$domain}";
    $sl = $pdo->prepare("SELECT id, description FROM lessons WHERE target_lang = ? AND description LIKE ?");
    $sl->execute([$lang, '%' . addcslashes($mark, '%_\\') . '%']);
    foreach ($sl->fetchAll(PDO::FETCH_ASSOC) as $l) {
        if (in_array($mark, preg_split('/\R/u', (string)$l['description']), true)) return (int)$l['id'];
    }
    $pdo->prepare("INSERT INTO lessons (target_lang, textbook_id, title, description, status) VALUES (?, NULL, ?, ?, 1)")
        ->execute([$lang, mb_substr('領域：' . $domain, 0, 100), "從錄音／文件擷取、自己選擇要練的句型例句（" . (AUTH_USERS[$uid] ?? '') . "）\n{$mark}"]);
    return (int)$pdo->lastInsertId();
}

// 一份錄音／文件已經加進句庫的句子，搬到它現在領域的那一課（改領域時用）
function mtMoveMaterialSentences(PDO $pdo, $lang, array $m) {
    $lessonId = mtLessonFor($pdo, $lang, (int)$m['user_id'], $m['domain'] ?? '');
    $st = $pdo->prepare("SELECT DISTINCT sentence_id FROM material_pattern_hits WHERE material_id = ? AND sentence_id IS NOT NULL");
    $st->execute([$m['id']]);
    $up = $pdo->prepare("UPDATE sentences SET lesson_id = ? WHERE id = ?");
    $old = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        $o = $pdo->prepare("SELECT lesson_id FROM sentences WHERE id = ?"); $o->execute([$sid]); $old[(int)$o->fetchColumn()] = true;
        $up->execute([$lessonId, $sid]);
    }
    unset($old[$lessonId]);
    mtDropEmptyLessons($pdo, array_keys($old));
}

// 錄音／文件建的課沒有句子了就刪掉
function mtDropEmptyLessons(PDO $pdo, array $ids) {
    foreach ($ids as $id) {
        $st = $pdo->prepare("SELECT (SELECT COUNT(*) FROM sentences WHERE lesson_id = l.id) n, l.description FROM lessons l WHERE l.id = ?");
        $st->execute([(int)$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r && (int)$r['n'] === 0 && strpos((string)$r['description'], 'material_') !== false) $pdo->prepare("DELETE FROM lessons WHERE id = ?")->execute([(int)$id]);
    }
}

// 把一句加進那個領域的課，之後口說、輸出模式會練到；回傳 sentences.id
function mtAddSentence(PDO $pdo, $lang, $lessonId, $plain, $html, $tw, $explain) {
    $dup = $pdo->prepare("SELECT id FROM sentences WHERE lesson_id = ? AND jp_plain = ? LIMIT 1");
    $dup->execute([$lessonId, $plain]);
    $sid = (int)$dup->fetchColumn();
    if ($sid) return $sid;
    $pdo->prepare("INSERT INTO sentences (lesson_id, target_lang, jp_plain, jp_html, tw_translation, ai_explanation, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$lessonId, $lang, $plain, $html ?: htmlspecialchars($plain, ENT_QUOTES, 'UTF-8'), (string)$tw, $explain, time() % 1000000]);
    return (int)$pdo->lastInsertId();
}

// 以前全部放在同一課「錄音／文件句型（名字）」：搬到各自那份所屬領域的課，搬完刪掉空的舊課。
// 搬課只改 sentences.lesson_id，複習進度（user_progress 用句子編號）不受影響
function mtMoveOldLesson(PDO $pdo, $lang, $uid) {
    $sl = $pdo->prepare("SELECT id FROM lessons WHERE title = ? AND target_lang = ? LIMIT 1");
    $sl->execute(['錄音／文件句型（' . (AUTH_USERS[$uid] ?? '') . '）', $lang]);
    $oldId = (int)$sl->fetchColumn();
    if (!$oldId) return;
    $dcol = mtHasDomain($pdo) ? 'm.domain' : 'NULL';
    $st = $pdo->prepare("SELECT s.id, MIN({$dcol}) AS domain FROM sentences s JOIN material_pattern_hits h ON h.sentence_id = s.id JOIN materials m ON m.id = h.material_id
        WHERE s.lesson_id = ? AND m.user_id = ? GROUP BY s.id");
    $st->execute([$oldId, $uid]);
    $up = $pdo->prepare("UPDATE sentences SET lesson_id = ? WHERE id = ?");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $up->execute([mtLessonFor($pdo, $lang, $uid, (string)$r['domain']), $r['id']]);
    $left = $pdo->prepare("SELECT COUNT(*) FROM sentences WHERE lesson_id = ?");
    $left->execute([$oldId]);
    if ((int)$left->fetchColumn() === 0) $pdo->prepare("DELETE FROM lessons WHERE id = ?")->execute([$oldId]);
}

// 一筆例句加進句庫：有練習用短句就加短句（會議原句通常太長不好練），原句放在解說裡
function mtSaveHit(PDO $pdo, $lang, array $hit, array $pat, array $material) {
    $materialTitle = $material['title'];
    if (!empty($hit['sentence_id'])) return (int)$hit['sentence_id'];
    $useShort = trim((string)$hit['short_jp']) !== '';
    $plain = $useShort ? $hit['short_jp'] : $hit['jp'];
    $html = $useShort ? $hit['short_html'] : $hit['jp_html'];
    $tw = $useShort ? $hit['short_tw'] : $hit['tw'];
    $explain = implode("\n", array_filter([
        '句型：' . $pat['pattern'] . (!empty($pat['meaning']) ? '（' . $pat['meaning'] . '）' : ''),
        !empty($pat['explain_text']) ? '用法：' . $pat['explain_text'] : '',
        '出處：' . $materialTitle,
        $useShort ? '原句：' . $hit['jp'] . (!empty($hit['tw']) ? '（' . $hit['tw'] . '）' : '') : '',
    ]));
    $lessonId = mtLessonFor($pdo, $lang, (int)$material['user_id'], $material['domain'] ?? '');
    $sid = mtAddSentence($pdo, $lang, $lessonId, $plain, $html, $tw, $explain);
    $pdo->prepare("UPDATE material_pattern_hits SET sentence_id = ? WHERE id = ?")->execute([$sid, $hit['id']]);
    return $sid;
}

// AI 的錯誤訊息轉成白話（不要把整段 JSON 丟給使用者看）
function mtFriendlyError($msg) {
    $msg = (string)$msg;
    if (preg_match('/API 呼叫失敗 \(HTTP (\d+)\)/u', $msg, $m)) {
        $code = (int)$m[1];
        $detail = '';
        if (preg_match('/"message"\s*:\s*"([^"]{1,200})/u', $msg, $d)) $detail = '（' . $d[1] . '）';
        if ($code === 200 && strpos($msg, 'SAFETY') !== false) return 'AI 的安全過濾擋下了這個請求（多半是誤判）。請按「繼續」再試一次；一直這樣的話，到「AI 模型」頁把「錄音／文件」的工作換成別的模型。';
        if ($code === 429) return 'AI 目前太忙或今天的額度用完了，請過幾分鐘再按「繼續」。';
        if ($code >= 500) return 'AI 的伺服器暫時出問題，請過一下再按「繼續」。';
        if ($code === 400 || $code === 403) return "AI 不接受這個請求（HTTP {$code}）{$detail}。如果是檔案格式的問題，可以把錄音轉成 mp3 再上傳。";
        return "AI 呼叫失敗（HTTP {$code}）{$detail}，請按「繼續」再試。";
    }
    return mb_strlen($msg) > 400 ? mb_substr($msg, 0, 400) . '…' : $msg;
}
