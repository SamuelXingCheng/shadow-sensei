<?php
// config.example.php
// 複製成 config.php 後填入真正的值：
//   cp config.example.php config.php
// config.php 已列在 .gitignore，不會被提交。這個範本裡不要放任何真實密碼或金鑰。

return [
    // ----- MySQL（db.php 讀取）-----
    'DB_HOST' => 'localhost',
    'DB_NAME' => 'shadow_sensei',      // 換成你的資料庫名稱，建表請用 schema.sql
    'DB_USER' => 'your_db_user',
    'DB_PASS' => 'your_db_password',

    // ----- Google Gemini（AiService.php、gemini_test.php 讀取）-----
    'GEMINI_API_KEY' => 'your_gemini_api_key',
    // 模型分級（見 ai_models.php）：出題、評分用 SMART，標級數、分類這類簡單工作用 FAST。
    // 也可以在網站的「AI 模型」頁（models.php）直接選，頁面上的設定優先。都沒寫就用內建預設。
    'GEMINI_MODEL_SMART' => 'gemini-3.8-flash',
    'GEMINI_MODEL_FAST'  => 'gemini-3.5-flash-lite',
    // 舊的 GEMINI_MODEL 仍可用（當成 SMART），但 gemini-2.5-flash 已在 2026-12-01 下架，會被忽略。

    // 登入密碼：只有這兩個人能用網站。值放 password_hash 產生的雜湊（打開 login.php 就能產生），沒設定的話誰都進不來。
    'LOGIN_PASSWORDS' => [
        1 => '$2y$10$...信呈的雜湊...',
        2 => '$2y$10$...倚恩的雜湊...',
    ],
];

// 注意：Google Text-to-Speech 的金鑰不在這裡，
// api.php 是從 .env 讀 GOOGLE_TTS_API_KEY，請參考 .env.example。
