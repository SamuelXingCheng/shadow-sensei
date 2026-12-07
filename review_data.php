<?php
// review_data.php
require_once 'db.php';
require_once 'analysis_lib.php';

// 🚀 1. 修復背景發送的「儲存學習時數」請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_time') {
    $lang = $_POST['target_lang'] ?? 'ja';
    $mode = $_POST['study_mode'] ?? 'listening';
    $duration = intval($_POST['duration_sec'] ?? 0);
    
    // 防呆：確保存入的模式是我們系統認可的模式之一（speech = 一段話口說）
    if (!in_array($mode, ['listening', 'speaking', 'output', 'fsi', 'speech', 'vocab'], true)) {
        $mode = 'listening'; 
    }

    if ($duration > 5) {
        try {
            // 確保你的 study_logs 表有 target_lang, study_mode, duration_sec 這三個欄位
            $stmt = $pdo->prepare("INSERT INTO study_logs (user_id, target_lang, study_mode, duration_sec) VALUES (?, ?, ?, ?)");
            try {
                $stmt->execute([CURRENT_USER_ID, $lang, $mode, $duration]);
            } catch (Exception $e) {
                // 還沒執行 2026-12-05_add_speech_study_mode.sql 時，一段話先記成口說；還沒執行 2026-12-07_add_vocab_cards.sql 時，單字先記成特訓，時間不會不見
                if ($mode !== 'speech' && $mode !== 'vocab') throw $e;
                $stmt->execute([CURRENT_USER_ID, $lang, $mode === 'vocab' ? 'drill' : 'speaking', $duration]);
            }
        } catch (Exception $e) {
            error_log("儲存時數失敗: " . $e->getMessage()); // 寫入錯誤日誌方便追蹤
        }
    }
    exit; 
}

// 修改今日各模式的學習時數（不小心待機讓時數多跑時用）：該模式今天的紀錄換成一筆新的總數
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'adjust_time') {
    header('Content-Type: application/json; charset=utf-8');
    $set = json_decode((string)($_POST['minutes'] ?? '{}'), true);
    if (!is_array($set)) { echo json_encode(['success' => false, 'error' => '格式不對']); exit; }
    try {
        $pdo->beginTransaction();
        foreach ($set as $mode => $min) {
            if (!in_array($mode, ['listening', 'speaking', 'output', 'fsi', 'drill', 'speech', 'vocab', 'class'], true)) continue;
            $sec = (int)round(max(0, min(720, (float)$min)) * 60);
            $pdo->prepare("DELETE FROM study_logs WHERE user_id = ? AND target_lang = ? AND study_mode = ? AND DATE(created_at) = CURDATE()")->execute([CURRENT_USER_ID, CURRENT_LANG, $mode]);
            if ($sec > 0) $pdo->prepare("INSERT INTO study_logs (user_id, target_lang, study_mode, duration_sec) VALUES (?, ?, ?, ?)")->execute([CURRENT_USER_ID, CURRENT_LANG, $mode, $sec]);
        }
        $pdo->commit();
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'error' => '儲存失敗']);
    }
    exit;
}

