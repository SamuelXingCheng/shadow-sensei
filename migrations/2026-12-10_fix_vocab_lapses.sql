-- =====================================================================
-- 2026-12-10：刷單字「忘記次數」修正（可選，不跑也能用）
-- =====================================================================
-- 以前新單字第一次按「困難」也算一次「困難」（lapses），但那只是還沒學過，不是忘記，
-- 所以這些字會被當成不熟、一直排在前面。現在只有學會過又按困難才算。
-- 這個檔案把以前「第一次作答就按困難」多算的那一次扣掉。只要跑一次。
-- =====================================================================

UPDATE vocab_cards c
JOIN (
  SELECT l.card_id
  FROM vocab_logs l
  JOIN (SELECT card_id, MIN(id) AS first_id FROM vocab_logs WHERE is_relearn = 0 GROUP BY card_id) f ON f.first_id = l.id
  WHERE l.score = 1
) x ON x.card_id = c.id
SET c.lapses = GREATEST(0, c.lapses - 1)
WHERE c.lapses > 0;
