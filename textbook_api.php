<?php
// textbook_api.php
// 課本資料庫：每一課的單字表、句型表與原始照片
// POST action:
//   extract       lesson_id, page_type(vocab|grammar), images(JSON 陣列的 data URL) → 存照片並讓 AI 整理，回傳待確認清單
//   save          lesson_id, page_type, items(JSON) → 存入資料庫 (同一課已有的單字/句型會更新內容；有 level 就一起存級數)
//   update        page_type, id, 各欄位 → 修改一筆
//   delete        page_type, id → 刪除一筆
//   delete_page   id → 刪除一張照片
//   create_textbook title → 新增課本
//   create_lesson title, textbook_id → 在某本課本下新增課程 (textbook_id 0 = 未指定課本)
//   delete_textbook textbook_id → 刪除課本，裡面的課程變成「未指定課本」
//   delete_lesson lesson_id → 刪除課程（含課本單字、句型、照片），句子搬到「未分類」課程，複習進度保留
//   rename_textbook textbook_id, title / rename_lesson lesson_id, title → 改名
//   move_lesson   lesson_id, textbook_id → 把課程歸到某本課本 (0 = 未指定課本)
ob_start();
require_once 'db.php';
require_once 'AiService.php';
ob_clean();
header('Content-Type: application/json; charset=utf-8');

function respond($data) {
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function cleanText($value, $maxLen = 0) {
    $t = preg_replace('/^[\pZ\pC]+|[\pZ\pC]+$/u', '', (string)($value ?? ''));
    if ($maxLen > 0 && mb_strlen($t) > $maxLen) $t = mb_substr($t, 0, $maxLen);
    return $t;
}

function nullableText($value, $maxLen = 0) {
    $t = cleanText($value, $maxLen);
    return $t === '' ? null : $t;
}

// 級數：日文 N5–N1、英文 A1–C2（跟弱點分析、AI 課本同一套）。不在清單裡的當作沒標
function levelList() {
    return CURRENT_LANG === 'en' ? ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'] : ['N5', 'N4', 'N3', 'N2', 'N1'];
}
function normalizeLevel($value) {
    $v = strtoupper(cleanText($value, 5));
    return in_array($v, levelList(), true) ? $v : null;
}
// 舊資料庫還沒跑 migrations/2026-12-04_add_vocab_level.sql、2026-12-03_add_grammar_level.sql 時，不存級數
function hasLevelColumn($pdo, $table) {
    static $cache = [];
    if (!isset($cache[$table])) {
        try { $pdo->query("SELECT `level` FROM `{$table}` LIMIT 1"); $cache[$table] = true; } catch (Exception $e) { $cache[$table] = false; }
    }
    return $cache[$table];
}

function normalizeVerbGroup($value) {
    $g = (int)$value;
    return in_array($g, [1, 2, 3], true) ? $g : null;
}

const POS_LIST = ['名詞', '動詞', 'い形容詞', 'な形容詞', '副詞', '其他'];

function normalizePos($value) {
    $p = cleanText($value, 30);
    if ($p === '') return null;
    return in_array($p, POS_LIST, true) ? $p : '其他';
}

// 把一筆單字整理成資料庫欄位
function vocabRow($item) {
    $pos = normalizePos($item['part_of_speech'] ?? '');
    $isVerb = ($pos === '動詞');
    return [
        'word' => cleanText($item['word'] ?? '', 100),
        'reading' => nullableText($item['reading'] ?? '', 100),
        'meaning' => nullableText($item['meaning'] ?? '', 255),
        'part_of_speech' => $pos,
        'verb_group' => $isVerb ? normalizeVerbGroup($item['verb_group'] ?? null) : null,
        'dict_form' => $isVerb ? nullableText($item['dict_form'] ?? '', 100) : null,
        'level' => normalizeLevel($item['level'] ?? ''),
    ];
}

// 把一筆句型整理成資料庫欄位
function grammarRow($item) {
    return [
        'pattern' => cleanText($item['pattern'] ?? '', 150),
        'meaning' => nullableText($item['meaning'] ?? ''),
        'connection' => nullableText($item['connection'] ?? '', 255),
        'example_jp' => nullableText($item['example_jp'] ?? ''),
        'example_tw' => nullableText($item['example_tw'] ?? ''),
        'level' => normalizeLevel($item['level'] ?? ''),
    ];
}

function requireLesson($pdo, $lessonId) {
    $stmt = $pdo->prepare("SELECT id FROM lessons WHERE id = ? AND target_lang = ?");
    $stmt->execute([$lessonId, CURRENT_LANG]);
    if (!$stmt->fetch()) respond(['success' => false, 'error' => '找不到這一課，請重新選擇課程。']);
}

// 0 代表「未指定課本」，回傳 NULL；其他值必須是同語言的課本
function requireTextbook($pdo, $textbookId) {
    if ($textbookId <= 0) return null;
    $stmt = $pdo->prepare("SELECT id FROM textbooks WHERE id = ? AND target_lang = ?");
    $stmt->execute([$textbookId, CURRENT_LANG]);
    if (!$stmt->fetch()) respond(['success' => false, 'error' => '找不到這本課本，請重新選擇。']);
    return $textbookId;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => '無效的請求方法']);
}

