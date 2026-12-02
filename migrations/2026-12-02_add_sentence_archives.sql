-- =====================================================================
-- 2026-12-02：新增「句子封存」功能（分模式封存）
-- =====================================================================
-- 用途：把太簡單的句子封存，封存後不再出現在該模式的練習中。
--       封存是「分模式」的：在聽力封存，口說、輸出還是會出現。
--       可在「句子管理」用「封存狀態」篩選查看，並逐一取消封存。
--
-- 封存也是「每個使用者各自」的：老公封存的句子，老婆那邊仍會出現。
-- 只新增一張表，不改動任何既有資料表或資料，可放心執行。
-- 句子被刪除時，封存紀錄會跟著自動刪除（ON DELETE CASCADE）。
--
-- 註：若之前已經執行過舊版（沒有 review_mode 欄位）的這個檔案，
--     下面的 DROP 會把那張舊的空表換掉。新程式上線前不會有任何封存資料，
--     所以不會遺失東西。
-- =====================================================================

DROP TABLE IF EXISTS `sentence_archives`;

CREATE TABLE `sentence_archives` (
  `user_id` int NOT NULL COMMENT '封存者 ID (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `review_mode` enum('listening','speaking','output','fsi') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '在哪個模式封存',
  `archived_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '封存時間',
  PRIMARY KEY (`user_id`, `sentence_id`, `review_mode`),
  KEY `sentence_id` (`sentence_id`),
  CONSTRAINT `sentence_archives_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