// 學校上課時數：加一筆（可以補以前的，日期選當天）、刪一筆
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_class', 'delete_class'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if ($_POST['action'] === 'delete_class') {
            $pdo->prepare("DELETE FROM study_logs WHERE id = ? AND user_id = ? AND study_mode = 'class'")->execute([(int)($_POST['id'] ?? 0), CURRENT_USER_ID]);
        } else {
            $min = (float)($_POST['hours'] ?? 0) * 60 + (float)($_POST['minutes'] ?? 0);
            if ($min <= 0 || $min > 2000 * 60) throw new Exception('時數要在 0 到 2000 小時之間');
            $date = (string)($_POST['date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false || $date > date('Y-m-d')) $date = date('Y-m-d');
            $pdo->prepare("INSERT INTO study_logs (user_id, target_lang, study_mode, duration_sec, created_at) VALUES (?, ?, 'class', ?, ?)")
                ->execute([CURRENT_USER_ID, CURRENT_LANG, (int)round($min * 60), $date . ($date === date('Y-m-d') ? date(' H:i:s') : ' 12:00:00')]);
        }
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => '儲存失敗。請先在 phpMyAdmin 執行 migrations/2026-12-05_add_class_study_mode.sql。'], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// 🚀 2. 修復背景發送的「單句完成統計」請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'log_stat') {
    $lang = $_POST['target_lang'] ?? 'ja';
    $mode = $_POST['study_mode'] ?? 'listening';
    
    if (!in_array($mode, ['listening', 'speaking', 'output', 'fsi'])) {
        $mode = 'listening'; 
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO daily_stats (stat_date, user_id, target_lang, study_mode, practiced_count, is_achieved) 
            VALUES (CURDATE(), ?, ?, ?, 1, 0) 
            ON DUPLICATE KEY UPDATE 
            practiced_count = practiced_count + 1,
            is_achieved = IF(practiced_count >= 20, 1, is_achieved)
        ");
        $stmt->execute([CURRENT_USER_ID, $lang, $mode]);
    } catch (Exception $e) {
        error_log("儲存日統計失敗: " . $e->getMessage());
    }
    exit;
}

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

// 「全部課程」時每個模式每天最多幾張新卡；待複習超過幾句就暫停新卡
const DAILY_NEW_LIMIT = 10;
const DEBT_THRESHOLD = 50;

// 評分「困難/勉強」時，讓使用者點選不熟的單字：從課本資料庫與單字庫找出句子裡出現的單字
function attachCandidateWords($pdo, &$sentences) {
    if (empty($sentences)) return;
    $words = [];
    try {
        $lessonIds = array_values(array_unique(array_map(fn($s) => (int)$s['lesson_id'], $sentences)));
        $in = implode(',', array_fill(0, count($lessonIds), '?'));
        $stmt = $pdo->prepare("SELECT lesson_id, word, dict_form FROM lesson_vocab WHERE lesson_id IN ($in)");
        $stmt->execute($lessonIds);
        foreach ($stmt->fetchAll() as $r) {
            $words[] = ['word' => $r['word'], 'dict' => $r['dict_form'], 'lesson' => (int)$r['lesson_id']];
        }
    } catch (PDOException $e) {
        // 還沒建課本資料庫時略過
    }
    try {
        $stmt = $pdo->prepare("SELECT word FROM vocabulary WHERE target_lang = ?");
        $stmt->execute([CURRENT_LANG]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $w) $words[] = ['word' => $w, 'dict' => null, 'lesson' => 0];
    } catch (PDOException $e) {
    }

    foreach ($sentences as &$s) {
        $text = (string)($s['jp_plain'] ?? '');
        $found = [];
        foreach ($words as $w) {
            if ($w['lesson'] && $w['lesson'] !== (int)$s['lesson_id']) continue;
            $word = trim((string)$w['word']);
            if ($word === '' || isset($found[$word])) continue;
            // 動詞也比對語幹：「書きます」→「書き」；辭書形本身，以及 3 個字以上的辭書形去掉字尾 (例如「休む」→「休」不比，「起きる」→「起き」會比)
            $keys = [$word];
            if (mb_substr($word, -2) === 'ます' && mb_strlen($word) > 3) $keys[] = mb_substr($word, 0, -2);
            // 動詞變化後 (書きます→書いて) 語幹會變，再比對開頭的漢字 (例如「書」)
            if (!empty($w['dict']) && preg_match('/^\p{Han}+/u', $word, $hm)) $keys[] = $hm[0];
            if (!empty($w['dict'])) {
                $keys[] = $w['dict'];
                if (mb_strlen($w['dict']) >= 3) $keys[] = mb_substr($w['dict'], 0, -1);
            }
            foreach ($keys as $k) {
                if ($k !== '' && mb_strpos($text, $k) !== false) { $found[$word] = mb_strlen($word); break; }
            }
        }
        arsort($found);
        $s['candidate_words'] = array_slice(array_keys($found), 0, 10);
    }
    unset($s);
}

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

