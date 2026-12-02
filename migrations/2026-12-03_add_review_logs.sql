-- =====================================================================
-- 2026-12-03：新增「作答紀錄」(review_logs)
-- =====================================================================
-- 用途：每次在智能複習按下評分，就記一筆紀錄（分數、卡在哪、不熟的單字）。
--       user_progress 只存每句的「最新狀態」，舊的會被覆蓋；
--       這張表把每一次作答都留下來，之後的弱點分析就靠它。
--
-- 只新增一張表，不改動任何既有資料表或資料，可放心執行。
-- 還沒執行這個檔之前，評分照常可以用，只是不會留下紀錄。
-- 句子被刪除時，該句的作答紀錄會跟著自動刪除。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `review_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `review_mode` enum('listening','speaking','output','fsi') COLLATE utf8mb4_unicode_ci NOT NULL,
  `score` tinyint NOT NULL COMMENT '1=困難 2=勉強 3=流利 4=太簡單',
  `reasons` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '卡在哪，逗號分隔：vocab=單字不熟, listening=聽不懂, shadowing=跟讀卡卡, recall=想不出來, grammar=文法/變化不會',
  `weak_words` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '不熟的單字，用「、」分隔',
  `is_relearn` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = 同一輪答錯後的重考',
  `interval_days` int DEFAULT NULL COMMENT '評分後的新間隔天數',
  `ease_factor` float DEFAULT NULL COMMENT '評分後的難度係數',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_time` (`user_id`, `created_at`),
  KEY `sentence_id` (`sentence_id`),
  CONSTRAINT `review_logs_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
