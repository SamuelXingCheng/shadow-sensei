-- =====================================================================
-- 2026-12-03：新增「主題特訓」作答紀錄 (drill_logs)
-- =====================================================================
-- 用途：動詞變化等主題特訓，每答一題記一筆（哪一題、對錯、花幾毫秒）。
--       用來讓答錯的題目更常出現，之後也會用在弱點分析。
--
-- 只新增一張表，不改動任何既有資料表或資料，可放心執行。
-- 還沒執行這個檔之前，特訓照常可以練，只是不會留下紀錄。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `drill_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `topic` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '主題：verb=動詞變化, adj=形容詞變化, number=數字與量詞, date=日期與時間, family=家族稱謂, reltime=時間詞, period=期間與頻率, kosoado=こそあど與位置詞',
  `item_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題目代號，例如 verb:12:te = 課本資料庫第 12 個單字的て形',
  `prompt` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '題目，例如 書きます → て形',
  `answer` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '正確答案',
  `user_answer` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '使用者選的答案',
  `is_correct` tinyint(1) NOT NULL,
  `response_ms` int DEFAULT NULL COMMENT '作答花了幾毫秒',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_topic_time` (`user_id`, `topic`, `created_at`),
  KEY `item_key` (`item_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
