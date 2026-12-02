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
    'GEMINI_MODEL'   => 'gemini-2.5-flash',  // 省略時 AiService 預設也是這個
];

// 注意：Google Text-to-Speech 的金鑰不在這裡，
// api.php 是從 .env 讀 GOOGLE_TTS_API_KEY，請參考 .env.example。
