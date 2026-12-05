-- 一段話口說：給題目講 1–2 分鐘，錄音直接給 AI 依 CEFR 評分（不先轉文字）
CREATE TABLE IF NOT EXISTS `speech_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en',
  `task_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題型：explain/argue/compare/situation/own',
  `topic` json NOT NULL COMMENT '題目：{title, prompt, points[], prompt_tw}',
  `duration_sec` smallint NOT NULL DEFAULT 0 COMMENT '錄音長度（秒）',
  `overall` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '整體 CEFR 等級 A1–C2',
  `result` json DEFAULT NULL COMMENT 'AI 評分：逐字稿、各項等級、修正、範例說法',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_lang` (`user_id`, `target_lang`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
