<?php
// login.php
// 登入／登出。密碼在 config.php 的 LOGIN_PASSWORDS；還沒設定時這頁會教怎麼設，並可產生密碼雜湊。
require_once __DIR__ . '/auth.php';
authStartSession();
$config = require __DIR__ . '/config.php';
if (!is_array($config)) $config = [];

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// 只接受站內的相對網址，避免被拿去轉到別的網站
$next = (string)($_POST['next'] ?? $_GET['next'] ?? '');
if (!preg_match('#^/(?![/\\\\])#', $next)) $next = 'index.php';

if (isset($_GET['logout'])) {
    authLogout();
    header('Location: login.php');
    exit;
}

$configured = authConfigured($config);
$error = '';
$hashOut = '';
$lastUser = (int)($_COOKIE['ss_last_user'] ?? 1);
if (!isset(AUTH_USERS[$lastUser])) $lastUser = 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'hash') {
        $pw = (string)($_POST['new_password'] ?? '');
        if (mb_strlen($pw) < 8) $error = '密碼至少 8 個字。';
        else $hashOut = password_hash($pw, PASSWORD_DEFAULT);
    } elseif ($configured) {
        $uid = (int)($_POST['uid'] ?? 0);
        $lastUser = isset(AUTH_USERS[$uid]) ? $uid : $lastUser;
        $fails = (int)($_SESSION['auth_fails'] ?? 0);
        if ($fails >= 5) sleep(min(10, $fails - 3)); // 連續猜錯就越來越慢
        if (authVerify($config, $uid, (string)($_POST['password'] ?? ''))) {
            $_SESSION['auth_fails'] = 0;
            authLogin($config, $uid);
            setcookie('ss_last_user', (string)$uid, authCookieOptions(time() + 365 * 86400));
            header('Location: ' . $next);
            exit;
        }
        $_SESSION['auth_fails'] = $fails + 1;
        sleep(1);
        $error = '密碼不對。';
    }
}

$loggedIn = $configured ? authCurrentUser($config) : 0;
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>登入 - 語言加強中心</title>
    <link rel="stylesheet" href="theme.css">
    <style>
        body { display: flex; justify-content: center; align-items: flex-start; min-height: 100vh; margin: 0; padding: 60px 16px; box-sizing: border-box; }
        .box { width: 100%; max-width: 380px; background: var(--card-bg, #1e1e1e); border: 1px solid var(--border-color, #333); border-radius: 10px; padding: 24px; }
        h1 { font-size: 1.3rem; margin: 0 0 18px; }
        h2 { font-size: 1rem; margin: 22px 0 8px; }
        label { display: block; font-size: 0.85rem; color: var(--text-muted); margin: 14px 0 6px; }
        input[type=password], input[type=text] { width: 100%; box-sizing: border-box; padding: 10px; font-size: 1rem; border-radius: 6px; border: 1px solid var(--border-color, #444); background: var(--light-bg-1, #2a2a2a); color: inherit; }
        .who { display: flex; gap: 8px; }
        .who label { flex: 1; margin: 0; }
        .who input { display: none; }
        .who span { display: block; text-align: center; padding: 10px; border-radius: 6px; border: 1px solid var(--border-color, #444); cursor: pointer; font-size: 1rem; color: inherit; }
        .who input:checked + span { background: var(--primary-color); color: #121212; font-weight: 700; border-color: var(--primary-color); }
        button { width: 100%; margin-top: 18px; padding: 11px; font-size: 1rem; font-weight: 700; border: 0; border-radius: 6px; background: var(--primary-color); color: #121212; cursor: pointer; }
        .err { color: #ff6b6b; margin-top: 12px; font-size: 0.9rem; }
        .note { font-size: 0.85rem; color: var(--text-muted); line-height: 1.6; }
        pre { white-space: pre-wrap; word-break: break-all; background: var(--light-bg-1, #2a2a2a); padding: 10px; border-radius: 6px; font-size: 0.8rem; }
        a { color: var(--primary-color); }
    </style>
</head>
<body>
<div class="box">
<?php if ($configured && $loggedIn): ?>
    <h1>已登入：<?= $h(AUTH_USERS[$loggedIn]) ?></h1>
    <p class="note"><a href="index.php">回首頁</a>　<a href="login.php?logout=1">登出</a></p>
<?php elseif ($configured): ?>
    <h1>語言加強中心</h1>
    <form method="post" autocomplete="on">
        <input type="hidden" name="next" value="<?= $h($next) ?>">
        <div class="who">
            <?php foreach (AUTH_USERS as $uid => $name): ?>
                <label><input type="radio" name="uid" value="<?= $uid ?>" <?= $uid === $lastUser ? 'checked' : '' ?>><span><?= $h($name) ?></span></label>
            <?php endforeach; ?>
        </div>
        <label for="pw">密碼</label>
        <input type="password" id="pw" name="password" autocomplete="current-password" autofocus required>
        <button type="submit">登入</button>
        <?php if ($error): ?><div class="err"><?= $h($error) ?></div><?php endif; ?>
        <p class="note">登入後這台裝置會記住一年。</p>
    </form>
<?php else: ?>
    <h1>先設定登入密碼</h1>
    <p class="note">網站還沒設定密碼，所以目前誰都不能進來。請照下面做：</p>
    <p class="note">1. 在下面輸入要用的密碼，按「產生」，會得到一串以 $2y$ 開頭的雜湊。兩個人各做一次。<br>
    2. 打開主機上的 config.php，在 return [ 裡面加上：</p>
    <pre>'LOGIN_PASSWORDS' =&gt; [
    1 =&gt; '信呈的雜湊',
    2 =&gt; '倚恩的雜湊',
],</pre>
    <p class="note">3. 存檔後重新整理這頁就能登入。</p>
<?php endif; ?>

<?php if (!$configured || isset($_GET['hash']) || $hashOut): ?>
    <h2>產生密碼雜湊</h2>
    <form method="post">
        <input type="hidden" name="action" value="hash">
        <input type="text" name="new_password" autocomplete="off" placeholder="至少 8 個字" required>
        <button type="submit">產生</button>
    </form>
    <?php if ($hashOut): ?>
        <p class="note">把這串複製到 config.php（只有這串，不是密碼本身）：</p>
        <pre><?= $h($hashOut) ?></pre>
    <?php elseif ($error && !$configured): ?><div class="err"><?= $h($error) ?></div><?php endif; ?>
    <p class="note">這頁不會存下密碼，也不會存雜湊。</p>
<?php endif; ?>
</div>
</body>
</html>