// 支援 4 種核心學習模式
// 聽力模式退場：聽解練習在 listen.php；聽力到期的句子在 listen_sentences.php（句子連續聽）。舊連結轉過去，預設改成口說
if (($_GET['mode'] ?? '') === 'listening' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $lid = (int)($_GET['lesson_id'] ?? 0);
    header('Location: listen_sentences.php' . ($lid ? '?lesson_id=' . $lid : ''));
    exit;
}
$currentMode = $_GET['mode'] ?? 'speaking';
// 舊的 FSI 一題一卡模式已封存，改到 FSI 連續變換
if ($currentMode === 'fsi') { header('Location: fsi.php'); exit; }
if (!in_array($currentMode, ['speaking', 'output', 'fsi'])) {
    $currentMode = 'speaking';
}
$modeNameTw = ($currentMode === 'listening') ? '聽力' : (($currentMode === 'speaking') ? '口說' : (($currentMode === 'output') ? '輸出' : 'FSI'));

// 支援課程複選 (陣列) 與防呆
$filterLessonIds = $_GET['lesson_ids'] ?? [];

if (empty($filterLessonIds) && isset($_GET['lesson_id']) && (int)$_GET['lesson_id'] > 0) {
    $filterLessonIds = [(int)$_GET['lesson_id']];
}

if (!is_array($filterLessonIds)) {
    $filterLessonIds = array_filter(explode(',', $filterLessonIds));
}
$filterLessonIds = array_map('intval', $filterLessonIds);
$filterLessonIds = array_filter($filterLessonIds, fn($id) => $id > 0);

$lessonFilterSql = "";
if (!empty($filterLessonIds)) {
    $inClause = implode(',', $filterLessonIds);
    $lessonFilterSql = " AND s.lesson_id IN ($inClause) ";
}

$queryParams = ['mode' => $currentMode];
if (!empty($filterLessonIds)) {
    $queryParams['lesson_ids'] = $filterLessonIds;
}
$queryString = http_build_query($queryParams);

