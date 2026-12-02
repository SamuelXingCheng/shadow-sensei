-- =====================================================================
-- shadow-sensei 資料庫結構 (MySQL 5.7+ / MariaDB 10.3+, InnoDB, utf8mb4)
-- =====================================================================
-- 這份檔案是「從 PHP 程式碼的查詢反推」出來的，不是從正式資料庫匯出。
--
-- 標記說明：
--   無標記        ：程式碼明確讀寫這個欄位，名稱確定（型別仍是依用途推定）
--   [推測]        ：程式碼沒有直接用到，或只能從用法間接推論，請依實際資料庫確認
--
-- 建議：之後若能登入正式主機，執行
--   mysqldump --no-data <資料庫名稱> > schema.sql
-- 用真正的結構覆蓋這份檔案。
--
-- 使用方式：
--   mysql -u <user> -p <資料庫名稱> < schema.sql
--
-- 共通慣例：
--   target_lang ：'ja' 或 'en'（見 db.php）
--   user_id     ：1 或 2，沒有 users 資料表（見 db.php 的 ?u= 切換）
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- 課程（句子的分組）
-- 用到：index.php, audio_manager.php, review_data.php, waitlist.php, mock_test.php
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lessons` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_lang` VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `title`       VARCHAR(255) NOT NULL,
  `description` TEXT         NULL,
  -- waitlist.php 新增課程時沒有給 status，但下拉選單只列 status = 1，
  -- 所以預設值應該是 1 [推測：預設值]
  `status`      TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  PRIMARY KEY (`id`),
  KEY `idx_lessons_lang_title` (`target_lang`, `title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 句子卡片（跟讀 / 聽寫 / FSI 練習的主體）
-- 用到：幾乎所有頁面
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sentences` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lesson_id`           INT UNSIGNED NULL,
  `target_lang`         VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `jp_html`             TEXT         NULL,   -- 含 ruby 標音的 HTML
  `jp_plain`            TEXT         NULL,   -- 純文字（拿來算音檔 hash）
  `tw_translation`      TEXT         NULL,
  `ai_explanation`      TEXT         NULL,   -- 「【公式】…」文法說明
  `ai_grammar_analysis` MEDIUMTEXT   NULL,   -- api.php 的深度文法解析快取 (HTML)
  `sort_order`          INT          NOT NULL DEFAULT 0,
  `is_drill`            TINYINT(1)   NOT NULL DEFAULT 0,  -- 1 = FSI 衍生練習句
  `base_sentence`       TEXT         NULL,   -- FSI：原句的 jp_plain
  `drill_cue`           VARCHAR(255) NULL,   -- FSI：替換提示詞
  `created_at`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  PRIMARY KEY (`id`),
  KEY `idx_sentences_lang_lesson` (`target_lang`, `lesson_id`),
  KEY `idx_sentences_lesson_sort` (`lesson_id`, `sort_order`),
  KEY `idx_sentences_base` (`base_sentence`(191))  -- audio_manager.php 用 base_sentence = jp_plain 找 FSI 子句
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 句子 SRS 進度（每個使用者 × 句子 × 模式 一筆）
-- review_mode：'listening' | 'speaking' | 'output' | 'fsi'
-- 用到：srs_api.php, review_data.php, index.php, audio_manager.php, vocab_manager.php
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_progress` (
  `id`               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `user_id`          INT UNSIGNED  NOT NULL DEFAULT 1,
  `sentence_id`      INT UNSIGNED  NOT NULL,
  `review_mode`      VARCHAR(20)   NOT NULL DEFAULT 'speaking',
  `ease_factor`      DECIMAL(4,2)  NOT NULL DEFAULT 2.50,  -- SM-2 難易係數；review_data.php 用 >= 2.3 判斷
  `interval_days`    INT           NOT NULL DEFAULT 0,
  `repetitions`      INT           NOT NULL DEFAULT 0,
  `next_review_time` DATETIME      NULL,
  `last_reviewed_at` DATETIME      NULL,
  `dictation_passed` TINYINT(1)    NULL DEFAULT 1,  -- srs_api.php 會自動 ALTER 補上這欄
  -- INSERT 沒有給 created_at，但 review_data.php 用它區分「今天新學 / 複習」，所以必須有預設值
  `created_at`       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  -- 程式碼是「先 SELECT 再決定 INSERT/UPDATE」，邏輯上一組只該有一筆 [推測：是否為 UNIQUE]
  UNIQUE KEY `uq_progress_user_sentence_mode` (`user_id`, `sentence_id`, `review_mode`),
  KEY `idx_progress_sentence` (`sentence_id`, `review_mode`),
  KEY `idx_progress_due` (`user_id`, `review_mode`, `next_review_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 讀秒紀錄（每次練習結束寫一筆）
-- study_mode：'listening' | 'speaking' | 'output' | 'fsi'
-- 用到：review_data.php
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `study_logs` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      INT UNSIGNED NOT NULL DEFAULT 1,
  `target_lang`  VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `study_mode`   VARCHAR(20)  NOT NULL,
  `duration_sec` INT          NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- 用於「今日學習時間」
  PRIMARY KEY (`id`),
  KEY `idx_logs_user_lang_mode` (`user_id`, `target_lang`, `study_mode`),
  KEY `idx_logs_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 每日達標統計（連續打卡天數）
-- review_data.php 用 ON DUPLICATE KEY UPDATE，所以這四欄一定要是唯一鍵
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `daily_stats` (
  `stat_date`       DATE         NOT NULL,
  `user_id`         INT UNSIGNED NOT NULL DEFAULT 1,
  `target_lang`     VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `study_mode`      VARCHAR(20)  NOT NULL,
  `practiced_count` INT          NOT NULL DEFAULT 0,
  `is_achieved`     TINYINT(1)   NOT NULL DEFAULT 0,
  -- [推測] 也可能原本有自增 id，再另外建 UNIQUE；對程式行為沒有差別
  PRIMARY KEY (`stat_date`, `user_id`, `target_lang`, `study_mode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 單字庫
-- dashboard_data.php / vocab_manager.php 用 INSERT IGNORE 與 ON DUPLICATE KEY，
-- 所以 (target_lang, word) 一定要是唯一鍵
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `vocabulary` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_lang`    VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `word`           VARCHAR(191) NOT NULL,
  `reading`        VARCHAR(255) NOT NULL DEFAULT '',
  `meaning`        VARCHAR(255) NOT NULL DEFAULT '',
  `sentence_count` INT          NOT NULL DEFAULT 0,
  `last_used_at`   DATETIME     NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vocab_lang_word` (`target_lang`, `word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 候補清單（AI 造句結果，確認後才轉成 sentences）
-- status：0 = 待處理，1 = 已匯入
-- 用到：dashboard_data.php, waitlist.php, 以及各頁的待處理數量
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `waitlist` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_lang`         VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `original_input`      TEXT         NULL,
  `translated_jp_html`  TEXT         NULL,
  `translated_jp_plain` TEXT         NULL,
  `translated_tw`       TEXT         NULL,
  `pattern_formula`     TEXT         NULL,
  `grammar_point`       TEXT         NULL,
  `practice_sentences`  MEDIUMTEXT   NULL,   -- JSON 陣列：[{jp_html, jp_plain, tw}, ...]
  `status`              TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- waitlist.php 依此排序
  PRIMARY KEY (`id`),
  KEY `idx_waitlist_status_lang` (`status`, `target_lang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- TTS 音檔快取紀錄（實體檔案在 audio/<md5>.mp3）
-- text_hash = md5(文字 . 語言代碼)；api.php 用 INSERT IGNORE，所以必須唯一
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audio_cache` (
  `text_hash`  CHAR(32)     NOT NULL,
  `plain_text` TEXT         NULL,
  `file_path`  VARCHAR(255) NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  -- [推測] 原本也可能有自增 id，text_hash 另設 UNIQUE；對程式行為沒有差別
  PRIMARY KEY (`text_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 自訂讀音字典（閱讀模式標音修正）
-- api_article.php 用 ON DUPLICATE KEY UPDATE，所以 (target_lang, kanji) 必須唯一
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `custom_pronunciations` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,  -- [推測] 程式碼未使用
  `target_lang`     VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `kanji`           VARCHAR(100) NOT NULL,
  `correct_reading` VARCHAR(255) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pron_lang_kanji` (`target_lang`, `kanji`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 書籍 / 文章閱讀
-- 用到：api_article.php, reading.php, dashboard.php
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `articles` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `target_lang` VARCHAR(5)   NOT NULL DEFAULT 'ja',
  `title`       VARCHAR(255) NOT NULL,
  `is_archived` TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  PRIMARY KEY (`id`),
  KEY `idx_articles_lang_archived` (`target_lang`, `is_archived`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `article_sentences` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `article_id`     INT UNSIGNED NOT NULL,
  `jp_html`        TEXT         NULL,
  `jp_plain`       TEXT         NULL,
  `tw_translation` TEXT         NULL,
  `ai_explanation` MEDIUMTEXT   NULL,   -- AI 文法解析的 JSON 快取（含 annotated_jp_html）
  `sort_order`     INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_artsent_article_sort` (`article_id`, `sort_order`),
  KEY `idx_artsent_plain` (`jp_plain`(191))  -- api_article.php 用 jp_plain 檢查重複
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 句子的分段音檔
-- [推測] 整張表：程式碼只有 audio_manager.php 用 SELECT * 讀取，沒有任何寫入。
-- 欄位名稱取自讀取時用到的 key：sentence_id, segment_order, jp_text, audio_path
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sentence_segments` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,  -- [推測]
  `sentence_id`   INT UNSIGNED NOT NULL,
  `segment_order` INT          NOT NULL DEFAULT 0,
  `jp_text`       TEXT         NULL,
  `audio_path`    VARCHAR(255) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_seg_sentence_order` (`sentence_id`, `segment_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- JLPT 模擬考
-- 用到：mock_editor.php, mock_test.php
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `mock_exams` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`      VARCHAR(255) NOT NULL,
  `level`      VARCHAR(20)  NOT NULL DEFAULT 'F-G',  -- mock_editor.php 的預設級別
  `status`     TINYINT(1)   NOT NULL DEFAULT 0,      -- 建立時寫 0，程式碼沒有讀取 [推測：用途]
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mock_questions` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `exam_id`        INT UNSIGNED NOT NULL,
  `section`        VARCHAR(30)  NOT NULL DEFAULT 'grammar',
  `context_text`   MEDIUMTEXT   NULL,     -- 閱讀文章 / 聽力腳本
  `question_text`  TEXT         NOT NULL,
  `options_json`   TEXT         NOT NULL, -- JSON 陣列
  `correct_option` VARCHAR(10)  NOT NULL, -- 正解的 index（以字串存）
  `ai_explanation` TEXT         NULL,
  -- INSERT 沒有給 sort_order，但 mock_test.php 依此排序，所以必須有預設值
  `sort_order`     INT          NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_mockq_exam_sort` (`exam_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mock_user_progress` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`          INT UNSIGNED NOT NULL DEFAULT 1,
  `question_id`      INT UNSIGNED NOT NULL,
  `ease_factor`      DECIMAL(4,2) NOT NULL DEFAULT 2.50,
  `interval_days`    INT          NOT NULL DEFAULT 0,
  `repetitions`      INT          NOT NULL DEFAULT 0,
  `next_review_time` DATETIME     NULL,
  `last_reviewed_at` DATETIME     NULL,
  `is_mastered`      TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  -- 同 user_progress：先 SELECT 再 INSERT/UPDATE [推測：是否為 UNIQUE]
  UNIQUE KEY `uq_mockprog_user_question` (`user_id`, `question_id`),
  KEY `idx_mockprog_question` (`question_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mock_results` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           INT UNSIGNED NOT NULL DEFAULT 1,
  `exam_id`           INT UNSIGNED NOT NULL,
  `total_score`       INT          NOT NULL DEFAULT 0,  -- 0–100
  `user_answers_json` MEDIUMTEXT   NULL,
  `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- [推測] 程式碼未使用
  PRIMARY KEY (`id`),
  KEY `idx_mockres_user_exam` (`user_id`, `exam_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
