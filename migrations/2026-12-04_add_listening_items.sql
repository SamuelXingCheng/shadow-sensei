-- 聽解練習：AI 產生的會話／廣播題目，以及作答紀錄（用答對率判斷聽力程度）
CREATE TABLE IF NOT EXISTS `listening_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '為誰產生的 (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja' COMMENT 'ja 或 en',
  `type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'point=抓重點, task=接下來做什麼, announce=廣播, response=即時回應',
  `skill` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '訓練目的代號，例如 reason、number、next_action',
  `level` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '程度：N5–N1 或 A1–C2',
  `scene` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '情境，例如 車站、公司',
  `script` json NOT NULL COMMENT '原文：[{speaker:M/F/N, text, tw}]',
  `question` json NOT NULL COMMENT '題目：{prompt, prompt_tw, options:[{text,tw}], answer, explain_tw, key_line}',
  `variant_of` int DEFAULT NULL COMMENT '變化題：由哪一題改出來的',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_lang` (`user_id`, `target_lang`),
  KEY `variant_of` (`variant_of`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `listening_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `item_id` int NOT NULL COMMENT '關聯至 listening_items',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `skill` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `level` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL,
  `chosen` tinyint DEFAULT NULL COMMENT '選了第幾個選項（0 起算）',
  `is_correct` tinyint(1) NOT NULL,
  `plays` tinyint NOT NULL DEFAULT 1 COMMENT '作答前播了幾次',
  `is_variant` tinyint(1) NOT NULL DEFAULT 0 COMMENT '是不是錯題的變化題',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_item` (`user_id`, `item_id`),
  KEY `user_level` (`user_id`, `target_lang`, `level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