try {
    // 1. 當前模式的累積時數 (加入 AND user_id = ?，後方對齊 3 個參數)
    $stmtModeTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = ? AND user_id = ?");
    $stmtModeTime->execute([CURRENT_LANG, $currentMode, CURRENT_USER_ID]);
    $modeTotalSeconds = (int)$stmtModeTime->fetchColumn();
    $modeTotalHours = floor($modeTotalSeconds / 3600);
    $modeTotalMinutes = floor(($modeTotalSeconds % 3600) / 60);
    $modeTotalTimeDisplay = "{$modeTotalHours}小時 {$modeTotalMinutes}分";

    // 2. 長期計畫總時數 (加入 AND user_id = ?，後方對齊 2 個參數)
    $stmtOverallTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ?");
    $stmtOverallTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $overallTotalSeconds = (int)$stmtOverallTime->fetchColumn();
    $overallTotalHoursRaw = $overallTotalSeconds / 3600;
    $overallTotalHours = floor($overallTotalHoursRaw);
    
    // 3. 四大模式細項時數 (通通加入 AND user_id = ?，後方對齊 2 個參數)
    $stmtListenTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'listening' AND user_id = ?");
    $stmtListenTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $listenTotalHours = number_format((int)$stmtListenTime->fetchColumn() / 3600, 1);

    $stmtSpeakTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'speaking' AND user_id = ?");
    $stmtSpeakTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $speakTotalHours = number_format((int)$stmtSpeakTime->fetchColumn() / 3600, 1);

    $stmtOutputTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'output' AND user_id = ?");
    $stmtOutputTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $outputTotalHours = number_format((int)$stmtOutputTime->fetchColumn() / 3600, 1);

    $stmtFsiTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'fsi' AND user_id = ?");
    $stmtFsiTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $fsiTotalHours = number_format((int)$stmtFsiTime->fetchColumn() / 3600, 1);

    // 主題特訓 (drill.php) 的練習時間
    $stmtDrillTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'drill' AND user_id = ?");
    $stmtDrillTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $drillTotalHours = number_format((int)$stmtDrillTime->fetchColumn() / 3600, 1);

    // 目標：日文對到研究的 N2 累積時數（有漢字背景約 960 小時，含上課）；英文從多益 725（約 B1）到 C2 約 700 小時（C1 在 400 小時）
    $targetHours = CURRENT_LANG === 'ja' ? 960 : 700;
    $targetSeconds = $targetHours * 3600;
    $progressPercent = min(100, round(($overallTotalSeconds / $targetSeconds) * 100, 2));
    $remainingHours = max(0, number_format($targetHours - $overallTotalHoursRaw, 1));

    // 時數圖表：各模式總秒數、最近 26 週每天每模式秒數、近 30 天平均與達標預估
    $chartModes = ['listening' => '聽力', 'speaking' => '口說', 'output' => '輸出', 'fsi' => 'FSI', 'drill' => '特訓', 'speech' => '一段話', 'vocab' => '單字', 'class' => '上課'];
    $modeSeconds = array_fill_keys(array_keys($chartModes), 0);
    $stmtModeSum = $pdo->prepare("SELECT study_mode, SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ? GROUP BY study_mode");
    $stmtModeSum->execute([CURRENT_LANG, CURRENT_USER_ID]);
    foreach ($stmtModeSum->fetchAll(PDO::FETCH_NUM) as [$m, $sec]) {
        if (isset($modeSeconds[$m])) $modeSeconds[$m] = (int)$sec;
    }
    $chartDays = 26 * 7;
    $stmtDaily = $pdo->prepare("SELECT DATE(created_at) d, study_mode, SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ? AND created_at >= CURDATE() - INTERVAL {$chartDays} DAY GROUP BY d, study_mode");
    $stmtDaily->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $dailyByMode = [];
    foreach ($stmtDaily->fetchAll(PDO::FETCH_NUM) as [$d, $m, $sec]) {
        $dailyByMode[$d][$m] = ($dailyByMode[$d][$m] ?? 0) + (int)$sec;
    }
    $last30 = 0;
    for ($i = 0; $i < 30; $i++) {
        $d = date('Y-m-d', strtotime("-{$i} day"));
        $last30 += array_sum($dailyByMode[$d] ?? []);
    }
    // 一次補很多的上課時數（單筆超過 6 小時，通常是補以前累積的）不算進最近的速度
    $stmtBackfill = $pdo->prepare("SELECT COALESCE(SUM(duration_sec), 0) FROM study_logs WHERE target_lang = ? AND user_id = ? AND study_mode = 'class' AND duration_sec > 6 * 3600 AND created_at >= CURDATE() - INTERVAL 29 DAY");
    $stmtBackfill->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $last30 = max(0, $last30 - (int)$stmtBackfill->fetchColumn());
    $avgDailyMin = round($last30 / 30 / 60);
    $examDate = '2027-12-05'; // JLPT 12 月第一個星期日
    $daysToExam = max(0, (int)floor((strtotime($examDate) - strtotime(date('Y-m-d'))) / 86400));
    $hoursByExam = round($overallTotalHoursRaw + $last30 / 30 * $daysToExam / 3600);
    $etaDate = null;
    if ($last30 > 0 && $overallTotalSeconds < $targetSeconds) {
        $etaDate = date('Y-m', strtotime('+' . ceil(($targetSeconds - $overallTotalSeconds) / ($last30 / 30)) . ' day'));
    }
    // 依句子掌握估的程度（詳細在弱點分析頁）
    $sentenceLevel = null;
    try {
        $an = anCompute($pdo, CURRENT_LANG, CURRENT_USER_ID);
        $sentenceLevel = ['solid' => $an['estimate']['solid'], 'learning' => $an['estimate']['learning'], 'mature' => [], 'tagged' => $an['hasLevel'] && count($an['patterns']) > $an['untagged']];
        foreach (AN_SHOW_MODES as $m => $name) $sentenceLevel['mature'][$name] = $an['modeCards'][$m]['mature'];
        $L = $an['listening'];
        $sentenceLevel['listen'] = $L['total'] ? ['level' => $L['level'], 'next' => $L['next'], 'total' => $L['total'], 'rate' => round($L['correct'] / $L['total'] * 100), 'audioMin' => round(($L['audioSec'] ?? 0) / 60)] : null;
    } catch (Exception $e) {}
    // 學校上課時數（最近幾筆，可刪）
    $classRows = [];
    $stmtClass = $pdo->prepare("SELECT id, DATE(created_at) d, duration_sec FROM study_logs WHERE target_lang = ? AND user_id = ? AND study_mode = 'class' ORDER BY created_at DESC LIMIT 8");
    $stmtClass->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $classRows = $stmtClass->fetchAll();
    $studyChart = [
        'modes' => $chartModes,
        'modeSeconds' => $modeSeconds,
        'daily' => $dailyByMode,
        'days' => $chartDays,
        'today' => date('Y-m-d'),
        'target' => $targetHours,
        'hoursByExam' => CURRENT_LANG === 'ja' && $daysToExam > 0 ? $hoursByExam : null,
        'stages' => anStages(CURRENT_LANG),
        'sentenceLevel' => $sentenceLevel ?? null,
    ];

    // 🚀 備註：下方 $stmtTotal (總庫存句子) 屬於全系統共用資產，請「維持原本狀態」，不要加上 user_id 條件喔！
    $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM sentences WHERE target_lang = ?");
    $stmtTotal->execute([CURRENT_LANG]);
    $statTotal = (int)$stmtTotal->fetchColumn();

    $stmtHist = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.user_id = ?");
    $stmtHist->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $statHist = (int)$stmtHist->fetchColumn();

    $stmtTodayL = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.review_mode = 'listening' AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE()");
    $stmtTodayL->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $statTodayL = (int)$stmtTodayL->fetchColumn();
    // 聽解練習（listen.php）今天作答的題數
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM listening_logs WHERE user_id = ? AND target_lang = ? AND DATE(created_at) = CURDATE()");
        $st->execute([CURRENT_USER_ID, CURRENT_LANG]);
        $statTodayL += (int)$st->fetchColumn();
    } catch (PDOException $e) {}

    $stmtTodayS = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.review_mode = 'speaking' AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE()");
    $stmtTodayS->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $statTodayS = (int)$stmtTodayS->fetchColumn();

    $stmtTodayO = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.review_mode = 'output' AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE()");
    $stmtTodayO->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $statTodayO = (int)$stmtTodayO->fetchColumn();

    $stmtTodayF = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.review_mode = 'fsi' AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE()");
    $stmtTodayF->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $statTodayF = (int)$stmtTodayF->fetchColumn();
    // FSI 連續變換（fsi.php）今天作答的提示數
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM fsi_logs WHERE user_id = ? AND target_lang = ? AND DATE(created_at) = CURDATE()");
        $st->execute([CURRENT_USER_ID, CURRENT_LANG]);
        $statTodayF += (int)$st->fetchColumn();
    } catch (PDOException $e) {}

    $stmtTodayTotal = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE()");
    $stmtTodayTotal->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $statTodayTotal = (int)$stmtTodayTotal->fetchColumn();

    $stmtTodayNew = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.review_mode = ? AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE() AND DATE(u.created_at) = CURDATE()");
    $stmtTodayNew->execute([CURRENT_LANG, $currentMode, CURRENT_USER_ID]);
    $todayNewCount = (int)$stmtTodayNew->fetchColumn();

    $stmtTodayRev = $pdo->prepare("SELECT COUNT(DISTINCT u.sentence_id) FROM user_progress u INNER JOIN sentences s ON u.sentence_id = s.id WHERE s.target_lang = ? AND u.review_mode = ? AND u.user_id = ? AND DATE(u.last_reviewed_at) = CURDATE() AND DATE(u.created_at) < CURDATE()");
    $stmtTodayRev->execute([CURRENT_LANG, $currentMode, CURRENT_USER_ID]);
    $todayRevCount = (int)$stmtTodayRev->fetchColumn();

    $stmtStreak = $pdo->prepare("SELECT stat_date FROM daily_stats WHERE target_lang = ? AND study_mode = ? AND user_id = ? AND is_achieved = 1 ORDER BY stat_date DESC");
    $stmtStreak->execute([CURRENT_LANG, $currentMode, CURRENT_USER_ID]);
    $achievedDates = $stmtStreak->fetchAll(PDO::FETCH_COLUMN);

    $totalAchievedDays = count($achievedDates);
    $currentStreak = 0;
    $todayAchieved = false;

    if ($totalAchievedDays > 0) {
        $dateLookup = array_flip($achievedDates);
        $currentDateStr = date('Y-m-d');
        $yesterdayStr = date('Y-m-d', strtotime('-1 day'));

        if (isset($dateLookup[$currentDateStr])) {
            $todayAchieved = true;
            $currentStreak = 1;
            $d = 1;
            while (isset($dateLookup[date('Y-m-d', strtotime("-$d day"))])) { $currentStreak++; $d++; }
        } elseif (isset($dateLookup[$yesterdayStr])) {
            $currentStreak = 1;
            $d = 2;
            while (isset($dateLookup[date('Y-m-d', strtotime("-$d day"))])) { $currentStreak++; $d++; }
        }
    }
} catch (Exception $e) {
    // 發生錯誤時確保變數都有初始值，避免畫面噴白
    $modeTotalTimeDisplay = "0小時 0分";
    $overallTotalHours = 0;
    $progressPercent = 0;
    $listenTotalHours = "0.0";
    $speakTotalHours = "0.0";
    $outputTotalHours = "0.0";
    $fsiTotalHours = "0.0";
    $remainingHours = "600.0";
    $statTotal = $statHist = $statTodayL = $statTodayS = $statTodayO = $statTodayF = $statTodayTotal = 0;
    $todayNewCount = $todayRevCount = $totalAchievedDays = $currentStreak = 0;
    $todayAchieved = false;
}

