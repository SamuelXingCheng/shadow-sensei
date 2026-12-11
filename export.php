<?php
// export.php
// 匯出紀錄：把自己的練習紀錄下載成 CSV（一張表一個檔）或 JSON（全部一個檔），拿去別的地方分析。
//   - 要登入（db.php），只匯出登入的人自己的紀錄（user_id），兩種語言都包含（有 target_lang 欄位的表會標出來）
//   - 只讀資料庫，不改任何東西
//   - 可以選「從哪天開始」，不選就全部
require_once 'db.php';
require_once 'export_lib.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$uid = (int)CURRENT_USER_ID;
$from = exportCleanDate($_GET['from'] ?? '');
$tables = exportAvailable($pdo);
$download = $_GET['download'] ?? '';

if ($download === 'csv' || $download === 'json') {
    @set_time_limit(300);
    // 大表也不會一次讀進記憶體
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stamp = date('Ymd');
    $suffix = $from !== null ? '_from' . str_replace('-', '', $from) : '';
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');

    if ($download === 'csv') {
        $name = (string)($_GET['table'] ?? '');
        if (!isset($tables[$name])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo '沒有這張表，或資料庫還沒建這張表。';
            exit;
        }
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"shadow-sensei_{$name}{$suffix}_{$stamp}.csv\"");
        exportWriteCsv($pdo, $name, $uid, $from, $out);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"shadow-sensei_all{$suffix}_{$stamp}.json\"");
    exportWriteJson($pdo, $tables, $uid, $from, $out, [
        'app' => 'shadow-sensei',
        'exported_at' => date('c'),
        'user_id' => $uid,
    ]);
    exit;
}

// 頁面：每張表的筆數和下載連結
$counts = [];
foreach (array_keys($tables) as $name) {
    try { $counts[$name] = exportCount($pdo, $name, $uid, $from); } catch (Exception $e) { $counts[$name] = null; }
}
$missing = array_diff(array_keys(EXPORT_TABLES), array_keys($tables));
$q = fn(array $p) => 'export.php?' . http_build_query($p + ($from !== null ? ['from' => $from] : []));
?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>匯出紀錄 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; margin: 0; }
        .wrap { max-width: 760px; margin: 0 auto; padding: 24px 16px 60px; box-sizing: border-box; }
        h1 { font-size: 1.4rem; margin: 0 0 4px; }
        .sub, .muted { color: var(--text-muted); font-size: 0.85rem; line-height: 1.7; }
        .sub { margin-bottom: 16px; }
        .card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
        .btn { display: inline-block; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); border-radius: 6px; padding: 7px 14px; font-size: 0.88rem; cursor: pointer; font-family: inherit; text-decoration: none; }
        .btn-primary { background: var(--primary-color); color: #121212; border-color: var(--primary-color); font-weight: 600; }
        .btn-sm { padding: 3px 10px; font-size: 0.8rem; }
        table { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
        td { padding: 8px 4px; border-top: 1px solid var(--border-color); vertical-align: middle; }
        td.n { text-align: right; white-space: nowrap; }
        td.a { text-align: right; white-space: nowrap; width: 1%; }
        code { font-size: 0.8rem; color: var(--text-muted); }
        form.from { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        input[type=date] { padding: 6px 8px; border-radius: 6px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); font-family: inherit; }
    </style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="wrap">
    <h1>匯出紀錄</h1>
    <div class="sub">把你自己的練習紀錄下載下來，拿去別的地方分析。只會匯出目前登入的人（<?= $h(AUTH_USERS[$uid] ?? $uid) ?>）的紀錄，日文和英文都包含；這頁只讀資料庫，不會改任何東西。</div>

    <div class="card">
        <form class="from" method="get" action="export.php">
            <label for="from">從哪天開始</label>
            <input type="date" id="from" name="from" value="<?= $h($from ?? '') ?>">
            <button class="btn" type="submit">套用</button>
            <?php if ($from !== null): ?><a class="btn" href="export.php">全部日期</a><?php endif; ?>
        </form>
        <div class="muted" style="margin-top:8px"><?= $from !== null ? '只匯出 ' . $h($from) . ' 以後的紀錄。' : '目前是全部日期。' ?></div>
    </div>

    <div class="card">
        <a class="btn btn-primary" href="<?= $h($q(['download' => 'json'])) ?>">全部下載（一個 JSON 檔）</a>
        <div class="muted" style="margin-top:8px">要整份交給 AI 或程式分析就用這個。想用試算表看，就在下面一張一張下載 CSV。</div>
    </div>

    <div class="card">
        <table>
            <?php foreach ($tables as $name => $def): ?>
                <tr>
                    <td><?= $h($def['label']) ?><br><code><?= $h($name) ?></code></td>
                    <td class="n"><?= $counts[$name] === null ? '—' : number_format($counts[$name]) . ' 筆' ?></td>
                    <td class="a"><a class="btn btn-sm" href="<?= $h($q(['download' => 'csv', 'table' => $name])) ?>">CSV</a></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php if ($missing): ?>
            <div class="muted" style="margin-top:10px">資料庫裡還沒有這些表（對應的 migration 還沒跑），所以沒列出來：<?= $h(implode('、', $missing)) ?></div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
