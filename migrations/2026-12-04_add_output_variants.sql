-- 輸出模式：AI 依原句的句型和單字換情境出新的中文題（看過的不再出），並記錄說出來花幾秒
CREATE TABLE IF NOT EXISTS `output_variants` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '給誰練的 (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '原句 (sentences.id)',
  `tw` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題目：中文',
  `jp_html` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '正解（日文標假名）',
  `jp_plain` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '正解純文字',
  `focus` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '這題保留的句型／單字',
  `seen_at` timestamp NULL DEFAULT NULL COMMENT '看過答案的時間，看過的不再出',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_sentence` (`user_id`, `sentence_id`, `seen_at`),
  CONSTRAINT `output_variants_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 作答紀錄加上秒數與用了哪一題換說法
ALTER TABLE `review_logs`
  ADD COLUMN `seconds` decimal(5,1) DEFAULT NULL COMMENT '輸出模式：看到中文到看答案花了幾秒' AFTER `ease_factor`,
  ADD COLUMN `variant_id` int DEFAULT NULL COMMENT '輸出模式：用的換說法題目 (output_variants.id)，原句為 NULL' AFTER `seconds`;
