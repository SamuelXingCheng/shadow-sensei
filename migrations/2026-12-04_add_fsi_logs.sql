-- FSI 連續變換：每一個提示的作答紀錄（變換種類、說出來花幾秒、評分），弱點分析用
CREATE TABLE IF NOT EXISTS `fsi_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `sentence_id` int DEFAULT NULL COMMENT '母句 (sentences.id)',
  `session_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同一輪練習',
  `step` tinyint NOT NULL DEFAULT 0 COMMENT '這個母句的第幾個提示（0 起算）',
  `cue_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '變換種類，例如 past、negative、potential、substitute、pattern',
  `grammar_id` int DEFAULT NULL COMMENT 'cue_type=pattern 時套用的課本句型 (lesson_grammar.id)',
  `cue` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '提示文字',
  `prompt_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '變換前的句子',
  `answer_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '正解',
  `seconds` decimal(5,1) DEFAULT NULL COMMENT '看到提示到看答案花了幾秒',
  `score` tinyint NOT NULL COMMENT '1=說錯 2=卡住 3=順',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_type` (`user_id`, `target_lang`, `cue_type`),
  KEY `sentence_id` (`sentence_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FSI 連續變換：學生按「還沒學過」的變換或課本句型，之後出題先不出
CREATE TABLE IF NOT EXISTS `fsi_skips` (
  `user_id` int NOT NULL,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `kind` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'type=變換種類, grammar=課本句型',
  `skip_key` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '變換代號或 lesson_grammar.id',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `target_lang`, `kind`, `skip_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
