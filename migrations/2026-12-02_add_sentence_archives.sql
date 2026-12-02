-- =====================================================================
-- 2026-12-02：新增「句子封存」功能
-- =====================================================================
-- 用途：把太簡單的句子封存，封存後不再出現在「智能複習」與「逐句特訓」。
--       可在「句子管理」頁用「封存狀態」篩選查看，並取消封存。
--
-- 封存是「每個使用者各自」的：老公封存的句子，老婆那邊仍會出現。
-- 只新增一張表，不改動任何既有資料表或資料，可放心執行。
-- 句子被刪除時，封存紀錄會跟著自動刪除（ON DELETE CASCADE）。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `sentence_archives` (
  `user_id` int NOT NULL COMMENT '封存者 ID (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `archived_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '封存時間',
  PRIMARY KEY (`user_id`, `sentence_id`),
  KEY `sentence_id` (`sentence_id`),
  CONSTRAINT `sentence_archives_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
