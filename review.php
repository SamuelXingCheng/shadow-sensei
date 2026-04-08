<?php
require_once 'db.php';

// 🚀 處理背景發送的「儲存學習時數」請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_time') {
    $lang = $_POST['target_lang'] ?? 'ja';
    $mode = $_POST['study_mode'] ?? 'listening';
    $duration = intval($_POST['duration_sec'] ?? 0);

    // 只有大於 5 秒的學習才記錄，避免誤觸產生垃圾資料
    if ($duration > 5) {
        try {
            $stmt = $pdo->prepare("INSERT INTO study_logs (target_lang, study_mode, duration_sec) VALUES (?, ?, ?)");
            $stmt->execute([$lang, $mode, $duration]);
        } catch (Exception $e) {
            // 背景執行，不需 echo 錯誤
        }
    }
    exit; 
}

// 處理背景發送的「單句完成統計」請求 (更新每日達標紀錄)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'log_stat') {
    $lang = $_POST['target_lang'] ?? 'ja';
    $mode = $_POST['study_mode'] ?? 'listening';
    try {
        $stmt = $pdo->prepare("
            INSERT INTO daily_stats (stat_date, target_lang, study_mode, practiced_count, is_achieved) 
            VALUES (CURDATE(), ?, ?, 1, 0) 
            ON DUPLICATE KEY UPDATE 
            practiced_count = practiced_count + 1,
            is_achieved = IF(practiced_count >= 20, 1, is_achieved)
        ");
        $stmt->execute([$lang, $mode]);
    } catch (Exception $e) {}
    exit;
}

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

$currentMode = $_GET['mode'] ?? 'listening'; 
if (!in_array($currentMode, ['speaking', 'listening'])) {
    $currentMode = 'listening';
}

$modeNameTw = ($currentMode === 'listening') ? '聽力' : '口說';