$action = $_POST['action'] ?? '';
$pageType = $_POST['page_type'] ?? '';
$validType = in_array($pageType, ['vocab', 'grammar'], true);

try {
    if ($action === 'create_textbook') {
        $title = cleanText($_POST['title'] ?? '', 100);
        if ($title === '') respond(['success' => false, 'error' => '請輸入課本名稱。']);
        $stmt = $pdo->prepare("INSERT INTO textbooks (target_lang, title) VALUES (?, ?)");
        $stmt->execute([CURRENT_LANG, $title]);
        respond(['success' => true, 'textbook_id' => (int)$pdo->lastInsertId()]);
    }

    if ($action === 'rename_textbook' || $action === 'rename_lesson') {
        $title = cleanText($_POST['title'] ?? '', 100);
        if ($title === '') respond(['success' => false, 'error' => '名稱不能空白。']);
        if ($action === 'rename_textbook') {
            $textbookId = requireTextbook($pdo, (int)($_POST['textbook_id'] ?? 0));
            if ($textbookId === null) respond(['success' => false, 'error' => '「未指定課本」不能改名。']);
            $pdo->prepare("UPDATE textbooks SET title = ? WHERE id = ?")->execute([$title, $textbookId]);
        } else {
            $lessonId = (int)($_POST['lesson_id'] ?? 0);
            requireLesson($pdo, $lessonId);
            $pdo->prepare("UPDATE lessons SET title = ? WHERE id = ?")->execute([$title, $lessonId]);
        }
        respond(['success' => true]);
    }

    if ($action === 'create_lesson' || $action === 'move_lesson') {
        $textbookId = requireTextbook($pdo, (int)($_POST['textbook_id'] ?? 0));
        if ($action === 'create_lesson') {
            $title = cleanText($_POST['title'] ?? '', 100);
            if ($title === '') respond(['success' => false, 'error' => '請輸入課程名稱。']);
            $stmt = $pdo->prepare("INSERT INTO lessons (target_lang, textbook_id, title, description) VALUES (?, ?, ?, '從課本資料庫建立')");
            $stmt->execute([CURRENT_LANG, $textbookId, $title]);
            respond(['success' => true, 'lesson_id' => (int)$pdo->lastInsertId()]);
        }
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        requireLesson($pdo, $lessonId);
        $pdo->prepare("UPDATE lessons SET textbook_id = ? WHERE id = ?")->execute([$textbookId, $lessonId]);
        respond(['success' => true]);
    }

    if ($action === 'delete_textbook') {
        $textbookId = requireTextbook($pdo, (int)($_POST['textbook_id'] ?? 0));
        if ($textbookId === null) respond(['success' => false, 'error' => '「未指定課本」不能刪除。']);
        $pdo->beginTransaction();
        $st = $pdo->prepare("UPDATE lessons SET textbook_id = NULL WHERE textbook_id = ?");
        $st->execute([$textbookId]);
        $n = $st->rowCount();
        $pdo->prepare("DELETE FROM textbooks WHERE id = ?")->execute([$textbookId]);
        $pdo->commit();
        respond(['success' => true, 'lessons' => $n]);
    }

    if ($action === 'delete_lesson') {
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        requireLesson($pdo, $lessonId);
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM sentences WHERE lesson_id = ?");
        $cnt->execute([$lessonId]);
        $sentenceCount = (int)$cnt->fetchColumn();

        $pdo->beginTransaction();
        $moved = 0;
        if ($sentenceCount > 0) {
            // 句子不刪，搬到沒有課本的「未分類」課程（沒有就建立）
            $find = $pdo->prepare("SELECT id FROM lessons WHERE textbook_id IS NULL AND title = '未分類' AND target_lang = ? LIMIT 1");
            $find->execute([CURRENT_LANG]);
            $holdId = (int)$find->fetchColumn();
            if ($holdId === $lessonId) {
                $pdo->rollBack();
                respond(['success' => false, 'error' => '「未分類」裡還有句子，請先把句子搬到別的課再刪除。']);
            }
            if (!$holdId) {
                $pdo->prepare("INSERT INTO lessons (target_lang, textbook_id, title, description) VALUES (?, NULL, '未分類', '刪除課程時留下的句子')")->execute([CURRENT_LANG]);
                $holdId = (int)$pdo->lastInsertId();
            }
            $max = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM sentences WHERE lesson_id = ?");
            $max->execute([$holdId]);
            $offset = (int)$max->fetchColumn();
            $mv = $pdo->prepare("UPDATE sentences SET lesson_id = ?, sort_order = sort_order + ? WHERE lesson_id = ?");
            $mv->execute([$holdId, $offset, $lessonId]);
            $moved = $mv->rowCount();
        }
        // 課本照片檔一起清掉（資料表的單字、句型、照片紀錄靠 ON DELETE CASCADE）
        $pages = $pdo->prepare("SELECT file_path FROM lesson_pages WHERE lesson_id = ?");
        $pages->execute([$lessonId]);
        $files = $pages->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare("DELETE FROM lessons WHERE id = ?")->execute([$lessonId]);
        $pdo->commit();
        foreach ($files as $path) {
            $full = __DIR__ . '/' . $path;
            if (strpos($path, 'textbook_pages/') === 0 && is_file($full)) @unlink($full);
        }
        @rmdir(__DIR__ . "/textbook_pages/{$lessonId}");
        respond(['success' => true, 'moved' => $moved]);
    }

    if ($action === 'extract') {
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        if (!$validType) respond(['success' => false, 'error' => '請選擇照片類型。']);
        requireLesson($pdo, $lessonId);

        $list = json_decode($_POST['images'] ?? '', true);
        if (!is_array($list) || count($list) === 0) respond(['success' => false, 'error' => '請至少選擇一張照片。']);
        if (count($list) > 6) respond(['success' => false, 'error' => '一次最多 6 張，請分批處理。']);

        $images = [];
        foreach ($list as $dataUrl) {
            if (!is_string($dataUrl) || !preg_match('/^data:(image\/(jpeg|png|webp|gif|heic|heif));base64,(.+)$/s', $dataUrl, $m)) {
                respond(['success' => false, 'error' => '圖片格式無法辨識，請重新選擇圖片。']);
            }
            $images[] = ['mime' => $m[1], 'ext' => ($m[2] === 'jpeg' ? 'jpg' : $m[2]), 'data' => $m[3]];
        }

        // 先把原始照片留存下來，AI 整理失敗也不會遺失
        $dir = __DIR__ . "/textbook_pages/{$lessonId}";
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $insPage = $pdo->prepare("INSERT INTO lesson_pages (lesson_id, page_type, file_path) VALUES (?, ?, ?)");
        foreach ($images as $img) {
            $name = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $img['ext'];
            $relPath = "textbook_pages/{$lessonId}/{$name}";
            if (file_put_contents(__DIR__ . '/' . $relPath, base64_decode($img['data'])) !== false) {
                $insPage->execute([$lessonId, $pageType, $relPath]);
            }
        }

        $aiService = new AiService($config);
        $result = $aiService->extractTextbookLibrary($images, $pageType);

        $seen = [];
        if ($pageType === 'vocab') {
            $existing = $pdo->prepare("SELECT word FROM lesson_vocab WHERE lesson_id = ?");
            $existing->execute([$lessonId]);
            $have = array_flip($existing->fetchAll(PDO::FETCH_COLUMN));
            $items = [];
            foreach ((array)($result['vocab'] ?? []) as $item) {
                if (!is_array($item)) continue;
                $row = vocabRow($item);
                if ($row['word'] === '' || isset($seen[$row['word']])) continue;
                $seen[$row['word']] = true;
                $row['exists'] = isset($have[$row['word']]);
                $items[] = $row;
            }
        } else {
            $existing = $pdo->prepare("SELECT pattern FROM lesson_grammar WHERE lesson_id = ?");
            $existing->execute([$lessonId]);
            $have = array_flip($existing->fetchAll(PDO::FETCH_COLUMN));
            $items = [];
            foreach ((array)($result['grammar'] ?? []) as $item) {
                if (!is_array($item)) continue;
                $row = grammarRow($item);
                if ($row['pattern'] === '' || isset($seen[$row['pattern']])) continue;
                $seen[$row['pattern']] = true;
                $row['exists'] = isset($have[$row['pattern']]);
                $items[] = $row;
            }
        }
        respond(['success' => true, 'page_type' => $pageType, 'items' => $items]);
    }

    if ($action === 'save') {
        $lessonId = (int)($_POST['lesson_id'] ?? 0);
        if (!$validType) respond(['success' => false, 'error' => '資料類型錯誤。']);
        requireLesson($pdo, $lessonId);
        $items = json_decode($_POST['items'] ?? '', true);
        if (!is_array($items) || count($items) === 0) respond(['success' => false, 'error' => '沒有勾選任何項目。']);

        $table = $pageType === 'vocab' ? 'lesson_vocab' : 'lesson_grammar';
        $maxStmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM {$table} WHERE lesson_id = ?");
        $maxStmt->execute([$lessonId]);
        $sort = (int)$maxStmt->fetchColumn();

        // 已存在的單字/句型只更新內容，保留原本的排序與筆記；級數沒標的話保留原本的
        $withLevel = hasLevelColumn($pdo, $table);
        if ($pageType === 'vocab') {
            $stmt = $pdo->prepare($withLevel ? "
                INSERT INTO lesson_vocab (lesson_id, word, reading, meaning, part_of_speech, verb_group, dict_form, level, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE reading = VALUES(reading), meaning = VALUES(meaning),
                    part_of_speech = VALUES(part_of_speech), verb_group = VALUES(verb_group), dict_form = VALUES(dict_form),
                    level = COALESCE(VALUES(level), level)
            " : "
                INSERT INTO lesson_vocab (lesson_id, word, reading, meaning, part_of_speech, verb_group, dict_form, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE reading = VALUES(reading), meaning = VALUES(meaning),
                    part_of_speech = VALUES(part_of_speech), verb_group = VALUES(verb_group), dict_form = VALUES(dict_form)
            ");
        } else {
            $stmt = $pdo->prepare($withLevel ? "
                INSERT INTO lesson_grammar (lesson_id, pattern, meaning, connection, example_jp, example_tw, level, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE meaning = VALUES(meaning), connection = VALUES(connection),
                    example_jp = VALUES(example_jp), example_tw = VALUES(example_tw), level = COALESCE(VALUES(level), level)
            " : "
                INSERT INTO lesson_grammar (lesson_id, pattern, meaning, connection, example_jp, example_tw, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE meaning = VALUES(meaning), connection = VALUES(connection),
                    example_jp = VALUES(example_jp), example_tw = VALUES(example_tw)
            ");
        }

        $saved = 0;
        $pdo->beginTransaction();
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if ($pageType === 'vocab') {
                $r = vocabRow($item);
                if ($r['word'] === '') continue;
                $vals = [$lessonId, $r['word'], $r['reading'], $r['meaning'], $r['part_of_speech'], $r['verb_group'], $r['dict_form']];
                if ($withLevel) $vals[] = $r['level'];
                $vals[] = ++$sort;
                $stmt->execute($vals);
            } else {
                $r = grammarRow($item);
                if ($r['pattern'] === '') continue;
                $vals = [$lessonId, $r['pattern'], $r['meaning'], $r['connection'], $r['example_jp'], $r['example_tw']];
                if ($withLevel) $vals[] = $r['level'];
                $vals[] = ++$sort;
                $stmt->execute($vals);
            }
            $saved++;
        }
        $pdo->commit();
        respond(['success' => true, 'saved' => $saved]);
    }

    if ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$validType || $id <= 0) respond(['success' => false, 'error' => '參數傳遞錯誤']);
        if ($pageType === 'vocab') {
            $r = vocabRow($_POST);
            if ($r['word'] === '') respond(['success' => false, 'error' => '單字不能空白。']);
            $stmt = $pdo->prepare("UPDATE lesson_vocab SET word = ?, reading = ?, meaning = ?, part_of_speech = ?, verb_group = ?, dict_form = ? WHERE id = ?");
            $stmt->execute([$r['word'], $r['reading'], $r['meaning'], $r['part_of_speech'], $r['verb_group'], $r['dict_form'], $id]);
            // 編輯畫面有級數欄位時才改級數（沒傳 level 的舊畫面不動它）
            if (isset($_POST['level']) && hasLevelColumn($pdo, 'lesson_vocab')) {
                $pdo->prepare("UPDATE lesson_vocab SET level = ? WHERE id = ?")->execute([$r['level'], $id]);
            }
        } else {
            $r = grammarRow($_POST);
            if ($r['pattern'] === '') respond(['success' => false, 'error' => '句型不能空白。']);
            $stmt = $pdo->prepare("UPDATE lesson_grammar SET pattern = ?, meaning = ?, connection = ?, example_jp = ?, example_tw = ?, note = ? WHERE id = ?");
            $stmt->execute([$r['pattern'], $r['meaning'], $r['connection'], $r['example_jp'], $r['example_tw'], nullableText($_POST['note'] ?? ''), $id]);
            if (isset($_POST['level']) && hasLevelColumn($pdo, 'lesson_grammar')) {
                $pdo->prepare("UPDATE lesson_grammar SET level = ? WHERE id = ?")->execute([$r['level'], $id]);
            }
        }
        respond(['success' => true]);
    }

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$validType || $id <= 0) respond(['success' => false, 'error' => '參數傳遞錯誤']);
        $table = $pageType === 'vocab' ? 'lesson_vocab' : 'lesson_grammar';
        $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        respond(['success' => true]);
    }

    if ($action === 'delete_page') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT file_path FROM lesson_pages WHERE id = ?");
        $stmt->execute([$id]);
        $path = $stmt->fetchColumn();
        if ($path === false) respond(['success' => false, 'error' => '找不到這張照片。']);
        $pdo->prepare("DELETE FROM lesson_pages WHERE id = ?")->execute([$id]);
        $full = __DIR__ . '/' . $path;
        if (strpos($path, 'textbook_pages/') === 0 && is_file($full)) unlink($full);
        respond(['success' => true]);
    }

    respond(['success' => false, 'error' => '未知的操作']);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($e instanceof PDOException && strpos($e->getMessage(), '1062') !== false) {
        respond(['success' => false, 'error' => '這一課已經有相同的單字或句型了。']);
    }
    respond(['success' => false, 'error' => $e->getMessage()]);
}
