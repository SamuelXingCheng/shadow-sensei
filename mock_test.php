<?php
// mock_test.php
require_once 'db.php';
$config = require 'config.php';
require_once 'AiService.php';

// 1. 處理實戰測驗交卷
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_exam') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $examId = (int)$_POST['exam_id'];
        $userAnswers = json_decode($_POST['answers'], true);
        
        if ($examId <= 0 || !is_array($userAnswers)) throw new Exception("無效的測驗資料。");

        $stmt = $pdo->prepare("SELECT id, correct_option FROM mock_questions WHERE exam_id = ?");
        $stmt->execute([$examId]);
        $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalQuestions = count($questions);
        $correctCount = 0;
        $detailedResults = [];

        foreach ($questions as $q) {
            $qId = $q['id'];
            $correctOpt = (string)$q['correct_option'];
            $userOpt = isset($userAnswers[$qId]) ? (string)$userAnswers[$qId] : null;

            $isCorrect = ($userOpt === $correctOpt);
            if ($isCorrect) $correctCount++;

            $detailedResults[$qId] = [
                'user_answer' => $userOpt,
                'is_correct' => $isCorrect
            ];
        }

        $score = $totalQuestions > 0 ? round(($correctCount / $totalQuestions) * 100) : 0;

        $insertStmt = $pdo->prepare("INSERT INTO mock_results (user_id, exam_id, total_score, user_answers_json) VALUES (?, ?, ?, ?)");
        $insertStmt->execute([CURRENT_USER_ID, $examId, $score, json_encode($detailedResults, JSON_UNESCAPED_UNICODE)]);

        echo json_encode(['success' => true, 'score' => $score, 'correct_count' => $correctCount, 'total' => $totalQuestions, 'message' => '測驗完成，成績已寫入資料庫。']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// 2. 處理刷題模式的 SRS 記憶曲線儲存
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_mock_srs') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $qId = (int)$_POST['q_id'];
        $score = (int)$_POST['score']; 
        $userId = CURRENT_USER_ID;

        $stmt = $pdo->prepare("SELECT * FROM mock_user_progress WHERE question_id = ? AND user_id = ?");
        $stmt->execute([$qId, $userId]);
        $progress = $stmt->fetch(PDO::FETCH_ASSOC);

        $easeFactor = $progress ? (float)$progress['ease_factor'] : 2.5;
        $intervalDays = $progress ? (int)$progress['interval_days'] : 0;
        $repetitions = $progress ? (int)$progress['repetitions'] : 0;
        $isMastered = 0;

        if ($score === 1) { 
            $repetitions = 0; $intervalDays = 0; $easeFactor -= 0.2;
        } elseif ($score === 2) { 
            $intervalDays = $intervalDays > 0 ? (int)ceil($intervalDays * 1.2) : 1;
            $easeFactor -= 0.15;
        } elseif ($score === 3) { 
            if ($repetitions === 0) $intervalDays = 1;
            elseif ($repetitions === 1) $intervalDays = 3;
            else $intervalDays = (int)ceil($intervalDays * $easeFactor);
            $repetitions++;
        } elseif ($score === 4) { 
            $isMastered = 1; 
            $intervalDays = 9999; 
            $easeFactor += 0.15;
        }

        $easeFactor = max(1.3, $easeFactor);
        $nextReviewTime = date('Y-m-d H:i:s', strtotime("+{$intervalDays} days"));

        if ($progress) {
            $upd = $pdo->prepare("UPDATE mock_user_progress SET ease_factor=?, interval_days=?, repetitions=?, next_review_time=?, last_reviewed_at=NOW(), is_mastered=? WHERE id=?");
            $upd->execute([$easeFactor, $intervalDays, $repetitions, $nextReviewTime, $isMastered, $progress['id']]);
        } else {
            $ins = $pdo->prepare("INSERT INTO mock_user_progress (user_id, question_id, ease_factor, interval_days, repetitions, next_review_time, last_reviewed_at, is_mastered) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)");
            $ins->execute([$userId, $qId, $easeFactor, $intervalDays, $repetitions, $nextReviewTime, $isMastered]);
        }

        echo json_encode(['success' => true]);
    } catch(Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// 3. 取得「完美句」的輔助函數 
function getPerfectSentence($q) {
    $options = json_decode($q['options_json'], true);
    $correctAnswer = $options[(int)$q['correct_option']] ?? '';
    $cleanAnswer = preg_replace('/^[A-Z]\.\s*/', '', $correctAnswer);
    $questionText = $q['question_text'] ?? '';
    $section = $q['section'];

    if (in_array($section, ['grammar', 'kanji'])) {
        $replaced = preg_replace('/[（\(]\s*[）\)]/u', $cleanAnswer, $questionText);
        return ($replaced !== $questionText) ? $replaced : ($questionText . " " . $cleanAnswer);
    } elseif ($section === 'listening_response') {
        $cleanContext = preg_replace('/^[A-Z男女人]+[:：]\s*/mu', '', $q['context_text']);
        return $cleanContext . " " . $cleanAnswer;
    } elseif ($section === 'picture') {
        return $cleanAnswer;
    } else {
        return $questionText . " 正解は、" . $cleanAnswer;
    }
}

// 4. 手動收藏至特訓庫
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_favorite_sentence') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $qId = (int)$_POST['q_id'];
        $stmt = $pdo->prepare("SELECT * FROM mock_questions WHERE id = ?");
        $stmt->execute([$qId]);
        $q = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$q) throw new Exception("無法取得題目資料。");

        $userName = (CURRENT_USER_ID === 1) ? '管理員' : '使用者';
        $lessonTitle = "模擬考精選句 ({$userName})";
        
        $stmtL = $pdo->prepare("SELECT id FROM lessons WHERE title = ? AND target_lang = ?");
        $stmtL->execute([$lessonTitle, CURRENT_LANG]);
        $lessonId = $stmtL->fetchColumn();

        if (!$lessonId) {
            $stmtInsL = $pdo->prepare("INSERT INTO lessons (target_lang, title, description, status) VALUES (?, ?, '手動收藏的模擬考原題精選', 1)");
            $stmtInsL->execute([CURRENT_LANG, $lessonTitle]);
            $lessonId = $pdo->lastInsertId();
        }

        $perfectSentence = getPerfectSentence($q);
        // 修正為深色模式友善的變數
        $jp_html = "<div style='font-size:0.85em;color:var(--text-muted);margin-bottom:4px;font-weight:600;'>[測驗精選] " . htmlspecialchars($q['question_text']) . "</div><div style='color:var(--text-main);'>" . htmlspecialchars($perfectSentence) . "</div>";
        $tw_trans = $q['ai_explanation'];

        $stmtInsS = $pdo->prepare("INSERT INTO sentences (lesson_id, target_lang, jp_html, jp_plain, tw_translation, is_drill) VALUES (?, ?, ?, ?, ?, 0)");
        $stmtInsS->execute([$lessonId, CURRENT_LANG, $jp_html, $perfectSentence, $tw_trans]);

        echo json_encode(['success' => true, 'message' => "已收藏至「{$lessonTitle}」。"]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// 5. AI 智能生成衍生特訓句 (僅預覽)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'generate_error_drills') {
    header('Content-Type: application/json; charset=utf-8');
    set_time_limit(150);
    try {
        $qId = (int)$_POST['q_id'];
        $stmt = $pdo->prepare("SELECT * FROM mock_questions WHERE id = ?");
        $stmt->execute([$qId]);
        $q = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$q) throw new Exception("無法取得題目資料。");

        $perfectSentence = getPerfectSentence($q);
        $customPrompt = "這是一道學生答錯的日文檢定題，原題解析為：「{$q['ai_explanation']}」。請嚴格針對此解析中提到的【核心文法或單字】進行解構，並生成 3 句生活實用的衍生練習句。";
        
        $aiService = new AiService($config);
        $aiResult = $aiService->analyzeSentence($perfectSentence, $customPrompt, 3);
        
        if (!isset($aiResult['practice_sentences']) || !is_array($aiResult['practice_sentences'])) {
            throw new Exception("AI 生成格式異常。");
        }

        echo json_encode(['success' => true, 'sentences' => $aiResult['practice_sentences']]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// 6. 儲存使用者勾選的衍生特訓句
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_selected_drills') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $sentences = json_decode($_POST['sentences'], true);
        if (!is_array($sentences) || count($sentences) === 0) throw new Exception("未選擇任何句子。");

        $userName = (CURRENT_USER_ID === 1) ? '管理員' : '使用者';
        $lessonTitle = "模擬考衍生特訓 ({$userName})";
        
        $stmtL = $pdo->prepare("SELECT id FROM lessons WHERE title = ? AND target_lang = ?");
        $stmtL->execute([$lessonTitle, CURRENT_LANG]);
        $lessonId = $stmtL->fetchColumn();

        if (!$lessonId) {
            $stmtInsL = $pdo->prepare("INSERT INTO lessons (target_lang, title, description, status) VALUES (?, ?, 'AI 針對模擬考錯題自動生成的衍生特訓句', 1)");
            $stmtInsL->execute([CURRENT_LANG, $lessonTitle]);
            $lessonId = $pdo->lastInsertId();
        }

        $insertedCount = 0;
        $stmtInsS = $pdo->prepare("INSERT INTO sentences (lesson_id, target_lang, jp_html, jp_plain, tw_translation, is_drill) VALUES (?, ?, ?, ?, ?, 0)");
        foreach ($sentences as $ps) {
            $jp_html = "<div style='font-size:0.85em;color:var(--text-muted);margin-bottom:4px;font-weight:600;'>[衍生特訓] 針對弱點延伸</div><div style='color:var(--text-main);'>" . $ps['jp_html'] . "</div>";
            $stmtInsS->execute([$lessonId, CURRENT_LANG, $jp_html, $ps['jp_plain'], $ps['tw']]);
            $insertedCount++;
        }

        echo json_encode(['success' => true, 'message' => "已成功將 {$insertedCount} 句特訓句匯入「{$lessonTitle}」。"]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$examId = isset($_GET['exam_id']) ? (int)$_GET['exam_id'] : 0;
$mode = isset($_GET['mode']) && in_array($_GET['mode'], ['practice', 'exam']) ? $_GET['mode'] : 'exam';

if ($examId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM mock_exams WHERE id = ?");
    $stmt->execute([$examId]);
    $exam = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$exam) die("查無此測驗卷。");

    $questions = [];
    if ($mode === 'practice') {
        $stmtDue = $pdo->prepare("SELECT q.* FROM mock_questions q JOIN mock_user_progress p ON q.id = p.question_id WHERE q.exam_id = ? AND p.user_id = ? AND p.next_review_time <= NOW() AND p.is_mastered = 0 ORDER BY p.next_review_time ASC");
        $stmtDue->execute([$examId, CURRENT_USER_ID]);
        $dueQ = $stmtDue->fetchAll(PDO::FETCH_ASSOC);

        $stmtNew = $pdo->prepare("SELECT q.* FROM mock_questions q LEFT JOIN mock_user_progress p ON q.id = p.question_id AND p.user_id = ? WHERE q.exam_id = ? AND p.id IS NULL ORDER BY q.sort_order ASC, q.id ASC");
        $stmtNew->execute([CURRENT_USER_ID, $examId]);
        $newQ = $stmtNew->fetchAll(PDO::FETCH_ASSOC);

        $questions = array_merge($dueQ, $newQ);
    } else {
        $stmtQ = $pdo->prepare("SELECT * FROM mock_questions WHERE exam_id = ? ORDER BY sort_order ASC, id ASC");
        $stmtQ->execute([$examId]);
        $questions = $stmtQ->fetchAll(PDO::FETCH_ASSOC);
    }
    $questionsJson = json_encode($questions, JSON_UNESCAPED_UNICODE);
} else {
    $exams = $pdo->query("SELECT * FROM mock_exams ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>測驗執行中心 - 語言加強中心</title>
    <style>
        :root { 
            /* 深色模式變數 */
            --primary-color: #63b3ed;     /* 亮藍色 */
            --primary-hover: #90cdf4;
            --secondary-color: #cbd5e0;
            --success-color: #48bb78;     /* 柔和綠 */
            --danger-color: #f56565;      /* 柔和紅 */
            
            --bg-color: #1a202c;          /* 網頁主背景 (深灰) */
            --card-bg: #2d3748;           /* 卡片背景 (稍淺) */
            --box-bg: #232b38;            /* 解析與文章區塊背景 */
            --item-bg: #2d3748;           /* 按鈕與列表預設背景 */
            --item-hover-bg: #3a4759;     /* 按鈕 Hover 背景 */
            
            --text-main: #e2e8f0;         /* 主要文字 (灰白) */
            --text-muted: #a0aec0;        /* 次要文字 (淺灰) */
            --border-color: #4a5568;      /* 邊框顏色 */
            
            --btn-hard: #d69e2e;
            --btn-easy: #4299e1;
            
            /* 選項狀態顏色 */
            --option-selected-bg: #2a4365;
            --option-selected-text: #90cdf4;
            --option-correct-bg: #22543d;
            --option-correct-text: #9ae6b4;
            --option-wrong-bg: #742a2a;
            --option-wrong-text: #feb2b2;
        }
        
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 20px; line-height: 1.6; }
        .container { max-width: 800px; margin: 0 auto; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 32px; box-shadow: 0 4px 6px rgba(0,0,0,0.3); margin-bottom: 24px; }
        
        .navbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; background: var(--card-bg); padding: 16px 24px; border-radius: 6px; border: 1px solid var(--border-color); font-weight: 500; }
        .navbar a { text-decoration: none; color: var(--text-muted); font-size: 0.95rem; margin-right: 15px; transition: color 0.2s; }
        .navbar a:hover { color: var(--primary-color); }
        .navbar a.active { color: var(--primary-color); font-weight: 600; }
        
        .btn { padding: 10px 20px; border: none; border-radius: 4px; cursor: pointer; font-weight: 500; font-size: 0.95rem; transition: filter 0.2s, background 0.2s; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
        .btn:hover { filter: brightness(1.1); }
        .btn:disabled { background: #4a5568; color: #a0aec0; cursor: not-allowed; }
        .btn-primary { background: var(--primary-color); color: #1a202c; font-weight: 600; }
        .btn-success { background: var(--success-color); color: #1a202c; font-weight: 600; }
        .btn-outline { background: transparent; border: 1px solid var(--border-color); color: var(--text-main); }
        .btn-outline:hover { background: var(--item-hover-bg); }
        
        .exam-list-item { display: flex; justify-content: space-between; align-items: center; padding: 16px; border: 1px solid var(--border-color); border-radius: 6px; margin-bottom: 12px; background: var(--item-bg); transition: 0.2s; }
        .exam-list-item:hover { border-color: var(--primary-color); background: var(--item-hover-bg); }

        .q-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding-bottom: 16px; border-bottom: 1px solid var(--border-color); }
        .q-meta { font-size: 0.9rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; }
        
        .context-box { background: var(--box-bg); border-left: 4px solid var(--primary-color); padding: 16px; margin-bottom: 24px; font-size: 0.95rem; white-space: pre-wrap; line-height: 1.6; display: none; border-radius: 4px; }
        .question-text { font-size: 1.15rem; font-weight: 600; margin-bottom: 24px; color: var(--text-main); }
        
        .options-grid { display: flex; flex-direction: column; gap: 12px; }
        .option-btn { text-align: left; padding: 16px; font-size: 1rem; background: var(--item-bg); border: 1px solid var(--border-color); border-radius: 6px; cursor: pointer; transition: 0.2s; color: var(--text-main); font-weight: 400; }
        .option-btn:hover:not(:disabled) { border-color: var(--primary-color); background: var(--item-hover-bg); }
        
        .option-btn.selected { border-color: var(--primary-color); background: var(--option-selected-bg); color: var(--option-selected-text); font-weight: 600; }
        .option-btn.correct { border-color: var(--success-color); background: var(--option-correct-bg); color: var(--option-correct-text); font-weight: 600; }
        .option-btn.wrong { border-color: var(--danger-color); background: var(--option-wrong-bg); color: var(--option-wrong-text); font-weight: 600; }
        .option-btn:disabled { cursor: default; }

        .explanation-box { background: var(--box-bg); border: 1px solid var(--border-color); padding: 20px; border-radius: 6px; margin-top: 24px; display: none; }
        .explanation-title { color: var(--primary-color); font-weight: 600; margin-bottom: 12px; font-size: 0.95rem; }
        .action-panel { display: flex; gap: 10px; margin-top: 16px; padding-top: 16px; border-top: 1px dashed var(--border-color); flex-wrap: wrap; }

        .audio-btn { background: var(--box-bg); color: var(--primary-color); border: 1px solid var(--border-color); border-radius: 4px; padding: 6px 12px; font-size: 0.85rem; font-weight: 500; cursor: pointer; display: inline-flex; align-items: center; transition: 0.2s; margin-left: 12px; }
        .audio-btn:hover { background: var(--primary-color); color: #1a202c; border-color: var(--primary-color); }
        .audio-btn.playing { background: var(--danger-color); color: #fff; border-color: var(--danger-color); }

        .controls { display: flex; justify-content: space-between; align-items: center; margin-top: 32px; padding-top: 24px; border-top: 1px solid var(--border-color); }
        
        .srs-panel { display: none; gap: 10px; flex-grow: 1; justify-content: flex-end; }
        .srs-btn { padding: 12px 0; border: none; border-radius: 4px; color: white; font-weight: 600; font-size: 0.95rem; cursor: pointer; flex: 1; max-width: 150px; text-align: center; transition: 0.2s; }
        .srs-btn:hover { filter: brightness(1.1); }
        .btn-hard { background-color: var(--btn-hard); color: #1a202c; }
        .btn-good { background-color: var(--success-color); color: #1a202c; }
        .btn-easy { background-color: var(--btn-easy); color: #1a202c; }

        .preview-list { background: var(--box-bg); padding: 16px; border: 1px solid var(--border-color); border-radius: 6px; margin-top: 16px; display: none; }
        .preview-item { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px dashed var(--border-color); }
        .preview-item:last-child { margin-bottom: 0; padding-bottom: 0; border-bottom: none; }
        .preview-item input[type="checkbox"] { margin-top: 4px; width: 16px; height: 16px; cursor: pointer; accent-color: var(--primary-color); }

        .result-screen { text-align: center; display: none; }
        .score-circle { width: 100px; height: 100px; border-radius: 50%; border: 6px solid var(--primary-color); display: flex; align-items: center; justify-content: center; font-size: 2rem; font-weight: 700; color: var(--primary-color); margin: 0 auto 24px auto; }
    </style>
</head>
<body>
    <div class="container">
        <div class="navbar">
            <div>
                <a href="index.php">返回特訓中心</a>
                <a href="mock_editor.php">測驗編輯管理</a>
                <a href="mock_test.php" class="active">測驗執行區</a>
            </div>
            <div style="font-size: 0.85rem; font-weight: 600; color: var(--secondary-color); background: var(--box-bg); padding: 4px 12px; border-radius: 4px; border: 1px solid var(--border-color);">
                目前使用者：<?= CURRENT_USER_ID === 1 ? '管理員' : '使用者' ?>
            </div>
        </div>

        <?php if ($examId === 0): ?>
            <div class="card">
                <h2 style="margin-top: 0; font-size: 1.25rem; color: var(--text-main);">測驗卷列表</h2>
                <p style="color: var(--text-muted); margin-bottom: 24px;">選擇測驗卷並指定執行模式。智能刷題模式將自動管理您的學習記憶曲線。</p>
                <?php if (empty($exams)): ?>
                    <div style="text-align: center; color: var(--text-muted); padding: 40px 0;">目前尚無測驗卷資料。</div>
                <?php else: ?>
                    <?php foreach ($exams as $ex): ?>
                        <div class="exam-list-item">
                            <div>
                                <div style="font-weight: 600; font-size: 1.05rem; color: var(--primary-color);"><?= htmlspecialchars($ex['title']) ?></div>
                                <div style="font-size: 0.85rem; color: var(--text-muted); margin-top: 4px;">測驗級別：<?= htmlspecialchars($ex['level']) ?></div>
                            </div>
                            <div style="display: flex; gap: 10px;">
                                <a href="?exam_id=<?= $ex['id'] ?>&mode=practice" class="btn btn-outline" style="padding: 8px 16px; font-size: 0.9rem;">智能刷題模式</a>
                                <a href="?exam_id=<?= $ex['id'] ?>&mode=exam" class="btn btn-primary" style="padding: 8px 16px; font-size: 0.9rem;">實戰測驗模式</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php else: ?>
            <div class="card" id="test-container">
                <div class="q-header">
                    <div>
                        <span class="q-meta" id="q-section-label">資料載入中</span>
                        <span style="font-size: 0.85rem; color: var(--text-muted); margin-left: 10px; background: var(--box-bg); padding: 2px 8px; border-radius: 4px; border: 1px solid var(--border-color);">
                            <?= $mode === 'exam' ? '實戰測驗模式' : '智能刷題模式' ?>
                        </span>
                    </div>
                    <div style="font-size: 1rem; font-weight: 600; color: var(--primary-color);">
                        <span id="current-num">1</span> / <span id="total-num">?</span>
                    </div>
                </div>

                <div id="context-box" class="context-box"></div>
                
                <div style="display: flex; align-items: flex-start; justify-content: space-between;">
                    <div id="question-text" class="question-text" style="flex: 1; margin-bottom: 24px;">讀取中...</div>
                    <button class="audio-btn" id="btn-play-audio" onclick="playQuestionAudio()">播放語音</button>
                </div>

                <div id="options-grid" class="options-grid"></div>

                <div id="explanation-box" class="explanation-box">
                    <div class="explanation-title">系統解析</div>
                    <div id="explanation-text" style="font-size: 0.95rem; color: var(--text-main); line-height: 1.6;"></div>
                    
                    <div class="action-panel" id="action-panel">
                        <button class="btn btn-outline" id="btn-fav" style="font-size: 0.85rem; padding: 6px 12px;" onclick="saveFavorite()">收藏至發音特訓庫</button>
                        <button class="btn btn-outline" id="btn-ai-drill" style="font-size: 0.85rem; padding: 6px 12px; color: var(--primary-color); border-color: var(--border-color);" onclick="generateDrillsPreview()">AI 智能生成衍生特訓句</button>
                    </div>

                    <div class="preview-list" id="ai-preview-list">
                        <div style="font-weight: 600; color: var(--primary-color); margin-bottom: 12px;">請勾選欲匯入的特訓句：</div>
                        <div id="ai-checkbox-container"></div>
                        <button class="btn btn-primary" id="btn-confirm-drills" style="width: 100%; margin-top: 16px; font-size: 0.9rem;" onclick="confirmSaveDrills()">確認匯入選取的項目</button>
                    </div>
                </div>

                <div class="controls">
                    <div style="display: flex; gap: 10px;">
                        <button id="btn-prev" class="btn btn-outline" onclick="prevQuestion()" style="display: none;">上一題</button>
                        <?php if ($mode === 'practice'): ?>
                            <button id="btn-skip" class="btn btn-outline" style="color: var(--text-muted);" onclick="skipQuestion()">跳過本題</button>
                        <?php endif; ?>
                    </div>
                    
                    <button id="btn-next" class="btn btn-primary" onclick="nextQuestion()">下一題</button>
                    
                    <div class="srs-panel" id="srs-panel">
                        <button class="srs-btn btn-hard" onclick="submitSrsScore(2)">猜對的</button>
                        <button class="srs-btn btn-good" onclick="submitSrsScore(3)">真的會</button>
                        <button class="srs-btn btn-easy" onclick="submitSrsScore(4)">太簡單 (封存)</button>
                    </div>
                </div>
            </div>

            <div class="card result-screen" id="result-screen">
                <h2 style="margin-top: 0; color: var(--primary-color);">測驗評估結果</h2>
                <div class="score-circle" id="final-score">100</div>
                <div style="font-size: 1.05rem; margin-bottom: 24px; color: var(--text-main);">
                    正確作答 <strong id="correct-count" style="color: var(--success-color);">?</strong> 題 / 總計 <strong id="total-count">?</strong> 題
                </div>
                <div style="display: flex; gap: 16px; justify-content: center;">
                    <a href="mock_test.php" class="btn btn-outline">返回管理大廳</a>
                    <a href="?exam_id=<?= $examId ?>&mode=practice" class="btn btn-primary">以智能模式重刷錯題</a>
                </div>
            </div>

            <script>
                const questions = <?= $questionsJson ?>;
                const mode = "<?= $mode ?>";
                const examId = <?= $examId ?>;
                const langCode = "<?= TTS_LANG_CODE ?>";
                
                let currentIndex = 0;
                let userAnswers = {}; 
                let practiceEvaluated = {}; 
                let currentAiSentences = []; 
                
                const globalAudioPlayer = new Audio();
                const btnPlayAudio = document.getElementById('btn-play-audio');

                document.getElementById('total-num').innerText = questions.length;

                function renderQuestion(index) {
                    const q = questions[index];
                    document.getElementById('current-num').innerText = index + 1;
                    
                    document.getElementById('explanation-box').style.display = 'none';
                    document.getElementById('ai-preview-list').style.display = 'none'; 
                    document.getElementById('srs-panel').style.display = 'none';
                    document.getElementById('btn-next').style.display = 'inline-flex';
                    if(document.getElementById('btn-skip')) document.getElementById('btn-skip').style.display = 'inline-flex';
                    document.getElementById('btn-prev').style.display = (mode === 'exam' && index > 0) ? 'inline-flex' : 'none';

                    const sectionMap = {
                        'grammar': '文法・語彙', 'kanji': '漢字問題', 'reading': '讀解問題',
                        'picture': '寫真問題', 'listening_reading': '聽讀解問題',
                        'listening_response': '聽解・應答', 'listening_conversation': '會話・說明'
                    };
                    document.getElementById('q-section-label').innerText = sectionMap[q.section] || q.section;

                    const contextBox = document.getElementById('context-box');
                    contextBox.style.display = 'none';
                    globalAudioPlayer.pause(); btnPlayAudio.classList.remove('playing');

                    if (q.context_text) {
                        if (q.section.includes('listening')) {
                            if (q.section === 'listening_reading' && q.context_text.includes('【書面資料】')) {
                                contextBox.innerHTML = q.context_text.split('【語音腳本】')[0].replace('【書面資料】', '<strong style="color:var(--primary-color);">[書面參考資料]</strong>').trim();
                                contextBox.style.display = 'block';
                            }
                        } else {
                            contextBox.innerHTML = q.context_text.replace('【閱讀本文】', '<strong style="color:var(--primary-color);">[閱讀本文]</strong>');
                            contextBox.style.display = 'block';
                        }
                    } else if (q.section === 'picture') {
                         contextBox.innerHTML = `<strong style="color:var(--primary-color);">[情境描述]</strong><br>` + q.question_text;
                         contextBox.style.display = 'block';
                    }

                    document.getElementById('question-text').innerText = (q.section === 'picture') ? "請選出最符合上述情境的發言：" : q.question_text;

                    const optionsGrid = document.getElementById('options-grid');
                    optionsGrid.innerHTML = '';
                    const optionsArr = JSON.parse(q.options_json);
                    const answeredOpt = userAnswers[q.id];
                    const isEvaluated = practiceEvaluated[q.id] || false;

                    optionsArr.forEach((opt, oIdx) => {
                        const btn = document.createElement('button');
                        btn.className = 'option-btn';
                        btn.innerText = opt;
                        
                        if (mode === 'exam') {
                            if (answeredOpt == oIdx) btn.classList.add('selected');
                        } else if (mode === 'practice') {
                            if (isEvaluated) {
                                btn.disabled = true;
                                if (oIdx == q.correct_option) btn.classList.add('correct');
                                else if (answeredOpt == oIdx) btn.classList.add('wrong');
                            } else {
                                if (answeredOpt == oIdx) btn.classList.add('selected');
                            }
                        }
                        btn.onclick = () => selectOption(oIdx, btn);
                        optionsGrid.appendChild(btn);
                    });

                    const btnNext = document.getElementById('btn-next');
                    if (mode === 'practice' && !isEvaluated) {
                        btnNext.innerText = '確認答案';
                        btnNext.className = 'btn btn-primary';
                    } else if (mode === 'practice' && isEvaluated) {
                        document.getElementById('explanation-text').innerHTML = q.ai_explanation;
                        document.getElementById('explanation-box').style.display = 'block';
                        
                        document.getElementById('btn-fav').disabled = false;
                        document.getElementById('btn-fav').innerText = "收藏至發音特訓庫";
                        document.getElementById('btn-ai-drill').disabled = false;
                        document.getElementById('btn-ai-drill').innerText = "AI 智能生成衍生特訓句";
                        document.getElementById('action-panel').style.display = 'flex';

                        if(document.getElementById('btn-skip')) document.getElementById('btn-skip').style.display = 'none';

                        if (answeredOpt != q.correct_option) {
                            btnNext.innerText = '下一題';
                            btnNext.className = 'btn btn-primary';
                        } else {
                            btnNext.style.display = 'none';
                            document.getElementById('srs-panel').style.display = 'flex';
                        }
                    } else {
                        if (index === questions.length - 1) {
                            btnNext.innerText = '交卷並計算成績';
                            btnNext.className = 'btn btn-success';
                        } else {
                            btnNext.innerText = '下一題';
                            btnNext.className = 'btn btn-primary';
                        }
                    }
                }

                function selectOption(optIndex, btn) {
                    const q = questions[currentIndex];
                    userAnswers[q.id] = optIndex; 
                    const allBtns = document.querySelectorAll('.option-btn');
                    allBtns.forEach(b => b.classList.remove('selected'));
                    btn.classList.add('selected');
                }

                function skipQuestion() {
                    currentIndex++;
                    if (currentIndex < questions.length) renderQuestion(currentIndex);
                    else { alert("排程刷題完畢！"); window.location.href = 'mock_test.php'; }
                }

                async function submitSrsScore(score) {
                    const q = questions[currentIndex];
                    const formData = new FormData();
                    formData.append('action', 'save_mock_srs');
                    formData.append('q_id', q.id);
                    formData.append('score', score);
                    fetch('mock_test.php', { method: 'POST', body: formData }); 
                    
                    currentIndex++;
                    if (currentIndex < questions.length) renderQuestion(currentIndex);
                    else { alert("排程刷題完畢！"); window.location.href = 'mock_test.php'; }
                }

                function nextQuestion() {
                    const q = questions[currentIndex];
                    if (mode === 'practice') {
                        if (!practiceEvaluated[q.id]) {
                            if (userAnswers[q.id] === undefined) { alert("請先選擇選項再確認答案！"); return; }
                            practiceEvaluated[q.id] = true;
                            if (userAnswers[q.id] != q.correct_option) {
                                const formData = new FormData();
                                formData.append('action', 'save_mock_srs');
                                formData.append('q_id', q.id);
                                formData.append('score', 1);
                                fetch('mock_test.php', { method: 'POST', body: formData });
                            }
                            renderQuestion(currentIndex); 
                            return; 
                        }
                    } else if (mode === 'exam') {
                        if (userAnswers[q.id] === undefined && !confirm("本題尚未作答，確定跳過？")) return;
                    }

                    if (currentIndex < questions.length - 1) {
                        currentIndex++; renderQuestion(currentIndex);
                    } else {
                        if (mode === 'exam') submitExam();
                        else { alert("排程刷題完畢！"); window.location.href = 'mock_test.php'; }
                    }
                }

                function prevQuestion() {
                    if (currentIndex > 0) { currentIndex--; renderQuestion(currentIndex); }
                }

                async function saveFavorite() {
                    const q = questions[currentIndex];
                    const btn = document.getElementById('btn-fav');
                    btn.disabled = true; btn.innerText = "資料儲存中...";
                    const formData = new FormData();
                    formData.append('action', 'save_favorite_sentence');
                    formData.append('q_id', q.id);
                    try {
                        const res = await fetch('mock_test.php', { method: 'POST', body: formData });
                        const data = await res.json();
                        if (data.success) { btn.innerText = "已成功收藏"; } 
                        else { alert("儲存失敗：" + data.error); btn.disabled = false; btn.innerText = "收藏至發音特訓庫"; }
                    } catch (err) { alert("通訊異常。"); btn.disabled = false; }
                }

                async function generateDrillsPreview() {
                    const q = questions[currentIndex];
                    const btn = document.getElementById('btn-ai-drill');
                    btn.disabled = true; btn.innerText = "AI 運算中 (約需 10 秒)...";
                    
                    const formData = new FormData();
                    formData.append('action', 'generate_error_drills');
                    formData.append('q_id', q.id);
                    try {
                        const res = await fetch('mock_test.php', { method: 'POST', body: formData });
                        const data = await res.json();
                        if (data.success) {
                            currentAiSentences = data.sentences;
                            btn.style.display = 'none'; 
                            
                            const container = document.getElementById('ai-checkbox-container');
                            container.innerHTML = '';
                            currentAiSentences.forEach((s, idx) => {
                                container.innerHTML += `
                                    <label class="preview-item">
                                        <input type="checkbox" class="drill-cb" value="${idx}" checked>
                                        <div style="padding-top: 2px;">
                                            <div style="font-size: 0.95rem; color: var(--text-main); margin-bottom: 4px;">${s.jp_plain}</div>
                                            <div style="font-size: 0.85rem; color: var(--text-muted);">${s.tw}</div>
                                        </div>
                                    </label>
                                `;
                            });
                            document.getElementById('ai-preview-list').style.display = 'block';
                        } else { 
                            alert("生成失敗：" + data.error); btn.disabled = false; btn.innerText = "AI 智能生成衍生特訓句"; 
                        }
                    } catch (err) { alert("通訊異常，AI 呼叫超時。"); btn.disabled = false; btn.innerText = "AI 智能生成衍生特訓句"; }
                }

                async function confirmSaveDrills() {
                    const checkboxes = document.querySelectorAll('.drill-cb:checked');
                    if (checkboxes.length === 0) { alert("請至少勾選一個項目！"); return; }
                    
                    const btn = document.getElementById('btn-confirm-drills');
                    btn.disabled = true; btn.innerText = "儲存中...";

                    const selectedSentences = Array.from(checkboxes).map(cb => currentAiSentences[cb.value]);
                    
                    const formData = new FormData();
                    formData.append('action', 'save_selected_drills');
                    formData.append('sentences', JSON.stringify(selectedSentences));

                    try {
                        const res = await fetch('mock_test.php', { method: 'POST', body: formData });
                        const data = await res.json();
                        if (data.success) {
                            document.getElementById('ai-preview-list').innerHTML = `<div style="color:var(--success-color); font-weight:600; text-align:center; padding: 12px;">${data.message}</div>`;
                        } else {
                            alert("儲存失敗：" + data.error); btn.disabled = false; btn.innerText = "確認匯入選取的項目";
                        }
                    } catch(err) { alert("通訊異常。"); btn.disabled = false; }
                }

                // 🚀 全域語音播放引擎 (支援動態角色辨識與 SSML 雙聲道)
                async function playQuestionAudio() {
                    if (!globalAudioPlayer.paused) {
                        globalAudioPlayer.pause(); btnPlayAudio.classList.remove('playing'); return;
                    }
                    const q = questions[currentIndex];
                    const optionsArr = JSON.parse(q.options_json);
                    const cleanAnswer = optionsArr[q.correct_option] ? optionsArr[q.correct_option].replace(/^[A-Z]\.\s*/, '') : '';
                    
                    let textToPlay = "";
                    
                    // 1. 根據不同題型整理出要播放的文本
                    if (q.section.includes('listening')) {
                        textToPlay = q.context_text || '';
                        if (q.section === 'listening_reading') textToPlay = textToPlay.split('【語音腳本】')[1] || '';
                        textToPlay = textToPlay.replace(/【.*?】/g, '').trim();
                    } else if (q.section === 'grammar' || q.section === 'kanji') {
                        textToPlay = q.question_text.replace(/[（\(]\s*[）\)]/g, cleanAnswer);
                        if (textToPlay === q.question_text) textToPlay += " " + cleanAnswer;
                    } else if (q.section === 'picture') {
                        textToPlay = cleanAnswer;
                    } else {
                        textToPlay = q.question_text + " 正解は、" + cleanAnswer;
                    }

                    if (!textToPlay.trim()) return;

                    // 2. 動態角色辨識與雙聲道指派
                    const lines = textToPlay.split('\n');
                    let speakers = [];
                    let isDialogue = false;

                    // 第一階段：抓出所有出現過的角色 (例如: 客, 店員, 男, 女, 鈴木...)
                    lines.forEach(line => {
                        const match = line.match(/^([^：:\n]{1,5})[：:]\s*(.*)/);
                        if (match) {
                            isDialogue = true;
                            const speaker = match[1].trim();
                            if (!speakers.includes(speaker)) speakers.push(speaker);
                        }
                    });

                    // 第二階段：如果是對話，自動封裝成 SSML
                    if (isDialogue) {
                        const voice1 = (langCode === 'en-US') ? 'en-US-Neural2-D' : 'ja-JP-Neural2-C'; // 聲音A
                        const voice2 = (langCode === 'en-US') ? 'en-US-Neural2-F' : 'ja-JP-Neural2-B'; // 聲音B
                        
                        let ssml = '<speak>';
                        lines.forEach(line => {
                            line = line.trim();
                            if (!line) return;
                            
                            const match = line.match(/^([^：:\n]{1,5})[：:]\s*(.*)/);
                            if (match) {
                                const speaker = match[1].trim();
                                let content = match[2];
                                
                                // 關鍵更新：在同一個人的發言中，根據標點符號加入微停頓
                                // 句號、問號、驚嘆號：停頓 400 毫秒
                                content = content.replace(/([。！？])/g, '$1<break time="400ms"/>');
                                // 逗號、頓號：停頓 200 毫秒
                                content = content.replace(/([、，])/g, '$1<break time="200ms"/>');

                                // 根據角色出現的順序，自動交替指派聲音A或聲音B
                                const voice = (speakers.indexOf(speaker) % 2 === 0) ? voice1 : voice2;
                                
                                // 對話角色切換時，加入 500 毫秒的換氣停頓
                                ssml += `<voice name="${voice}">${content}</voice><break time="500ms"/>\n`;
                            } else {
                                ssml += `${line}\n`;
                            }
                        });
                        ssml += '</speak>';
                        textToPlay = ssml;
                    }

                    // 3. 送出語音請求
                    btnPlayAudio.classList.add('playing');
                    const formData = new FormData();
                    formData.append('text', textToPlay); 
                    formData.append('lang', langCode);
                    
                    try {
                        const res = await fetch('api.php', { method: 'POST', body: formData });
                        const data = await res.json();
                        if(data.success) {
                            globalAudioPlayer.src = data.audioUrl; globalAudioPlayer.play();
                            globalAudioPlayer.onended = () => btnPlayAudio.classList.remove('playing');
                        } else {
                            alert("語音合成失敗！請確認腳本格式。");
                            btnPlayAudio.classList.remove('playing');
                        }
                    } catch (err) { 
                        btnPlayAudio.classList.remove('playing'); 
                    }
                }

                async function submitExam() {
                    const btn = document.getElementById('btn-next');
                    btn.disabled = true; btn.innerText = "系統結算中...";
                    const formData = new FormData();
                    formData.append('action', 'submit_exam'); formData.append('exam_id', examId);
                    formData.append('answers', JSON.stringify(userAnswers));
                    try {
                        const res = await fetch('mock_test.php', { method: 'POST', body: formData });
                        const data = await res.json();
                        if (data.success) {
                            document.getElementById('test-container').style.display = 'none';
                            const sc = document.getElementById('final-score');
                            sc.innerText = data.score;
                            if (data.score >= 80) sc.style.borderColor = 'var(--success-color)';
                            else if (data.score < 60) sc.style.borderColor = 'var(--danger-color)';
                            document.getElementById('correct-count').innerText = data.correct_count;
                            document.getElementById('total-count').innerText = data.total;
                            document.getElementById('result-screen').style.display = 'block';
                        }
                    } catch (err) { btn.disabled = false; btn.innerText = "交卷並計算成績"; }
                }

                if (questions && questions.length > 0) renderQuestion(0);
                else {
                    const msg = (mode === 'practice') ? "本測驗卷目前沒有需要複習的錯題，也沒有尚未挑戰的新題目。" : "本測驗卷尚未設定題目資料。";
                    document.getElementById('test-container').innerHTML = `<div style='text-align:center; padding:40px; color:var(--text-muted);'>${msg}</div>`;
                }
            </script>
        <?php endif; ?>
    </div>
</body>
</html>