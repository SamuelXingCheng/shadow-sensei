-- =====================================================================
-- 2026-12-07：刷單字模式（智能複習的「單字」）
-- =====================================================================
-- vocab_cards：每人每個單字一張卡（課本單字、複習時標不熟的字、聽解點的不懂單字、一段話想講但不會的字），
--              自己的 SRS 排程和例句（句庫找得到就用句庫，找不到刷的時候讓 AI 生成）。
-- vocab_logs：每次評分一筆，用來看哪些字一直不熟。
-- study_logs.study_mode 加 vocab，學習時數圖單獨算「單字」。
-- 還沒執行之前，單字頁會提示先執行這個檔案。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `vocab_cards` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=信呈, 2=倚恩)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '單字（照課本或原文的寫法）',
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '假名讀音',
  `meaning` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '中文意思',
  `source` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'lesson' COMMENT 'lesson=課本單字, marked=複習時標不熟, listening=聽解不懂, speech=一段話想講但不會',
  `lesson_vocab_id` int DEFAULT NULL COMMENT '對應的課本單字 (lesson_vocab.id)',
  `weak_count` int NOT NULL DEFAULT '0' COMMENT '在其他練習被標成不熟的次數',
  `ex_html` text COLLATE utf8mb4_unicode_ci COMMENT '例句（日文標假名）',
  `ex_plain` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '例句純文字',
  `ex_tw` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '例句中文',
  `ex_source` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'library=句庫, context=原本出現的句子, ai=刷單字時生成',
  `ease_factor` float NOT NULL DEFAULT '2.5',
  `interval_days` int NOT NULL DEFAULT '0',
  `repetitions` int NOT NULL DEFAULT '0',
  `lapses` int NOT NULL DEFAULT '0' COMMENT '按「困難」的次數',
  `next_review_time` datetime DEFAULT NULL COMMENT 'NULL = 還沒練過的新單字',
  `introduced_at` datetime DEFAULT NULL COMMENT '第一次練的時間（算每天新單字上限）',
  `last_reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_lang_word` (`user_id`, `target_lang`, `word`),
  KEY `due` (`user_id`, `target_lang`, `next_review_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vocab_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `card_id` int NOT NULL COMMENT '關聯至 vocab_cards',
  `score` tinyint NOT NULL COMMENT '1 困難 2 勉強 3 流利 4 太簡單',
  `stage` tinyint NOT NULL DEFAULT '0' COMMENT '評分時翻到哪：0 只看單字 1 看了例句 2 看了中文',
  `is_relearn` tinyint(1) NOT NULL DEFAULT '0' COMMENT '同一輪重考',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_card` (`user_id`, `card_id`),
  CONSTRAINT `vocab_logs_ibfk_1` FOREIGN KEY (`card_id`) REFERENCES `vocab_cards` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `study_logs`
  MODIFY `study_mode` enum('listening','speaking','output','fsi','drill','class','speech','vocab') NOT NULL DEFAULT 'listening';
