<?php
// materials.php
// 錄音／文件：匯入開會或特定場合的錄音、PDF／Word／圖片或貼上的文字，AI 轉成逐字稿後擷取
//   - 專業單字：自動加進刷單字（vocab.php），例句用錄音裡的原句，來源標「錄音／文件」
//   - 學過的句型（對得到課本句型）：看實際場合怎麼用，例句可以加進句庫練
//   - 沒學過的句型：只放「待學句型」清單，看懂就好，不進任何刷題；出現 3 次以上提醒，按「開始學」才加進句庫複習
// 錄音流程（每一步都是瀏覽器發一個請求，避免一個請求跑太久被主機中斷）：
//   create → chunk（分塊上傳）→ step（上傳到 Gemini → 每 10 分鐘轉一次逐字稿 → 擷取）
require_once 'db.php';
require_once 'material_lib.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
$ready = mtReady($pdo);
$hasDomain = $ready && mtHasDomain($pdo);
$dsel = $hasDomain ? 'm.domain' : 'NULL AS domain';
$fmtTime = fn($s) => sprintf('%d:%02d', intdiv((int)$s, 60), (int)$s % 60);

// 每塊上傳多大：看主機的上傳限制，留一點空間
$iniBytes = function ($v) {
    $v = trim((string)$v);
    if ($v === '') return 0;
    $n = (float)$v;
    $u = strtolower(substr($v, -1));
    return (int)($u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n)));
};
$limits = array_filter([$iniBytes(ini_get('upload_max_filesize')), $iniBytes(ini_get('post_max_size'))]);
$chunkBytes = max(256 * 1024, min(8 * 1048576, ($limits ? min($limits) : 2 * 1048576) - 64 * 1024));