// 取得精準統計數據 
try {
    $stmtModeTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = ?");
    $stmtModeTime->execute([CURRENT_LANG, $currentMode]);
    $modeTotalSeconds = (int)$stmtModeTime->fetchColumn();
    $modeTotalHours = floor($modeTotalSeconds / 3600);
    $modeTotalMinutes = floor(($modeTotalSeconds % 3600) / 60);
    $modeTotalTimeDisplay = "{$modeTotalHours}小時 {$modeTotalMinutes}分";

    $stmtOverallTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ?");
    $stmtOverallTime->execute([CURRENT_LANG]);
    $overallTotalSeconds = (int)$stmtOverallTime->fetchColumn();
    $overallTotalHoursRaw = $overallTotalSeconds / 3600;
    $overallTotalHours = floor($overallTotalHoursRaw);
    
    $stmtListenTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'listening'");
    $stmtListenTime->execute([CURRENT_LANG]);
    $listenTotalHours = number_format((int)$stmtListenTime->fetchColumn() / 3600, 1);

    $stmtSpeakTime = $pdo->prepare("SELECT SUM(duration_sec) FROM study_logs WHERE target_lang = ? AND study_mode = 'speaking'");
    $stmtSpeakTime->execute([CURRENT_LANG]);
    $speakTotalHours = number_format((int)$stmtSpeakTime->fetchColumn() / 3600, 1);

    $targetHours = 600;
    $targetSeconds = $targetHours * 3600;
    $progressPercent = min(100, round(($overallTotalSeconds / $targetSeconds) * 100, 2));
    $remainingHours = max(0, number_format($targetHours - $overallTotalHoursRaw, 1));

    $stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM sentences WHERE target_lang = ?");
    $stmtTotal->execute([CURRENT_LANG]);
    $statTotal = (int)$stmtTotal->fetchColumn();

    $stmtHist = $pdo->prepare("
        SELECT COUNT(DISTINCT u.sentence_id) 
        FROM user_progress u 
        INNER JOIN sentences s ON u.sentence_id = s.id 
        WHERE s.target_lang = ?
    ");
    $stmtHist->execute([CURRENT_LANG]);
    $statHist = (int)$stmtHist->fetchColumn();

    $stmtTodayL = $pdo->prepare("
        SELECT COUNT(DISTINCT u.sentence_id) 
        FROM user_progress u 
        INNER JOIN sentences s ON u.sentence_id = s.id 
        WHERE s.target_lang = ? 
          AND u.review_mode = 'listening' 
          AND DATE(u.last_reviewed_at) = CURDATE()
    ");
    $stmtTodayL->execute([CURRENT_LANG]);
    $statTodayL = (int)$stmtTodayL->fetchColumn();

    $stmtTodayS = $pdo->prepare("
        SELECT COUNT(DISTINCT u.sentence_id) 
        FROM user_progress u 
        INNER JOIN sentences s ON u.sentence_id = s.id 
        WHERE s.target_lang = ? 
          AND u.review_mode = 'speaking' 
          AND DATE(u.last_reviewed_at) = CURDATE()
    ");
    $stmtTodayS->execute([CURRENT_LANG]);
    $statTodayS = (int)$stmtTodayS->fetchColumn();

    $stmtTodayTotal = $pdo->prepare("
        SELECT COUNT(DISTINCT u.sentence_id) 
        FROM user_progress u 
        INNER JOIN sentences s ON u.sentence_id = s.id 
        WHERE s.target_lang = ? 
          AND DATE(u.last_reviewed_at) = CURDATE()
    ");
    $stmtTodayTotal->execute([CURRENT_LANG]);
    $statTodayTotal = (int)$stmtTodayTotal->fetchColumn();

    // 本日任務統計
    $stmtTodayNew = $pdo->prepare("
        SELECT COUNT(DISTINCT u.sentence_id) 
        FROM user_progress u 
        INNER JOIN sentences s ON u.sentence_id = s.id 
        WHERE s.target_lang = ? 
          AND u.review_mode = ? 
          AND DATE(u.last_reviewed_at) = CURDATE()
          AND DATE(u.created_at) = CURDATE()
    ");
    $stmtTodayNew->execute([CURRENT_LANG, $currentMode]);
    $todayNewCount = (int)$stmtTodayNew->fetchColumn();

    $stmtTodayRev = $pdo->prepare("
        SELECT COUNT(DISTINCT u.sentence_id) 
        FROM user_progress u 
        INNER JOIN sentences s ON u.sentence_id = s.id 
        WHERE s.target_lang = ? 
          AND u.review_mode = ? 
          AND DATE(u.last_reviewed_at) = CURDATE()
          AND DATE(u.created_at) < CURDATE()
    ");
    $stmtTodayRev->execute([CURRENT_LANG, $currentMode]);
    $todayRevCount = (int)$stmtTodayRev->fetchColumn();

    // 連續達標演算法
    $stmtStreak = $pdo->prepare("SELECT stat_date FROM daily_stats WHERE target_lang = ? AND study_mode = ? AND is_achieved = 1 ORDER BY stat_date DESC");
    $stmtStreak->execute([CURRENT_LANG, $currentMode]);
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
            while (isset($dateLookup[date('Y-m-d', strtotime("-$d day"))])) {
                $currentStreak++;
                $d++;
            }
        } elseif (isset($dateLookup[$yesterdayStr])) {
            $currentStreak = 1;
            $d = 2;
            while (isset($dateLookup[date('Y-m-d', strtotime("-$d day"))])) {
                $currentStreak++;
                $d++;
            }
        }
    }

} catch (Exception $e) {
    $modeTotalTimeDisplay = "0小時 0分";
    $overallTotalHours = 0;
    $progressPercent = 0;
    $listenTotalHours = "0.0";
    $speakTotalHours = "0.0";
    $remainingHours = "600.0";
    $statTotal = $statHist = $statTodayL = $statTodayS = $statTodayTotal = 0;
    $todayNewCount = $todayRevCount = $totalAchievedDays = $currentStreak = 0;
    $todayAchieved = false;
}

$stmtL = $pdo->prepare("SELECT * FROM lessons WHERE target_lang = ? ORDER BY id ASC");
$stmtL->execute([CURRENT_LANG]);
$lessons = $stmtL->fetchAll();

$filterLessonId = isset($_GET['lesson_id']) ? (int)$_GET['lesson_id'] : 0;
$lessonFilterSql = $filterLessonId > 0 ? " AND s.lesson_id = " . $pdo->quote($filterLessonId) : "";

try {
    $listenReqSql = "";
    if ($currentMode === 'speaking') {
        $listenReqSql = " AND EXISTS (SELECT 1 FROM user_progress up_l WHERE up_l.sentence_id = s.id AND up_l.review_mode = 'listening') ";
    }

    $sqlReview = "
        SELECT s.*, u.next_review_time, u.ease_factor, u.interval_days, u.dictation_passed, u.repetitions 
        FROM sentences s 
        JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = ?
        WHERE u.next_review_time <= NOW() AND s.target_lang = ? {$lessonFilterSql} {$listenReqSql}
        ORDER BY u.next_review_time ASC 
        LIMIT 15
    ";
    $stmt = $pdo->prepare($sqlReview);
    $stmt->execute([$currentMode, CURRENT_LANG]);
    $reviewCards = $stmt->fetchAll();

    $neededNewCards = 20 - count($reviewCards);
    $newCards = [];
    
    if ($neededNewCards > 0) {
        $sqlNew = "
            SELECT s.*, NULL as next_review_time, NULL as ease_factor, NULL as interval_days, NULL as dictation_passed, NULL as repetitions 
            FROM sentences s 
            LEFT JOIN user_progress u ON s.id = u.sentence_id AND u.review_mode = ?
            WHERE u.id IS NULL AND s.target_lang = ? {$lessonFilterSql} {$listenReqSql}
            ORDER BY s.id ASC 
            LIMIT " . (int)$neededNewCards;
        $stmt = $pdo->prepare($sqlNew);
        $stmt->execute([$currentMode, CURRENT_LANG]);
        $newCards = $stmt->fetchAll();
    }

    $sentences = array_merge($reviewCards, $newCards);
    shuffle($sentences);

} catch (Exception $e) {
    die("資料庫讀取失敗：" . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>智能複習 - 語言加強中心</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3;
            --success-color: #00875a; --danger-color: #de350b;  
            --bg-color: #f4f5f7; --card-bg: #ffffff;
            --text-main: #172b4d; --text-muted: #5e6c84;
            --border-color: #dfe1e6;
            
            --btn-again: #de350b; --btn-hard: #ff991f;   
            --btn-good: #00875a; --btn-easy: #00b8d9;   
        }

        body { 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background-color: var(--bg-color); color: var(--text-main);
            margin: 0; padding: 0; display: flex; flex-direction: column; min-height: 100vh;
            -webkit-tap-highlight-color: transparent; /* 防止連點高亮 */
        }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(9, 30, 66, 0.03); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 650px; margin: 0 auto; padding: 24px 20px; flex-grow: 1; display: flex; flex-direction: column; width: 100%; box-sizing: border-box; }

        .goal-panel { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 16px 20px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); }
        .goal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .goal-title { font-size: 0.95rem; font-weight: 600; color: var(--text-main); }
        .goal-stats { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; }
        .goal-progress-track { width: 100%; height: 10px; background: #ebecf0; border-radius: 6px; overflow: hidden; }
        .goal-progress-fill { height: 100%; background: linear-gradient(90deg, #0052cc, #00b8d9); border-radius: 6px; transition: width 1s ease-in-out; }

        .mission-panel { display: flex; gap: 12px; margin-bottom: 24px; flex-wrap: wrap; }
        .mission-box { flex: 1; min-width: 150px; background: white; border: 1px solid var(--border-color); padding: 12px 16px; border-radius: 6px; box-shadow: 0 1px 3px rgba(9,30,66,0.03); transition: border-color 0.3s; }
        .mission-label { display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 8px; }

        .stats-panel { display: flex; background: var(--card-bg); padding: 16px; border-radius: 6px; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(9, 30, 66, 0.04); justify-content: space-between; text-align: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
        .stat-item { flex: 1; min-width: 80px; }
        .stat-num { font-size: 1.25rem; font-weight: 700; color: var(--primary-color); }
        .stat-lbl { font-size: 0.75rem; color: var(--text-muted); font-weight: 600; margin-top: 4px; }

        .header { margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-end; }
        .header h2 { margin: 0; font-size: 1.25rem; display: flex; align-items: center; gap: 12px; }
        .progress-badge { font-size: 0.85rem; font-weight: 600; background: #e9f2ff; color: var(--primary-color); padding: 4px 10px; border-radius: 12px; }
        
        .filters { display: flex; gap: 10px; margin-bottom: 20px; }
        .mode-switch { display: flex; background: #ebecf0; border-radius: 6px; padding: 4px; flex: 1; }
        .mode-btn { flex: 1; text-align: center; padding: 8px 0; font-size: 0.95rem; font-weight: 600; color: var(--text-muted); text-decoration: none; border-radius: 4px; transition: 0.2s; user-select: none; }
        .mode-btn.active { background: white; color: var(--primary-color); box-shadow: 0 1px 2px rgba(9,30,66,0.08); pointer-events: none; }
        
        .lesson-selector { padding: 8px 12px; border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.9rem; font-weight: 500; color: var(--text-main); outline: none; cursor: pointer; flex: 1; }

        .flashcard { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; flex-grow: 1; display: flex; flex-direction: column; justify-content: center; align-items: center; cursor: pointer; box-shadow: 0 4px 12px rgba(9, 30, 66, 0.04); padding: 40px 30px; text-align: center; position: relative; transition: all 0.2s ease; -webkit-tap-highlight-color: transparent; min-height: 280px; }
        
        .instruction { position: absolute; top: 16px; left: 20px; font-size: 0.85rem; color: #a5adba; font-weight: 600; letter-spacing: 0.05em; pointer-events: none; }
        .history-badge { position: absolute; top: 16px; right: 20px; font-size: 0.8rem; background: #ebecf0; color: var(--text-muted); padding: 4px 8px; border-radius: 4px; font-weight: 600; pointer-events: none; }

        .content-jp-plain { font-size: 2rem; font-weight: 600; margin-bottom: 15px; color: var(--text-main); display: none; }
        .content-jp-html { font-size: 2rem; font-weight: 600; margin-bottom: 15px; display: none; }
        .content-tw { font-size: 1.1rem; color: var(--text-muted); margin-top: 20px; display: none; border-top: 1px dashed var(--border-color); padding-top: 20px; width: 100%; }
        
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.5em; font-weight: 500; color: var(--primary-color); letter-spacing: 0; }

        .dictation-wrapper { position: relative; width: 100%; max-width: 400px; margin-top: 20px; display: none; margin-left: auto; margin-right: auto; }
        .dictation-box { width: 100%; box-sizing: border-box; padding: 12px 40px 12px 12px; font-size: 1.1rem; border: 1px dashed var(--border-color); border-radius: 4px; resize: none; text-align: center; outline: none; transition: 0.2s; background: #fafbfc; margin-top: 0; }
        .dictation-box:focus { border-color: var(--primary-color); background: white; }
        .clear-btn { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: #ebecf0; border: none; border-radius: 50%; width: 24px; height: 24px; color: var(--text-muted); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1rem; line-height: 1; transition: 0.2s; padding: 0; -webkit-tap-highlight-color: transparent;}

        .tool-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 30px; justify-content: center; width: 100%; z-index: 10; }
        .btn-tool { background: white; border: 1px solid var(--border-color); padding: 8px 16px; border-radius: 4px; color: var(--text-main); cursor: pointer; font-size: 0.9rem; font-weight: 600; transition: transform 0.1s, filter 0.1s, background 0.2s; -webkit-tap-highlight-color: transparent;}
        .btn-record { border-color: var(--primary-color); color: var(--primary-color); background: #e9f2ff; }
        .btn-record.recording { background: var(--danger-color); color: white; border-color: var(--danger-color); animation: pulse 1.5s infinite; }
        
        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.7; } 100% { opacity: 1; } }

        .segment-container { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; justify-content: center; width: 100%; display: none; z-index: 10; }
        .btn-segment { background: #fafbfc; border: 1px dashed var(--border-color); padding: 6px 14px; border-radius: 4px; color: var(--text-muted); font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: transform 0.1s, filter 0.1s, background 0.2s; -webkit-tap-highlight-color: transparent;}

        /* 聽寫切換按鈕 */
        .dictation-toggle-panel { margin-top: 24px; margin-bottom: 12px; display: flex; justify-content: center; display: none; }
        .dictation-toggle-group { display: inline-flex; border: 1px solid var(--border-color); border-radius: 4px; overflow: hidden; }
        .dictation-toggle-btn { padding: 8px 16px; border: none; background: white; color: var(--text-muted); font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: transform 0.1s, filter 0.1s, background 0.2s; -webkit-tap-highlight-color: transparent;}
        .dictation-toggle-btn:first-child { border-right: 1px solid var(--border-color); }
        .dictation-toggle-btn.active.pass { background: var(--success-color); color: white; }
        .dictation-toggle-btn.active.fail { background: var(--danger-color); color: white; }

        /* 難度評分按鈕 */
        .srs-panel { margin-top: 10px; display: flex; gap: 10px; justify-content: space-between; display: none; }
        .srs-btn { flex: 1; padding: 14px 0; border: none; border-radius: 4px; color: white; font-weight: 600; font-size: 0.95rem; cursor: pointer; transition: transform 0.1s, filter 0.1s; -webkit-tap-highlight-color: transparent;}
        .btn-again { background-color: var(--btn-again); }
        .btn-hard { background-color: var(--btn-hard); }
        .btn-good { background-color: var(--btn-good); }
        .btn-easy { background-color: var(--btn-easy); }

        .end-screen { display: none; flex-direction: column; align-items: center; justify-content: center; height: 100%; text-align: center; }
        .btn-primary { background: var(--primary-color); color: white; padding: 12px 24px; border: none; border-radius: 4px; font-weight: 600; font-size: 1rem; cursor: pointer; text-decoration: none; margin-top: 20px; transition: transform 0.1s, filter 0.1s; -webkit-tap-highlight-color: transparent;}

        .inline-timer { display: flex; align-items: center; gap: 12px; background: #fff; padding: 6px 12px; border-radius: 24px; border: 1px solid var(--border-color); box-shadow: 0 2px 4px rgba(9, 30, 66, 0.04); transition: transform 0.3s, border-color 0.3s; }
        .timer-display { font-size: 1.15rem; font-weight: 700; color: var(--text-main); font-family: monospace; font-variant-numeric: tabular-nums; width: 95px; text-align: center; }
        
        /* 🚀 恢復所有計時器按鈕 CSS */
        .timer-btn { border: none; border-radius: 16px; padding: 4px 14px; font-weight: 600; font-size: 0.85rem; cursor: pointer; color: #fff; transition: transform 0.1s, filter 0.1s; outline: none; -webkit-tap-highlight-color: transparent;}
        .btn-start { background: var(--success-color); display: block; }
        .btn-pause { background: #ff991f; display: none; }
        .btn-stop { background: var(--danger-color); display: none; }
        .btn-discard { background: #a5adba; color: #172b4d; display: none; }
        .status-dot { width: 10px; height: 10px; background: #ccc; border-radius: 50%; display: inline-block; }
        .status-dot.active { background: var(--danger-color); animation: pulse 1.5s infinite; }

        /* =========================================
           🚀 iOS / Safari Hover 雙擊 Bug 終極解法
           ========================================= */
        @media (hover: hover) {
            .nav-link:hover { color: var(--primary-color); font-weight: 600; }
            .mode-btn:hover:not(.active) { background: #dfe1e6; }
            .flashcard:hover { border-color: var(--primary-color); }
            .clear-btn:hover { background: var(--danger-color); color: white; }
            .btn-tool:hover { background: #fafbfc; border-color: #c1c7d0; }
            .btn-segment:hover { border-color: var(--primary-color); color: var(--primary-color); background: white; }
            .srs-btn:hover { filter: brightness(0.9); }
            .dictation-toggle-btn:hover { filter: brightness(0.95); }
            .btn-primary:hover { background: var(--primary-hover); }
            .btn-start:hover { background: #006644; }
            .btn-pause:hover { background: #e2871b; }
            .btn-stop:hover { background: #bf2600; }
            .btn-discard:hover { background: #dfe1e6; }
        }

        /* 觸控專用的實體按壓回饋，一觸即發 */
        .srs-btn:active, .dictation-toggle-btn:active, .btn-tool:active, .btn-segment:active, .btn-primary:active, .timer-btn:active, .clear-btn:active {
            transform: scale(0.95);
            filter: brightness(0.85);
        }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; padding: 4px 0; }
            .filters { flex-direction: column; }
            .srs-panel { flex-wrap: wrap; }
            .srs-btn { flex: 1 1 calc(50% - 10px); }
            .header { flex-direction: column; align-items: flex-start; gap: 16px; }
            .inline-timer { align-self: flex-start; flex-wrap: wrap; }
            .stats-panel { justify-content: flex-start; }
            .stat-item { flex: 1 1 40%; margin-bottom: 8px; }
            .goal-header { flex-direction: column; align-items: flex-start; gap: 4px; }
            .instruction { position: static; margin-bottom: 10px; text-align: center; }
            .history-badge { position: static; display: inline-block; margin-bottom: 15px; }
        }
    </style>
</head>
<body ontouchstart=""> 

    <nav class="navbar">
        <div class="navbar-brand">
            語言加強中心
            <div style="display: inline-flex; background: #ebecf0; border-radius: 4px; margin-left: 16px; font-size: 0.8rem; overflow: hidden; vertical-align: middle;">
                <a href="?mode=<?= $currentMode ?>&lesson_id=<?= $filterLessonId ?>&set_lang=ja" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'ja' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'ja' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'ja' ? '600' : '500' ?>;">日文</a>
                <a href="?mode=<?= $currentMode ?>&lesson_id=<?= $filterLessonId ?>&set_lang=en" style="padding: 4px 10px; text-decoration: none; color: <?= CURRENT_LANG === 'en' ? 'white' : 'var(--text-muted)' ?>; background: <?= CURRENT_LANG === 'en' ? 'var(--primary-color)' : 'transparent' ?>; font-weight: <?= CURRENT_LANG === 'en' ? '600' : '500' ?>;">英文</a>
            </div>
        </div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= $waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">逐句特訓</a>
            <a href="review.php" class="nav-link active">智能複習</a>
            <a href="vocab_manager.php" class="nav-link">單字管理</a>
            <a href="audio_manager.php" class="nav-link">句子管理</a>
        </div>
    </nav>

    <div class="container">
        
        <div class="goal-panel">
            <div class="goal-header">
                <span class="goal-title">長期目標：語言 600 小時精通計畫</span>
                <span class="goal-stats"><?= $overallTotalHours ?> / 600.0 小時 (<?= $progressPercent ?>%)</span>
            </div>
            <div class="goal-progress-track">
                <div class="goal-progress-fill" style="width: <?= $progressPercent ?>%;"></div>
            </div>
            <div style="display: flex; justify-content: space-between; margin-top: 10px; font-size: 0.8rem; color: var(--text-muted); font-weight: 600;">
                <span>聽力輸入：<?= $listenTotalHours ?> 小時</span>
                <span>口說輸出：<?= $speakTotalHours ?> 小時</span>
                <span>距離達標剩餘：<?= $remainingHours ?> 小時</span>
            </div>
        </div>

        <div class="mission-panel">
            <div class="mission-box">
                <div class="mission-label">
                    <span>本日特訓：學習新句</span>
                    <span id="goal-new-text" style="color: <?= $todayNewCount >= 5 ? 'var(--success-color)' : 'var(--text-main)' ?>;">
                        <?= min(5, $todayNewCount) ?> / 5 <?= $todayNewCount >= 5 ? ' [已達標]' : '' ?>
                    </span>
                </div>
                <div class="goal-progress-track" style="background: #f4f5f7;">
                    <div id="goal-new-bar" class="goal-progress-fill" style="width: <?= min(100, ($todayNewCount/5)*100) ?>%; background: <?= $todayNewCount >= 5 ? 'var(--success-color)' : 'var(--primary-color)' ?>;"></div>
                </div>
            </div>
            <div class="mission-box">
                <div class="mission-label">
                    <span>本日特訓：舊句複習</span>
                    <span id="goal-rev-text" style="color: <?= $todayRevCount >= 15 ? 'var(--success-color)' : 'var(--text-main)' ?>;">
                        <?= min(15, $todayRevCount) ?> / 15 <?= $todayRevCount >= 15 ? ' [已達標]' : '' ?>
                    </span>
                </div>
                <div class="goal-progress-track" style="background: #f4f5f7;">
                    <div id="goal-rev-bar" class="goal-progress-fill" style="width: <?= min(100, ($todayRevCount/15)*100) ?>%; background: <?= $todayRevCount >= 15 ? 'var(--success-color)' : 'var(--primary-color)' ?>;"></div>
                </div>
            </div>
            <div class="mission-box" id="streak-box" style="<?= $currentStreak > 0 ? 'border-color: var(--success-color);' : '' ?>">
                <div class="mission-label">
                    <span id="streak-title" style="<?= $currentStreak > 0 ? 'color: var(--success-color);' : '' ?>">連續達標 (20句)</span>
                    <span id="streak-text" style="color: var(--text-main); font-weight: 700;"><?= $currentStreak ?> 天 (總計 <?= $totalAchievedDays ?> 天)</span>
                </div>
                <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 4px;">目前 <?= $modeNameTw ?> 模式專屬紀錄</div>
            </div>
        </div>

        <div class="stats-panel">
            <div class="stat-item">
                <div class="stat-num"><?= $statTotal ?></div>
                <div class="stat-lbl">總庫存句子</div>
            </div>
            <div class="stat-item">
                <div class="stat-num"><?= $statHist ?></div>
                <div class="stat-lbl">歷史已複習</div>
            </div>
            <div class="stat-item">
                <div class="stat-num" id="stat-today-l"><?= $statTodayL ?></div>
                <div class="stat-lbl">今日聽力數</div>
            </div>
            <div class="stat-item">
                <div class="stat-num" id="stat-today-s"><?= $statTodayS ?></div>
                <div class="stat-lbl">今日口說數</div>
            </div>
        </div>

        <div class="header">
            <div>
                <h2>
                    特訓場
                    <span class="progress-badge" id="progress-indicator">今日已練: <?= $statTodayTotal ?> 句</span>
                </h2>
                <div style="font-size: 0.85rem; color: var(--primary-color); font-weight: 600; margin-top: 6px;">
                    <?= $modeNameTw ?>歷史總時數：<?= $modeTotalTimeDisplay ?>
                </div>
            </div>
            
            <div class="inline-timer" id="inlineTimer">
                <span id="statusDot" class="status-dot"></span>
                <span id="timerDisplay" class="timer-display">00:00:00</span>
                <button id="btnStartTimer" class="timer-btn btn-start" onclick="startTimer()">開始</button>
                <button id="btnPauseTimer" class="timer-btn btn-pause" onclick="pauseTimer()">暫停</button>
                <button id="btnStopTimer" class="timer-btn btn-stop" onclick="stopAndSaveTimer()">結算</button>
                <button id="btnDiscardTimer" class="timer-btn btn-discard" onclick="discardTimer()">放棄</button>
            </div>
        </div>

        <div class="filters">
            <div class="mode-switch">
                <a href="?mode=listening&lesson_id=<?= $filterLessonId ?>" class="mode-btn <?= $currentMode === 'listening' ? 'active' : '' ?>">聽力模式 (優先)</a>
                <a href="?mode=speaking&lesson_id=<?= $filterLessonId ?>" class="mode-btn <?= $currentMode === 'speaking' ? 'active' : '' ?>">口說模式</a>
            </div>
            
            <select class="lesson-selector" onchange="window.location.href='?mode=<?= $currentMode ?>&lesson_id='+this.value">
                <option value="0">全部課程混合複習</option>
                <?php foreach ($lessons as $lesson): ?>
                    <option value="<?= $lesson['id'] ?>" <?= $lesson['id'] == $filterLessonId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($lesson['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="flashcard end-screen" id="end-screen">
            <h2 style="margin: 0; color: var(--text-main);">此回合訓練完成！</h2>
            <p style="color: var(--text-muted); margin-bottom: 0;">演算法已更新您的記憶曲線。</p>
            <a href="review.php?mode=<?= $currentMode ?>&lesson_id=<?= $filterLessonId ?>" class="btn-primary">再來一組 (繼續學習 20 句)</a>
        </div>

        <div class="flashcard" id="card-area" onclick="advanceCardState(event)">
            <div class="instruction" id="instruction-text">系統載入中...</div>
            <div class="history-badge" id="historical-status">新卡片</div>
            
            <div class="content-jp-plain" id="ui-jp-plain"></div>
            <div class="content-jp-html" id="ui-jp-html"></div>
            
            <div class="dictation-wrapper" id="dictation-wrapper">
                <textarea id="dictation-box" class="dictation-box" rows="2" placeholder="請輸入您聽到的<?= $langName ?>..." onclick="event.stopPropagation()"></textarea>
                <button class="clear-btn" onclick="clearDictation(event)">&times;</button>
            </div>
            
            <div class="content-tw" id="ui-tw"></div>
            
            <div class="tool-bar" onclick="event.stopPropagation()">
                <button class="btn-tool" onclick="playAudio(1.0)">原音播放</button>
                <button class="btn-tool" onclick="playAudio(0.75)">慢速播放</button>
                <button class="btn-tool btn-record" id="btn-record" onclick="toggleRecord()">開始錄音</button>
            </div>

            <div id="segment-container" class="segment-container" onclick="event.stopPropagation()"></div>
        </div>

        <div id="dictation-toggle-panel" class="dictation-toggle-panel">
            <div class="dictation-toggle-group">
                <button type="button" id="btn-dict-pass" class="dictation-toggle-btn active pass" onclick="setDictationState(1)">2 錯字以內 (通過)</button>
                <button type="button" id="btn-dict-fail" class="dictation-toggle-btn" onclick="setDictationState(0)">3 錯字以上 (失敗)</button>
            </div>
        </div>

        <div class="srs-panel" id="srs-panel">
            <button class="srs-btn btn-again" onclick="submitRating(1)">困難</button>
            <button class="srs-btn btn-hard"  onclick="submitRating(2)">勉強</button>
            <button class="srs-btn btn-good"  onclick="submitRating(3)">流利</button>
            <button class="srs-btn btn-easy"  onclick="submitRating(4)">太簡單</button>
        </div>
    </div>

    <script>
        let timerInterval = null;
        let secondsElapsed = 0;
        let isTracking = false;
        let hasAnswered = false; 

        let todayPracticedCount = <?= $statTodayTotal ?>;
        let todayLCount = <?= $statTodayL ?>;
        let todaySCount = <?= $statTodayS ?>;

        let todayNewCount = <?= $todayNewCount ?>;
        let todayRevCount = <?= $todayRevCount ?>;
        let currentStreak = <?= $currentStreak ?>;
        let totalAchievedDays = <?= $totalAchievedDays ?>;
        let todayAchieved = <?= $todayAchieved ? 'true' : 'false' ?>;
        let totalTodayCombined = todayNewCount + todayRevCount;
        
        const displayEl = document.getElementById('timerDisplay');
        const btnStartTimer = document.getElementById('btnStartTimer');
        const btnPauseTimer = document.getElementById('btnPauseTimer');
        const btnStopTimer = document.getElementById('btnStopTimer');
        const btnDiscardTimer = document.getElementById('btnDiscardTimer');
        const statusDot = document.getElementById('statusDot');
        const inlineTimerEl = document.getElementById('inlineTimer');

        function formatTime(totalSeconds) {
            const h = String(Math.floor(totalSeconds / 3600)).padStart(2, '0');
            const m = String(Math.floor((totalSeconds % 3600) / 60)).padStart(2, '0');
            const s = String(totalSeconds % 60).padStart(2, '0');
            return `${h}:${m}:${s}`;
        }

        function startTimer() {
            if (isTracking) return;
            isTracking = true;
            
            btnStartTimer.style.display = 'none';
            btnPauseTimer.style.display = 'block';
            btnStopTimer.style.display = 'block';
            btnDiscardTimer.style.display = 'block';
            statusDot.classList.add('active');

            timerInterval = setInterval(() => {
                secondsElapsed++;
                displayEl.innerText = formatTime(secondsElapsed);
            }, 1000);
        }

        function pauseTimer() {
            if (!isTracking) return;
            
            clearInterval(timerInterval);
            isTracking = false;
            
            btnStartTimer.innerText = '繼續';
            btnStartTimer.style.display = 'block';
            btnPauseTimer.style.display = 'none';
            statusDot.classList.remove('active');
        }

        function discardTimer() {
            if (confirm('確定要放棄這段時間的紀錄嗎？時間將歸零且不會寫入資料庫。')) {
                clearInterval(timerInterval);
                isTracking = false;
                hasAnswered = false;
                secondsElapsed = 0;
                displayEl.innerText = formatTime(0);
                
                btnStartTimer.innerText = '開始';
                btnStartTimer.style.display = 'block';
                btnPauseTimer.style.display = 'none';
                btnStopTimer.style.display = 'none';
                btnDiscardTimer.style.display = 'none';
                statusDot.classList.remove('active');
            }
        }

        function stopAndSaveTimer(isAsync = true) {
            // 防護：如果沒計時也沒時間，直接略過
            if (!isTracking && secondsElapsed === 0) return; 
            
            clearInterval(timerInterval);
            isTracking = false;
            const finalSeconds = secondsElapsed;
            
            secondsElapsed = 0;
            displayEl.innerText = formatTime(0);
            btnStartTimer.innerText = '開始';
            btnStartTimer.style.display = 'block';
            btnPauseTimer.style.display = 'none';
            btnStopTimer.style.display = 'none';
            btnDiscardTimer.style.display = 'none';
            statusDot.classList.remove('active');

            if (finalSeconds < 5) return;

            const formData = new FormData();
            formData.append('action', 'save_time');
            formData.append('target_lang', '<?= CURRENT_LANG ?>');
            formData.append('study_mode', '<?= $currentMode ?>');
            formData.append('duration_sec', finalSeconds);

            if (isAsync) {
                fetch('review.php', { method: 'POST', body: formData })
                    .then(() => { window.location.reload(); });
            } else {
                navigator.sendBeacon('review.php', formData);
            }
        }

        document.addEventListener("visibilitychange", function() {
            if (document.hidden && (isTracking || secondsElapsed > 0)) stopAndSaveTimer(false);
        });

        window.addEventListener("beforeunload", function() {
            if (isTracking || secondsElapsed > 0) stopAndSaveTimer(false);
        });
    </script>

    <script>
        const sentences = <?= json_encode($sentences) ?>;
        const currentMode = "<?= $currentMode ?>";
        const currentLang = "<?= CURRENT_LANG ?>";
        
        let currentIndex = 0;
        let cardState = 0; 
        let currentDictationPassed = 1;
        
        const globalAudioPlayer = new Audio();
        let isRecording = false;
        let mediaRecorder = null;
        let audioChunks = [];
        let userAudioUrl = null;

        let practicedThisSessionTotal = [];
        let practicedThisSessionL = [];
        let practicedThisSessionS = [];

        function clearDictation(e) {
            e.stopPropagation();
            if(!isTracking) startTimer();
            const dictBox = document.getElementById('dictation-box');
            dictBox.value = '';
            dictBox.focus();
        }

        window.onload = () => {
            if (sentences.length > 0) {
                loadCard(currentIndex);
            } else {
                document.getElementById('card-area').style.display = 'none';
                document.getElementById('srs-panel').style.display = 'none';
                document.getElementById('dictation-toggle-panel').style.display = 'none';
                document.getElementById('end-screen').style.display = 'flex';
                let msg = '目前指定的範圍內，沒有需要複習或新學的卡片了。';
                if (currentMode === 'speaking') {
                    msg = '口說模式需先在「聽力模式」完成學習後才會解鎖。若目前無卡片，請切換至聽力模式進行訓練。';
                }
                document.getElementById('end-screen').innerHTML = `
                    <h2 style="margin: 0; color: var(--text-main);">太棒了！</h2>
                    <p style="color: var(--text-muted); padding: 0 20px;">${msg}</p>
                `;
            }
        };

        function setupChunks(text) {
            let chunks = [];
            if (currentLang === 'en') {
                let rawChunks = text.split(/(?<=[.,?!;:]\s*)/g).map(c => c.trim()).filter(c => c.length > 0);
                rawChunks.forEach(rawChunk => {
                    let wordCount = rawChunk.split(/\s+/).length;
                    if (wordCount > 4) {
                        let subChunks = rawChunk.split(/(?=\b(?:and|but|or|because|so|that|which|who|where|when|if|although|while|to|for|with|in|on|at|about|as)\b)/ig);
                        let currentStr = "";
                        for (let i = 0; i < subChunks.length; i++) {
                            let piece = subChunks[i].trim();
                            currentStr += (currentStr.length > 0 ? " " : "") + piece;
                            let currentWordCount = currentStr.trim().split(/\s+/).length;
                            if (i === subChunks.length - 1 || currentWordCount >= 3) {
                                chunks.push(currentStr.trim());
                                currentStr = "";
                            }
                        }
                    } else {
                        chunks.push(rawChunk);
                    }
                });
            } else {
                let rawChunks = text.split(/(?<=[、。？！\s　])/g).map(c => c.trim()).filter(c => c.length > 0);
                if (rawChunks.length === 1 && text.length > 10) {
                    let subChunks = text.split(/(?<=[はがをにでて])/g);
                    let currentStr = "";
                    for (let i = 0; i < subChunks.length; i++) {
                        currentStr += subChunks[i];
                        if (i === subChunks.length - 1 || currentStr.length >= 3) {
                            chunks.push(currentStr.trim());
                            currentStr = "";
                        }
                    }
                    chunks = chunks.filter(c => c.length > 0);
                } else {
                    chunks = rawChunks;
                }
            }

            const container = document.getElementById('segment-container');
            container.innerHTML = '';
            if (chunks.length > 1) {
                chunks.forEach((chunk, idx) => {
                    const btn = document.createElement('button');
                    btn.className = 'btn-segment';
                    btn.innerText = `段落 ${idx + 1}`;
                    btn.title = chunk; 
                    btn.onclick = (e) => { 
                        e.stopPropagation(); 
                        if(!isTracking) startTimer();
                        playAudio(1.0, chunk); 
                    };
                    container.appendChild(btn);
                });
                container.style.display = 'flex';
            } else {
                container.style.display = 'none';
            }
        }

        function loadCard(index) {
            document.getElementById('progress-indicator').innerText = `今日已練: ${todayPracticedCount} 句 (本輪 ${index + 1}/${sentences.length})`;
            
            cardState = 0;
            setDictationState(1);
            resetRecordState();
            
            const dictBox = document.getElementById('dictation-box');
            if(dictBox) dictBox.value = '';

            setupChunks(sentences[index].jp_plain);
            updateUIState();
            
            playAudio(1.0);

            if(index === 0 && !isTracking) {
                if (inlineTimerEl) {
                    inlineTimerEl.style.transform = 'scale(1.05)';
                    inlineTimerEl.style.borderColor = 'var(--primary-color)';
                    setTimeout(() => {
                        inlineTimerEl.style.transform = 'scale(1)';
                        inlineTimerEl.style.borderColor = 'var(--border-color)';
                    }, 1000);
                }
            }
        }

        function advanceCardState(e) {
            if(!isTracking) startTimer();

            if (e.target.closest('.tool-bar') || e.target.closest('.segment-container') || e.target.closest('#dictation-wrapper') || e.target.closest('.inline-timer') || e.target.closest('.srs-panel') || e.target.closest('.dictation-toggle-panel')) return;

            if (currentMode === 'speaking') {
                if (cardState === 0) cardState = 1; 
                else if (cardState === 1) cardState = 2; 
            } else if (currentMode === 'listening') {
                if (cardState === 0) cardState = 1; 
            }
            updateUIState();
        }

        function setDictationState(passed) {
            currentDictationPassed = passed;
            const btnPass = document.getElementById('btn-dict-pass');
            const btnFail = document.getElementById('btn-dict-fail');
            
            if (passed === 1) {
                btnPass.classList.add('active', 'pass');
                btnFail.classList.remove('active', 'fail');
            } else {
                btnPass.classList.remove('active', 'pass');
                btnFail.classList.add('active', 'fail');
            }
        }

        function updateGoalProgressUI() {
            const newUI = Math.min(5, todayNewCount);
            const revUI = Math.min(15, todayRevCount);
            
            const textNew = document.getElementById('goal-new-text');
            const barNew = document.getElementById('goal-new-bar');
            textNew.innerText = `${newUI} / 5 ${todayNewCount >= 5 ? ' [已達標]' : ''}`;
            textNew.style.color = todayNewCount >= 5 ? 'var(--success-color)' : 'var(--text-main)';
            barNew.style.width = `${(newUI/5)*100}%`;
            barNew.style.background = todayNewCount >= 5 ? 'var(--success-color)' : 'var(--primary-color)';

            const textRev = document.getElementById('goal-rev-text');
            const barRev = document.getElementById('goal-rev-bar');
            textRev.innerText = `${revUI} / 15 ${todayRevCount >= 15 ? ' [已達標]' : ''}`;
            textRev.style.color = todayRevCount >= 15 ? 'var(--success-color)' : 'var(--text-main)';
            barRev.style.width = `${(revUI/15)*100}%`;
            barRev.style.background = todayRevCount >= 15 ? 'var(--success-color)' : 'var(--primary-color)';
        }

        function updateUIState() {
            const s = sentences[currentIndex];
            const uiPlain = document.getElementById('ui-jp-plain');
            const uiHtml = document.getElementById('ui-jp-html');
            const uiTw = document.getElementById('ui-tw');
            const dictWrapper = document.getElementById('dictation-wrapper');
            const inst = document.getElementById('instruction-text');
            const segmentContainer = document.getElementById('segment-container'); 
            const srsPanel = document.getElementById('srs-panel');
            const dictTogglePanel = document.getElementById('dictation-toggle-panel');
            const historyBadge = document.getElementById('historical-status');
            
            let historyText = "新卡片";
            if (s.ease_factor !== null) {
                const ease = parseFloat(s.ease_factor).toFixed(1);
                let diffStatus = "練習中";
                if (ease < 2.0) diffStatus = "困難";
                else if (ease > 2.6) diffStatus = "熟練";

                if (currentMode === 'listening') {
                    const dictStatus = (s.dictation_passed == 1) ? "通過" : "失敗";
                    historyText = `記憶: ${diffStatus} (${ease}) | 聽寫: ${dictStatus}`;
                } else {
                    historyText = `記憶: ${diffStatus} (${ease})`;
                }
            }
            historyBadge.innerText = historyText;

            uiPlain.style.display = 'none'; uiHtml.style.display = 'none'; uiTw.style.display = 'none'; 
            dictWrapper.style.display = 'none';

            if (segmentContainer.hasChildNodes()) {
                segmentContainer.style.display = 'flex';
            } else {
                segmentContainer.style.display = 'none';
            }

            srsPanel.style.display = 'flex';

            if (currentMode === 'speaking') {
                dictTogglePanel.style.display = 'none';

                if (cardState === 0) {
                    inst.innerText = `【盲說階段】請聽音跟讀 (點擊畫面顯示${currentLang === 'ja' ? '漢字' : '文字'})`;
                } else if (cardState === 1) {
                    inst.innerText = `【${currentLang === 'ja' ? '漢字' : '文字'}提示】(點擊畫面顯示完整解析)`;
                    uiPlain.innerText = s.jp_plain;
                    uiPlain.style.display = 'block';
                } else if (cardState === 2) {
                    inst.innerText = "【核對與評分】請依據您的順暢度進行評估";
                    uiHtml.innerHTML = s.jp_html; 
                    uiTw.innerText = s.tw_translation;
                    uiHtml.style.display = 'block'; 
                    uiTw.style.display = 'block'; 
                }
            } else if (currentMode === 'listening') {
                dictTogglePanel.style.display = 'flex';

                if (cardState === 0) {
                    inst.innerText = "【聽寫階段】請聽音並輸入內容 (點擊空白處看解答)";
                    dictWrapper.style.display = 'block';
                    document.getElementById('dictation-box').readOnly = false;
                    // 🚀 已移除 focus()，徹底阻止手機鍵盤自動彈出
                } else if (cardState === 1) {
                    inst.innerText = "【核對與評分】請核對聽寫結果並評估難度";
                    uiHtml.innerHTML = s.jp_html; 
                    uiTw.innerText = s.tw_translation;
                    dictWrapper.style.display = 'block'; 
                    document.getElementById('dictation-box').readOnly = true; 
                    uiHtml.style.display = 'block'; 
                    uiTw.style.display = 'block'; 
                }
            }
            
            // 強制零延遲平順置底
            setTimeout(() => window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' }), 50);
        }

        async function playAudio(speed = 1.0, customText = null) {
            if(!isTracking) startTimer();
            const textToPlay = customText || sentences[currentIndex].jp_plain;
            const formData = new FormData();
            formData.append('text', textToPlay);
            formData.append('lang', '<?= TTS_LANG_CODE ?>');
            try {
                const res = await fetch('api.php', { method: 'POST', body: formData });
                const data = await res.json();
                globalAudioPlayer.src = data.audioUrl;
                globalAudioPlayer.playbackRate = speed;
                globalAudioPlayer.play().catch(e => console.log(e));
            } catch (err) { console.error("語音載入失敗", err); }
        }

        async function toggleRecord() {
            if(!isTracking) startTimer();
            const btn = document.getElementById('btn-record');
            if (userAudioUrl && !isRecording) {
                const originalText = btn.innerText; btn.innerText = "播放中...";
                const audio = new Audio(userAudioUrl);
                audio.onended = () => { btn.innerText = "播放錄音"; }; audio.play(); return;
            }
            if (isRecording) {
                mediaRecorder.stop(); isRecording = false; btn.classList.remove('recording'); return;
            }
            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                audioChunks = []; mediaRecorder = new MediaRecorder(stream);
                mediaRecorder.ondataavailable = e => { if (e.data.size > 0) audioChunks.push(e.data); };
                mediaRecorder.onstop = () => {
                    const blob = new Blob(audioChunks, { type: 'audio/webm' });
                    if (userAudioUrl) URL.revokeObjectURL(userAudioUrl);
                    userAudioUrl = URL.createObjectURL(blob);
                    btn.innerText = "播放錄音"; stream.getTracks().forEach(t => t.stop());
                };
                mediaRecorder.start(); isRecording = true; btn.innerText = "結束錄音"; btn.classList.add('recording');
            } catch (e) { alert("麥克風存取失敗。"); }
        }

        function resetRecordState() {
            const btn = document.getElementById('btn-record');
            if (isRecording && mediaRecorder) mediaRecorder.stop();
            isRecording = false;
            if (userAudioUrl) URL.revokeObjectURL(userAudioUrl);
            userAudioUrl = null;
            btn.innerText = "開始錄音"; btn.classList.remove('recording');
        }

        function submitRating(score) {
            if(!isTracking) startTimer();
            hasAnswered = true; 
            
            const s = sentences[currentIndex];
            globalAudioPlayer.pause();
            
            if (!practicedThisSessionTotal.includes(s.id)) {
                practicedThisSessionTotal.push(s.id);
                todayPracticedCount++;
                
                if (s.ease_factor === null) {
                    todayNewCount++;
                } else {
                    todayRevCount++;
                }
                
                totalTodayCombined++;
                document.getElementById('progress-indicator').innerText = `今日已練: ${totalTodayCombined} 句`;
                updateGoalProgressUI();

                const statData = new FormData();
                statData.append('action', 'log_stat');
                statData.append('target_lang', currentLang);
                statData.append('study_mode', currentMode);
                fetch('review.php', { method: 'POST', body: statData });

                if (totalTodayCombined >= 20 && !todayAchieved) {
                    todayAchieved = true;
                    currentStreak++;
                    totalAchievedDays++;
                    document.getElementById('streak-text').innerText = `${currentStreak} 天 (總計 ${totalAchievedDays} 天)`;
                    document.getElementById('streak-box').style.borderColor = 'var(--success-color)';
                    document.getElementById('streak-title').style.color = 'var(--success-color)';
                }
            }

            if (currentMode === 'listening') {
                if (!practicedThisSessionL.includes(s.id)) {
                    practicedThisSessionL.push(s.id);
                    todayLCount++;
                    document.getElementById('stat-today-l').innerText = todayLCount;
                }
            } else {
                if (!practicedThisSessionS.includes(s.id)) {
                    practicedThisSessionS.push(s.id);
                    todaySCount++;
                    document.getElementById('stat-today-s').innerText = todaySCount;
                }
            }

            const formData = new FormData();
            formData.append('sentence_id', s.id);
            formData.append('score', score);
            formData.append('mode', currentMode);
            formData.append('dictation_passed', currentMode === 'listening' ? currentDictationPassed : 1);

            fetch('srs_api.php', { method: 'POST', body: formData }).catch(e => console.error(e));

            currentIndex++;
            if (currentIndex < sentences.length) {
                loadCard(currentIndex);
            } else {
                document.getElementById('card-area').style.display = 'none';
                document.getElementById('srs-panel').style.display = 'none';
                document.getElementById('dictation-toggle-panel').style.display = 'none';
                document.getElementById('end-screen').style.display = 'flex';
                if(isTracking || secondsElapsed > 0) stopAndSaveTimer(true);
            }
        }
    </script>
</body>
</html>