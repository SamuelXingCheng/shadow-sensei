-- =====================================================================
-- 2026-12-02：讓使用者 2 的進度與每日統計能獨立存檔
-- =====================================================================
-- 問題：
--   1. user_progress 的唯一鍵只有 (sentence_id, review_mode)，
--      使用者 2 練習使用者 1 練過的句子時，INSERT 會撞 Duplicate entry。
--   2. daily_stats 的主鍵沒有 user_id，兩人的每日練習數會合併成一筆。
--
-- 執行前請先備份這兩張表（phpMyAdmin > 匯出 > 自訂 > 只勾這兩張表，結構和資料都要）。
-- 這兩個改動只是「放寬」唯一條件，不會因為現有資料而失敗，也不會刪任何資料。
-- =====================================================================

-- 1. user_progress：先建含 user_id 的新唯一鍵，再刪舊的
--    （sentence_id 放第一欄，外鍵 user_progress_ibfk_1 才有索引可用）
ALTER TABLE `user_progress`
  ADD UNIQUE KEY `unique_sentence_mode_user` (`sentence_id`, `review_mode`, `user_id`);
ALTER TABLE `user_progress`
  DROP INDEX `unique_sentence_mode`;

-- 2. daily_stats：主鍵加入 user_id
ALTER TABLE `daily_stats`
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (`stat_date`, `user_id`, `target_lang`, `study_mode`);
