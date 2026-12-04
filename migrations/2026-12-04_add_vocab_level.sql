-- 弱點分析：課本單字的程度級數（日文 N5–N1，英文 A1–C2），由 AI 標記，也可手動改
ALTER TABLE `lesson_vocab`
  ADD COLUMN `level` varchar(5) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '程度級數：N5–N1 或 A1–C2' AFTER `dict_form`;
