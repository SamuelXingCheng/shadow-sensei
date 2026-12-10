-- =====================================================================
-- 2026-12-10：刷單字「延伸單字」
-- =====================================================================
-- vocab_extensions：每個單字的延伸資料（AI 產生一次就存起來，兩個人共用）
--   英文：字首／字根／字尾拆解、同根字、詞性變化、搭配
--   日文：同漢字同音讀的詞群、自他動詞配對、跟中文意思不同的提醒、反義／類義
-- 還沒執行之前，刷單字照常可以用，只是不會出現延伸單字。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `vocab_extensions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `data` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'JSON',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lang_word_reading` (`target_lang`, `word`, `reading`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