// 播放原始錄音（要登入；支援拖曳進度條的 Range 請求）
if (isset($_GET['file']) && $ready) {
    try { $m = mtGet($pdo, (int)$_GET['file'], $uid); } catch (Exception $e) { http_response_code(404); exit; }
    $path = MT_DIR . '/' . basename((string)$m['audio_file']);
    if (!$m['audio_file'] || !is_file($path)) { http_response_code(404); exit; }
    $size = filesize($path);
    $start = 0; $end = $size - 1;
    header('Content-Type: ' . ($m['file_mime'] === 'audio/mp3' ? 'audio/mpeg' : ($m['file_mime'] === 'audio/m4a' ? 'audio/mp4' : $m['file_mime'])));
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    if (preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'] ?? '', $r)) {
        if ($r[1] !== '') { $start = (int)$r[1]; if ($r[2] !== '') $end = min($end, (int)$r[2]); }
        elseif ($r[2] !== '') { $start = max(0, $size - (int)$r[2]); }
        if ($start > $end) { http_response_code(416); header("Content-Range: bytes */{$size}"); exit; }
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    }
    header('Content-Length: ' . ($end - $start + 1));
    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fp)) { $buf = fread($fp, min(262144, $left)); echo $buf; $left -= strlen($buf); flush(); }
    fclose($fp);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    @set_time_limit(600);
    $action = $_POST['action'] ?? '';
    $out = ['success' => true];
    try {
        if (!$ready) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-10_add_materials.sql。');

        // 建立一筆：貼文字／Word／txt 直接變逐字稿；錄音、PDF、圖片先建好再分塊上傳
        if ($action === 'create') {
            $title = trim(mb_substr((string)($_POST['title'] ?? ''), 0, 150));
            $field = trim(mb_substr((string)($_POST['field'] ?? ''), 0, 150));
            $domain = mtCleanDomain($_POST['domain'] ?? '');
            $fileName = (string)($_POST['file_name'] ?? '');
            $text = (string)($_POST['text'] ?? '');
            $segs = null;
            if (!empty($_FILES['doc']['tmp_name']) && is_uploaded_file($_FILES['doc']['tmp_name'])) {
                $ext = strtolower(pathinfo($_FILES['doc']['name'], PATHINFO_EXTENSION));
                if ($ext === 'docx') $text = mtDocxText($_FILES['doc']['tmp_name']);
                elseif (in_array($ext, ['txt', 'md', 'srt', 'vtt'], true)) $text = (string)file_get_contents($_FILES['doc']['tmp_name']);
                else throw new Exception('這種檔案要用上傳錄音／PDF 的方式。');
                if ($ext === 'srt' || $ext === 'vtt') $text = preg_replace('/^(WEBVTT.*|\d+|[\d:.,]+ --> [\d:.,]+.*)$/mu', '', $text);
                if ($title === '') $title = pathinfo($_FILES['doc']['name'], PATHINFO_FILENAME);
            }
            if (trim($text) !== '') {
                $segs = mtTextToSegments($text);
                if (!$segs) throw new Exception('沒有讀到文字。');
                $kind = 'text'; $mime = null;
            } else {
                $mime = mtMime($fileName);
                if (!$mime) throw new Exception('不支援這種檔案。錄音請用 mp3、m4a、wav、ogg、webm、flac，文件請用 PDF、Word（docx）、txt 或圖片。');
                $size = (int)($_POST['file_size'] ?? 0);
                if ($size <= 0) throw new Exception('檔案是空的。');
                if ($size > 1900 * 1048576) throw new Exception('檔案太大了（超過 1.9GB）。');
                $kind = mtIsAudio($mime) ? 'audio' : 'document';
                if ($title === '') $title = pathinfo($fileName, PATHINFO_FILENAME);
            }
            if ($title === '') $title = date('m/d') . ' 的' . ($kind === 'audio' ? '錄音' : '文件');
            $dur = $kind === 'audio' ? max(0, (int)($_POST['duration'] ?? 0)) : null;
            $pdo->prepare("INSERT INTO materials (user_id, target_lang, title, kind, field, file_mime, file_size, duration_sec, transcript, status) VALUES (?,?,?,?,?,?,?,?,?,?)")
                ->execute([$uid, $lang, mb_substr($title, 0, 150), $kind, $field ?: null, $mime, $kind === 'text' ? null : (int)$_POST['file_size'], $dur,
                    $segs ? json_encode($segs, JSON_UNESCAPED_UNICODE) : null, $segs ? 'extracting' : 'uploading']);
            $out['id'] = (int)$pdo->lastInsertId();
            $out['status'] = $segs ? 'extracting' : 'uploading';
            if ($hasDomain && $domain !== '') $pdo->prepare("UPDATE materials SET domain = ? WHERE id = ?")->execute([$domain, $out['id']]);
        }

        // 分塊上傳原始檔（主機單次上傳有大小限制）
        elseif ($action === 'chunk') {
            $m = mtGet($pdo, $_POST['id'] ?? 0, $uid);
            if ($m['status'] !== 'uploading') throw new Exception('這份已經上傳完了。');
            if (empty($_FILES['blob']['tmp_name']) || !is_uploaded_file($_FILES['blob']['tmp_name'])) throw new Exception('這一塊沒有傳到伺服器（可能超過主機的上傳限制）。');
            $idx = (int)($_POST['index'] ?? 0); $total = (int)($_POST['total'] ?? 1);
            $dir = mtDir();
            $name = $m['audio_file'] ?: ($uid . '_' . $m['id'] . '_' . bin2hex(random_bytes(6)) . '.' . (strtolower(pathinfo((string)($_POST['file_name'] ?? ''), PATHINFO_EXTENSION)) ?: 'bin'));
            if (!$m['audio_file']) $pdo->prepare("UPDATE materials SET audio_file = ? WHERE id = ?")->execute([$name, $m['id']]);
            $path = $dir . '/' . $name;
            if ($idx === 0 && is_file($path)) unlink($path);
            $cur = is_file($path) ? filesize($path) : 0;
            $expect = (int)($_POST['offset'] ?? 0);
            if ($cur > $expect) { $fh = fopen($path, 'r+b'); ftruncate($fh, $expect); fclose($fh); $cur = $expect; } // 同一塊重傳
            if ($cur !== $expect) throw new Exception('上傳順序亂掉了，請刪掉這份重新上傳。');
            $in = fopen($_FILES['blob']['tmp_name'], 'rb'); $outF = fopen($path, 'ab');
            stream_copy_to_stream($in, $outF);
            fclose($in); fclose($outF);
            clearstatcache();
            if ($idx >= $total - 1) {
                if (filesize($path) !== (int)$m['file_size']) throw new Exception('檔案大小對不上，請刪掉這份重新上傳。');
                $pdo->prepare("UPDATE materials SET status = 'transcribing' WHERE id = ?")->execute([$m['id']]);
                $out['status'] = 'transcribing';
            }
        }

        // 往下做一步：上傳到 Gemini → 轉逐字稿（錄音每次 10 分鐘）→ 擷取單字句型
        elseif ($action === 'step') {
            $m = mtGet($pdo, $_POST['id'] ?? 0, $uid);
            $ai = new AiService($config);
            $out['status'] = $m['status'];
            try {
                if ($m['status'] === 'transcribing') {
                    $path = MT_DIR . '/' . basename((string)$m['audio_file']);
                    $state = $m['gemini_file'] ? $ai->geminiFileState($m['gemini_file']) : 'MISSING';
                    if ($state === 'MISSING' || $state === 'FAILED') {
                        if (!is_file($path)) throw new Exception('原始檔不見了，請刪掉這份重新上傳。');
                        $f = $ai->geminiUploadFile($path, $m['file_mime'], $m['title']);
                        $pdo->prepare("UPDATE materials SET gemini_file = ?, gemini_uri = ? WHERE id = ?")->execute([$f['name'], $f['uri'], $m['id']]);
                        $out['note'] = '已上傳給 AI，等它處理檔案';
                        $out['wait'] = $f['state'] !== 'ACTIVE';
                        $state = 'UPLOADED'; // 上傳很花時間，這次先回去，下一步再開始轉
                    }
                    if ($state === 'PROCESSING') { $out['wait'] = true; $out['note'] = 'AI 還在處理檔案'; }
                    if ($state === 'ACTIVE') {
                        $segs = json_decode((string)$m['transcript'], true) ?: [];
                        $file = ['uri' => $m['gemini_uri'], 'mime' => $m['file_mime']];
                        $done = false;
                        if ($m['kind'] === 'audio') {
                            $from = (int)$m['progress_sec'];
                            $dur = (int)$m['duration_sec'];
                            $to = $dur > 0 ? min($dur, $from + MT_WINDOW_SEC) : $from + MT_WINDOW_SEC;
                            try {
                                $r = $ai->transcribeMaterial($file, $from, $to, (string)$m['field']);
                            } catch (AiBlockedException $e) {
                                // 換了說法和模型還是被安全過濾擋：這一段先略過（標出來），繼續轉下一段，不要整份卡住
                                $r = ['segments' => [['t' => $from, 'sp' => '', 'text' => '（' . $fmtTime($from) . '–' . $fmtTime($to) . ' 這一段被 AI 的安全過濾擋下，沒有轉出來）', 'skip' => 1]], 'ended' => false];
                                $out['note'] = '有一段被 AI 的安全過濾擋下，已略過，繼續轉下一段';
                            }
                            $segs = array_merge($segs, $r['segments']);
                            // 長度不知道時（有些格式瀏覽器讀不到長度）：AI 說錄音結束了、或這段完全沒聲音就停（最多 6 小時）
                            $done = $dur > 0 ? $to >= $dur : ($r['ended'] || !$r['segments'] || $to >= 21600);
                            $pdo->prepare("UPDATE materials SET transcript = ?, progress_sec = ? WHERE id = ?")->execute([json_encode($segs, JSON_UNESCAPED_UNICODE), $to, $m['id']]);
                            $out['progress'] = $to; $out['duration'] = $dur;
                        } else {
                            $segs = $ai->transcribeMaterial($file, 0, null, (string)$m['field'])['segments'];
                            if (!$segs) throw new Exception('文件裡沒有讀到文字。');
                            $pdo->prepare("UPDATE materials SET transcript = ? WHERE id = ?")->execute([json_encode($segs, JSON_UNESCAPED_UNICODE), $m['id']]);
                            $done = true;
                        }
                        if ($done) {
                            if (!$segs) throw new Exception('錄音裡沒有聽到說話。');
                            if (!array_filter($segs, fn($x) => empty($x['skip']))) {
                                // 每一段都被擋：清掉重來的話也一樣，先停在這裡讓使用者決定
                                $pdo->prepare("UPDATE materials SET transcript = NULL, progress_sec = 0 WHERE id = ?")->execute([$m['id']]);
                                throw new Exception('整份錄音每一段都被 AI 的安全過濾擋下（多半是誤判，例如討論災害、事故、安全分析）。可以到「AI 模型」頁把「錄音／文件：轉逐字稿」換成別的模型，再回來按「繼續」重新轉。');
                            }
                            $ai->geminiDeleteFile($m['gemini_file']);
                            $pdo->prepare("UPDATE materials SET status = 'extracting', gemini_file = NULL, gemini_uri = NULL WHERE id = ?")->execute([$m['id']]);
                            $out['status'] = 'extracting';
                        }
                    }
                } elseif ($m['status'] === 'extracting') {
                    $segs = json_decode((string)$m['transcript'], true) ?: [];
                    $grammar = mtLessonGrammar($pdo, $lang);
                    $res = $ai->extractMaterial(mtTranscriptText($segs), (string)$m['field'], $grammar);
                    mtSaveExtraction($pdo, $m, $res);
                    mtSettingSet($pdo, "material_gsig_{$uid}_{$lang}", mtGrammarSig($pdo, $lang));
                    $out['status'] = 'done';
                }
                if ($m['error']) $pdo->prepare("UPDATE materials SET error = NULL WHERE id = ?")->execute([$m['id']]);
            } catch (Exception $e) {
                $msg = mtFriendlyError($e->getMessage());
                $pdo->prepare("UPDATE materials SET error = ? WHERE id = ?")->execute([mb_substr($msg, 0, 1000), $m['id']]);
                throw new Exception($msg);
            }
        }

        // 重新擷取（換了場合說明、或想重來）
        elseif ($action === 'reextract') {
            $m = mtGet($pdo, $_POST['id'] ?? 0, $uid);
            if (!$m['transcript']) throw new Exception('還沒有逐字稿。');
            $field = trim(mb_substr((string)($_POST['field'] ?? $m['field']), 0, 150));
            $pdo->prepare("UPDATE materials SET status = 'extracting', field = ? WHERE id = ?")->execute([$field ?: null, $m['id']]);
            $out['status'] = 'extracting';
        }

        // 改這份的領域：已經加進句庫的句子搬到新領域的課
        elseif ($action === 'set_domain') {
            if (!$hasDomain) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-10_add_material_domain.sql。');
            $m = mtGet($pdo, $_POST['id'] ?? 0, $uid);
            $m['domain'] = mtCleanDomain($_POST['domain'] ?? '');
            $pdo->prepare("UPDATE materials SET domain = ? WHERE id = ?")->execute([$m['domain'] !== '' ? $m['domain'] : null, $m['id']]);
            mtMoveMaterialSentences($pdo, $lang, $m);
        }

        elseif ($action === 'delete') {
            $m = mtGet($pdo, $_POST['id'] ?? 0, $uid);
            if ($m['gemini_file']) { try { (new AiService($config))->geminiDeleteFile($m['gemini_file']); } catch (Exception $e) {} }
            if ($m['audio_file'] && is_file(MT_DIR . '/' . basename($m['audio_file']))) @unlink(MT_DIR . '/' . basename($m['audio_file']));
            $pdo->prepare("DELETE FROM materials WHERE id = ?")->execute([$m['id']]);
            $pdo->prepare("DELETE p FROM material_patterns p LEFT JOIN material_pattern_hits h ON h.pattern_id = p.id WHERE p.user_id = ? AND p.target_lang = ? AND h.id IS NULL")->execute([$uid, $lang]);
        }

        // 單字不想刷：從這份移除（還沒練過的單字卡下次打開刷單字時一起刪）
        elseif ($action === 'word_remove') {
            $pdo->prepare("DELETE FROM material_words WHERE id = ? AND user_id = ?")->execute([(int)($_POST['word_id'] ?? 0), $uid]);
        }

        // 學過的句型：這一句加進句庫
        elseif ($action === 'hit_save') {
            $st = $pdo->prepare("SELECT h.*, p.pattern, p.meaning, p.explain_text, m.title, m.kind, m.user_id, {$dsel} FROM material_pattern_hits h JOIN material_patterns p ON p.id = h.pattern_id JOIN materials m ON m.id = h.material_id WHERE h.id = ? AND p.user_id = ?");
            $st->execute([(int)($_POST['hit_id'] ?? 0), $uid]);
            $hit = $st->fetch(PDO::FETCH_ASSOC);
            if (!$hit) throw new Exception('找不到這一句。');
            $out['sentence_id'] = mtSaveHit($pdo, $lang, $hit, $hit, $hit);
        }

        // 待學句型「開始學」：這個句型在所有錄音／文件裡的例句都加進句庫，之後進口說複習
        elseif ($action === 'study') {
            $st = $pdo->prepare("SELECT * FROM material_patterns WHERE id = ? AND user_id = ?");
            $st->execute([(int)($_POST['pattern_id'] ?? 0), $uid]);
            $pat = $st->fetch(PDO::FETCH_ASSOC);
            if (!$pat) throw new Exception('找不到這個句型。');
            $st = $pdo->prepare("SELECT h.*, m.title, m.kind, m.user_id, {$dsel} FROM material_pattern_hits h JOIN materials m ON m.id = h.material_id WHERE h.pattern_id = ? ORDER BY h.id");
            $st->execute([$pat['id']]);
            $n = 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $hit) { mtSaveHit($pdo, $lang, $hit, $pat, $hit); $n++; }
            $pdo->prepare("UPDATE material_patterns SET status = 'study', studied_at = NOW() WHERE id = ?")->execute([$pat['id']]);
            $out['added'] = $n;
        }

        // 課本加了新句型：待學句型再跟課本比一次，對得到的變成學過的
        elseif ($action === 'rematch') {
            $st = $pdo->prepare("SELECT id, pattern, meaning FROM material_patterns WHERE user_id = ? AND target_lang = ? AND lesson_grammar_id IS NULL");
            $st->execute([$uid, $lang]);
            $pats = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) $pats[(int)$p['id']] = $p['pattern'] . ($p['meaning'] ? '（' . $p['meaning'] . '）' : '');
            $sig = mtGrammarSig($pdo, $lang);
            $map = $pats ? (new AiService($config))->matchMaterialPatterns($pats, mtLessonGrammar($pdo, $lang)) : [];
            $up = $pdo->prepare("UPDATE material_patterns SET lesson_grammar_id = ? WHERE id = ? AND user_id = ?");
            foreach ($map as $pid => $gid) $up->execute([$gid, $pid, $uid]);
            mtSettingSet($pdo, "material_gsig_{$uid}_{$lang}", $sig);
            $out['matched'] = count($map);
        }
        else throw new Exception('未知的動作');
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ===== 頁面資料 =====
$detail = null; $list = []; $watch = []; $studying = [];
$domains = $ready ? mtDomains($pdo, $uid, $lang) : [];
$domainFilter = mtCleanDomain($_GET['domain'] ?? '');
if (!isset($domains[$domainFilter])) $domainFilter = '';
$needRematch = false;
if ($ready) {
    try { mtMoveOldLesson($pdo, $lang, $uid); } catch (Exception $e) {}
    // 待學句型：每個句型出現幾次、在哪幾份
    $patRows = function ($where, array $params) use ($pdo) {
        $st = $pdo->prepare("SELECT p.*, g.pattern AS lesson_pattern, l.title AS lesson_title,
                (SELECT COUNT(*) FROM material_pattern_hits h WHERE h.pattern_id = p.id) AS hits,
                (SELECT COUNT(DISTINCT h.material_id) FROM material_pattern_hits h WHERE h.pattern_id = p.id) AS mats
            FROM material_patterns p LEFT JOIN lesson_grammar g ON g.id = p.lesson_grammar_id LEFT JOIN lessons l ON l.id = g.lesson_id
            WHERE p.user_id = ? AND p.target_lang = ? {$where}");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    $hitsOf = function (array $patIds, $materialId = null) use ($pdo, $dsel) {
        if (!$patIds) return [];
        $in = implode(',', array_map('intval', $patIds));
        $sql = "SELECT h.*, m.title, {$dsel} FROM material_pattern_hits h JOIN materials m ON m.id = h.material_id WHERE h.pattern_id IN ({$in})" . ($materialId ? ' AND h.material_id = ' . (int)$materialId : '') . " ORDER BY h.id DESC";
        $out = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['pattern_id']][] = $r;
        return $out;
    };

    if (isset($_GET['id'])) {
        try { $detail = mtGet($pdo, (int)$_GET['id'], $uid); } catch (Exception $e) { $detail = null; }
    }
    if ($detail) {
        $detail['segs'] = json_decode((string)$detail['transcript'], true) ?: [];
        $st = $pdo->prepare("SELECT w.*, c.id AS card_id, c.next_review_time FROM material_words w LEFT JOIN vocab_cards c ON c.user_id = w.user_id AND c.target_lang = w.target_lang AND c.word = w.word WHERE w.material_id = ? ORDER BY w.id");
        try { $st->execute([$detail['id']]); $detail['words'] = $st->fetchAll(PDO::FETCH_ASSOC); }
        catch (PDOException $e) { $st = $pdo->prepare("SELECT * FROM material_words WHERE material_id = ? ORDER BY id"); $st->execute([$detail['id']]); $detail['words'] = $st->fetchAll(PDO::FETCH_ASSOC); }
        $pats = $patRows("AND p.id IN (SELECT pattern_id FROM material_pattern_hits WHERE material_id = ?) ORDER BY p.lesson_grammar_id IS NULL, p.id", [$uid, $lang, $detail['id']]);
        $hits = $hitsOf(array_column($pats, 'id'), $detail['id']);
        $detail['learned'] = []; $detail['unlearned'] = [];
        foreach ($pats as $p) {
            $p['examples'] = $hits[(int)$p['id']] ?? [];
            if ($p['lesson_pattern'] !== null) $detail['learned'][] = $p; else $detail['unlearned'][] = $p;
        }
    } else {
        $st = $pdo->prepare("SELECT m.id, m.title, {$dsel}, m.kind, m.field, m.status, m.error, m.duration_sec, m.progress_sec, m.created_at,
                (SELECT COUNT(*) FROM material_words w WHERE w.material_id = m.id) AS words,
                (SELECT COUNT(DISTINCT h.pattern_id) FROM material_pattern_hits h WHERE h.material_id = m.id) AS pats
            FROM materials m WHERE m.user_id = ? AND m.target_lang = ? ORDER BY " . ($hasDomain ? "m.domain IS NULL, m.domain, " : '') . "m.id DESC LIMIT 200");
        $st->execute([$uid, $lang]);
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
        $all = $patRows("AND (p.lesson_grammar_id IS NULL OR NOT EXISTS (SELECT 1 FROM lesson_grammar g2 WHERE g2.id = p.lesson_grammar_id)) ORDER BY hits DESC, p.id DESC", [$uid, $lang]);
        $hits = $hitsOf(array_column($all, 'id'));
        foreach ($all as $p) {
            $p['examples'] = $hits[(int)$p['id']] ?? [];
            $p['domains'] = array_values(array_unique(array_filter(array_map(fn($e) => (string)$e['domain'], $p['examples']))));
            if ($domainFilter !== '' && !in_array($domainFilter, $p['domains'], true)) continue;
            if ($p['status'] === 'study') $studying[] = $p; else $watch[] = $p;
        }
    }
    // 有待學句型、而且課本句型變了 → 背景再比一次
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM material_patterns WHERE user_id = ? AND target_lang = ? AND lesson_grammar_id IS NULL");
        $st->execute([$uid, $lang]);
        if ((int)$st->fetchColumn() > 0) {
            $last = mtSettingGet($pdo, "material_gsig_{$uid}_{$lang}");
            $needRematch = $last !== null && $last !== mtGrammarSig($pdo, $lang);
        }
    } catch (PDOException $e) {}
}
$statusName = ['uploading' => '上傳中斷', 'transcribing' => '轉逐字稿中', 'extracting' => '擷取中', 'done' => '完成'];
$kindName = ['audio' => '錄音', 'document' => '文件', 'text' => '文字'];

