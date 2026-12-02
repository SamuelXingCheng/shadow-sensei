<?php
// mock_editor.php
require_once 'db.php';
$config = require 'config.php';
require_once 'AiService.php';

// 1. AJAX：處理 AI 生成題目的請求
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'generate_ai') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $aiService = new AiService($config);
        $level = $_POST['level'] ?? 'F-G';
        $type = $_POST['q_type'] ?? 'grammar';
        $count = (int)($_POST['count'] ?? 5);
        
        // 🚀 擴充路由判斷 (共 7 種題型)
        if ($type === 'reading') {
            $questions = $aiService->generateMockReadingQuestions($level);
        } elseif ($type === 'listening_response') {
            $questions = $aiService->generateMockListeningResponse($level, $count);
        } elseif ($type === 'kanji') {
            $questions = $aiService->generateMockKanjiQuestions($level, $count);
        } elseif ($type === 'listening_conversation') {
            $questions = $aiService->generateMockListeningConversation($level);
        } elseif ($type === 'picture') {
            $questions = $aiService->generateMockPictureQuestions($level, $count);
        } elseif ($type === 'listening_reading') {
            $questions = $aiService->generateMockListeningReadingQuestions($level);
        } else {
            $questions = $aiService->generateMockGrammarQuestions($level, $count);
        }
        
        echo json_encode(['success' => true, 'questions' => $questions]);

    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// 2. AJAX：處理將生成的題目存入資料庫
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_questions') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $examId = (int)$_POST['exam_id'];
        $questions = json_decode($_POST['questions_json'], true);

        if ($examId <= 0 || !is_array($questions)) {
            throw new Exception("系統驗證失敗：無效的測驗卷編號或題目資料異常。");
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO mock_questions (exam_id, section, context_text, question_text, options_json, correct_option, ai_explanation) VALUES (?, ?, ?, ?, ?, ?, ?)");

        $inserted = 0;
        foreach ($questions as $q) {
            $stmt->execute([
                $examId,
                $q['section'] ?? 'grammar',
                $q['context_text'] ?? null,
                $q['question_text'],
                json_encode($q['options'], JSON_UNESCAPED_UNICODE),
                (string)$q['correct_index'],
                $q['ai_explanation']
            ]);
            $inserted++;
        }
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => "資料庫更新完成：已將 {$inserted} 題寫入測驗卷。"]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

// 3. 一般 POST：處理建立新考卷
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_exam') {
    $title = trim($_POST['title'] ?? '');
    $level = trim($_POST['level'] ?? 'F-G');
    if (!empty($title)) {
        $stmt = $pdo->prepare("INSERT INTO mock_exams (title, level, status) VALUES (?, ?, 0)");
        $stmt->execute([$title, $level]);
        $newId = $pdo->lastInsertId();
        header("Location: mock_editor.php?exam_id=" . $newId);
        exit;
    }
}

