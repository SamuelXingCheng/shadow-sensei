<?php
require_once 'db.php';
require_once 'AiService.php';
$config = require 'config.php';
$aiService = new AiService($config);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_POST['action'] === 'parse_article') {
        try {
            $base64 = explode(',', $_POST['image_base64'])[1] ?? $_POST['image_base64'];
            
            // 撈取專屬發音記憶字典
            $dict = $pdo->query("SELECT kanji, correct_reading FROM custom_pronunciations WHERE target_lang = '".CURRENT_LANG."'")->fetchAll(PDO::FETCH_KEY_PAIR);
            
            // 呼叫我們剛剛在 AiService 擴充的函數
            $sentences = $aiService->extractAndParseArticleImage($base64, $_POST['mime_type'], $dict);
            
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO articles (target_lang, title) VALUES (?, ?)");
            $stmt->execute([CURRENT_LANG, $_POST['title']]);
            $articleId = $pdo->lastInsertId();
            
            $stmtSent = $pdo->prepare("INSERT INTO article_sentences (article_id, jp_html, jp_plain, tw_translation, sort_order) VALUES (?, ?, ?, ?, ?)");
            foreach ($sentences as $idx => $s) {
                $stmtSent->execute([$articleId, $s['jp_html'], $s['jp_plain'], $s['tw'], $idx]);
            }
            $pdo->commit();
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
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