// 一個句型的卡片（詳細頁和待學清單共用）
$patCard = function (array $p, $mode) use ($h) {
    $hits = (int)$p['hits'];
    $hot = $mode !== 'learned' && $p['status'] !== 'study' && $hits >= MT_PROMOTE_HITS;
    ob_start(); ?>
    <div class="pat<?= $hot ? ' hot' : '' ?>" data-pid="<?= (int)$p['id'] ?>">
        <div class="pat-head">
            <span class="pat-name"><?= $h($p['pattern']) ?></span>
            <?php if ($p['level']): ?><span class="tag"><?= $h($p['level']) ?></span><?php endif; ?>
            <?php if ($mode === 'learned'): ?>
                <span class="tag ok">學過：<?= $h($p['lesson_title'] ? $p['lesson_title'] . '・' : '') ?><?= $h($p['lesson_pattern']) ?></span>
            <?php else: ?>
                <span class="tag">出現 <?= $hits ?> 次<?= (int)$p['mats'] > 1 ? '（' . (int)$p['mats'] . ' 份）' : '' ?></span>
                <?php foreach ($p['domains'] ?? [] as $d): ?><span class="tag"><?= $h($d) ?></span><?php endforeach; ?>
                <?php if ($p['status'] === 'study'): ?><span class="tag ok">已開始學</span>
                <?php elseif ($hot): ?><span class="tag warn">常出現，建議開始學</span><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($p['meaning']): ?><div class="pat-mean"><?= $h($p['meaning']) ?></div><?php endif; ?>
        <?php if ($p['explain_text']): ?><div class="muted"><?= $h($p['explain_text']) ?></div><?php endif; ?>
        <?php foreach (array_slice($p['examples'], 0, $mode === 'watch' ? 3 : 4) as $e): ?>
            <div class="ex">
                <div class="ex-jp"><?= $e['jp_html'] ?: $h($e['jp']) ?></div>
                <?php if ($e['tw']): ?><div class="ex-tw"><?= $h($e['tw']) ?></div><?php endif; ?>
                <?php if ($mode === 'watch'): ?><div class="ex-src">出處：<?= $h($e['title']) ?></div><?php endif; ?>
                <?php if ($e['short_jp']): ?>
                    <div class="ex-short"><span class="lbl">練習用短句</span> <span class="jp"><?= $e['short_html'] ?: $h($e['short_jp']) ?></span> <span class="ex-tw"><?= $h($e['short_tw']) ?></span></div>
                <?php endif; ?>
                <?php if ($mode === 'learned'): ?>
                    <div class="row" style="margin-top:6px">
                        <?php if ($e['sentence_id']): ?><span class="muted">已加進句庫</span>
                        <?php else: ?><button class="btn sm" onclick="saveHit(this, <?= (int)$e['id'] ?>)">加進句庫練習</button><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($mode !== 'learned' && $p['status'] !== 'study'): ?>
            <div class="row" style="margin-top:8px">
                <button class="btn sm<?= $hot ? ' btn-primary' : '' ?>" onclick="study(this, <?= (int)$p['id'] ?>)">開始學（例句加進句庫複習）</button>
            </div>
        <?php endif; ?>
    </div>
    <?php return ob_get_clean();
};
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>錄音／文件 - 語言加強中心</title>
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 860px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        h2 { font-size: 1.05rem; margin: 0 0 10px; }
        .sub { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; margin-bottom: 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; text-decoration: none; font-family: inherit; white-space: nowrap; }
        .btn:hover { border-color: var(--primary-color); }
        .btn.sm { padding: 4px 10px; font-size: 0.8rem; }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn-danger { color: var(--danger-color); }
        .btn:disabled { opacity: 0.5; cursor: default; }
        .row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
        input[type=text], textarea, select { padding: 7px 9px; border-radius: 6px; font-size: 0.9rem; font-family: inherit; border: 1px solid var(--border-color); box-sizing: border-box; }
        input[type=text] { width: 100%; }
        textarea { width: 100%; min-height: 110px; }
        label.f { display: block; font-size: 0.82rem; color: var(--text-muted); margin: 10px 0 4px; }
        .muted { color: var(--text-muted); font-size: 0.82rem; line-height: 1.7; }
        .err { color: var(--danger-color); font-size: 0.85rem; margin-top: 8px; white-space: pre-wrap; }
        .seg-tabs { display: inline-flex; background: var(--light-bg-1); border-radius: 6px; overflow: hidden; margin-bottom: 4px; }
        .seg-tabs a { padding: 6px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.88rem; }
        .seg-tabs a.on { background: var(--primary-color); color: #121212; font-weight: 600; }
        .bar { height: 6px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; margin-top: 8px; }
        .bar > div { height: 100%; background: var(--primary-color); width: 0; transition: width .3s; }
        table.list { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
        table.list td { padding: 8px 6px; border-top: 1px solid var(--border-color); vertical-align: top; }
        table.list a { color: var(--primary-color); text-decoration: none; }
        .tag { display: inline-block; font-size: 0.72rem; padding: 1px 7px; border-radius: 10px; background: var(--light-bg-1); color: var(--text-muted); margin-left: 4px; }
        .tag.ok { background: var(--option-correct-bg); color: var(--option-correct-text); }
        .tag.warn { background: rgba(255, 171, 0, 0.15); color: var(--warn-color); }
        .pat { border: 1px solid var(--border-color); border-radius: 8px; padding: 12px 14px; margin-bottom: 10px; background: var(--light-bg-2); }
        .pat.hot { border-color: var(--warn-color); }
        .pat-head { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
        .pat-name { font-weight: 700; font-size: 1.02rem; margin-right: 4px; }
        .pat-mean { font-size: 0.9rem; margin: 4px 0 2px; }
        .ex { border-left: 3px solid var(--border-color); padding: 4px 0 4px 10px; margin-top: 8px; }
        .ex-jp { font-size: 1.02rem; line-height: 1.9; }
        .ex-tw { color: var(--text-muted); font-size: 0.84rem; }
        .ex-src { color: var(--text-muted); font-size: 0.75rem; }
        .ex-short { margin-top: 4px; font-size: 0.9rem; line-height: 1.8; }
        .ex-short .lbl { font-size: 0.72rem; color: var(--primary-color); }
        rt { font-size: 0.55em; color: var(--text-muted); }
        .word { display: grid; grid-template-columns: 1fr auto; gap: 4px 10px; padding: 10px 0; border-top: 1px solid var(--border-color); }
        .word .w { font-weight: 700; font-size: 1.02rem; }
        .word .r { color: var(--text-muted); font-size: 0.84rem; margin-left: 6px; font-weight: 400; }
        .word .ctx { grid-column: 1 / -1; font-size: 0.9rem; line-height: 1.8; }
        .tr-line { display: flex; gap: 10px; padding: 3px 0; font-size: 0.92rem; line-height: 1.7; }
        .tr-line .t { flex: 0 0 auto; color: var(--primary-color); cursor: pointer; font-size: 0.78rem; padding-top: 3px; min-width: 42px; }
        .tr-line .sp { color: var(--text-muted); font-size: 0.78rem; padding-top: 3px; }
        .tr-box { max-height: 520px; overflow-y: auto; }
        audio { width: 100%; margin: 6px 0 10px; }
        .section-note { font-size: 0.82rem; color: var(--text-muted); margin: -4px 0 10px; line-height: 1.7; }
    </style>
    <link rel="stylesheet" href="theme.css">
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
<?php if (!$ready): ?>
    <h1>錄音／文件</h1>
    <div class="card">請先在 phpMyAdmin 執行 <code>migrations/2026-12-10_add_materials.sql</code>，執行完重新整理這一頁。</div>
<?php elseif ($detail): ?>
    <div class="row" style="justify-content:space-between">
        <div>
            <a href="materials.php" class="muted" style="text-decoration:none">回列表</a>
            <h1><?= $h($detail['title']) ?></h1>
            <div class="sub"><?= $h($kindName[$detail['kind']] ?? '') ?><?= $detail['duration_sec'] ? '・' . $fmtTime($detail['duration_sec']) : '' ?><?= $detail['field'] ? '・' . $h($detail['field']) : '' ?>・<?= $h(substr($detail['created_at'], 0, 10)) ?></div>
        </div>
        <button class="btn sm btn-danger" onclick="delMaterial(<?= (int)$detail['id'] ?>)">刪除這份</button>
    </div>
    <?php if ($hasDomain): ?>
        <div class="row" style="margin:-6px 0 14px">
            <span class="muted">領域</span>
            <input type="text" id="domainEdit" list="domainList" value="<?= $h($detail['domain']) ?>" placeholder="例如：安全分析用語" style="width:220px">
            <button class="btn sm" onclick="setDomain(<?= (int)$detail['id'] ?>)">儲存</button>
            <span class="muted" id="domainNote"></span>
        </div>
    <?php endif; ?>

    <?php if ($detail['status'] !== 'done'): ?>
        <div class="card" id="runCard">
            <h2 id="runTitle"><?= $h($statusName[$detail['status']] ?? $detail['status']) ?></h2>
            <div class="muted" id="runNote"><?= $detail['status'] === 'uploading' ? '上傳沒有完成，請刪掉這份重新上傳。' : '可以留在這頁等，關掉之後回來按「繼續」也可以。' ?></div>
            <div class="bar"><div id="runBar"></div></div>
            <?php if ($detail['error']): ?><div class="err"><?= $h(mtFriendlyError($detail['error'])) ?></div><?php endif; ?>
            <?php if ($detail['status'] !== 'uploading'): ?><div class="row" style="margin-top:10px"><button class="btn btn-primary" id="runBtn" onclick="runSteps(<?= (int)$detail['id'] ?>)">繼續</button></div><?php endif; ?>
            <div class="err" id="runErr"></div>
        </div>
    <?php else: ?>
        <?php if ($detail['summary']): ?><div class="card"><h2>摘要</h2><div style="line-height:1.8"><?= nl2br($h($detail['summary'])) ?></div></div><?php endif; ?>

        <div class="card">
            <h2>專業單字（<?= count($detail['words']) ?>）</h2>
            <div class="section-note">已經加進刷單字（智能複習的「單字」），來源標「錄音／文件」，例句就是這份裡的原句。不想刷的按「移除」。</div>
            <?php if ($detail['words']): ?><a class="btn sm" href="vocab.php?<?= $h(http_build_query(['scope' => !empty($detail['domain']) ? 'D:' . $detail['domain'] : 'weak'])) ?>">去刷<?= !empty($detail['domain']) ? '「' . $h($detail['domain']) . '」的' : '' ?>單字</a><?php endif; ?>
            <?php foreach ($detail['words'] as $w): ?>
                <div class="word" id="w<?= (int)$w['id'] ?>">
                    <div><span class="w"><?= $h($w['word']) ?></span><span class="r"><?= $h($w['reading']) ?></span> <span><?= $h($w['meaning']) ?></span>
                        <?php if (!empty($w['next_review_time'])): ?><span class="tag ok">刷過</span><?php endif; ?></div>
                    <div><button class="btn sm" onclick="removeWord(this, <?= (int)$w['id'] ?>)">移除</button></div>
                    <?php if ($w['context']): ?><div class="ctx"><?= $w['context_html'] ?: $h($w['context']) ?><div class="ex-tw"><?= $h($w['context_tw']) ?></div></div><?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if (!$detail['words']): ?><div class="muted">沒有擷取到專業單字。</div><?php endif; ?>
        </div>

        <div class="card">
            <h2>學過的句型（<?= count($detail['learned']) ?>）</h2>
            <div class="section-note">課本學過的句型在這個場合實際怎麼用。想多練的例句按「加進句庫練習」，會加進句庫裡這個領域的課（例如「領域：安全分析用語」），之後口說、輸出模式會出到（有練習用短句的加短句）。</div>
            <?php foreach ($detail['learned'] as $p) echo $patCard($p, 'learned'); ?>
            <?php if (!$detail['learned']): ?><div class="muted">這份裡沒有對到課本學過的句型。</div><?php endif; ?>
        </div>

        <div class="card">
            <h2>沒學過的句型（<?= count($detail['unlearned']) ?>）</h2>
            <div class="section-note">只要看懂就好，不會進任何刷題。已放進<a href="materials.php#watch" style="color:var(--primary-color)">待學句型</a>，在其他錄音／文件再出現會累計次數，出現 <?= MT_PROMOTE_HITS ?> 次以上會提醒；你按「開始學」才會進複習。課本之後教到，會自動變成學過的。</div>
            <?php foreach ($detail['unlearned'] as $p) echo $patCard($p, 'unlearned'); ?>
            <?php if (!$detail['unlearned']): ?><div class="muted">沒有沒學過的句型。</div><?php endif; ?>
        </div>

        <div class="card">
            <div class="row" style="justify-content:space-between"><h2 style="margin:0">重新擷取</h2></div>
            <div class="section-note" style="margin-top:6px">結果不理想時，可以補充場合說明再擷取一次（逐字稿不用重轉）。已加進句庫的句子會保留。</div>
            <div class="row"><input type="text" id="reField" value="<?= $h($detail['field']) ?>" placeholder="例如：資訊工程研究室的每週進度報告" style="flex:1;min-width:200px">
                <button class="btn" onclick="reextract(<?= (int)$detail['id'] ?>)">重新擷取</button></div>
        </div>
    <?php endif; ?>

    <?php if ($detail['segs']): ?>
        <div class="card">
            <h2><?= $detail['kind'] === 'audio' ? '逐字稿' : '內容' ?></h2>
            <?php if ($detail['kind'] === 'audio' && $detail['audio_file']): ?>
                <audio id="player" controls preload="none" src="materials.php?file=<?= (int)$detail['id'] ?>"></audio>
                <div class="section-note">點時間從那裡開始聽（AI 標的時間可能差幾秒）。</div>
            <?php endif; ?>
            <div class="tr-box">
                <?php foreach ($detail['segs'] as $s): ?>
                    <div class="tr-line">
                        <?php if ($s['t'] !== null && $detail['kind'] === 'audio'): ?><span class="t" onclick="seek(<?= (int)$s['t'] ?>)"><?= $fmtTime($s['t']) ?></span><?php endif; ?>
                        <?php if (($s['sp'] ?? '') !== ''): ?><span class="sp"><?= $h($s['sp']) ?></span><?php endif; ?>
                        <span<?= !empty($s['skip']) ? ' class="muted"' : '' ?>><?= $h($s['text']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

<?php else: ?>
    <h1>錄音／文件</h1>
    <?php if (!$hasDomain): ?><div class="card muted">要依領域分（例如教會用語、安全分析用語），請先在 phpMyAdmin 執行 <code>migrations/2026-12-10_add_material_domain.sql</code>。</div><?php endif; ?>
    <div class="sub">匯入開會或特定場合的錄音、文件，AI 會轉成逐字稿，擷取專業單字（自動加進刷單字）和句型：學過的句型看實際怎麼用，沒學過的只放待學清單，不會一直刷。</div>

    <div class="card">
        <h2>匯入</h2>
        <div class="seg-tabs"><a class="on" data-tab="file" onclick="tab('file')">上傳檔案</a><a data-tab="text" onclick="tab('text')">貼上文字</a></div>
        <div id="tab-file">
            <label class="f">錄音（mp3、m4a、wav、ogg、webm、flac）或文件（PDF、Word docx、txt、圖片）</label>
            <input type="file" id="fileIn" accept="audio/*,video/mp4,.m4a,.mp3,.wav,.ogg,.webm,.flac,.pdf,.docx,.txt,.srt,.vtt,image/*">
        </div>
        <div id="tab-text" style="display:none">
            <label class="f">貼上文字（會議紀錄、講稿、文章、信件都可以）</label>
            <textarea id="textIn" placeholder="貼在這裡"></textarea>
        </div>
        <label class="f">名稱（可不填）</label>
        <input type="text" id="titleIn" placeholder="例如：研究室會議 12/10">
        <?php if ($hasDomain): ?>
            <label class="f">領域（同一個領域的單字可以一起刷，加進句庫的句子放同一課；可以選以前用過的）</label>
            <input type="text" id="domainIn" list="domainList" placeholder="例如：教會用語、安全分析用語" value="<?= $h($domainFilter ?: (array_key_first($domains) ?? '')) ?>">
        <?php endif; ?>
        <label class="f">場合說明（建議填，AI 會比較準）</label>
        <input type="text" id="fieldIn" placeholder="例如：資訊工程研究室的每週進度報告">
        <div class="row" style="margin-top:12px"><button class="btn btn-primary" id="goBtn" onclick="startImport()">開始</button><span class="muted" id="goNote"></span></div>
        <div class="bar" id="upBarWrap" style="display:none"><div id="upBar"></div></div>
        <div class="err" id="goErr"></div>
        <div class="muted" style="margin-top:8px">錄音會分段交給 AI 轉逐字稿（每 10 分鐘一段），一小時的會議大約要幾分鐘。原始檔只存在這個網站，登入後才聽得到；處理完會從 AI 那邊刪掉。</div>
    </div>

    <?php if ($list): ?>
        <div class="card">
            <h2>匯入過的</h2>
            <table class="list">
                <?php $lastD = null; foreach ($list as $m): ?>
                    <?php if ($hasDomain && $m['domain'] !== $lastD): $lastD = $m['domain']; ?>
                        <tr><td colspan="3" style="padding-top:14px"><strong><?= $h($m['domain'] ?: '未分領域') ?></strong>
                            <?php if ($m['domain']): ?><a class="btn sm" style="margin-left:8px" href="vocab.php?<?= $h(http_build_query(['scope' => 'D:' . $m['domain']])) ?>">刷這個領域的單字</a>
                            <a class="btn sm" href="materials.php?<?= $h(http_build_query(['domain' => $m['domain']])) ?>#watch">這個領域的待學句型</a><?php endif; ?></td></tr>
                    <?php endif; ?>
                    <tr>
                        <td><a href="materials.php?id=<?= (int)$m['id'] ?>"><?= $h($m['title']) ?></a>
                            <div class="muted"><?= $h($kindName[$m['kind']] ?? '') ?><?= $m['duration_sec'] ? '・' . $fmtTime($m['duration_sec']) : '' ?><?= $m['field'] ? '・' . $h($m['field']) : '' ?></div></td>
                        <td class="muted" style="white-space:nowrap">
                            <?php if ($m['status'] === 'done'): ?>單字 <?= (int)$m['words'] ?>・句型 <?= (int)$m['pats'] ?>
                            <?php else: ?><span style="color:var(--warn-color)"><?= $h($statusName[$m['status']] ?? $m['status']) ?><?= $m['error'] ? '（出錯）' : '' ?></span><?php endif; ?>
                        </td>
                        <td class="muted" style="white-space:nowrap"><?= $h(substr($m['created_at'], 0, 10)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>

    <div class="card" id="watch">
        <div class="row" style="justify-content:space-between"><h2 style="margin:0">待學句型（<?= count($watch) ?>）</h2>
            <?php if (count($domains) > 1): ?>
                <select onchange="location.href='materials.php' + (this.value ? '?domain=' + encodeURIComponent(this.value) : '') + '#watch'">
                    <option value="">全部領域</option>
                    <?php foreach ($domains as $d => $n): ?><option value="<?= $h($d) ?>" <?= $d === $domainFilter ? 'selected' : '' ?>><?= $h($d) ?></option><?php endforeach; ?>
                </select>
            <?php endif; ?></div>
        <div style="height:10px"></div>
        <div class="section-note">錄音／文件裡遇到、課本還沒學過的句型。這裡只要看懂，不會出現在任何刷題裡。出現 <?= MT_PROMOTE_HITS ?> 次以上的排在前面並提醒；按「開始學」，它在各份裡的例句就會加進句庫（放在那一份所屬領域的課，例如「領域：安全分析用語」），之後進口說複習。</div>
        <?php foreach ($watch as $p) echo $patCard($p, 'watch'); ?>
        <?php if (!$watch): ?><div class="muted">目前沒有。</div><?php endif; ?>
    </div>
    <?php if ($studying): ?>
        <div class="card">
            <h2>已開始學（<?= count($studying) ?>）</h2>
            <?php foreach ($studying as $p) echo $patCard($p, 'watch'); ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
</div>

<datalist id="domainList"><?php foreach ($domains as $d => $n): ?><option value="<?= $h($d) ?>"><?php endforeach; ?></datalist>
<script>
const CHUNK = <?= (int)$chunkBytes ?>;
const NEED_REMATCH = <?= $needRematch ? 'true' : 'false' ?>;
const STATUS_NAME = <?= json_encode($statusName, JSON_UNESCAPED_UNICODE) ?>;

async function post(data, file) {
    const fd = new FormData();
    for (const k in data) fd.append(k, data[k]);
    if (file) fd.append(file[0], file[1], file[2] || 'blob');
    const res = await fetch('materials.php', { method: 'POST', body: fd });
    let j;
    try { j = await res.json(); } catch (e) { throw new Error('伺服器回應不是預期的格式（HTTP ' + res.status + '），可能是處理太久被主機中斷，請按「繼續」再試。'); }
    if (!j.success) throw new Error(j.error || '發生錯誤');
    return j;
}
const sleep = ms => new Promise(r => setTimeout(r, ms));

function tab(t) {
    document.querySelectorAll('.seg-tabs a').forEach(a => a.classList.toggle('on', a.dataset.tab === t));
    document.getElementById('tab-file').style.display = t === 'file' ? '' : 'none';
    document.getElementById('tab-text').style.display = t === 'text' ? '' : 'none';
}

function mediaDuration(file) {
    return new Promise(resolve => {
        const el = document.createElement(file.type.startsWith('video') ? 'video' : 'audio');
        const url = URL.createObjectURL(file);
        const done = v => { URL.revokeObjectURL(url); resolve(v); };
        el.preload = 'metadata';
        el.onloadedmetadata = () => done(isFinite(el.duration) ? Math.ceil(el.duration) : 0);
        el.onerror = () => done(0);
        setTimeout(() => done(0), 8000);
        el.src = url;
    });
}

async function startImport() {
    const btn = document.getElementById('goBtn'), note = document.getElementById('goNote'), err = document.getElementById('goErr');
    err.textContent = '';
    const textMode = document.getElementById('tab-text').style.display !== 'none';
    const base = { action: 'create', title: document.getElementById('titleIn').value, field: document.getElementById('fieldIn').value, domain: (document.getElementById('domainIn') || {}).value || '' };
    btn.disabled = true;
    try {
        let id;
        if (textMode) {
            const text = document.getElementById('textIn').value.trim();
            if (!text) throw new Error('請先貼上文字。');
            id = (await post({ ...base, text })).id;
        } else {
            const f = document.getElementById('fileIn').files[0];
            if (!f) throw new Error('請先選檔案。');
            const ext = f.name.split('.').pop().toLowerCase();
            if (['docx', 'txt', 'md', 'srt', 'vtt'].includes(ext)) {
                note.textContent = '讀取檔案中';
                id = (await post(base, ['doc', f, f.name])).id;
            } else {
                const isMedia = f.type.startsWith('audio') || f.type.startsWith('video') || ['mp3', 'm4a', 'wav', 'ogg', 'webm', 'flac', 'aac', 'opus', 'mp4'].includes(ext);
                const duration = isMedia ? await mediaDuration(f) : 0;
                const j = await post({ ...base, file_name: f.name, file_size: f.size, duration });
                id = j.id;
                const total = Math.max(1, Math.ceil(f.size / CHUNK));
                document.getElementById('upBarWrap').style.display = '';
                for (let i = 0; i < total; i++) {
                    note.textContent = `上傳中 ${i + 1} / ${total}`;
                    const blob = f.slice(i * CHUNK, Math.min(f.size, (i + 1) * CHUNK));
                    let tries = 0;
                    for (;;) {
                        try { await post({ action: 'chunk', id, index: i, total, offset: i * CHUNK, file_name: f.name }, ['blob', blob, 'part']); break; }
                        catch (e) { if (++tries >= 3) throw e; await sleep(1500 * tries); }
                    }
                    document.getElementById('upBar').style.width = Math.round((i + 1) / total * 100) + '%';
                }
            }
        }
        location.href = 'materials.php?id=' + id + '&run=1';
    } catch (e) {
        err.textContent = e.message;
        note.textContent = '';
        btn.disabled = false;
    }
}

// 一步一步往下做，直到完成
async function runSteps(id) {
    const btn = document.getElementById('runBtn'), title = document.getElementById('runTitle'), note = document.getElementById('runNote'), bar = document.getElementById('runBar'), err = document.getElementById('runErr');
    if (btn) btn.disabled = true;
    err.textContent = '';
    try {
        for (let n = 0; n < 200; n++) {
            title.textContent = '處理中';
            const j = await post({ action: 'step', id });
            if (j.status === 'done') { location.href = 'materials.php?id=' + id; return; }
            title.textContent = STATUS_NAME[j.status] || j.status;
            if (j.status === 'extracting') { note.textContent = '逐字稿好了，正在擷取專業單字和句型（大約 1 分鐘）'; bar.style.width = '90%'; }
            else if (j.duration) { note.textContent = `已轉到 ${Math.floor(j.progress / 60)} 分 / 共 ${Math.ceil(j.duration / 60)} 分`; bar.style.width = Math.min(88, Math.round(j.progress / j.duration * 88)) + '%'; }
            else if (j.progress) { note.textContent = `已轉到 ${Math.floor(j.progress / 60)} 分`; }
            else if (j.note) { note.textContent = j.note; }
            if (j.wait) await sleep(4000);
        }
    } catch (e) {
        err.textContent = e.message;
        if (btn) btn.disabled = false;
    }
}

async function act(btn, data, okText) {
    btn.disabled = true;
    try { const j = await post(data); btn.textContent = okText; return j; }
    catch (e) { alert(e.message); btn.disabled = false; }
}
function saveHit(btn, hitId) { act(btn, { action: 'hit_save', hit_id: hitId }, '已加進句庫'); }
async function study(btn, pid) {
    if (!confirm('這個句型在各份裡的例句會加進句庫，之後出現在口說複習。確定開始學？')) return;
    const j = await act(btn, { action: 'study', pattern_id: pid }, '已開始學');
    if (j) btn.textContent = `已開始學（加了 ${j.added} 句）`;
}
async function removeWord(btn, wid) {
    const j = await act(btn, { action: 'word_remove', word_id: wid }, '已移除');
    if (j) document.getElementById('w' + wid).style.opacity = 0.4;
}
async function delMaterial(id) {
    if (!confirm('刪除這份錄音／文件？逐字稿、原始檔和還沒刷過的單字會一起刪掉（已加進句庫的句子會留著）。')) return;
    try { await post({ action: 'delete', id }); location.href = 'materials.php'; } catch (e) { alert(e.message); }
}
async function reextract(id) {
    if (!confirm('重新擷取專業單字和句型？')) return;
    try { await post({ action: 'reextract', id, field: document.getElementById('reField').value }); location.href = 'materials.php?id=' + id + '&run=1'; } catch (e) { alert(e.message); }
}
async function setDomain(id) {
    const note = document.getElementById('domainNote');
    try { await post({ action: 'set_domain', id, domain: document.getElementById('domainEdit').value }); note.textContent = '已儲存，加進句庫的句子也搬到這個領域的課了'; }
    catch (e) { alert(e.message); }
}
function seek(t) {
    const p = document.getElementById('player');
    if (!p) return;
    p.currentTime = Math.max(0, t - 1);
    p.play();
}

if (document.getElementById('runBtn') && new URLSearchParams(location.search).get('run') === '1') runSteps(<?= $detail ? (int)$detail['id'] : 0 ?>);
// 課本加了新句型：待學句型在背景再比一次，有變成學過的就重新整理
if (NEED_REMATCH) post({ action: 'rematch' }).then(j => { if (j.matched > 0) location.reload(); }).catch(() => {});
</script>
</body>
</html>
