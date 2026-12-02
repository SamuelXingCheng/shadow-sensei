-- =====================================================================
-- 2026-12-02：新增「課本資料庫」
-- =====================================================================
-- 用途：每一課存一份正式的單字表與句型表（拍課本單字頁、文法頁，
--       AI 整理、使用者確認後存入），之後生成句子、句庫健檢、
--       單字卡、弱點分析都從這裡取資料。原始照片也留存。
--
-- 另外新增「課本」這一層（textbooks），課程可以歸屬到某一本課本；
-- 既有課程的 textbook_id 是 NULL，顯示為「未指定課本」，照常可以練習。
--
-- 課本資料是兩位使用者共用的（跟 lessons、sentences 一樣）。
-- 新增四張表，並在 lessons 加一個可為空的 textbook_id 欄位，
-- 不改動任何既有資料，可放心執行（請只執行一次）。
-- 課程被刪除時，該課的單字、句型、照片紀錄會跟著自動刪除。
-- （照片檔案本身存在主機的 textbook_pages/ 資料夾）
-- =====================================================================

CREATE TABLE IF NOT EXISTS `textbooks` (
  `id` int NOT NULL AUTO_INCREMENT,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '課本名稱，例如：大學的日本語 初級',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `lessons`
  ADD COLUMN `textbook_id` int DEFAULT NULL COMMENT '屬於哪本課本，NULL = 未指定課本' AFTER `target_lang`,
  ADD KEY `textbook_id` (`textbook_id`),
  ADD CONSTRAINT `lessons_textbook_fk` FOREIGN KEY (`textbook_id`) REFERENCES `textbooks` (`id`) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS `lesson_vocab` (
  `id` int NOT NULL AUTO_INCREMENT,
  `lesson_id` int NOT NULL COMMENT '關聯至 lessons 表',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '課本上的寫法',
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '假名讀音',
  `meaning` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '繁體中文意思',
  `part_of_speech` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '詞性：名詞/動詞/い形容詞/な形容詞/副詞/其他',
  `verb_group` tinyint DEFAULT NULL COMMENT '動詞分類：1/2/3 類，非動詞為 NULL',
  `dict_form` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '動詞辭書形',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_lesson_word` (`lesson_id`, `word`),
  CONSTRAINT `lesson_vocab_ibfk_1` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lesson_grammar` (
  `id` int NOT NULL AUTO_INCREMENT,
  `lesson_id` int NOT NULL COMMENT '關聯至 lessons 表',
  `pattern` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '句型公式，例如：V て ください',
  `meaning` text COLLATE utf8mb4_unicode_ci COMMENT '用法說明（繁體中文）',
  `connection` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '接續方式',
  `example_jp` text COLLATE utf8mb4_unicode_ci COMMENT '課本例句',
  `example_tw` text COLLATE utf8mb4_unicode_ci COMMENT '例句翻譯',
  `note` text COLLATE utf8mb4_unicode_ci COMMENT '自己的筆記',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_lesson_pattern` (`lesson_id`, `pattern`),
  CONSTRAINT `lesson_grammar_ibfk_1` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lesson_pages` (
  `id` int NOT NULL AUTO_INCREMENT,
  `lesson_id` int NOT NULL COMMENT '關聯至 lessons 表',
  `page_type` enum('vocab','grammar') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '單字頁 / 文法頁',
  `file_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '照片路徑，例如 textbook_pages/12/xxx.jpg',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `lesson_id` (`lesson_id`),
  CONSTRAINT `lesson_pages_ibfk_1` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
