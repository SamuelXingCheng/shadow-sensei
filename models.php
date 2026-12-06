<?php
// models.php
// AI 模型：看目前出題／評分（smart）和簡單工作（fast）各用哪個模型，從 Google 目前提供的模型清單裡換，並可測試。
require_once 'db.php';
require_once 'ai_models.php';
require_once 'AiService.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$ready = aiSettingsReady($pdo);
$apiKey = $config['GEMINI_API_KEY'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save') {
            if (!$ready) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-06_add_app_settings.sql。');
            foreach (array_keys(AI_MODEL_DEFAULTS) as $tier) {
                $m = trim((string)($_POST[$tier] ?? ''));
                if ($m !== '' && !aiModelValid($m)) throw new Exception("模型名稱看起來不對：{$m}");
                aiSettingSet($pdo, 'model_' . $tier, $m === '' ? null : $m);
                aiSettingSet($pdo, 'warn_' . $tier, null);
            }
            echo json_encode(['success' => true]);
            exit;
        }
        // 每項工作分開設定：值是 smart／fast／自訂模型名稱，空的就用預設分級
        if ($action === 'save_tasks') {
            if (!$ready) throw new Exception('請先在 phpMyAdmin 執行 migrations/2026-12-06_add_app_settings.sql。');
            $sets = json_decode((string)($_POST['tasks'] ?? '{}'), true) ?: [];
            foreach (AI_TASKS as $tasks) foreach ($tasks as $method => [$label, $def]) {
                $v = trim((string)($sets[$method] ?? ''));
                if ($v === $def) $v = '';
                if ($v !== '' && $v !== 'smart' && $v !== 'fast' && !aiModelValid($v)) throw new Exception("「{$label}」的模型名稱看起來不對：{$v}");
                aiSettingSet($pdo, 'task_' . $method, $v === '' ? null : $v);
                if ($v === '' || $v === 'smart' || $v === 'fast') aiSettingSet($pdo, 'warn_task_' . $method, null);
            }
            echo json_encode(['success' => true]);
            exit;
        }
        if ($action === 'test') {
            $tier = isset(AI_MODEL_DEFAULTS[$_POST['tier'] ?? '']) ? $_POST['tier'] : 'smart';
            $r = (new AiService($config))->ping($tier);
            echo json_encode(['success' => true] + $r, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($action === 'list') {
            if ($apiKey === '') throw new Exception('找不到 Gemini API Key。');
            $ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000&key=' . $apiKey);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
            $raw = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $j = json_decode((string)$raw, true);
            if ($code !== 200 || !isset($j['models'])) throw new Exception("取得模型清單失敗（HTTP {$code}）");
            $list = [];
            foreach ($j['models'] as $m) {
                $id = preg_replace('#^models/#', '', $m['name'] ?? '');
                if (strpos($id, 'gemini') !== 0 || !in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) continue;
                if (preg_match('/(embedding|image|tts|audio|live|robotics|computer-use)/', $id)) continue;
                $list[] = ['id' => $id, 'name' => $m['displayName'] ?? $id, 'desc' => mb_substr((string)($m['description'] ?? ''), 0, 160)];
            }
            usort($list, fn($a, $b) => strnatcmp($b['id'], $a['id']));
            echo json_encode(['success' => true, 'models' => $list], JSON_UNESCAPED_UNICODE);
            exit;
        }
        throw new Exception('未知的動作');
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

$cur = aiModels($config, $pdo);
$srcName = ['db' => '這個頁面的設定', 'config' => 'config.php', 'default' => '內建預設'];
$warn = ['smart' => aiSettingGet($pdo, 'warn_smart'), 'fast' => aiSettingGet($pdo, 'warn_fast')];
$legacy = $config['GEMINI_MODEL'] ?? '';
$taskSet = aiTaskOverrides($pdo);
$taskWarn = [];
if ($ready) foreach ($pdo->query("SELECT k, v FROM app_settings WHERE k LIKE 'warn\\_task\\_%'") as $r) $taskWarn[substr($r['k'], 10)] = $r['v'];
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI 模型 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        h2 { font-size: 1rem; margin: 0 0 8px; }
        .sub, .muted { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; }
        .sub { margin-bottom: 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .tier { display: grid; grid-template-columns: 1fr auto; gap: 8px; align-items: center; padding: 10px 0; border-top: 1px solid var(--border-color); }
        .tier:first-of-type { border-top: 0; }
        .tier b { font-size: 1.05rem; }
        input[type=text] { width: 100%; box-sizing: border-box; padding: 7px 9px; border-radius: 6px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); font-family: inherit; font-size: 0.9rem; margin-top: 6px; }
        .btn { border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; font-family: inherit; }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .warn { color: #ffc400; font-size: 0.85rem; margin-top: 4px; }
        .ok { color: #57d9a3; font-size: 0.85rem; }
        .err { color: var(--danger-color); font-size: 0.85rem; }
        table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        td { padding: 6px 4px; border-top: 1px solid var(--border-color); vertical-align: top; }
        td code { font-size: 0.85rem; }
        .pick { white-space: nowrap; }
        .tgroup { font-weight: 700; font-size: 0.9rem; margin: 14px 0 4px; color: var(--primary-color); }
        .task { display: grid; grid-template-columns: 1fr minmax(220px, 300px); gap: 8px; align-items: center; padding: 6px 0; border-top: 1px solid var(--border-color); font-size: 0.9rem; }
        .task select, .task input { width: 100%; box-sizing: border-box; padding: 5px 7px; border-radius: 6px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); font-family: inherit; font-size: 0.85rem; }
        .task input { margin-top: 4px; }
        .changed { font-size: 0.72rem; border: 1px solid #ffc400; color: #ffc400; border-radius: 999px; padding: 0 6px; }
        @media (max-width: 560px) { .task { grid-template-columns: 1fr; } }
        .pick .btn { padding: 3px 8px; font-size: 0.78rem; }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>AI 模型</h1>
    <div class="sub">模型分兩級：「出題與評分」給需要判斷品質的工作，「簡單工作」給標級數、分類這類工作，比較便宜也比較快。每一項工作預設用哪一級列在下面，也可以一項一項分開改。Google 換新模型或下架舊模型時，在這裡換掉就好；設定的模型下架時會自動改用內建預設，並在這裡顯示警告。</div>

    <?php if (!$ready): ?>
        <div class="card warn">要在這頁存設定，請先在 phpMyAdmin 執行 <code>migrations/2026-12-06_add_app_settings.sql</code>。還沒執行時照 config.php 或內建預設。</div>
    <?php endif; ?>
    <?php if ($legacy && aiModelRetired($legacy)): ?>
        <div class="card warn">config.php 的 GEMINI_MODEL 是 <code><?= $h($legacy) ?></code>，這個模型已在 2026-12-01 下架（Google 會自動轉到 gemini-3.5-flash-lite），所以系統不用它，改用下面的設定。</div>
    <?php endif; ?>

    <div class="card">
        <?php foreach (AI_MODEL_TIERS as $tier => $label): ?>
            <div class="tier">
                <div>
                    <b><?= $h($label) ?></b> <span class="muted">目前：<code><?= $h($cur[$tier][0]) ?></code>（<?= $h($srcName[$cur[$tier][1]]) ?>）</span>
                    <input type="text" id="in-<?= $tier ?>" value="<?= $cur[$tier][1] === 'db' ? $h($cur[$tier][0]) : '' ?>" placeholder="留空 = <?= $h($cur[$tier][1] === 'config' ? $cur[$tier][0] . '（config.php）' : AI_MODEL_DEFAULTS[$tier] . '（內建預設）') ?>">
                    <?php if ($warn[$tier]): ?><div class="warn"><?= $h($warn[$tier]) ?></div><?php endif; ?>
                    <div id="test-<?= $tier ?>" class="muted"></div>
                </div>
                <button class="btn" type="button" data-test="<?= $tier ?>">測試</button>
            </div>
        <?php endforeach; ?>
        <div style="margin-top: 10px;"><button class="btn btn-primary" id="saveBtn" <?= $ready ? '' : 'disabled' ?>>儲存</button> <span id="saveMsg" class="muted"></span></div>
        <div class="muted" style="margin-top: 8px;">內建預設（2026-12-06）：出題與評分 <code><?= AI_MODEL_DEFAULTS['smart'] ?></code>、簡單工作 <code><?= AI_MODEL_DEFAULTS['fast'] ?></code>。也可以填 Google 的自動更新名稱（例如 gemini-flash-latest），會跟著 Google 換，但 Google 建議用固定名稱，換之前比較好測試。</div>
    </div>

    <div class="card">
        <h2>每一項工作用哪個模型</h2>
        <div class="muted" style="margin-bottom: 8px;">預設依工作難度分到兩級。想讓某一項用別的，就在這裡改：選另一級，或選「指定模型」填一個模型名稱（例如只讓「一段話評分」用更強的模型）。改完按最下面的儲存。</div>
        <?php foreach (AI_TASKS as $group => $tasks): ?>
            <div class="tgroup"><?= $h($group) ?></div>
            <?php foreach ($tasks as $method => [$label, $def]):
                $v = $taskSet[$method] ?? '';
                $mode = $v === '' ? $def : (($v === 'smart' || $v === 'fast') ? $v : 'custom'); ?>
                <div class="task" data-method="<?= $h($method) ?>" data-def="<?= $def ?>">
                    <div class="tl"><?= $h($label) ?><?php if ($mode !== $def): ?> <span class="changed">已改</span><?php endif; ?>
                        <?php if (!empty($taskWarn[$method])): ?><div class="warn"><?= $h($taskWarn[$method]) ?></div><?php endif; ?></div>
                    <div class="tc">
                        <select class="tsel">
                            <?php foreach (AI_MODEL_TIERS as $tier => $tname): ?>
                                <option value="<?= $tier ?>" <?= $mode === $tier ? 'selected' : '' ?>><?= $h($tname) ?>（<?= $h($cur[$tier][0]) ?>）<?= $tier === $def ? '・預設' : '' ?></option>
                            <?php endforeach; ?>
                            <option value="custom" <?= $mode === 'custom' ? 'selected' : '' ?>>指定模型</option>
                        </select>
                        <input type="text" class="tcustom" placeholder="模型名稱，例如 gemini-4-carbon" value="<?= $mode === 'custom' ? $h($v) : '' ?>" <?= $mode === 'custom' ? '' : 'hidden' ?>>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <div style="margin-top: 12px;"><button class="btn btn-primary" id="saveTasks" <?= $ready ? '' : 'disabled' ?>>儲存每項工作的設定</button> <button class="btn" id="resetTasks" type="button">全部改回預設</button> <span id="taskMsg" class="muted"></span></div>
    </div>

    <div class="card">
        <h2>你的金鑰目前能用的模型</h2>
        <div class="muted" id="listNote">載入中…</div>
        <table id="list"></table>
    </div>
</div>
<script>
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
async function post(data) {
    const fd = new FormData(); Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    const j = await (await fetch('models.php', { method: 'POST', body: fd })).json();
    if (!j.success) throw new Error(j.error || '失敗');
    return j;
}
document.querySelectorAll('[data-test]').forEach(b => b.onclick = async () => {
    const tier = b.dataset.test, out = $('test-' + tier);
    b.disabled = true; out.className = 'muted'; out.textContent = '測試中…（測的是已儲存的設定）';
    try { const j = await post({ action: 'test', tier }); out.className = 'ok'; out.textContent = `${j.model} 可以用，花了 ${(j.ms / 1000).toFixed(1)} 秒`; }
    catch (e) { out.className = 'err'; out.textContent = e.message.slice(0, 300); }
    b.disabled = false;
});
document.querySelectorAll('.task .tsel').forEach(sel => sel.onchange = () => {
    const inp = sel.parentNode.querySelector('.tcustom');
    inp.hidden = sel.value !== 'custom';
    if (!inp.hidden) inp.focus();
});
$('resetTasks').onclick = () => document.querySelectorAll('.task').forEach(t => { t.querySelector('.tsel').value = t.dataset.def; t.querySelector('.tcustom').hidden = true; });
$('saveTasks').onclick = async () => {
    const tasks = {};
    for (const t of document.querySelectorAll('.task')) {
        const v = t.querySelector('.tsel').value;
        tasks[t.dataset.method] = v === 'custom' ? t.querySelector('.tcustom').value.trim() : v;
        if (v === 'custom' && !tasks[t.dataset.method]) { $('taskMsg').textContent = '選了「指定模型」的請填模型名稱。'; t.querySelector('.tcustom').focus(); return; }
    }
    $('taskMsg').textContent = '儲存中…';
    try { await post({ action: 'save_tasks', tasks: JSON.stringify(tasks) }); location.reload(); }
    catch (e) { $('taskMsg').textContent = e.message; }
};
$('saveBtn').onclick = async () => {
    $('saveMsg').textContent = '儲存中…';
    try { await post({ action: 'save', smart: $('in-smart').value.trim(), fast: $('in-fast').value.trim() }); location.reload(); }
    catch (e) { $('saveMsg').textContent = e.message; }
};
(async () => {
    try {
        const j = await post({ action: 'list' });
        $('listNote').textContent = `共 ${j.models.length} 個可以產生文字的 Gemini 模型（新的在上面）。按「出題」或「簡單」填進上面的欄位，再按儲存。`;
        $('list').innerHTML = j.models.map(m => `<tr><td><code>${esc(m.id)}</code><div class="muted">${esc(m.name)}${m.desc ? '：' + esc(m.desc) : ''}</div></td>
            <td class="pick"><button class="btn" data-fill="smart" data-id="${esc(m.id)}">出題</button> <button class="btn" data-fill="fast" data-id="${esc(m.id)}">簡單</button></td></tr>`).join('');
        $('list').querySelectorAll('[data-fill]').forEach(b => b.onclick = () => { $('in-' + b.dataset.fill).value = b.dataset.id; $('in-' + b.dataset.fill).focus(); });
    } catch (e) { $('listNote').textContent = e.message; }
})();
</script>
</body>
</html>
