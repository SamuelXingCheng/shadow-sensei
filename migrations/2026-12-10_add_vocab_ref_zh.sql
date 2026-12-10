-- =====================================================================
-- 2026-12-10：標準單字表的中文翻譯
-- =====================================================================
-- 標準單字表只有英文意思（日文 JLPT 表）或詞性（英文 CEFR 表），沒有中文。
-- 快速篩選、熱力圖清單會請 AI 翻成中文，存在這裡（兩人共用，翻過一次就不再翻）。
-- 沒跑這個也能用，只是看不到中文翻譯。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `vocab_ref_zh` (
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `zh` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '繁體中文意思',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`target_lang`, `word`, `reading`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