$stmtL = $pdo->prepare("SELECT * FROM lessons WHERE target_lang = ? ORDER BY id ASC");
$stmtL->execute([CURRENT_LANG]);
$lessons = $stmtL->fetchAll();

// 定義各模式的「解鎖門檻 (Prerequisites)」與專屬過濾
$prereqSql = "";
if ($currentMode === 'listening') {
    // 聽力模式：只抓取一般母句，排除 FSI 變形題
    $prereqSql = " AND s.is_drill = 0 ";
} elseif ($currentMode === 'speaking') {
    // 口說模式：只抓取一般母句，取消聽力門檻，新卡片可直接練習
    $prereqSql = " AND s.is_drill = 0 "; 
} elseif ($currentMode === 'output') {
    // 輸出模式：口說最近練穩了才出（複習間隔已到 3 天以上，按困難會歸零），或口說按過「太簡單」封存
    $uidO = (int)CURRENT_USER_ID;
    $prereqSql = " AND s.is_drill = 0 AND (EXISTS (SELECT 1 FROM user_progress up_req WHERE up_req.sentence_id = s.id AND up_req.review_mode = 'speaking' AND up_req.interval_days >= 3 AND up_req.user_id = {$uidO})"
        . " OR EXISTS (SELECT 1 FROM sentence_archives sa_req WHERE sa_req.sentence_id = s.id AND sa_req.review_mode = 'speaking' AND sa_req.user_id = {$uidO})) ";
} elseif ($currentMode === 'fsi') {
    // FSI模式：這裡是變形題的唯一主場，只抓取變形題
    $prereqSql = " AND s.is_drill = 1 ";
}

