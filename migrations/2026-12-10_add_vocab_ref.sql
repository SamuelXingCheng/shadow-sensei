-- =====================================================================
-- 2026-12-10：單字覆蓋度用的標準單字表
-- =====================================================================
-- vocab_ref：每一級應該會哪些字（日文 JLPT N5–N1、英文 CEFR A1–C2），弱點分析頁的「單字覆蓋度」當分母。
-- 內容不用手動匯入：建好表後打開弱點分析頁，會自動從 data/vocab_ref/ 的 CSV 匯入（約 1 萬 8 千字，幾秒）。
-- 資料來源與授權見 data/vocab_ref/README.md。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `vocab_ref` (
  `id` int NOT NULL AUTO_INCREMENT,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `level` varchar(4) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'N5–N1 或 A1–C2',
  `level_rank` tinyint NOT NULL COMMENT '1 最簡單',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '日文：漢字寫法（沒有就假名）；英文：第一個拼法',
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '日文假名',
  `alts` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '其他拼法（/ 分隔）',
  `gloss` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '英文意思（日文表）或詞性（英文表）',
  `sort_order` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lang_word_reading` (`target_lang`, `word`, `reading`),
  KEY `lang_level` (`target_lang`, `level_rank`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
