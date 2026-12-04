<?php
// output_variants.php
// 輸出模式的換說法題：智能複習輸出模式載入後在背景呼叫，幫還沒有新題目的句子請 AI 出題，回傳每句一題。
require_once 'db.php';
require_once 'output_lib.php';
require_once 'AiService.php';

header('Content-Type: application/json; charset=utf-8');
$uid = (int)CURRENT_USER_ID;
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('無效的請求');
    // 我的說法不一樣：打字或錄音，請 AI 判斷可不可以
    if (($_POST['action'] ?? '') === 'judge') {
        $target = trim((string)($_POST['target'] ?? ''));
        $said = mb_substr(trim((string)($_POST['said'] ?? '')), 0, 300);
        $audio = null;
        if (!empty($_FILES['audio']['tmp_name']) && is_uploaded_file($_FILES['audio']['tmp_name'])) {
            if ($_FILES['audio']['size'] > 5 * 1024 * 1024) throw new Exception('錄音太長了，請錄短一點。');
            $mime = preg_replace('/;.*$/', '', (string)($_POST['audio_mime'] ?? $_FILES['audio']['type'] ?? 'audio/webm')) ?: 'audio/webm';
            if (strpos($mime, 'audio/') !== 0) $mime = 'audio/webm';
            $audio = ['mime' => $mime, 'data' => base64_encode(file_get_contents($_FILES['audio']['tmp_name']))];
        }
        if ($target === '' || ($said === '' && !$audio)) throw new Exception('請先打字或錄下你的說法。');
        $r = (new AiService($config))->judgeOutput(mb_substr(trim((string)($_POST['tw'] ?? '')), 0, 300), $target, $said, $audio);
        echo json_encode(['success' => true] + $r, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (($_POST['action'] ?? '') !== 'prepare') throw new Exception('無效的請求');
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
