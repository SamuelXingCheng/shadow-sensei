<?php
// output_variants.php
// 輸出模式的換說法題：智能複習輸出模式載入後在背景呼叫，幫還沒有新題目的句子請 AI 出題，回傳每句一題。
require_once 'db.php';
require_once 'output_lib.php';
require_once 'AiService.php';

header('Content-Type: application/json; charset=utf-8');
$uid = (int)CURRENT_USER_ID;
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'prepare') throw new Exception('無效的請求');
    if (!ovReady($pdo)) throw new Exception('請先執行 migrations/2026-12-04_add_output_variants.sql。');
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? '')))))), 0, 30);
    if (!$ids) { echo json_encode(['success' => true, 'variants' => new stdClass()]); exit; }

    $have = ovPick($pdo, $uid, $ids);
    $need = array_slice(array_values(array_diff($ids, array_keys($have))), 0, 8); // 一次最多 8 句，大約 20–30 秒
    $made = 0;
    if ($need) {
        $bases = ovBases($pdo, $need);
        if ($bases) {
            $res = (new AiService($config))->generateOutputVariants($bases, ovWeakWords($pdo, $uid, CURRENT_LANG), OUT_VARIANTS_EACH);
            $ins = $pdo->prepare("INSERT INTO output_variants (user_id, sentence_id, tw, jp_html, jp_plain, focus) VALUES (?,?,?,?,?,?)");
            foreach ($res as $sid => $list) foreach ($list as $v) {
                $ins->execute([$uid, (int)$sid, mb_substr($v['tw'], 0, 255), $v['html'], mb_substr($v['text'], 0, 255), mb_substr($v['focus'], 0, 150)]);
                $made++;
            }
        }
    }
    echo json_encode(['success' => true, 'made' => $made, 'variants' => (object)ovPick($pdo, $uid, $ids)], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
