<?php
// nav.php
// 全站共用導航列。需先 require db.php（要有 $pdo、CURRENT_LANG、CURRENT_USER_ID）。
// 樣式在 theme.css。

if (!isset($waitlistCount)) {
    try {
        $stmtNavWl = $pdo->prepare("SELECT COUNT(*) FROM waitlist WHERE status = 0 AND target_lang = ?");
        $stmtNavWl->execute([CURRENT_LANG]);
        $waitlistCount = (int)$stmtNavWl->fetchColumn();
    } catch (PDOException $e) {
        $waitlistCount = 0;
    }
}

$navCurrent = basename($_SERVER['SCRIPT_NAME']);
$navLinks = [
    'dashboard.php'     => '內容解析台',
    'waitlist.php'      => '待歸檔清單',
    'index.php'         => '逐句特訓',
    'review.php'        => '智能複習',
    'analysis.php'      => '弱點分析',
    'drill.php'         => '主題特訓',
    'reading.php'       => '書籍閱讀',
    'materials.php'     => '錄音／文件',
    'vocab_manager.php' => '單字管理',
    'audio_manager.php' => '句子管理',
    'textbook.php'      => '課本資料庫',
    'mock_test.php'     => '模擬考',
    'models.php'        => 'AI 模型',
];
// 編輯模擬考時，導航列仍標在「模擬考」
$navActive = ['mock_editor.php' => 'mock_test.php', 'library_check.php' => 'textbook.php', 'listen.php' => 'review.php', 'listen_sentences.php' => 'review.php', 'fsi.php' => 'review.php', 'speech.php' => 'review.php', 'vocab.php' => 'review.php', 'vocab_legacy.php' => 'vocab_manager.php', 'textbook_ai.php' => 'textbook.php', 'export.php' => 'analysis.php'][$navCurrent] ?? $navCurrent;

// 切換語言時保留目前頁面的網址參數（例如選好的課程）
$navQuery = $_GET;
unset($navQuery['set_lang']);
$navLangUrl = fn($lang) => '?' . http_build_query(array_merge($navQuery, ['set_lang' => $lang]));
?>
<nav class="site-nav">
    <div class="brand">
        <a href="index.php" class="brand-name">語言加強中心</a>
        <span class="seg">
            <a href="<?= htmlspecialchars($navLangUrl('ja')) ?>" class="<?= CURRENT_LANG === 'ja' ? 'on' : '' ?>">日文</a>
            <a href="<?= htmlspecialchars($navLangUrl('en')) ?>" class="<?= CURRENT_LANG === 'en' ? 'on' : '' ?>">英文</a>
        </span>
        <span class="seg user<?= CURRENT_USER_ID === 2 ? ' u2' : '' ?>" title="目前登入的人（紀錄分開存）">
            <a class="on"><?= htmlspecialchars(AUTH_USERS[CURRENT_USER_ID] ?? '') ?></a>
            <a href="login.php?logout=1" title="登出，換另一個人登入">登出</a>
        </span>
    </div>
    <div class="links">
        <?php foreach ($navLinks as $href => $label): ?>
            <a href="<?= $href ?>" class="<?= $href === $navActive ? 'active' : '' ?>"><?= $label ?><?php if ($href === 'waitlist.php'): ?><span class="count"><?= (int)$waitlistCount ?></span><?php endif; ?></a>
        <?php endforeach; ?>
    </div>
</nav>
