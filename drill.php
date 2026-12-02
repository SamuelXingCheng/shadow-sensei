<?php
// drill.php
// 主題特訓：規則固定、組合很多的主題 (目前是動詞變化)，大量快速出題、立刻對答案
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
        SELECT v.id, v.lesson_id, v.word, v.reading, v.verb_group, v.dict_form,
               l.title AS lesson_title, COALESCE(t.title, '未指定課本') AS book_title, COALESCE(l.textbook_id, 0) AS book_id
        FROM lesson_vocab v
        JOIN lessons l ON l.id = v.lesson_id
        LEFT JOIN textbooks t ON t.id = l.textbook_id
        WHERE v.part_of_speech = '動詞' AND l.target_lang = ?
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
        WHERE user_id = ? AND topic = 'verb' AND created_at > NOW() - INTERVAL 60 DAY
        GROUP BY item_key
    ");
    $stmt->execute([CURRENT_USER_ID]);
    foreach ($stmt->fetchAll() as $r) {
        $stats[$r['item_key']] = ['n' => (int)$r['n'], 'wrong' => (int)$r['wrong'], 'ms' => (int)$r['ms']];
    }
} catch (PDOException $e) {
    // 還沒建作答紀錄表時，照常可以練
}

// 依課本、課程整理成勾選清單
$lessonGroups = [];
foreach ($verbs as $v) {
    $book = $v['book_title'];
    $lid = (int)$v['lesson_id'];
    if (!isset($lessonGroups[$book][$lid])) $lessonGroups[$book][$lid] = ['title' => $v['lesson_title'], 'count' => 0];
    $lessonGroups[$book][$lid]['count']++;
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
            --text-muted: #5e6c84; --border-color: #dfe1e6;
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: var(--bg-color); color: var(--text-main); margin: 0; line-height: 1.5; }

        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; padding: 4px 0; }
        .nav-link:hover, .nav-link.active { color: var(--primary-color); font-weight: 600; }
        .badge { background-color: #e9f2ff; color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }

        .container { max-width: 720px; margin: 28px auto; padding: 0 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 22px; margin-bottom: 18px; }
        .card-header { margin: 0 0 12px; font-size: 1.05rem; font-weight: 600; }
        .hint { font-size: 0.85rem; color: var(--text-muted); }
        .alert { padding: 14px; border-radius: 4px; margin-bottom: 18px; background: #ffebe6; color: var(--danger-color); }

        .topics { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 18px; }
        .topic { border: 1px solid var(--border-color); background: var(--card-bg); border-radius: 6px; padding: 10px 6px; text-align: center; font-size: 0.9rem; font-weight: 600; }
        .topic.on { border-color: var(--primary-color); color: var(--primary-color); background: #e9f2ff; }
        .topic.soon { color: #a5adba; }
        .topic small { display: block; font-weight: 400; font-size: 0.72rem; }

        .section-label { font-size: 0.8rem; font-weight: 700; color: var(--text-muted); margin: 14px 0 6px; }
        .chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .chip { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--border-color); border-radius: 18px; padding: 6px 12px; font-size: 0.9rem; cursor: pointer; background: var(--card-bg); user-select: none; }
        .chip input { margin: 0; }
        .chip:has(input:checked) { border-color: var(--primary-color); background: #e9f2ff; color: var(--primary-color); }
        .chip .acc { font-size: 0.72rem; color: var(--text-muted); }
        .book-name { font-size: 0.85rem; font-weight: 600; margin: 8px 0 4px; }

        .btn { padding: 12px 20px; border: none; border-radius: 6px; font-weight: 600; font-size: 1rem; cursor: pointer; }
        .btn-primary { background: var(--primary-color); color: #fff; }
        .btn-secondary { background: var(--card-bg); color: var(--text-main); border: 1px solid var(--border-color); }
        .btn-block { width: 100%; margin-top: 18px; }

        #drillScreen, #endScreen { display: none; }
        .progress { display: flex; justify-content: space-between; font-size: 0.85rem; color: var(--text-muted); margin-bottom: 8px; }
        .bar { height: 6px; background: #ebecf0; border-radius: 3px; overflow: hidden; margin-bottom: 18px; }
        .bar > div { height: 100%; background: var(--primary-color); width: 0; transition: width 0.2s; }
        .prompt-word { font-size: 2.2rem; font-weight: 700; text-align: center; }
        .prompt-reading { text-align: center; color: var(--text-muted); font-size: 0.95rem; }
        .prompt-form { text-align: center; margin: 14px 0 20px; font-size: 1.3rem; font-weight: 700; color: var(--danger-color); }
        .options { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .option { padding: 16px 8px; font-size: 1.25rem; border: 2px solid var(--border-color); border-radius: 8px; background: var(--card-bg); cursor: pointer; color: var(--text-main); -webkit-tap-highlight-color: transparent; }
        .option.correct { border-color: var(--success-color); background: #e3fcef; color: #006644; font-weight: 700; }
        .option.wrong { border-color: var(--danger-color); background: #ffebe6; color: var(--danger-color); }
        .option:disabled { cursor: default; }
        .feedback { margin-top: 16px; padding: 12px 14px; border-radius: 6px; font-size: 0.92rem; display: none; }
        .feedback.ok { background: #e3fcef; color: #006644; }
        .feedback.ng { background: #fff4e5; color: #7a4100; }
        .answer-big { font-size: 1.6rem; font-weight: 700; text-align: center; margin: 6px 0; }
        .speak-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .result-num { font-size: 2.4rem; font-weight: 700; color: var(--primary-color); text-align: center; }
        .wrong-list div { padding: 6px 0; border-bottom: 1px solid #f0f1f3; font-size: 0.95rem; }

        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { text-align: center; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; }
            .topics { grid-template-columns: repeat(2, 1fr); }
            .card { padding: 16px; }
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <div class="navbar-brand">語言加強中心</div>
        <div class="navbar-nav">
            <a href="dashboard.php" class="nav-link">內容解析台</a>
            <a href="waitlist.php" class="nav-link">待歸檔清單<span class="badge"><?= (int)$waitlistCount ?></span></a>
            <a href="index.php" class="nav-link">逐句特訓</a>
            <a href="review.php" class="nav-link">智能複習</a>
            <a href="reading.php" class="nav-link">書籍閱讀</a>
            <a href="audio_manager.php" class="nav-link">句子管理</a>
            <a href="textbook.php" class="nav-link">課本資料庫</a>
            <a href="drill.php" class="nav-link active">主題特訓</a>
        </div>
    </nav>

    <div class="container">
        <?php if ($dbError): ?><div class="alert"><?= h($dbError) ?></div><?php endif; ?>

        <div id="setupScreen">
            <div class="topics">
                <div class="topic on">動詞變化<small>て形・ない形…</small></div>
                <div class="topic soon">數字與量詞<small>準備中</small></div>
                <div class="topic soon">日期與星期<small>準備中</small></div>
                <div class="topic soon">時間<small>準備中</small></div>
            </div>

            <div class="card">
                <h2 class="card-header">動詞變化特訓</h2>
                <?php if (!$verbs): ?>
                    <div class="hint">課本資料庫裡還沒有動詞。到 <a href="textbook.php">課本資料庫</a> 拍單字頁，AI 會記下每個動詞是第幾類，這裡就能出題了。</div>
                <?php else: ?>
                    <div class="hint">題目從課本資料庫裡你學過的動詞出。答錯的題目之後會更常出現。</div>

                    <div class="section-label">要練哪幾課</div>
                    <?php foreach ($lessonGroups as $book => $lessonsInBook): ?>
                        <div class="book-name"><?= h($book) ?></div>
                        <div class="chips">
                            <?php foreach ($lessonsInBook as $lid => $info): ?>
                                <label class="chip"><input type="checkbox" class="lesson-pick" value="<?= $lid ?>" checked><?= h($info['title']) ?> <span class="acc"><?= $info['count'] ?> 個</span></label>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>

                    <div class="section-label">要練哪幾種變化 <span id="formAccNote" style="font-weight: 400;"></span></div>
                    <div class="chips" id="formChips"></div>

                    <div class="section-label">題數與作答方式</div>
                    <div class="chips">
                        <label class="chip"><input type="radio" name="count" value="10">10 題</label>
                        <label class="chip"><input type="radio" name="count" value="20" checked>20 題</label>
                        <label class="chip"><input type="radio" name="count" value="40">40 題</label>
                    </div>
                    <div class="chips" style="margin-top: 8px;">
                        <label class="chip"><input type="radio" name="answerMode" value="choice" checked>四選一</label>
                        <label class="chip"><input type="radio" name="answerMode" value="speak">自己念出來再看答案</label>
                        <label class="chip"><input type="checkbox" id="autoSpeak" checked>念出正確答案</label>
                    </div>

                    <button class="btn btn-primary btn-block" onclick="startDrill()">開始</button>
                <?php endif; ?>
            </div>
        </div>

        <div id="drillScreen" class="card">
            <div class="progress"><span id="progText"></span><span id="scoreText"></span></div>
            <div class="bar"><div id="progBar"></div></div>
            <div class="prompt-word" id="promptWord"></div>
            <div class="prompt-reading" id="promptReading"></div>
            <div class="prompt-form" id="promptForm"></div>

            <div class="options" id="options"></div>
            <div id="speakBox" style="display: none;">
                <button class="btn btn-secondary btn-block" id="revealBtn" onclick="revealSpeak()">念好了，看答案</button>
                <div id="speakAnswer" style="display: none;">
                    <div class="answer-big" id="speakAnswerText"></div>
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

<script src="drill_verb.js"></script>
<script>
const VERBS = <?= json_encode($verbs, JSON_UNESCAPED_UNICODE) ?>;
const STATS = <?= json_encode((object)$stats, JSON_UNESCAPED_UNICODE) ?>;
const DEFAULT_FORMS = ['te', 'nai', 'ta', 'dict'];

const TE_RULE = { 'う': 'う・つ・る → って', 'つ': 'う・つ・る → って', 'る': 'う・つ・る → って', 'む': 'む・ぶ・ぬ → んで', 'ぶ': 'む・ぶ・ぬ → んで', 'ぬ': 'む・ぶ・ぬ → んで', 'く': 'く → いて (行く例外：行って)', 'ぐ': 'ぐ → いで', 'す': 'す → して' };
const GROUP_NAME = { 1: '第一類', 2: '第二類', 3: '第三類' };

// 各種變化最近的正確率，顯示在勾選框旁邊
function formAccuracy(form) {
    let n = 0, wrong = 0;
    for (const [k, s] of Object.entries(STATS)) {
        if (k.endsWith(':' + form)) { n += s.n; wrong += s.wrong; }
    }
    return n ? Math.round((1 - wrong / n) * 100) : null;
}

(function renderFormChips() {
    const box = document.getElementById('formChips');
    if (!box) return;
    Object.entries(VerbDrill.FORMS).forEach(([key, f]) => {
        const acc = formAccuracy(key);
        const label = document.createElement('label');
        label.className = 'chip';
        label.innerHTML = `<input type="checkbox" class="form-pick" value="${key}" ${DEFAULT_FORMS.includes(key) ? 'checked' : ''}>${f.label}` +
            (acc !== null ? ` <span class="acc" style="color: ${acc < 70 ? 'var(--danger-color)' : 'var(--text-muted)'}">${acc}%</span>` : '');
        box.appendChild(label);
    });
    if (Object.keys(STATS).length) document.getElementById('formAccNote').innerText = '(百分比是最近 60 天的正確率)';
})();

let queue = [], qIndex = 0, correctCount = 0, answeredCount = 0, wrongItems = [], current = null, shownAt = 0, answered = false;
let audio = new Audio();

function shuffle(a) { for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; }

function buildPool(lessonIds, forms) {
    const pool = [];
    VERBS.forEach(raw => {
        if (!lessonIds.includes(String(raw.lesson_id))) return;
        const v = VerbDrill.normalize(raw);
        if (!v) return;
        forms.forEach(form => {
            if (!VerbDrill.supports(v, form)) return;
            const kana = VerbDrill.conjugate(v.dictKana, v.group, form);
            if (!kana) return;
            pool.push({ key: `verb:${raw.id}:${form}`, v, raw, form, kana, display: VerbDrill.withKanji(v, kana) });
        });
    });
    return pool;
}

// 依過去答錯比例加權抽題：從沒練過的稍微優先，常錯的明顯優先
function weightedPick(pool, count) {
    const items = pool.map(it => {
        const s = STATS[it.key];
        const w = s ? 1 + 4 * (s.wrong / s.n) : 1.5;
        return { it, w };
    });
    const picked = [];
    while (picked.length < count && items.length) {
        const total = items.reduce((t, x) => t + x.w, 0);
        let r = Math.random() * total;
        let idx = items.findIndex(x => (r -= x.w) <= 0);
        if (idx < 0) idx = items.length - 1;
        picked.push(items[idx].it);
        items.splice(idx, 1);
    }
    // 題目不夠就重複出
    while (picked.length < count && pool.length) picked.push(pool[Math.floor(Math.random() * pool.length)]);
    return picked;
}

function startDrill(items) {
    if (!items) {
        const lessonIds = [...document.querySelectorAll('.lesson-pick:checked')].map(c => c.value);
        const forms = [...document.querySelectorAll('.form-pick:checked')].map(c => c.value);
        if (!lessonIds.length) return alert('請至少勾選一課。');
        if (!forms.length) return alert('請至少勾選一種變化。');
        const pool = buildPool(lessonIds, forms);
        if (!pool.length) return alert('這幾課的動詞資料不完整 (缺讀音或動詞分類)，請到課本資料庫補上。');
        const count = parseInt(document.querySelector('input[name="count"]:checked').value, 10);
        items = weightedPick(pool, count);
    }
    queue = items.slice();
    qIndex = 0; correctCount = 0; answeredCount = 0; wrongItems = [];
    document.getElementById('setupScreen').style.display = 'none';
    document.getElementById('endScreen').style.display = 'none';
    document.getElementById('drillScreen').style.display = 'block';
    showQuestion();
}

function answerMode() {
    const el = document.querySelector('input[name="answerMode"]:checked');
    return el ? el.value : 'choice';
}

function showQuestion() {
    if (qIndex >= queue.length) return finishDrill();
    current = queue[qIndex];
    answered = false;
    document.getElementById('progText').innerText = `第 ${qIndex + 1} / ${queue.length} 題`;
    document.getElementById('scoreText').innerText = answeredCount ? `答對 ${correctCount} / ${answeredCount}` : '';
    document.getElementById('progBar').style.width = `${qIndex / queue.length * 100}%`;
    document.getElementById('promptWord').innerText = current.raw.word;
    document.getElementById('promptReading').innerText = current.raw.reading || '';
    document.getElementById('promptForm').innerText = `→ ${VerbDrill.FORMS[current.form].label}`;
    document.getElementById('feedback').style.display = 'none';
    document.getElementById('nextBtn').style.display = 'none';

    const opts = document.getElementById('options');
    const speakBox = document.getElementById('speakBox');
    if (answerMode() === 'choice') {
        speakBox.style.display = 'none';
        opts.style.display = 'grid';
        const wrongs = shuffle(VerbDrill.distractors(current.v, current.form, current.kana)
            .map(k => VerbDrill.withKanji(current.v, k))
            .filter((d, i, arr) => d !== current.display && arr.indexOf(d) === i)).slice(0, 3);
        const choices = shuffle([current.display, ...wrongs]);
        opts.innerHTML = '';
        choices.forEach(c => {
            const b = document.createElement('button');
            b.className = 'option';
            b.innerText = c;
            b.onclick = () => choose(b, c);
            opts.appendChild(b);
        });
    } else {
        opts.style.display = 'none';
        speakBox.style.display = 'block';
        document.getElementById('revealBtn').style.display = 'block';
        document.getElementById('speakAnswer').style.display = 'none';
    }
    shownAt = Date.now();
}

function ruleText(it) {
    const v = it.v;
    let text = `${GROUP_NAME[v.group]}動詞，辭書形 ${VerbDrill.withKanji(v, v.dictKana)}。`;
    if (v.group === 1 && (it.form === 'te' || it.form === 'ta')) {
        text += ` て形／た形音便：${TE_RULE[v.dictKana.slice(-1)] || ''}`;
    } else {
        text += ' ' + VerbDrill.GROUP_RULE[v.group];
    }
    return text;
}

function speak(text) {
    if (!document.getElementById('autoSpeak').checked) return;
    const fd = new FormData();
    fd.append('text', text);
    fd.append('lang', 'ja-JP');
    fetch('api.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
        if (d.audioUrl) { audio.src = d.audioUrl; audio.play().catch(() => {}); }
    }).catch(() => {});
}

function record(isCorrect, userAnswer) {
    const ms = Date.now() - shownAt;
    answeredCount++;
    if (isCorrect) correctCount++;
    else if (!wrongItems.includes(current)) wrongItems.push(current);
    const fd = new FormData();
    fd.append('action', 'log');
    fd.append('topic', 'verb');
    fd.append('item_key', current.key);
    fd.append('prompt', `${current.raw.word} → ${VerbDrill.FORMS[current.form].label}`);
    fd.append('answer', current.display);
    fd.append('user_answer', userAnswer);
    fd.append('is_correct', isCorrect ? 1 : 0);
    fd.append('response_ms', ms);
    fetch('drill_api.php', { method: 'POST', body: fd }).catch(() => {});

    // 答錯的題目在 3 題後再考一次 (同一題最多重考一次)
    if (!isCorrect && !current.retried) {
        const again = Object.assign({}, current, { retried: true });
        queue.splice(Math.min(queue.length, qIndex + 4), 0, again);
    }

    const fb = document.getElementById('feedback');
    fb.className = 'feedback ' + (isCorrect ? 'ok' : 'ng');
    fb.innerHTML = (isCorrect ? '答對了！' : `正確答案是 <b>${current.display}</b>（${current.kana}），等一下會再考一次。`) +
        `<div style="margin-top: 6px;">${ruleText(current)}</div>`;
    fb.style.display = 'block';
    speak(current.kana);

    if (isCorrect) {
        setTimeout(() => { if (answered && queue[qIndex] === current) nextQuestion(); }, 1200);
    } else {
        document.getElementById('nextBtn').style.display = 'block';
    }
}

function choose(btn, choice) {
    if (answered) return;
    answered = true;
    const ok = choice === current.display;
    document.querySelectorAll('#options .option').forEach(b => {
        b.disabled = true;
        if (b.innerText === current.display) b.classList.add('correct');
    });
    if (!ok) btn.classList.add('wrong');
    record(ok, choice);
}

function revealSpeak() {
    document.getElementById('revealBtn').style.display = 'none';
    document.getElementById('speakAnswerText').innerText = `${current.display}（${current.kana}）`;
    document.getElementById('speakAnswer').style.display = 'block';
    speak(current.kana);
}

function markSpeak(ok) {
    if (answered) return;
    answered = true;
    document.getElementById('speakAnswer').style.display = 'none';
    record(ok, ok ? '(自評念對)' : '(自評念錯)');
}

function nextQuestion() {
    qIndex++;
    showQuestion();
}

function finishDrill() {
    document.getElementById('drillScreen').style.display = 'none';
    document.getElementById('endScreen').style.display = 'block';
    const pct = answeredCount ? Math.round(correctCount / answeredCount * 100) : 0;
    document.getElementById('resultNum').innerText = `${pct}%`;
    document.getElementById('resultSub').innerText = `答對 ${correctCount} / ${answeredCount} 題（含重考）`;
    const list = document.getElementById('wrongList');
    list.innerHTML = wrongItems.length
        ? wrongItems.map(it => `<div>${it.raw.word} → ${VerbDrill.FORMS[it.form].label}：<b>${it.display}</b> <span class="hint">${GROUP_NAME[it.v.group]}</span></div>`).join('')
        : '<div class="hint">全部答對，太強了！</div>';
    document.getElementById('retryWrongBtn').style.display = wrongItems.length ? 'block' : 'none';
}

function retryWrong() {
    startDrill(shuffle(wrongItems.map(it => Object.assign({}, it, { retried: false }))));
}
</script>
</body>
</html>
