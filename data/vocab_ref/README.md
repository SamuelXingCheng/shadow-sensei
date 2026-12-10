# 標準單字表（單字覆蓋度用）

弱點分析頁的「單字覆蓋度」用這些表當分母：每一級應該會哪些字。第一次打開時自動匯入資料表 `vocab_ref`
（要先執行 `migrations/2026-12-10_add_vocab_ref.sql`）。檔案換版本時改 `vocab_ref_lib.php` 的 `VR_DATA_VERSION`。

## 日文：JLPT N5–N1（ja_jlpt_n*.csv）
- 來源：Jonathan Waller 的 JLPT Resources（http://www.tanos.co.uk/jlpt/），Creative Commons BY。
- 檔案取自 stephenmk/yomitan-jlpt-vocab 的 `original_data/`（加上 JMdict 編號）：https://github.com/stephenmk/yomitan-jlpt-vocab
- 欄位：jmdict_seq, kana, kanji, waller_definition（英文意思）
- 注意：JLPT 2010 年後沒有官方單字表，這是推估的表，同一個字可能出現在兩級（匯入時留比較簡單的那一級）。

## 英文：CEFR A1–B2（en_cefrj_1.5.csv）
- 來源：The CEFR-J Wordlist Version 1.5. Compiled by Yukio Tono, Tokyo University of Foreign Studies.（http://www.cefr-j.org/）
- 取自 Open Language Profiles：https://github.com/openlanguageprofiles/olp-en-cefrj
- 使用條件：研究與商業用途免費，需註明出處（上面這行）。著作權屬東京外國語大學投野研究室。

## 英文：CEFR C1–C2（en_octanove_c1c2_1.0.csv）
- 來源：Octanove Vocabulary Profile C1/C2 ver 1.0，Octanove Labs（http://www.octanove.com/）
- 授權：Creative Commons Attribution-ShareAlike 4.0 International（https://creativecommons.org/licenses/by-sa/4.0/），本檔照原樣、同樣授權。
