-- =====================================================================
-- 2026-12-06：全站設定表 app_settings（目前用來存 AI 模型分級）
-- =====================================================================
-- 用途：在「AI 模型」頁（models.php）選出題／評分用的模型和簡單工作用的模型，不用改 config.php。
-- 還沒執行之前，模型照 config.php 的 GEMINI_MODEL_SMART／GEMINI_MODEL_FAST，沒寫就用內建預設。
-- =====================================================================

CREATE TABLE IF NOT EXISTS `app_settings` (
  `k` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '設定名稱，例如 model_smart、model_fast、warn_smart',
  `v` text COLLATE utf8mb4_unicode_ci COMMENT '設定值',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
