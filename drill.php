<?php
// drill.php
// 主題特訓：規則固定、組合很多的主題，大量快速出題、立刻對答案；日文、英文各有自己的主題
require_once 'db.php';

$langName = (CURRENT_LANG === 'en') ? '英文' : '日文';

$stmtWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
$stmtWl->execute([CURRENT_LANG]);
$waitlistCount = $stmtWl->fetchColumn();

$verbs = [];
$stats = [];
$dbError = '';
try {
    $stmt = $pdo->prepare("
        SELECT v.id, v.lesson_id, v.word, v.reading, v.part_of_speech, v.verb_group, v.dict_form,
               l.title AS lesson_title, COALESCE(t.title, '未指定課本') AS book_title, COALESCE(l.textbook_id, 0) AS book_id
        FROM lesson_vocab v
        JOIN lessons l ON l.id = v.lesson_id
        LEFT JOIN textbooks t ON t.id = l.textbook_id
        WHERE v.part_of_speech IN ('動詞', 'い形容詞', 'な形容詞') AND l.target_lang = ?
        ORDER BY l.textbook_id IS NULL, l.textbook_id, l.id, v.sort_order, v.id
    ");
    $stmt->execute([CURRENT_LANG]);
    $verbs = $stmt->fetchAll();
} catch (PDOException $e) {
    $dbError = '讀取課本資料庫失敗，請確認已執行 migrations/2026-12-02_add_textbook_library.sql。';
}

// 最近 60 天每一題的作答次數與答錯次數 (答錯多的題目會更常出現)
try {
    $stmt = $pdo->prepare("
        SELECT item_key, COUNT(*) AS n, SUM(is_correct = 0) AS wrong, AVG(response_ms) AS ms
        FROM drill_logs
        WHERE user_id = ? AND created_at > NOW() - INTERVAL 60 DAY
        GROUP BY item_key
    ");
    $stmt->execute([CURRENT_USER_ID]);
    foreach ($stmt->fetchAll() as $r) {
        $stats[$r['item_key']] = ['n' => (int)$r['n'], 'wrong' => (int)$r['wrong'], 'ms' => (int)$r['ms']];
    }
} catch (PDOException $e) {
    // 還沒建作答紀錄表時，照常可以練
}

// 依課本、課程整理成勾選清單 (動詞、形容詞各一份)
$lessonGroups = ['verb' => [], 'adj' => []];
foreach ($verbs as $v) {
    $type = $v['part_of_speech'] === '動詞' ? 'verb' : 'adj';
    $book = $v['book_title'];
    $lid = (int)$v['lesson_id'];
    if (!isset($lessonGroups[$type][$book][$lid])) $lessonGroups[$type][$book][$lid] = ['title' => $v['lesson_title'], 'count' => 0];
    $lessonGroups[$type][$book][$lid]['count']++;
}

function renderLessonPicks($groups, $type) {
    foreach ($groups as $book => $lessonsInBook) {
        echo '<div class="book-name">' . h($book) . '</div><div class="chips">';
        foreach ($lessonsInBook as $lid => $info) {
            echo '<label class="chip"><input type="checkbox" class="lesson-pick-' . $type . '" value="' . (int)$lid . '" checked>' . h($info['title']) . ' <span class="acc">' . (int)$info['count'] . ' 個</span></label>';
        }
        echo '</div>';
    }
}

function h($t) { return htmlspecialchars((string)($t ?? ''), ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>主題特訓 - 語言加強中心</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3; --success-color: #00875a;
            --danger-color: #de350b; --warn-color: #ff991f; --bg-color: #f4f5f7; --card-bg: #ffffff; --text-main: #172b4d;
            --text-muted: #5e6c84; --border-color: var(--border-color);
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: var(--badge-bg); color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 720px; margin: 28px auto; padding: 0 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 22px; margin-bottom: 18px; }
        .card-header { margin: 0 0 12px; font-size: 1.05rem; font-weight: 600; }
        .hint { font-size: 0.85rem; color: var(--text-muted); }
        .alert { padding: 14px; border-radius: 4px; margin-bottom: 18px; background: rgba(255, 86, 48, 0.15); color: var(--danger-color); }

        .topics { display: grid; grid-template-columns: repeat(5, 1fr); gap: 8px; margin-bottom: 18px; }
        .topic { border: 1px solid var(--border-color); background: var(--card-bg); border-radius: 6px; padding: 10px 6px; text-align: center; font-size: 0.9rem; font-weight: 600; cursor: pointer; color: var(--text-main); font-family: inherit; }
        .topic.on { border-color: var(--primary-color); color: var(--primary-color); background: var(--badge-bg); }
        .topic.soon { color: #a5adba; }
        .topic small { display: block; font-weight: 400; font-size: 0.72rem; }

        .section-label { font-size: 0.8rem; font-weight: 700; color: var(--text-muted); margin: 14px 0 6px; }
        .chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .chip { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--border-color); border-radius: 18px; padding: 6px 12px; font-size: 0.9rem; cursor: pointer; background: var(--card-bg); user-select: none; }
        .chip input { margin: 0; }
        .chip:has(input:checked) { border-color: var(--primary-color); background: var(--badge-bg); color: var(--primary-color); }
        .chip .acc { font-size: 0.72rem; color: var(--text-muted); }
        .book-name { font-size: 0.85rem; font-weight: 600; margin: 8px 0 4px; }

        .btn { padding: 12px 20px; border: none; border-radius: 6px; font-weight: 600; font-size: 1rem; cursor: pointer; }
        .btn-primary { background: var(--primary-color); color: #fff; }
        .btn-secondary { background: var(--card-bg); color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-block { width: 100%; margin-top: 18px; }

        #drillScreen, #endScreen { display: none; }
        .progress { display: flex; justify-content: space-between; font-size: 0.85rem; color: var(--text-muted); margin-bottom: 8px; }
        .bar { height: 6px; background: var(--light-bg-1); border-radius: 3px; overflow: hidden; margin-bottom: 18px; }
        .bar > div { height: 100%; background: var(--primary-color); width: 0; transition: width 0.2s; }
        .prompt-word { font-size: 2.2rem; font-weight: 700; text-align: center; }
        .prompt-reading { text-align: center; color: var(--text-muted); font-size: 0.95rem; }
        .prompt-form { text-align: center; margin: 14px 0 20px; font-size: 1.3rem; font-weight: 700; color: var(--danger-color); }
        .options { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .option { padding: 16px 8px; font-size: 1.25rem; border: 2px solid var(--border-color); border-radius: 8px; background: var(--card-bg); cursor: pointer; color: var(--text-main); -webkit-tap-highlight-color: transparent; }
        .option.correct { border-color: var(--success-color); background: rgba(54, 179, 126, 0.15); color: #57d9a3; font-weight: 700; }
        .option.wrong { border-color: var(--danger-color); background: rgba(255, 86, 48, 0.15); color: var(--danger-color); }
        .option:disabled { cursor: default; }
        .feedback { margin-top: 16px; padding: 12px 14px; border-radius: 6px; font-size: 0.92rem; display: none; }
        .feedback.ok { background: rgba(54, 179, 126, 0.15); color: #57d9a3; }
        .vr { color: var(--text-main); }
        .vr-head { font-weight: 700; margin-bottom: 4px; display: flex; gap: 8px; align-items: center; }
        .vr-tag { background: var(--border-color); border-radius: 4px; padding: 1px 8px; font-size: 0.85rem; }
        .vr-line { font-family: Georgia, 'Times New Roman', serif; border: 1px solid var(--border-color); border-radius: 4px; padding: 3px 10px; display: inline-block; margin-bottom: 6px; }
        .vr-ex { font-size: 1.05rem; margin-bottom: 6px; }
        .vr-table { display: grid; gap: 2px; }
        .vr-row { display: grid; grid-template-columns: minmax(110px, auto) 24px auto; align-items: center; padding: 2px 8px; border-radius: 4px; color: var(--text-muted); font-size: 0.92rem; justify-content: start; }
        .vr-row.on { background: rgba(76, 154, 255, 0.18); color: var(--text-main); font-weight: 600; }
        .vr-arrow { text-align: center; }
        .vr-box { display: inline-block; border: 1px solid currentColor; border-radius: 3px; padding: 0 3px; margin: 0 1px; line-height: 1.3; }
        .vr-note { margin-top: 6px; font-size: 0.85rem; color: var(--text-muted); }
        .vr-on-text { color: var(--text-main); }
        .feedback.ng { background: rgba(255, 171, 0, 0.15); color: #ffc400; }
        .answer-big { font-size: 1.6rem; font-weight: 700; text-align: center; margin: 6px 0; }
        .speak-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .result-num { font-size: 2.4rem; font-weight: 700; color: var(--primary-color); text-align: center; }
        .wrong-list div { padding: 6px 0; border-bottom: 1px solid #f0f1f3; font-size: 0.95rem; }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { text-align: center; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; }
            .topics { grid-template-columns: repeat(4, 1fr); gap: 6px; }
            .topic { font-size: 0.8rem; padding: 8px 2px; }
            .topic small { font-size: 0.62rem; }
            .card { padding: 16px; }
        }
    </style>
    <link rel="stylesheet" href="theme.css">
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="container">
        <?php if ($dbError): ?><div class="alert"><?= h($dbError) ?></div><?php endif; ?>

        <div id="setupScreen">
            <div class="topics" id="topicTabs">
<?php if (CURRENT_LANG === 'en'): ?>
                <button type="button" class="topic" data-topic="en_irr" onclick="selectTopic('en_irr')">不規則動詞<small>went・gone</small></button>
                <button type="button" class="topic" data-topic="en_cmp" onclick="selectTopic('en_cmp')">比較級<small>bigger・best</small></button>
                <button type="button" class="topic" data-topic="en_emo" onclick="selectTopic('en_emo')">-ed 與 -ing<small>bored・boring</small></button>
                <button type="button" class="topic" data-topic="en_prep" onclick="selectTopic('en_prep')">介系詞<small>in・on・at</small></button>
                <button type="button" class="topic" data-topic="en_word" onclick="selectTopic('en_word')">顏色與形容詞<small>意思・反義詞</small></button>
<?php else: ?>
                <button type="button" class="topic" data-topic="verb" onclick="selectTopic('verb')">動詞變化<small>て形・ない形</small></button>
                <button type="button" class="topic" data-topic="adj" onclick="selectTopic('adj')">形容詞變化<small>い・な</small></button>
                <button type="button" class="topic" data-topic="number" onclick="selectTopic('number')">數字與量詞<small>價錢・量詞</small></button>
                <button type="button" class="topic" data-topic="date" onclick="selectTopic('date')">日期與時間<small>月日・時刻</small></button>
                <button type="button" class="topic" data-topic="family" onclick="selectTopic('family')">家族稱謂<small>自己家・對方家</small></button>
                <button type="button" class="topic" data-topic="reltime" onclick="selectTopic('reltime')">時間詞<small>昨日・来週</small></button>
                <button type="button" class="topic" data-topic="period" onclick="selectTopic('period')">期間與頻率<small>〜時間・〜回</small></button>
                <button type="button" class="topic" data-topic="kosoado" onclick="selectTopic('kosoado')">こそあど<small>これ・ここ・上下</small></button>
                <button type="button" class="topic" data-topic="color" onclick="selectTopic('color')">顏色<small>赤い・緑の</small></button>
                <button type="button" class="topic" data-topic="adjword" onclick="selectTopic('adjword')">形容詞單字<small>意思・反義詞</small></button>
<?php endif; ?>
            </div>

            <div class="card">
<?php if (CURRENT_LANG === 'en'): ?>
                <div class="topic-panel" data-topic="en_irr" style="display: none;">
                    <h2 class="card-header">不規則動詞特訓</h2>
                    <div class="hint">常用不規則動詞的過去式、過去分詞。go - went - gone、bring - brought 這類要背的，也有 lie／lay 這種容易混的。</div>
                    <div class="section-label">要練哪一個形</div>
                    <div class="chips" data-chips="enIrr"></div>
                </div>

                <div class="topic-panel" data-topic="en_cmp" style="display: none;">
                    <h2 class="card-header">形容詞比較級・最高級特訓</h2>
                    <div class="hint">-er／-est、more／most、重複字尾（bigger）、y 改 i（easier），以及 good - better - best 這種不規則的。</div>
                    <div class="section-label">要練哪一個</div>
                    <div class="chips" data-chips="enCmp"></div>
                </div>

                <div class="topic-panel" data-topic="en_emo" style="display: none;">
                    <h2 class="card-header">-ed 與 -ing 形容詞特訓</h2>
                    <div class="hint">人覺得用 -ed（I was bored），事情讓人覺得用 -ing（the lecture was boring）。看句子選對的那一個。</div>
                </div>

                <div class="topic-panel" data-topic="en_prep" style="display: none;">
                    <h2 class="card-header">介系詞 in・on・at 特訓</h2>
                    <div class="hint">時間：年月季節用 in、星期日期用 on、時刻用 at。地點：裡面用 in、表面和公車用 on、一個點用 at。</div>
                </div>

                <div class="topic-panel" data-topic="en_word" style="display: none;">
                    <h2 class="card-header">顏色與形容詞特訓</h2>
                    <div class="hint">顏色（navy、beige 這類不常用但會遇到的）、常用形容詞的意思和反義詞（polite ↔ rude、shallow ↔ deep）。</div>
                    <div class="section-label">要練哪些</div>
                    <div class="chips" data-chips="enWord"></div>
                </div>

<?php else: ?>
                <div class="topic-panel" data-topic="verb" style="display: none;">
                    <h2 class="card-header">動詞變化特訓</h2>
                    <?php if (!$lessonGroups['verb']): ?>
                        <div class="hint">課本資料庫裡還沒有動詞。到 <a href="textbook.php">課本資料庫</a> 拍單字頁，AI 會記下每個動詞是第幾類，這裡就能出題了。</div>
                    <?php else: ?>
                        <div class="hint">題目從課本資料庫裡你學過的動詞出。</div>
                        <div class="section-label">要練哪幾課</div>
                        <?php renderLessonPicks($lessonGroups['verb'], 'verb'); ?>
                        <div class="section-label">要練哪幾種變化</div>
                        <div class="chips" data-chips="verb"></div>
                    <?php endif; ?>
                </div>

                <div class="topic-panel" data-topic="adj" style="display: none;">
                    <h2 class="card-header">形容詞變化特訓</h2>
                    <?php if (!$lessonGroups['adj']): ?>
                        <div class="hint">課本資料庫裡還沒有形容詞。到 <a href="textbook.php">課本資料庫</a> 拍單字頁，詞性標成「い形容詞」或「な形容詞」的單字就會出現在這裡。</div>
                    <?php else: ?>
                        <div class="hint">題目從課本資料庫裡的い形容詞、な形容詞出，特別注意 いい 和 きれい 這種陷阱。</div>
                        <div class="section-label">要練哪幾課</div>
                        <?php renderLessonPicks($lessonGroups['adj'], 'adj'); ?>
                        <div class="section-label">要練哪幾種變化</div>
                        <div class="chips" data-chips="adj"></div>
                    <?php endif; ?>
                </div>

                <div class="topic-panel" data-topic="number" style="display: none;">
                    <h2 class="card-header">數字與量詞特訓</h2>
                    <div class="hint">百、千的音變 (さんびゃく、はっせん)、價錢，以及常用量詞 1〜10 的念法。可以選「聽音選答案」練聽力。</div>
                    <div class="section-label">數字</div>
                    <div class="chips" data-chips="numberKinds"></div>
                    <div class="section-label">量詞</div>
                    <div class="chips" data-chips="counters"></div>
                </div>

                <div class="topic-panel" data-topic="date" style="display: none;">
                    <h2 class="card-header">日期與時間特訓</h2>
                    <div class="hint">ついたち、はつか、よっか／ようか、しがつ、くじ、ろっぷん 這些特殊念法會特別多考。</div>
                    <div class="section-label">要練哪些</div>
                    <div class="chips" data-chips="dateKinds"></div>
                </div>

                <div class="topic-panel" data-topic="family" style="display: none;">
                    <h2 class="card-header">家族稱謂特訓</h2>
                    <div class="hint">跟別人提到自己家人用謙稱 (はは、あに)，提到對方家人用尊稱 (お母さん、お兄さん)。</div>
                    <div class="section-label">要練哪一邊</div>
                    <div class="chips" data-chips="familySides"></div>
                </div>

                <div class="topic-panel" data-topic="reltime" style="display: none;">
                    <h2 class="card-header">時間詞特訓</h2>
                    <div class="hint">前天、上週、下個月、去年這類相對時間。特別注意年是例外（きょねん、ことし），月是 げつ 不是 がつ。可以選「聽音選答案」練聽力。</div>
                    <div class="section-label">要練哪些</div>
                    <div class="chips" data-chips="relTime"></div>
                </div>

                <div class="topic-panel" data-topic="period" style="display: none;">
                    <h2 class="card-header">期間與頻率特訓</h2>
                    <div class="hint">〜時間、〜日間、〜週間、〜か月、〜年間 的念法，還有「一週兩次」這種頻率說法。小心 3時（三點）和 3時間（三個小時）、一月和一か月。</div>
                    <div class="section-label">要練哪些</div>
                    <div class="chips" data-chips="periodKinds"></div>
                </div>

                <div class="topic-panel" data-topic="kosoado" style="display: none;">
                    <h2 class="card-header">こそあど與位置詞特訓</h2>
                    <div class="hint">こ＝靠近我、そ＝靠近對方、あ＝離兩人都遠、ど＝疑問。位置詞練 上・下・前・後ろ・隣・横・間 這些。</div>
                    <div class="section-label">こそあど</div>
                    <div class="chips" data-chips="kosoado"></div>
                    <div class="section-label">位置詞</div>
                    <div class="chips" data-chips="positionDirs"></div>
                </div>

                <div class="topic-panel" data-topic="color" style="display: none;">
                    <h2 class="card-header">顏色特訓</h2>
                    <div class="hint">赤・青・白・黒・黄色・茶色 有い形容詞（赤い車、黄色い花）；其他顏色要用「の」（緑の車、ピンクの服）。</div>
                    <div class="section-label">要練哪些</div>
                    <div class="chips" data-chips="colorKinds"></div>
                </div>

                <div class="topic-panel" data-topic="adjword" style="display: none;">
                    <h2 class="card-header">形容詞單字特訓</h2>
                    <div class="hint">常用い形容詞、な形容詞的意思和反義詞，還有接名詞時要不要加な（きれいな花、有名な人）。同音的 暑い・熱い・厚い 會放在一起考。形容詞的變化（〜くない、〜かった）在「形容詞變化」。</div>
                    <div class="section-label">要練哪些</div>
                    <div class="chips" data-chips="adjWordKinds"></div>
                </div>

<?php endif; ?>
                <div class="section-label">題數與作答方式 <span id="statNote" style="font-weight: 400;"></span></div>
                <div class="chips">
                    <label class="chip"><input type="radio" name="count" value="10">10 題</label>
                    <label class="chip"><input type="radio" name="count" value="20" checked>20 題</label>
                    <label class="chip"><input type="radio" name="count" value="40">40 題</label>
                </div>
                <div class="chips" style="margin-top: 8px;">
                    <label class="chip"><input type="radio" name="answerMode" value="choice" checked>四選一</label>
                    <label class="chip" id="listenModeChip"><input type="radio" name="answerMode" value="listen">聽音選答案</label>
                    <label class="chip"><input type="radio" name="answerMode" value="speak">自己念出來再看答案</label>
                    <label class="chip"><input type="checkbox" id="autoSpeak" checked>念出正確答案</label>
                </div>

                <button class="btn btn-primary btn-block" onclick="startDrill()">開始</button>
            </div>
        </div>

        <div id="drillScreen" class="card">
            <div class="progress"><span id="progText"></span><span id="scoreText"></span></div>
            <div class="bar"><div id="progBar"></div></div>
            <div id="listenBox" style="display: none; text-align: center; margin-bottom: 12px;">
                <button class="btn btn-secondary" onclick="playCurrent()">再聽一次</button>
            </div>
            <div class="prompt-word" id="promptWord"></div>
            <div class="prompt-reading" id="promptReading"></div>
            <div class="prompt-form" id="promptForm"></div>

            <div class="options" id="options"></div>
            <div id="speakBox" style="display: none;">
                <button class="btn btn-secondary btn-block" id="revealBtn" onclick="revealSpeak()">念好了，看答案</button>
                <div id="speakAnswer" style="display: none;">
                    <div class="answer-big" id="speakAnswerText"></div>
                    <div style="text-align: center; margin: 4px 0 8px;"><button class="btn btn-secondary" type="button" onclick="playCurrent()">播放答案</button></div>
                    <div class="feedback" id="speakRule" style="display: none; text-align: left; margin: 0 0 10px; background: var(--light-bg-1); color: var(--text-main); line-height: 1.7;"></div>
                    <div class="speak-actions">
                        <button class="btn btn-secondary" onclick="markSpeak(false)">念錯了</button>
                        <button class="btn btn-primary" onclick="markSpeak(true)">念對了</button>
                    </div>
                </div>
            </div>

            <div class="feedback" id="feedback"></div>
            <button class="btn btn-primary btn-block" id="nextBtn" style="display: none;" onclick="nextQuestion()">下一題</button>
            <div style="text-align: center; margin-top: 12px;"><button class="btn btn-secondary" style="padding: 6px 14px; font-size: 0.85rem;" onclick="finishDrill()">結束這一輪</button></div>
        </div>

        <div id="endScreen" class="card">
            <h2 class="card-header">這一輪結果</h2>
            <div class="result-num" id="resultNum"></div>
            <div class="hint" style="text-align: center;" id="resultSub"></div>
            <div class="section-label">答錯的題目</div>
            <div class="wrong-list" id="wrongList"></div>
            <button class="btn btn-primary btn-block" id="retryWrongBtn" onclick="retryWrong()">只練答錯的</button>
            <button class="btn btn-secondary btn-block" style="margin-top: 10px;" onclick="location.reload()">回到設定</button>
        </div>
    </div>

<script src="drill_verb.js?v=<?= @filemtime(__DIR__ . "/drill_verb.js") ?>"></script>
<script src="drill_topics.js?v=<?= @filemtime(__DIR__ . "/drill_topics.js") ?>"></script>
<script src="drill_topics_more.js?v=<?= @filemtime(__DIR__ . "/drill_topics_more.js") ?>"></script>
<script src="drill_topics_vocab.js?v=<?= @filemtime(__DIR__ . "/drill_topics_vocab.js") ?>"></script>
<script src="drill_en.js?v=<?= @filemtime(__DIR__ . "/drill_en.js") ?>"></script>
<script src="drill.js?v=<?= @filemtime(__DIR__ . "/drill.js") ?>"></script>
<script>
const WORDS = <?= json_encode($verbs, JSON_UNESCAPED_UNICODE) ?>;
const STATS = <?= json_encode((object)$stats, JSON_UNESCAPED_UNICODE) ?>;
const DRILL_LANG = <?= json_encode(CURRENT_LANG) ?>;
initDrill();
</script>
</body>
</html>
