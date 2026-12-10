-- =====================================================================
-- 2026-12-10：錄音／文件（materials.php）
-- =====================================================================
-- 匯入開會或特定場合的錄音、文件，AI 轉成逐字稿後擷取：
--   - 專業單字 → material_words，刷單字（vocab.php）會把它們併進單字卡，來源「錄音／文件」
--   - 句型 → material_patterns（每人每語言每個句型一筆），出現的句子記在 material_pattern_hits
--       lesson_grammar_id 有值 = 課本學過的句型；NULL = 沒學過，只放待學清單，不進任何刷題
--       status = 'study' 是自己按了「開始學」，例句才會加進句庫進複習
-- 還沒執行之前，錄音／文件頁會提示先執行這個檔案。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `materials` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=信呈, 2=倚恩)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `title` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '名稱，例如：研究室會議 12/10',
  `kind` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'audio' COMMENT 'audio=錄音, document=PDF／Word／圖片, text=貼上的文字',
  `field` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '場合或領域，給 AI 參考（例如：資訊工程研究室的進度報告）',
  `audio_file` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '原始檔存在 material_files/ 底下的檔名',
  `file_mime` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `file_size` int DEFAULT NULL,
  `duration_sec` int DEFAULT NULL COMMENT '錄音長度（秒）',
  `gemini_file` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '上傳到 Gemini 的檔案名稱（files/...），處理完會刪掉',
  `gemini_uri` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transcript` mediumtext COLLATE utf8mb4_unicode_ci COMMENT '逐字稿 JSON：[{"t":秒數或null,"text":"..."}]',
  `summary` text COLLATE utf8mb4_unicode_ci COMMENT 'AI 摘要（繁體中文）',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'uploading' COMMENT 'uploading / transcribing / extracting / done / error',
  `progress_sec` int NOT NULL DEFAULT '0' COMMENT '錄音已經轉到第幾秒',
  `error` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_lang` (`user_id`, `target_lang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `material_words` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `material_id` int NOT NULL COMMENT '關聯至 materials',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meaning` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `context` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '錄音／文件裡的原句',
  `context_html` text COLLATE utf8mb4_unicode_ci COMMENT '原句（日文標假名）',
  `context_tw` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `material_word` (`material_id`, `word`),
  KEY `user_lang` (`user_id`, `target_lang`),
  CONSTRAINT `material_words_ibfk_1` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `material_patterns` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `pattern` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '句型公式，例如：〜ざるを得ない',
  `meaning` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `explain_text` text COLLATE utf8mb4_unicode_ci COMMENT '怎麼用、什麼場合用',
  `level` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'N5–N1／A1–C2',
  `lesson_grammar_id` int DEFAULT NULL COMMENT '對到的課本句型；NULL = 還沒學過',
  `status` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'watch' COMMENT 'watch=待學（只認得、不刷）, study=按了開始學',
  `studied_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_lang_pattern` (`user_id`, `target_lang`, `pattern`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `material_pattern_hits` (
  `id` int NOT NULL AUTO_INCREMENT,
  `pattern_id` int NOT NULL COMMENT '關聯至 material_patterns',
  `material_id` int NOT NULL COMMENT '關聯至 materials',
  `jp` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '原句',
  `jp_html` text COLLATE utf8mb4_unicode_ci,
  `tw` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `short_jp` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '照原句改的練習用短句',
  `short_html` text COLLATE utf8mb4_unicode_ci,
  `short_tw` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sentence_id` int DEFAULT NULL COMMENT '加進句庫後的 sentences.id',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `pattern` (`pattern_id`),
  KEY `material` (`material_id`),
  CONSTRAINT `material_pattern_hits_ibfk_1` FOREIGN KEY (`pattern_id`) REFERENCES `material_patterns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `material_pattern_hits_ibfk_2` FOREIGN KEY (`material_id`) REFERENCES `materials` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