// 取得所有考卷清單
$exams = $pdo->query("SELECT * FROM mock_exams ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$currentExamId = isset($_GET['exam_id']) ? (int)$_GET['exam_id'] : ($exams[0]['id'] ?? 0);

// 取得當前選擇考卷的已存題目，並計算進度
$currentQuestions = [];
$currentExam = null;
$typeCounts = ['grammar' => 0, 'reading' => 0, 'listening_response' => 0];

if ($currentExamId > 0) {
    $key = array_search($currentExamId, array_column($exams, 'id'));
    if ($key !== false) $currentExam = $exams[$key];

    $stmt = $pdo->prepare("SELECT * FROM mock_questions WHERE exam_id = ? ORDER BY id ASC");
    $stmt->execute([$currentExamId]);
    $currentQuestions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 計算各題型目前已有幾題
    foreach ($currentQuestions as $q) {
        $sec = $q['section'];
        if (isset($typeCounts[$sec])) {
            $typeCounts[$sec]++;
        } else {
            $typeCounts[$sec] = 1;
        }
    }
}

// 🚀 設定各題型的目標數量 (組成一份完整的 J.test 模擬考)
$examTargets = [
    'grammar' => ['label' => '文法語彙 (選擇題)', 'target' => 10],
    'kanji' => ['label' => '漢字問題 (讀音寫法)', 'target' => 10],
    'reading' => ['label' => '讀解問題 (長文閱讀)', 'target' => 3],
    'picture' => ['label' => '寫真問題 (情境替代)', 'target' => 5],
    'listening_reading' => ['label' => '聽讀解題 (圖表文字)', 'target' => 3],
    'listening_response' => ['label' => '聽解應答 (短句回應)', 'target' => 6],
    'listening_conversation' => ['label' => '會話說明 (長篇聽力)', 'target' => 3]
];
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>測驗編輯管理系統 - 語言加強中心</title>
    <style>
        :root { 
            --primary-color: #2c3e50; --primary-hover: #1a252f; 
            --secondary-color: #34495e; 
            --success-color: #27ae60; --success-hover: #219653;
            --bg-color: #f8f9fa; --card-bg: #ffffff; 
            --text-main: #333333; --text-muted: #7f8c8d; 
            --border-color: var(--border-color); 
        }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; line-height: 1.6; }
        .container { padding: 20px; box-sizing: border-box; }
        .container { max-width: 1100px; margin: 0 auto; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 4px; padding: 24px; margin-bottom: 20px; box-shadow: 0 2px 4px rgba(0,0,0,0.02); }
        .btn { padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 3px; cursor: pointer; font-weight: 500; font-size: 0.95rem; transition: background 0.2s; }
        .btn:hover:not(:disabled) { background: var(--primary-hover); }
        .btn:disabled { background: #444444; cursor: not-allowed; }
        .btn-success { background: var(--success-color); }
        .btn-success:hover:not(:disabled) { background: var(--success-hover); }
        .input-control { padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 3px; outline: none; width: 100%; box-sizing: border-box; margin-bottom: 12px; font-size: 0.95rem; }
        .input-control:focus { border-color: var(--primary-color); }
        .header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 20px; }
        .q-box { border: 1px solid var(--border-color); padding: 16px; border-radius: 4px; margin-bottom: 16px; background: var(--card-bg); }
        .q-title { font-size: 1rem; font-weight: 600; margin-bottom: 12px; color: var(--primary-color); }
        .options { margin-left: 10px; margin-bottom: 16px; color: var(--secondary-color); font-size: 0.95rem; }
        .ans-box { background: var(--light-bg-1); color: var(--secondary-color); padding: 12px; border-radius: 3px; font-size: 0.9rem; border-left: 3px solid var(--primary-color); }
        
        .navbar { display: flex; gap: 20px; margin-bottom: 24px; background: var(--card-bg); padding: 16px 24px; border-radius: 4px; border: 1px solid var(--border-color); font-weight: 500; box-shadow: 0 1px 3px rgba(0,0,0,0.02); }
        .navbar a { text-decoration: none; color: var(--text-muted); font-size: 0.95rem; padding-bottom: 4px; border-bottom: 2px solid transparent; transition: all 0.2s; }
        .navbar a:hover { color: var(--primary-color); }
        .navbar a.active { color: var(--primary-color); border-bottom-color: var(--primary-color); font-weight: 600; }
        
        .label-text { font-size: 0.85rem; font-weight: 600; color: var(--secondary-color); margin-bottom: 6px; display: block; text-transform: uppercase; letter-spacing: 0.05em; }

        /* 進度條專用樣式 */
        .progress-container { margin-bottom: 16px; }
        .progress-header { display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 600; margin-bottom: 6px; }
        .progress-track { width: 100%; height: 8px; background: var(--border-color); border-radius: 4px; overflow: hidden; }
        .progress-fill { height: 100%; transition: width 0.4s ease; }
    </style>
    <link rel="stylesheet" href="theme.css">
