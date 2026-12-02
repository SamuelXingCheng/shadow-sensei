<?php
require_once 'db.php';
require_once 'AiService.php';
$config = require 'config.php';
$aiService = new AiService($config);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_POST['action'] === 'parse_article') {
        set_time_limit(150); 
        try {
            $textContent = $_POST['text_content'] ?? '';
            $articleId = $_POST['article_id'] ?? 'new';
            $title = trim($_POST['title'] ?? '');
            
            if (empty($textContent)) throw new Exception("未接收到文字內容");

            // 1. 撈取專屬發音記憶字典
            $dict = $pdo->query("SELECT kanji, correct_reading FROM custom_pronunciations WHERE target_lang = '".CURRENT_LANG."'")->fetchAll(PDO::FETCH_KEY_PAIR);
            
            // 💡 關鍵修復 1：解除 PHP Session 鎖定！
            // 讓耗時的 AI 運算不會卡住伺服器，允許使用者開啟其他分頁或重新整理
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            
            // 2. 呼叫【純文字】解析引擎
            $sentences = $aiService->extractAndParseArticleText($textContent, $dict);
            
            // 💡 關鍵修復 2：嚴格確保 AI 回傳的是陣列，防止 foreach 報錯導致伺服器 500 當機
            if (!is_array($sentences) || empty($sentences)) {
                throw new Exception("AI 回傳了無法辨識的格式，請檢查文字是否過長或包含特殊符號。");
            }
            
            $pdo->beginTransaction();
            
            if ($articleId === 'new') {
                if (empty($title)) throw new Exception("請提供新書籍的標題");
                $stmt = $pdo->prepare("INSERT INTO articles (target_lang, title) VALUES (?, ?)");
                $stmt->execute([CURRENT_LANG, $title]);
                $articleId = $pdo->lastInsertId();
                $currentMaxSort = 0;
            } else {
                $articleId = (int)$articleId;
                $stmtSort = $pdo->prepare("SELECT MAX(sort_order) FROM article_sentences WHERE article_id = ?");
                $stmtSort->execute([$articleId]);
                $currentMaxSort = (int)$stmtSort->fetchColumn();
            }
            
            // 只在「同一本書」裡去重，避免別本書（或另一種語言）有相同句子時被誤判略過
            $stmtCheck = $pdo->prepare("SELECT id FROM article_sentences WHERE article_id = ? AND jp_plain = ? LIMIT 1");
            $skippedCount = 0;
            $insertedCount = 0;

            $stmtSent = $pdo->prepare("INSERT INTO article_sentences (article_id, jp_html, jp_plain, tw_translation, sort_order) VALUES (?, ?, ?, ?, ?)");
            
            foreach ($sentences as $s) {
                // 執行去重檢查
                $stmtCheck->execute([$articleId, trim($s['jp_plain'] ?? '')]);
                if ($stmtCheck->fetchColumn()) {
                    // 如果這本書已經有這段經文/句子，直接跳過不寫入資料庫
                    $skippedCount++;
                    continue; 
                }
                
                $currentMaxSort++;
                $stmtSent->execute([$articleId, $s['jp_html'], $s['jp_plain'], $s['tw'], $currentMaxSort]);
                $insertedCount++;
            }
            
            $pdo->commit();
            echo json_encode(['success' => true, 'inserted' => $insertedCount, 'skipped' => $skippedCount]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            echo json_encode(['error' => $e->getMessage()]);
        }
    }
    elseif ($_POST['action'] === 'update_ruby') {
        try {
            $pdo->beginTransaction();
            $stmtUpdate = $pdo->prepare("UPDATE article_sentences SET jp_html = ? WHERE id = ?");
            $stmtUpdate->execute([$_POST['updated_html'], $_POST['sentence_id']]);
            
            $stmtDict = $pdo->prepare("INSERT INTO custom_pronunciations (target_lang, kanji, correct_reading) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE correct_reading = VALUES(correct_reading)");
            $stmtDict->execute([CURRENT_LANG, $_POST['kanji'], $_POST['correct_reading']]);
            $pdo->commit();
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
    } elseif ($_POST['action'] === 'archive_article') {
        try {
            $articleId = (int)$_POST['article_id'];
            $stmtUpdate = $pdo->prepare("UPDATE articles SET is_archived = 1 WHERE id = ?");
            $stmtUpdate->execute([$articleId]);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
    } elseif ($_POST['action'] === 'analyze') {
        try {
            $sentenceId = (int)$_POST['sentence_id'];
            $sentenceText = $_POST['sentence'];

            // 1. 檢查快取
            $stmtCheck = $pdo->prepare("SELECT ai_explanation FROM article_sentences WHERE id = ?");
            $stmtCheck->execute([$sentenceId]);
            $row = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['ai_explanation'])) {
                $cachedData = json_decode($row['ai_explanation'], true);
                
                // 檢查是否為最新版的「行內標註」結構
                if (is_array($cachedData) && isset($cachedData['annotated_jp_html'])) {
                    echo json_encode($cachedData, JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            // 2. 呼叫 AI 重新生成新版解析
            $result = $aiService->generateArticleSentenceAnalysis($sentenceText);
            
            if (!is_array($result) || !isset($result['annotated_jp_html'])) {
                throw new Exception("AI 回傳格式錯誤：" . json_encode($result, JSON_UNESCAPED_UNICODE));
            }
            
            // 3. 覆蓋存入資料庫
            $savedJson = json_encode($result, JSON_UNESCAPED_UNICODE);
            $stmtUpdate = $pdo->prepare("UPDATE article_sentences SET ai_explanation = ? WHERE id = ?");
            $stmtUpdate->execute([$savedJson, $sentenceId]);

            echo $savedJson;
        } catch (Exception $e) {
            echo json_encode(['error' => $e->getMessage()]);
        }
    }
}