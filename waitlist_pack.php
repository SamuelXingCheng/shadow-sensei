<?php
// waitlist_pack.php
// 把待歸檔清單的項目打包進課程（寫入 sentences、標記用到的課本單字、標成已歸檔）。
// 呼叫端負責交易（beginTransaction / commit）。需要 library_check_lib.php。回傳打包了幾個項目。

function packWaitlistItems(PDO $pdo, array $selectedIds, int $lessonId): int {
    $packed = 0;
    // 目標課程的課本單字，用來把 AI 標的單字對應到課本單字（還沒建標記表就略過）
    $lessonVocab = [];
    $tagStmt = null;
    try {
        $lv = $pdo->prepare("SELECT * FROM lesson_vocab WHERE lesson_id = ?");
        $lv->execute([$lessonId]);
        $lessonVocab = $lv->fetchAll();
        $tagStmt = $pdo->prepare("INSERT IGNORE INTO sentence_vocab_tags (sentence_id, word, lesson_vocab_id, source) VALUES (?, ?, ?, 'generate')");
        $pdo->query("SELECT 1 FROM sentence_vocab_tags LIMIT 1");
    } catch (PDOException $e) {
        $tagStmt = null;
    }
    $tagSentence = function ($sentenceId, array $words) use ($tagStmt, $lessonVocab) {
        if (!$tagStmt) return;
        foreach ($words as $w) {
            $w = mb_substr(trim((string)$w), 0, 100);
            if ($w === '') continue;
            $tagStmt->execute([$sentenceId, $w, lcResolveVocabId($w, $lessonVocab)]);
        }
    };

    $sortQuery = $pdo->prepare("SELECT MAX(sort_order) FROM sentences WHERE lesson_id = ?");
    $sortQuery->execute([$lessonId]);
    $currentMaxSort = (int)$sortQuery->fetchColumn();

    foreach ($selectedIds as $wid) {
        $stmt = $pdo->prepare("SELECT * FROM waitlist WHERE id = ? AND status = 0 AND target_lang = ?");
        $stmt->execute([$wid, CURRENT_LANG]);
        $waitlistItem = $stmt->fetch();

        if (!$waitlistItem) continue;

        $aiExplanation = "【公式】" . $waitlistItem['pattern_formula'] . "\n" . $waitlistItem['grammar_point'];
        $insertStmt = $pdo->prepare("INSERT INTO sentences (lesson_id, target_lang, jp_plain, jp_html, tw_translation, ai_explanation, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)");

        // 核心防護：判斷是否為「單字壓縮特訓」
        $isVocabCompression = (strpos($waitlistItem['original_input'], '單字壓縮特訓') !== false);

        // 若為一般句型，才將主句寫入資料庫
        if (!$isVocabCompression) {
            $currentMaxSort += 10;
            $insertStmt->execute([
                $lessonId, CURRENT_LANG, $waitlistItem['translated_jp_plain'], $waitlistItem['translated_jp_html'],
                $waitlistItem['translated_tw'], $aiExplanation, $currentMaxSort
            ]);
        }

        // 處理衍生練習句
        $practiceSentences = json_decode($waitlistItem['practice_sentences'], true);
        if (is_array($practiceSentences)) {
            $batchIds = [];
            $batchWords = [];
            foreach ($practiceSentences as $ps) {
                $currentMaxSort += 10;
                $insertStmt->execute([
                    $lessonId, CURRENT_LANG, $ps['jp_plain'], $ps['jp_html'],
                    $ps['tw'], $aiExplanation, $currentMaxSort
                ]);
                $newId = (int)$pdo->lastInsertId();
                if (!empty($ps['words'])) {
                    $tagSentence($newId, (array)$ps['words']); // AI 標的這一句用到的單字
                } elseif (!empty($ps['batch_words'])) {
                    $batchIds[$newId] = ['text' => (string)$ps['jp_plain'], 'kana' => lcKanaText($ps['jp_html'] ?? '', $ps['jp_plain'])];
                    $batchWords = (array)$ps['batch_words'];
                }
            }
            // 舊格式只有整組的已用單字：文字找得到的標在那一句，找不到的標在整組每一句
            foreach ($batchWords as $w) {
                $vid = lcResolveVocabId($w, $lessonVocab);
                $row = null;
                foreach ($lessonVocab as $lvRow) if ((int)$lvRow['id'] === $vid) $row = $lvRow;
                $hit = [];
                if ($row) {
                    $row['keys'] = lcVocabKeys($row); $row['rkeys'] = lcReadingKeys($row);
                    foreach ($batchIds as $sid => $st) if (lcHasVocab($st, $row)) $hit[] = $sid;
                }
                foreach ($hit ?: array_keys($batchIds) as $sid) $tagSentence($sid, [$w]);
            }
        }

        $updateWaitlist = $pdo->prepare("UPDATE waitlist SET status = 1 WHERE id = ?");
        $updateWaitlist->execute([$wid]);
        $packed++;
    }
    return $packed;
}