</head>
<body>
<?php include 'nav.php'; ?>
    <div class="container">
        <div class="navbar">
            <a href="mock_editor.php" class="active">測驗編輯管理</a>
            <a href="mock_test.php">測驗執行區</a>
            <!-- <a href="#" style="color: #cbd5e1; cursor: default;">測驗執行區 (建置中)</a> -->
        </div>

        <div style="display: flex; gap: 24px; flex-wrap: wrap;">
            <div style="flex: 1.2; min-width: 320px;">
                <div class="card">
                    <div class="header">
                        <h2 style="margin: 0; font-size: 1.15rem; color: var(--primary-color);">測驗卷管理</h2>
                    </div>
                    
                    <span class="label-text">選擇現有測驗卷</span>
                    <select class="input-control" onchange="window.location.href='?exam_id='+this.value">
                        <?php if(empty($exams)): ?><option>請先建立測驗卷</option><?php endif; ?>
                        <?php foreach($exams as $ex): ?>
                            <option value="<?= $ex['id'] ?>" <?= $ex['id'] == $currentExamId ? 'selected' : '' ?>>
                                [<?= htmlspecialchars($ex['level']) ?>] <?= htmlspecialchars($ex['title']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 20px 0;">

                    <span class="label-text">建立新測驗卷</span>
                    <form method="POST" style="display: flex; gap: 10px; margin-bottom: 0;">
                        <input type="hidden" name="action" value="create_exam">
                        <input type="text" name="title" class="input-control" placeholder="測驗卷標題" style="margin-bottom: 0; flex: 2;" required>
                        <select name="level" class="input-control" style="margin-bottom: 0; flex: 1;">
                            <option value="F-G">F-G 級</option>
                            <option value="D-E">D-E 級</option>
                            <option value="A-C">A-C 級</option>
                        </select>
                        <button type="submit" class="btn">新增</button>
                    </form>
                </div>

                <?php if ($currentExam): ?>
                <div class="card" style="border-top: 3px solid var(--primary-color);">
                    <div class="header">
                        <h2 style="margin: 0; font-size: 1.15rem; color: var(--primary-color);">目標配置完整度</h2>
                    </div>
                    <?php 
                        foreach ($examTargets as $type => $data): 
                            $current = $typeCounts[$type] ?? 0;
                            $target = $data['target'];
                            $percent = min(100, round(($current / $target) * 100));
                            $isComplete = $current >= $target;
                            $color = $isComplete ? 'var(--success-color)' : 'var(--primary-color)';
                    ?>
                        <div class="progress-container">
                            <div class="progress-header">
                                <span style="color: var(--secondary-color);"><?= $data['label'] ?></span>
                                <span style="color: <?= $color ?>;">
                                    <?= $current ?> / <?= $target ?> 題 <?= $isComplete ? '✓' : '' ?>
                                </span>
                            </div>
                            <div class="progress-track">
                                <div class="progress-fill" style="width: <?= $percent ?>%; background: <?= $color ?>;"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="card" style="border-top: 3px solid var(--success-color);">
                    <div class="header">
                        <h2 style="margin: 0; font-size: 1.15rem; color: var(--primary-color);">已建置題目清單 (共 <?= count($currentQuestions) ?> 題)</h2>
                    </div>
                    <?php if (count($currentQuestions) === 0): ?>
                        <p style="color: var(--text-muted); text-align: center; font-size: 0.95rem;">目前測驗卷尚未包含題目，請透過右側引擎生成。</p>
                    <?php else: ?>
                        <div style="max-height: 400px; overflow-y: auto;">
                            <?php foreach($currentQuestions as $idx => $q): ?>
                                <div style="border-bottom: 1px solid var(--border-color); padding: 12px 0;">
                                    <div style="font-size: 0.75rem; color: var(--text-muted); margin-bottom: 4px; text-transform: uppercase;">[<?= $q['section'] ?>]</div>
                                    <strong style="color: var(--text-main); font-size: 0.95rem;"><?= $idx + 1 ?>. <?= htmlspecialchars($q['question_text']) ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <div style="flex: 1.5; min-width: 400px;">
                <div class="card" style="border-top: 3px solid var(--primary-color);">
                    <div class="header">
                        <h2 style="margin: 0; font-size: 1.15rem; color: var(--primary-color);">智能出題引擎</h2>
                    </div>
                    
                    <div style="display: flex; gap: 12px; margin-bottom: 12px; flex-wrap: wrap;">
                        <div style="flex: 1.5; min-width: 150px;">
                            <span class="label-text">題型種類</span>
                            <select id="ai-type" class="input-control">
                                <option value="grammar">文法語彙 (選擇題)</option>
                                <option value="kanji">漢字問題 (讀音寫法)</option>
                                <option value="reading">讀解問題 (長文閱讀)</option>
                                <option value="picture">寫真問題 (情境替代)</option>
                                <option value="listening_reading">聽讀解題 (圖表文字)</option>
                                <option value="listening_response">聽解應答 (短句回應)</option>
                                <option value="listening_conversation">會話說明 (長篇聽力)</option>
                            </select>
                        </div>
                        <div style="flex: 1; min-width: 120px;">
                            <span class="label-text">目標難度</span>
                            <select id="ai-level" class="input-control">
                                <option value="F-G" <?= ($currentExam['level'] ?? '') === 'F-G' ? 'selected' : '' ?>>F-G 級別</option>
                                <option value="D-E" <?= ($currentExam['level'] ?? '') === 'D-E' ? 'selected' : '' ?>>D-E 級別</option>
                                <option value="A-C" <?= ($currentExam['level'] ?? '') === 'A-C' ? 'selected' : '' ?>>A-C 級別</option>
                            </select>
                        </div>
                        <div style="flex: 0.5; min-width: 80px;">
                            <span class="label-text">數量</span>
                            <select id="ai-count" class="input-control">
                                <option value="3">3 題</option>
                                <option value="5" selected>5 題</option>
                            </select>
                        </div>
                    </div>
                    <button class="btn" id="btn-generate" onclick="generateAI()" style="width: 100%; margin-top: 8px;" <?= !$currentExamId ? 'disabled title="請先於左側選擇或建立測驗卷"' : '' ?>>
                        執行系統出題程序
                    </button>
                    
                    <div id="ai-preview-area" style="display: none; margin-top: 32px; border-top: 1px solid var(--border-color); padding-top: 24px;">
                        <h3 style="color: var(--primary-color); font-size: 1.1rem; margin-top: 0; margin-bottom: 16px;">生成結果預覽</h3>
                        <div id="ai-questions-container"></div>
                        <button class="btn btn-success" id="btn-save" onclick="saveQuestions()" style="width: 100%; margin-top: 16px;">
                            確認寫入測驗資料庫
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        let currentAIQuestions = [];
        const currentExamId = <?= $currentExamId ?>;

        async function generateAI() {
            const btn = document.getElementById('btn-generate');
            const type = document.getElementById('ai-type').value;
            const level = document.getElementById('ai-level').value;
            const count = document.getElementById('ai-count').value;
            
            btn.disabled = true;
            btn.innerText = "系統運算中，請稍候...";
            document.getElementById('ai-preview-area').style.display = 'none';

            const formData = new FormData();
            formData.append('action', 'generate_ai');
            formData.append('q_type', type);
            formData.append('level', level);
            formData.append('count', count);

            try {
                const res = await fetch('mock_editor.php', { method: 'POST', body: formData });
                const data = await res.json();
                
                if (data.success) {
                    currentAIQuestions = data.questions;
                    renderPreview(currentAIQuestions);
                    document.getElementById('ai-preview-area').style.display = 'block';
                } else {
                    alert("系統生成失敗：" + data.error);
                }
            } catch (err) {
                alert("網路或系統發生通訊異常，請重試。");
            } finally {
                btn.disabled = false;
                btn.innerText = "重新執行出題程序";
            }
        }

        function renderPreview(questions) {
            const container = document.getElementById('ai-questions-container');
            let html = '';
            
            // 如果是多題共用文本(閱讀題、長聽力、聽讀解)，把共用文本拉出來顯示在上方
            if (questions.length > 0 && 
               (questions[0].section === 'reading' || questions[0].section === 'listening_conversation' || questions[0].section === 'listening_reading') && 
               questions[0].context_text) {
                
                let label = '共用文本';
                if (questions[0].section === 'reading') label = '閱讀文本';
                if (questions[0].section === 'listening_conversation') label = '聽力語音腳本';
                if (questions[0].section === 'listening_reading') label = '書面資料與語音腳本';

                html += `<div style="background: var(--light-bg-2); border-left: 4px solid var(--primary-color); padding: 16px; margin-bottom: 20px; white-space: pre-wrap; font-size: 0.95rem; line-height: 1.6;">
                            <strong style="color:var(--primary-color); display:block; margin-bottom:8px;">[${label}]</strong>
                            ${questions[0].context_text}
                         </div>`;
            }

            questions.forEach((q, idx) => {
                let optionsHtml = '';
                q.options.forEach((opt, oIdx) => {
                    const isCorrect = (oIdx == q.correct_index);
                    optionsHtml += `<div style="${isCorrect ? 'color:var(--success-color); font-weight:600;' : ''}; margin-bottom: 4px;">
                                        ${opt} ${isCorrect ? ' <span style="font-size:0.8rem; background:var(--success-color); color:white; padding:1px 6px; border-radius:3px; margin-left:6px;">正確答案</span>' : ''}
                                    </div>`;
                });

                // 個別題目的情境顯示 (寫真問題、短句回應)
                let shortContext = '';
                if (q.section === 'listening_response') {
                    shortContext = `<div style="color:var(--primary-color); font-weight:600; margin-bottom:8px;">[語音腳本] ${q.context_text}</div>`;
                } else if (q.section === 'picture') {
                    shortContext = `<div style="color:var(--primary-color); font-weight:600; margin-bottom:8px; line-height:1.5;">${q.context_text}</div>`;
                }

                html += `
                    <div class="q-box">
                        ${shortContext}
                        <div class="q-title">Q${idx + 1}. ${q.question_text}</div>
                        <div class="options">${optionsHtml}</div>
                        <div class="ans-box"><strong style="color:var(--primary-color);">系統解析：</strong><br>${q.ai_explanation}</div>
                    </div>
                `;
            });
            container.innerHTML = html;
        }

        async function saveQuestions() {
            if (!currentExamId) { alert("請先指定測驗卷。"); return; }
            if (currentAIQuestions.length === 0) return;

            const btn = document.getElementById('btn-save');
            btn.disabled = true;
            btn.innerText = "資料寫入中...";

            const formData = new FormData();
            formData.append('action', 'save_questions');
            formData.append('exam_id', currentExamId);
            formData.append('questions_json', JSON.stringify(currentAIQuestions));

            try {
                const res = await fetch('mock_editor.php', { method: 'POST', body: formData });
                const data = await res.json();
                if (data.success) {
                    alert(data.message);
                    window.location.reload(); 
                } else {
                    alert("資料寫入失敗：" + data.error);
                    btn.disabled = false;
                    btn.innerText = "確認寫入測驗資料庫";
                }
            } catch (err) {
                alert("網路通訊異常！");
                btn.disabled = false;
                btn.innerText = "確認寫入測驗資料庫";
            }
        }
    </script>
</body>
</html>