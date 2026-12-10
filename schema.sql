-- =====================================================================
-- shadow-sensei 資料庫結構
-- =====================================================================
-- 來源：正式主機 phpMyAdmin「只有結構」匯出（2026-12-02，MySQL 8.0.46）
-- 只含資料表結構，不含任何資料。
--
-- 需求：MySQL 8.0 以上（用到 json 型別與 utf8mb4_0900_ai_ci 定序）
--
-- 使用方式（建立空的新資料庫後）：
--   mysql -u <user> -p <資料庫名稱> < schema.sql
--
-- 2026-12-02 之後另套用 migrations/2026-12-02_add_user_id_to_keys.sql（已反映在下方）。
-- 2026-12-02 另套用 migrations/2026-12-02_add_sentence_archives.sql（已反映在下方）。
-- 2026-12-02 另套用 migrations/2026-12-02_add_textbook_library.sql（課本資料庫：textbooks 等四張表附在檔案最後，lessons 多了 textbook_id）。
-- 2026-12-03 另套用 migrations/2026-12-03_add_review_logs.sql（作答紀錄表，附在檔案最後）。
-- 2026-12-03 另套用 migrations/2026-12-03_add_drill_logs.sql（主題特訓作答紀錄表，附在檔案最後）。
-- 2026-12-03 另套用 migrations/2026-12-03_add_sentence_vocab_tags.sql（句子用到哪些課本單字，附在檔案最後）。
-- 2026-12-03 另套用 migrations/2026-12-03_add_drill_study_mode.sql（study_logs、daily_stats 的 study_mode 加 drill，已反映在下方）。
-- 2026-12-04 另套用 migrations/2026-12-04_add_listening_items.sql（聽解練習題目與作答紀錄，附在檔案最後）。
-- 2026-12-04 另套用 migrations/2026-12-04_add_fsi_logs.sql（FSI 連續變換作答紀錄、還沒學過的變換，附在檔案最後）。
-- 2026-12-04 另套用 migrations/2026-12-04_add_output_variants.sql（輸出模式換情境題目、review_logs 加秒數）。
--
-- 之後若在主機上改了資料表結構，請重新匯出覆蓋這份檔案，保持一致。
-- =====================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--

-- --------------------------------------------------------

--
-- 資料表結構 `articles`
--

