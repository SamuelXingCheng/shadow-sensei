-- 聽解：作答後自評聽懂多少（只抓到關鍵句答對的題目不算進聽力程度）、實際聽音檔的秒數
ALTER TABLE `listening_logs`
  ADD COLUMN `comprehension` tinyint DEFAULT NULL COMMENT '聽懂多少：3=幾乎都懂, 2=大概懂, 1=只抓到關鍵句；舊紀錄為 NULL' AFTER `plays`,
  ADD COLUMN `audio_sec` smallint NOT NULL DEFAULT 0 COMMENT '這一題實際播放音檔的秒數（作答前後的重聽都算）' AFTER `comprehension`;

-- 聽解看解答時點選的不懂單字（之後在弱點分析補例句練）
CREATE TABLE IF NOT EXISTS `listening_words` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '點選的單字',
  `context` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '出現的那一句原文',
  `context_tw` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '那一句的中文',
  `item_id` int DEFAULT NULL COMMENT '關聯至 listening_items',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_word` (`user_id`, `target_lang`, `word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
