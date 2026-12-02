-- =====================================================================
-- 2026-12-03：新增「句子用到哪些課本單字」標記 (sentence_vocab_tags)
-- =====================================================================
-- 用途：句庫健檢判斷某個課本單字有沒有句子。
--       來源有兩種：
--         generate = 用內容解析台產生句子時，AI 標的「這句用到哪些單字」，打包歸檔時寫入
--         ai_check = 在句庫健檢按「請 AI 檢查這一課」時，AI 逐句判斷後寫入
--       有標記時以標記為準，比文字比對準（動詞變化、漢字／假名都認得）。
--
-- 只新增一張表，不改動任何既有資料表或資料，可放心執行。
-- 句子刪除時，它的標記會自動一起刪除。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `sentence_vocab_tags` (
  `id` int NOT NULL AUTO_INCREMENT,
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'AI 標的單字（照課本單字表寫法）',
  `lesson_vocab_id` int DEFAULT NULL COMMENT '對應到的課本單字 (lesson_vocab.id)，對不到時為 NULL',
  `source` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'generate' COMMENT 'generate=產生句子時標的, ai_check=句庫健檢 AI 檢查',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sentence_word` (`sentence_id`, `word`),
  KEY `lesson_vocab_id` (`lesson_vocab_id`),
  CONSTRAINT `sentence_vocab_tags_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