// 排除目前使用者在「這個模式」封存的句子 (太簡單的句子不再出現，本課進度/待複習數也不計入)
// $currentMode 已經過白名單檢查，可以直接放進 SQL
$prereqSql .= " AND NOT EXISTS (SELECT 1 FROM sentence_archives sa WHERE sa.sentence_id = s.id AND sa.user_id = " . (int)CURRENT_USER_ID . " AND sa.review_mode = '{$currentMode}') ";

try {
    // 1. 本課總句數
    $stmtLT = $pdo->prepare("SELECT COUNT(*) FROM sentences s WHERE s.target_lang = ? {$lessonFilterSql} {$prereqSql}");
    $stmtLT->execute([CURRENT_LANG]);
    $lessonTotalCount = (int)$stmtLT->fetchColumn();

    // 2. 本課已複習句數
    $stmtLR = $pdo->prepare("
        SELECT COUNT(DISTINCT s.id) 
        FROM sentences s 
        JOIN user_progress u ON s.id = u.sentence_id 
        WHERE s.target_lang = ? AND u.review_mode = ? AND u.user_id = ? {$lessonFilterSql} {$prereqSql}
    ");
    $stmtLR->execute([CURRENT_LANG, $currentMode, CURRENT_USER_ID]);
    $lessonReviewedCount = (int)$stmtLR->fetchColumn();

    // 3. 剩餘未複習新卡片
    $lessonNewRemaining = max(0, $lessonTotalCount - $lessonReviewedCount);

    // 3.5 撈取「待複習卡片數量」
    $stmtDue = $pdo->prepare("
        SELECT COUNT(DISTINCT s.id) 
        FROM sentences s 
        JOIN user_progress u ON s.id = u.sentence_id 
        WHERE s.target_lang = ? AND u.review_mode = ? AND u.user_id = ?
        AND u.next_review_time <= NOW() 
        {$lessonFilterSql} {$prereqSql}
    ");
    $stmtDue->execute([CURRENT_LANG, $currentMode, CURRENT_USER_ID]);
    $dueReviewCount = (int)$stmtDue->fetchColumn();

    // 封存的句子數 (目前模式、目前選的課程範圍)
    $archivedCount = 0;
    try {
        $stmtArc = $pdo->prepare("SELECT COUNT(DISTINCT s.id) FROM sentences s JOIN sentence_archives sa ON sa.sentence_id = s.id WHERE sa.user_id = ? AND sa.review_mode = ? AND s.target_lang = ? {$lessonFilterSql}");
        $stmtArc->execute([CURRENT_USER_ID, $currentMode, CURRENT_LANG]);
        $archivedCount = (int)$stmtArc->fetchColumn();
    } catch (Exception $e) {}

    // 4. 撈取今日累積學習時數 (總和)
    $stmtTodayTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ? AND DATE(created_at) = CURDATE()");
    $stmtTodayTime->execute([CURRENT_LANG, CURRENT_USER_ID]);
    $todaySeconds = (int)$stmtTodayTime->fetchColumn();
    $todayByMode = ['listening' => 0, 'speaking' => 0, 'output' => 0, 'fsi' => 0, 'drill' => 0, 'speech' => 0, 'vocab' => 0, 'class' => 0];
    $stBM = $pdo->prepare("SELECT study_mode, SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND user_id = ? AND DATE(created_at) = CURDATE() GROUP BY study_mode");
    $stBM->execute([CURRENT_LANG, CURRENT_USER_ID]);
    foreach ($stBM->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) if (isset($todayByMode[$k])) $todayByMode[$k] = (int)$v;
    // 「現在先做什麼」建議卡
    require_once __DIR__ . '/coach_lib.php';
    $coachD = coachData($pdo, CURRENT_LANG, CURRENT_USER_ID, ['speaking' => $statTodayS ?? 0, 'output' => $statTodayO ?? 0], $todayByMode, DEBT_THRESHOLD);
    $coach = coachAdvice($coachD);
    
    $h = str_pad(floor($todaySeconds / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad(floor(($todaySeconds % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $sec = str_pad($todaySeconds % 60, 2, '0', STR_PAD_LEFT);
    $todayTotalTimeDisplay = "{$h}:{$m}:{$sec}";

} catch (Exception $e) {
    $lessonTotalCount = $lessonReviewedCount = $lessonNewRemaining = $dueReviewCount = 0;
    $todayTotalTimeDisplay = "00:00:00";
}

try {
    // 撈取應複習的舊卡片 (加入 AND u.user_id = ?)
    $sqlReview = "SELECT s.*, u.next_review_time, u.ease_factor, u.interval_days, u.dictation_passed, u.repetitions, u.last_reviewed_at FROM sentences s JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = ? WHERE u.next_review_time <= NOW() AND s.target_lang = ? AND u.user_id = ? {$lessonFilterSql} {$prereqSql} ORDER BY u.next_review_time ASC LIMIT 15";
    $stmt = $pdo->prepare($sqlReview);
    $stmt->execute([$currentMode, CURRENT_LANG, CURRENT_USER_ID]);
    $reviewCards = $stmt->fetchAll();

    $neededNewCards = 20 - count($reviewCards);

    // 新卡上限：有選課程 (例如考前衝某課) 時不限制；選「全部課程」時每天每個模式最多 DAILY_NEW_LIMIT 張，
    // 待複習超過 DEBT_THRESHOLD 句時暫停新卡，先把舊的複習完 (還債模式)
    $newCardNotice = '';
    if (empty($filterLessonIds)) {
        $newLeftToday = max(0, DAILY_NEW_LIMIT - (int)($todayNewCount ?? 0));
        if (($dueReviewCount ?? 0) > DEBT_THRESHOLD) {
            $newLeftToday = 0;
            $newCardNotice = "待複習有 {$dueReviewCount} 句，先暫停新卡，把舊的複習完再說。想衝某一課的話，選那一課就不受限制。";
        } elseif ($newLeftToday === 0) {
            $newCardNotice = '今天「全部課程」的新卡已達 ' . DAILY_NEW_LIMIT . ' 張上限，明天再繼續。想衝某一課的話，選那一課就不受限制。';
        }
        $neededNewCards = min($neededNewCards, $newLeftToday);
    }

    $newCards = [];
    if ($neededNewCards > 0) {
        // 撈取新卡片 (加入 AND u.user_id = ? 到 LEFT JOIN 的條件中)
        $sqlNew = "SELECT s.*, NULL as next_review_time, NULL as ease_factor, NULL as interval_days, NULL as dictation_passed, NULL as repetitions, NULL as last_reviewed_at FROM sentences s LEFT JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = ? AND u.user_id = ? WHERE u.id IS NULL AND s.target_lang = ? {$lessonFilterSql} {$prereqSql} ORDER BY s.id ASC LIMIT ";
        // 全部課程的口說、輸出：多抓一些候選，先出含有「這個模式還沒練過的課本句型」的句子，每個句型輪流一句
        $byPattern = empty($filterLessonIds) && in_array($currentMode, ['speaking', 'output'], true);
        $stmt = $pdo->prepare($sqlNew . ($byPattern ? 400 : (int)$neededNewCards));
        $stmt->execute([$currentMode, CURRENT_USER_ID, CURRENT_LANG]);
        $newCards = $stmt->fetchAll();
        if ($byPattern) {
            require_once __DIR__ . '/coverage_lib.php';
            $newCards = cvPickNewCards($pdo, $currentMode, CURRENT_USER_ID, CURRENT_LANG, $newCards, $neededNewCards);
        }
    }

    $sentences = array_merge($reviewCards, $newCards);
    shuffle($sentences);
    attachCandidateWords($pdo, $sentences);
    // 輸出模式：有 AI 換情境的題目就用新題（看過的不再出），沒有的在頁面載入後背景出題
    $outputReady = false;
    if ($currentMode === 'output') {
        require_once __DIR__ . '/output_lib.php';
        $outputReady = ovReady($pdo);
        $picked = ovPick($pdo, CURRENT_USER_ID, array_column($sentences, 'id'));
        foreach ($sentences as &$s) $s['variant'] = $picked[(int)$s['id']] ?? null;
        unset($s);
    }

} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}
?>