<?php
// vocab_coverage.php
// 弱點分析頁「單字覆蓋度」用的 API（POST，回 JSON）：
//   summary：每一級各狀態字數（熱力圖）
//   list：某一級某個狀態的字
//   add：把一個標準單字加進單字卡；know：早就會（加進去直接斬掉，算已掌握）
//   undo：快速篩選按「上一個」，還原剛剛那一下
//   zh：標準單字的中文翻譯（沒有的請 AI 翻）
//   trend：單字趨勢（各級覆蓋度每天的變化、這段期間的變化、每天練習量），用作答紀錄回推
//   fill：補強，請 AI 從某一級還沒碰過的字挑常用的加進單字卡
require_once 'db.php';
require_once 'vocab_ref_lib.php';
header('Content-Type: application/json; charset=utf-8');

$uid = (int)CURRENT_USER_ID;
$lang = CURRENT_LANG;
try {
    if (!vlReady($pdo)) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-07_add_vocab_cards.sql。');
    if (!vrReady($pdo)) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-10_add_vocab_ref.sql。');
    vrImport($pdo);
    $action = $_POST['action'] ?? 'summary';
    $level = (string)($_POST['level'] ?? '');
    if (!in_array($action, ['summary', 'add', 'know', 'undo', 'zh', 'trend'], true) && !in_array($level, VR_LEVELS[$lang] ?? [], true)) throw new Exception('級數不對');
    $out = ['success' => true];
    if ($action === 'summary') {
        $out += vrCoverage($pdo, $uid, $lang) + ['status' => VR_STATUS];
    } elseif ($action === 'list') {
        $status = (string)($_POST['status'] ?? '');
        if ($status !== '' && !isset(VR_STATUS[$status])) throw new Exception('狀態不對');
        $out['items'] = vrList($pdo, $uid, $lang, $level, $status, 1000);
    } elseif ($action === 'add' || $action === 'know') {
        // know：早就會，直接當斬掉的字放進單字卡
        $r = vrAddOne($pdo, $uid, $lang, (int)($_POST['id'] ?? 0), $action === 'know');
        $out += ['dup' => $r['dup'], 'status' => $r['status'], 'card_id' => $r['id'], 'undo' => $r['undo']];
    } elseif ($action === 'trend') {
        $out += vrTrend($pdo, $uid, $lang, (int)($_POST['days'] ?? 30));
    } elseif ($action === 'undo') {
        vrUndo($pdo, $uid, $lang, (int)($_POST['card_id'] ?? 0), (string)($_POST['how'] ?? ''));
    } elseif ($action === 'zh') {
        $out['zh'] = (object)vrZhFetch($pdo, $config, $lang, explode(',', (string)($_POST['ids'] ?? '')));
    } elseif ($action === 'fill') {
        $out += vrFill($pdo, $config, $uid, $lang, $level, (int)($_POST['n'] ?? 20));
    } else {
        throw new Exception('不知道要做什麼');
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