CREATE TABLE `articles` (
  `id` int NOT NULL,
  `target_lang` varchar(10) NOT NULL,
  `title` varchar(255) NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `is_archived` tinyint(1) DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `article_sentences`
--

CREATE TABLE `article_sentences` (
  `id` int NOT NULL,
  `article_id` int NOT NULL,
  `jp_html` text NOT NULL,
  `jp_plain` text NOT NULL,
  `tw_translation` text NOT NULL,
  `ai_explanation` json DEFAULT NULL,
  `sort_order` int NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `audio_cache`
--

CREATE TABLE `audio_cache` (
  `text_hash` varchar(32) NOT NULL,
  `plain_text` text NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `custom_pronunciations`
--

CREATE TABLE `custom_pronunciations` (
  `id` int NOT NULL,
  `target_lang` varchar(10) NOT NULL DEFAULT 'ja',
  `kanji` varchar(255) NOT NULL,
  `correct_reading` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `daily_stats`
--

CREATE TABLE `daily_stats` (
  `stat_date` date NOT NULL,
  `target_lang` varchar(10) NOT NULL,
  `study_mode` enum('listening','speaking','output','fsi','drill') NOT NULL DEFAULT 'listening' COMMENT 'drill=主題特訓 (2026-12-03 新增)',
  `practiced_count` int DEFAULT '0',
  `is_achieved` tinyint(1) DEFAULT '0',
  `user_id` int NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `lessons`
--

CREATE TABLE `lessons` (
  `id` int NOT NULL,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `textbook_id` int DEFAULT NULL COMMENT '屬於哪本課本，NULL = 未指定課本 (2026-12-02 新增，見 migrations/)',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '課程名稱，例如：第三課_場所',
  `description` text COLLATE utf8mb4_unicode_ci COMMENT '課程說明或學習目標',
  `status` tinyint(1) DEFAULT '1' COMMENT '1:啟用, 0:停用',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `mock_exams`
--

CREATE TABLE `mock_exams` (
  `id` int NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '考卷名稱，例如：J.test F-G級 週末模擬考 01',
  `level` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '級別，例如：F-G',
  `description` text COLLATE utf8mb4_unicode_ci COMMENT '考卷說明',
  `status` tinyint(1) DEFAULT '0' COMMENT '狀態：0=草稿(編輯中), 1=已發布(可測驗)',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `mock_questions`
--

CREATE TABLE `mock_questions` (
  `id` int NOT NULL,
  `exam_id` int NOT NULL COMMENT '關聯的考卷 ID',
  `section` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題型：grammar(文法), reading(閱讀), listening(聽力)',
  `context_text` text COLLATE utf8mb4_unicode_ci COMMENT '共用文本(閱讀文章或聽力腳本)',
  `question_text` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題目本身',
  `options_json` json NOT NULL COMMENT '四個選項，格式如 ["A. 食べる", "B. 食べた", "C. 食べて", "D. 食べない"]',
  `correct_option` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '正確答案的索引或代號，例如 0, 1, 2, 3 或 A, B, C, D',
  `ai_explanation` text COLLATE utf8mb4_unicode_ci COMMENT 'AI 生成的詳細解析',
  `audio_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '如果是聽力題，這裡存放產生的 mp3 路徑',
  `sort_order` int DEFAULT '0' COMMENT '題目排序用',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `mock_results`
--

CREATE TABLE `mock_results` (
  `id` int NOT NULL,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `exam_id` int NOT NULL COMMENT '作答的考卷 ID',
  `total_score` int DEFAULT '0' COMMENT '總得分',
  `user_answers_json` json DEFAULT NULL COMMENT '使用者的作答紀錄，用來考後檢討',
  `completed_at` datetime DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `mock_user_progress`
--

CREATE TABLE `mock_user_progress` (
  `id` int NOT NULL,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `question_id` int NOT NULL COMMENT '關聯的題目 ID',
  `ease_factor` float DEFAULT '2.5' COMMENT '記憶難度參數',
  `interval_days` int DEFAULT '0' COMMENT '下次複習間隔天數',
  `repetitions` int DEFAULT '0' COMMENT '連續答對次數',
  `next_review_time` datetime DEFAULT NULL COMMENT '下次應複習時間',
  `last_reviewed_at` datetime DEFAULT NULL COMMENT '最後複習時間',
  `is_mastered` tinyint(1) DEFAULT '0' COMMENT '是否標記為太簡單 (1=不再出現)'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `sentences`
--

CREATE TABLE `sentences` (
  `id` int NOT NULL COMMENT '系統流水號',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `lesson_id` int NOT NULL COMMENT '關聯至 lessons 表',
  `jp_plain` text COLLATE utf8mb4_unicode_ci,
  `jp_html` text COLLATE utf8mb4_unicode_ci,
  `tw_translation` text COLLATE utf8mb4_unicode_ci,
  `audio_jp_file` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '日文音檔名，例如：jp_001.mp3',
  `audio_tw_file` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '中文音檔名，例如：tw_001.mp3',
  `vocab_swaps` json DEFAULT NULL COMMENT '供「抽換單字」使用的 JSON 陣列',
  `ai_explanation` text COLLATE utf8mb4_unicode_ci,
  `difficulty_level` tinyint(1) DEFAULT '1' COMMENT '難易度評級 1-5',
  `sort_order` int DEFAULT '0' COMMENT '排序權重，控制播放順序',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `is_drill` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否為FSI替換題',
  `base_sentence` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'FSI基底句 (純文字)',
  `drill_cue` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'FSI變形提示 (例如: 過去式 / 請...)',
  `ai_grammar_analysis` text COLLATE utf8mb4_unicode_ci COMMENT 'AI 深度文法解析快取'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `sentence_archives`（2026-12-02 新增，見 migrations/）
--

CREATE TABLE `sentence_archives` (
  `user_id` int NOT NULL COMMENT '封存者 ID (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `review_mode` enum('listening','speaking','output','fsi') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '在哪個模式封存',
  `archived_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '封存時間'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `sentence_segments`
--

CREATE TABLE `sentence_segments` (
  `id` int NOT NULL,
  `sentence_id` int NOT NULL,
  `segment_order` int NOT NULL DEFAULT '0' COMMENT '段落順序',
  `jp_text` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '段落日文',
  `audio_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '實體音檔路徑',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `study_logs`
--

CREATE TABLE `study_logs` (
  `id` int NOT NULL,
  `user_id` int NOT NULL DEFAULT '1',
  `target_lang` varchar(10) NOT NULL,
  `study_mode` enum('listening','speaking','output','fsi','drill','class','speech','vocab') NOT NULL DEFAULT 'listening' COMMENT 'drill=主題特訓 (2026-12-03 新增), class=學校上課, speech=一段話口說 (2026-12-05 新增), vocab=刷單字 (2026-12-07 新增)',
  `duration_sec` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `users`
--

CREATE TABLE `users` (
  `id` int NOT NULL,
  `token` varchar(50) NOT NULL,
  `username` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `user_progress`
--

CREATE TABLE `user_progress` (
  `id` int NOT NULL,
  `user_id` int NOT NULL DEFAULT '1',
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `ease_factor` float DEFAULT '2.5' COMMENT '平滑係數：預設 2.5，代表正常難度',
  `interval_days` int DEFAULT '0' COMMENT '下次出現的間隔天數',
  `repetitions` int DEFAULT '0' COMMENT '連續答對的次數',
  `next_review_time` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '下次該複習的精確時間',
  `last_reviewed_at` datetime DEFAULT NULL COMMENT '最後一次複習時間',
  `review_mode` enum('listening','speaking','output','fsi') COLLATE utf8mb4_unicode_ci NOT NULL,
  `dictation_passed` tinyint(1) DEFAULT '1' COMMENT '聽寫是否過關(1:過關, 0:失敗)',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP COMMENT '首次學習時間'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `vocabulary`
--

CREATE TABLE `vocabulary` (
  `id` int NOT NULL,
  `target_lang` varchar(10) NOT NULL,
  `word` varchar(100) NOT NULL,
  `reading` varchar(100) DEFAULT NULL,
  `meaning` text,
  `sentence_count` int DEFAULT '0',
  `mastery_score` int DEFAULT '0',
  `last_used_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --------------------------------------------------------

--
-- 資料表結構 `waitlist`
--

CREATE TABLE `waitlist` (
  `id` int NOT NULL,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `original_input` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '您原本查詢的句子',
  `translated_jp_html` text COLLATE utf8mb4_unicode_ci,
  `translated_jp_plain` text COLLATE utf8mb4_unicode_ci,
  `translated_tw` text COLLATE utf8mb4_unicode_ci,
  `pattern_formula` text COLLATE utf8mb4_unicode_ci,
  `grammar_point` text COLLATE utf8mb4_unicode_ci,
  `practice_sentences` json NOT NULL COMMENT '3句衍生句的JSON陣列',
  `status` tinyint(1) DEFAULT '0' COMMENT '0: 候補中, 1: 已打包成正式課程',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- 已傾印資料表的索引
--

--
-- 資料表索引 `articles`
--
ALTER TABLE `articles`
  ADD PRIMARY KEY (`id`);

--
-- 資料表索引 `article_sentences`
--
ALTER TABLE `article_sentences`
  ADD PRIMARY KEY (`id`),
  ADD KEY `article_id` (`article_id`);

--
-- 資料表索引 `audio_cache`
--
ALTER TABLE `audio_cache`
  ADD PRIMARY KEY (`text_hash`);

--
-- 資料表索引 `custom_pronunciations`
--
ALTER TABLE `custom_pronunciations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_kanji` (`kanji`,`target_lang`);

--
-- 資料表索引 `daily_stats`
--
ALTER TABLE `daily_stats`
  ADD PRIMARY KEY (`stat_date`,`user_id`,`target_lang`,`study_mode`);  -- 2026-12-02 加入 user_id，見 migrations/

--
-- 資料表索引 `lessons`
--
ALTER TABLE `lessons`
  ADD PRIMARY KEY (`id`);

--
-- 資料表索引 `mock_exams`
--
ALTER TABLE `mock_exams`
  ADD PRIMARY KEY (`id`);

--
-- 資料表索引 `mock_questions`
--
ALTER TABLE `mock_questions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `exam_id` (`exam_id`);

--
-- 資料表索引 `mock_results`
--
ALTER TABLE `mock_results`
  ADD PRIMARY KEY (`id`),
  ADD KEY `exam_id` (`exam_id`);

--
-- 資料表索引 `mock_user_progress`
--
ALTER TABLE `mock_user_progress`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_user_question` (`user_id`,`question_id`),
  ADD KEY `question_id` (`question_id`);

--
-- 資料表索引 `sentences`
--
ALTER TABLE `sentences`
  ADD PRIMARY KEY (`id`),
  ADD KEY `lesson_id` (`lesson_id`);

--
-- 資料表索引 `sentence_segments`
--
ALTER TABLE `sentence_segments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `sentence_id` (`sentence_id`);

--
-- 資料表索引 `study_logs`
--
ALTER TABLE `study_logs`
  ADD PRIMARY KEY (`id`);

--
-- 資料表索引 `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `token` (`token`);

--
-- 資料表索引 `sentence_archives`
--
ALTER TABLE `sentence_archives`
  ADD PRIMARY KEY (`user_id`,`sentence_id`,`review_mode`),
  ADD KEY `sentence_id` (`sentence_id`);

--
-- 資料表索引 `user_progress`
--
ALTER TABLE `user_progress`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_sentence_mode_user` (`sentence_id`,`review_mode`,`user_id`);  -- 2026-12-02 加入 user_id，見 migrations/

--
-- 資料表索引 `vocabulary`
--
ALTER TABLE `vocabulary`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `lang_word` (`target_lang`,`word`);

--
-- 資料表索引 `waitlist`
--
ALTER TABLE `waitlist`
  ADD PRIMARY KEY (`id`);

--
-- 在傾印的資料表使用自動遞增(AUTO_INCREMENT)
--

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `articles`
--
ALTER TABLE `articles`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `article_sentences`
--
ALTER TABLE `article_sentences`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `custom_pronunciations`
--
ALTER TABLE `custom_pronunciations`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `lessons`
--
ALTER TABLE `lessons`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `mock_exams`
--
ALTER TABLE `mock_exams`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `mock_questions`
--
ALTER TABLE `mock_questions`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `mock_results`
--
ALTER TABLE `mock_results`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `mock_user_progress`
--
ALTER TABLE `mock_user_progress`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `sentences`
--
ALTER TABLE `sentences`
  MODIFY `id` int NOT NULL AUTO_INCREMENT COMMENT '系統流水號';

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `sentence_segments`
--
ALTER TABLE `sentence_segments`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `study_logs`
--
ALTER TABLE `study_logs`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `users`
--
ALTER TABLE `users`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `user_progress`
--
ALTER TABLE `user_progress`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `vocabulary`
--
ALTER TABLE `vocabulary`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 使用資料表自動遞增(AUTO_INCREMENT) `waitlist`
--
ALTER TABLE `waitlist`
  MODIFY `id` int NOT NULL AUTO_INCREMENT;

--
-- 已傾印資料表的限制式
--

--
-- 資料表的限制式 `article_sentences`
--
ALTER TABLE `article_sentences`
  ADD CONSTRAINT `article_sentences_ibfk_1` FOREIGN KEY (`article_id`) REFERENCES `articles` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `mock_questions`
--
ALTER TABLE `mock_questions`
  ADD CONSTRAINT `mock_questions_ibfk_1` FOREIGN KEY (`exam_id`) REFERENCES `mock_exams` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `mock_results`
--
ALTER TABLE `mock_results`
  ADD CONSTRAINT `mock_results_ibfk_1` FOREIGN KEY (`exam_id`) REFERENCES `mock_exams` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `mock_user_progress`
--
ALTER TABLE `mock_user_progress`
  ADD CONSTRAINT `mock_user_progress_ibfk_1` FOREIGN KEY (`question_id`) REFERENCES `mock_questions` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `sentences`
--
ALTER TABLE `sentences`
  ADD CONSTRAINT `sentences_ibfk_1` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `sentence_archives`
--
ALTER TABLE `sentence_archives`
  ADD CONSTRAINT `sentence_archives_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `sentence_segments`
--
ALTER TABLE `sentence_segments`
  ADD CONSTRAINT `sentence_segments_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE;

--
-- 資料表的限制式 `user_progress`
--
ALTER TABLE `user_progress`
  ADD CONSTRAINT `user_progress_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE;
--
-- 課本資料庫（2026-12-02 新增，見 migrations/2026-12-02_add_textbook_library.sql）
--

CREATE TABLE IF NOT EXISTS `textbooks` (
  `id` int NOT NULL AUTO_INCREMENT,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '課本名稱，例如：大學的日本語 初級',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `lessons`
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
  `level` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '程度級數：N5–N1 或 A1–C2（migrations/2026-12-04_add_vocab_level.sql）',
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
  `level` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '程度級數：N5–N1 或 A1–C2（migrations/2026-12-03_add_grammar_level.sql）',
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

--
-- 作答紀錄（2026-12-03 新增，見 migrations/2026-12-03_add_review_logs.sql）
--

CREATE TABLE IF NOT EXISTS `review_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `review_mode` enum('listening','speaking','output','fsi') COLLATE utf8mb4_unicode_ci NOT NULL,
  `score` tinyint NOT NULL COMMENT '1=困難 2=勉強 3=流利 4=太簡單',
  `reasons` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '卡在哪，逗號分隔：vocab=單字不熟, listening=聽不懂, shadowing=跟讀卡卡, recall=想不出來, grammar=文法/變化不會',
  `weak_words` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '不熟的單字，用「、」分隔',
  `is_relearn` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = 同一輪答錯後的重考',
  `interval_days` int DEFAULT NULL COMMENT '評分後的新間隔天數',
  `ease_factor` float DEFAULT NULL COMMENT '評分後的難度係數',
  `seconds` decimal(5,1) DEFAULT NULL COMMENT '輸出模式：看到中文到看答案花了幾秒',
  `variant_id` int DEFAULT NULL COMMENT '輸出模式：用的換說法題目 (output_variants.id)，原句為 NULL',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_time` (`user_id`, `created_at`),
  KEY `sentence_id` (`sentence_id`),
  CONSTRAINT `review_logs_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- 主題特訓作答紀錄（2026-12-03 新增，見 migrations/2026-12-03_add_drill_logs.sql）
--

CREATE TABLE IF NOT EXISTS `drill_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `topic` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '主題：verb=動詞變化, adj=形容詞變化, number=數字與量詞, date=日期與時間, family=家族稱謂, reltime=時間詞, period=期間與頻率, kosoado=こそあど與位置詞, color=顏色, adjword=形容詞單字, en_irr=不規則動詞, en_cmp=比較級, en_emo=-ed/-ing 形容詞, en_prep=介系詞, en_word=英文顏色與形容詞',
  `item_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題目代號，例如 verb:12:te = 課本資料庫第 12 個單字的て形',
  `prompt` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '題目，例如 書きます → て形',
  `answer` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '正確答案',
  `user_answer` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '使用者選的答案',
  `is_correct` tinyint(1) NOT NULL,
  `response_ms` int DEFAULT NULL COMMENT '作答花了幾毫秒',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_topic_time` (`user_id`, `topic`, `created_at`),
  KEY `item_key` (`item_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 句子用到哪些課本單字（2026-12-03 新增，見 migrations/2026-12-03_add_sentence_vocab_tags.sql）
CREATE TABLE IF NOT EXISTS `sentence_vocab_tags` (
  `id` int NOT NULL AUTO_INCREMENT,
  `sentence_id` int NOT NULL COMMENT '關聯至 sentences 表',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'AI 標的單字（照課本單字表寫法）',
  `lesson_vocab_id` int DEFAULT NULL COMMENT '對應到的課本單字 (lesson_vocab.id)，對不到時為 NULL',
  `source` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'generate' COMMENT 'generate=產生句子時標的, ai_check=句庫健檢 AI 檢查',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sentence_word` (`sentence_id`, `word`),
  KEY `lesson_vocab_id` (`lesson_vocab_id`),
  CONSTRAINT `sentence_vocab_tags_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 聽解練習題目與作答紀錄（2026-12-04 新增，見 migrations/2026-12-04_add_listening_items.sql）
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
  `comprehension` tinyint DEFAULT NULL COMMENT '聽懂多少：3=幾乎都懂, 2=大概懂, 1=只抓到關鍵句（migrations/2026-12-05_add_listening_comprehension.sql）',
  `audio_sec` smallint NOT NULL DEFAULT 0 COMMENT '這一題實際播放音檔的秒數（作答前後的重聽都算）',
  `is_variant` tinyint(1) NOT NULL DEFAULT 0 COMMENT '是不是錯題的變化題',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_item` (`user_id`, `item_id`),
  KEY `user_level` (`user_id`, `target_lang`, `level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 聽解不懂的單字（2026-12-05 新增，見 migrations/2026-12-05_add_listening_comprehension.sql）
CREATE TABLE IF NOT EXISTS `listening_words` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '點選的單字',
  `context` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '出現的那一句原文',
  `context_tw` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '那一句的中文',
  `item_id` int DEFAULT NULL COMMENT '關聯至 listening_items',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_word` (`user_id`, `target_lang`, `word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FSI 連續變換作答紀錄（2026-12-04 新增，見 migrations/2026-12-04_add_fsi_logs.sql）
CREATE TABLE IF NOT EXISTS `fsi_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '作答者 ID (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `sentence_id` int DEFAULT NULL COMMENT '母句 (sentences.id)',
  `session_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '同一輪練習',
  `step` tinyint NOT NULL DEFAULT 0 COMMENT '這個母句的第幾個提示（0 起算）',
  `cue_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '變換種類，例如 past、negative、potential、substitute、pattern',
  `grammar_id` int DEFAULT NULL COMMENT 'cue_type=pattern 時套用的課本句型 (lesson_grammar.id)',
  `cue` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '提示文字',
  `prompt_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '變換前的句子',
  `answer_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '正解',
  `seconds` decimal(5,1) DEFAULT NULL COMMENT '看到提示到看答案花了幾秒',
  `score` tinyint NOT NULL COMMENT '1=說錯 2=卡住 3=順',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_type` (`user_id`, `target_lang`, `cue_type`),
  KEY `sentence_id` (`sentence_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- FSI 連續變換：學生按「還沒學過」的變換或課本句型，之後出題先不出
CREATE TABLE IF NOT EXISTS `fsi_skips` (
  `user_id` int NOT NULL,
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `kind` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'type=變換種類, grammar=課本句型',
  `skip_key` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '變換代號或 lesson_grammar.id',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `target_lang`, `kind`, `skip_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 輸出模式：AI 依原句的句型和單字換情境出新的中文題（看過的不再出），並記錄說出來花幾秒
CREATE TABLE IF NOT EXISTS `output_variants` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '給誰練的 (1=老公, 2=老婆)',
  `sentence_id` int NOT NULL COMMENT '原句 (sentences.id)',
  `tw` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題目：中文',
  `jp_html` text COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '正解（日文標假名）',
  `jp_plain` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '正解純文字',
  `focus` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '這題保留的句型／單字',
  `seen_at` timestamp NULL DEFAULT NULL COMMENT '看過答案的時間，看過的不再出',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_sentence` (`user_id`, `sentence_id`, `seen_at`),
  CONSTRAINT `output_variants_ibfk_1` FOREIGN KEY (`sentence_id`) REFERENCES `sentences` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

-- 一段話口說（2026-12-05 新增，見 migrations/2026-12-05_add_speech_logs.sql）
CREATE TABLE IF NOT EXISTS `speech_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=老公, 2=老婆)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en',
  `task_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '題型：explain/argue/compare/situation/own',
  `topic` json NOT NULL COMMENT '題目：{title, prompt, points[], prompt_tw}',
  `duration_sec` smallint NOT NULL DEFAULT 0 COMMENT '錄音長度（秒）',
  `overall` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '整體 CEFR 等級 A1–C2',
  `result` json DEFAULT NULL COMMENT 'AI 評分：逐字稿、各項等級、修正、範例說法',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_lang` (`user_id`, `target_lang`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- 資料表結構 `app_settings`（2026-12-06 新增，見 migrations/2026-12-06_add_app_settings.sql）
--

CREATE TABLE IF NOT EXISTS `app_settings` (
  `k` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '設定名稱，例如 model_smart、model_fast、warn_smart',
  `v` text COLLATE utf8mb4_unicode_ci COMMENT '設定值',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------
--
-- 刷單字模式（2026-12-07 新增，見 migrations/2026-12-07_add_vocab_cards.sql）
--

CREATE TABLE IF NOT EXISTS `vocab_cards` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=信呈, 2=倚恩)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `word` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '單字（照課本或原文的寫法）',
  `reading` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '假名讀音',
  `meaning` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '中文意思',
  `source` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'lesson' COMMENT 'lesson=課本單字, marked=複習時標不熟, listening=聽解不懂, speech=一段話想講但不會',
  `lesson_vocab_id` int DEFAULT NULL COMMENT '對應的課本單字 (lesson_vocab.id)',
  `weak_count` int NOT NULL DEFAULT '0' COMMENT '在其他練習被標成不熟的次數',
  `ex_html` text COLLATE utf8mb4_unicode_ci COMMENT '例句（日文標假名）',
  `ex_plain` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '例句純文字',
  `ex_tw` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '例句中文',
  `ex_source` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'library=句庫, context=原本出現的句子, ai=刷單字時生成',
  `ease_factor` float NOT NULL DEFAULT '2.5',
  `interval_days` int NOT NULL DEFAULT '0',
  `repetitions` int NOT NULL DEFAULT '0',
  `lapses` int NOT NULL DEFAULT '0' COMMENT '按「困難」的次數',
  `next_review_time` datetime DEFAULT NULL COMMENT 'NULL = 還沒練過的新單字',
  `introduced_at` datetime DEFAULT NULL COMMENT '第一次練的時間（算每天新單字上限）',
  `last_reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_lang_word` (`user_id`, `target_lang`, `word`),
  KEY `due` (`user_id`, `target_lang`, `next_review_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vocab_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `card_id` int NOT NULL COMMENT '關聯至 vocab_cards',
  `score` tinyint NOT NULL COMMENT '1 困難 2 勉強 3 流利 4 太簡單',
  `stage` tinyint NOT NULL DEFAULT '0' COMMENT '評分時翻到哪：0 只看單字 1 看了例句 2 看了中文',
  `is_relearn` tinyint(1) NOT NULL DEFAULT '0' COMMENT '同一輪重考',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_card` (`user_id`, `card_id`),
  CONSTRAINT `vocab_logs_ibfk_1` FOREIGN KEY (`card_id`) REFERENCES `vocab_cards` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- 錄音／文件（2026-12-10 新增，見 migrations/2026-12-10_add_materials.sql）
--

CREATE TABLE IF NOT EXISTS `materials` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '使用者 ID (1=信呈, 2=倚恩)',
  `target_lang` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ja',
  `title` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '名稱，例如：研究室會議 12/10',
  `domain` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '領域，例如：教會用語、安全分析用語（2026-12-10_add_material_domain.sql）',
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
  KEY `user_lang` (`user_id`, `target_lang`),
  KEY `user_domain` (`user_id`, `target_lang`, `domain`)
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
