-- =====================================================================
-- 2026-12-03：學習時數加入「主題特訓」(study_logs / daily_stats 的 study_mode 加 drill)
-- =====================================================================
-- 用途：主題特訓的練習時間也計入累積學習時數（600 小時目標）。
--
-- 只是在選項清單最後多加一個 'drill'，既有資料完全不變，可放心執行。
-- 還沒執行之前，主題特訓照常可以練，只是時間不會計入。
-- =====================================================================

ALTER TABLE `study_logs`
  MODIFY `study_mode` enum('listening','speaking','output','fsi','drill') NOT NULL DEFAULT 'listening';

ALTER TABLE `daily_stats`
  MODIFY `study_mode` enum('listening','speaking','output','fsi','drill') NOT NULL DEFAULT 'listening';
