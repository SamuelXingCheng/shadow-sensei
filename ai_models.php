<?php
// ai_models.php
// AI 模型分級管理：
//   - smart：出題、評分、聽錄音、改錯、解析這類需要判斷品質的工作
//   - fast ：標級數、分類、標單字這類簡單的工作，用輕量模型省錢省時間
// 用哪個模型的優先順序：model.php 頁面存在資料庫的設定 → config.php 的 GEMINI_MODEL_SMART／GEMINI_MODEL_FAST → 內建預設。
// 模型下架（API 回 404）時，AiService 會自動改用內建預設，並把警告存起來顯示在 models.php。

// 內建預設（2026-12-06 依 Google 官方模型頁）：
//   gemini-3.8-flash：目前最強的 Flash（2026-09 GA）
//   gemini-3.5-flash-lite：目前的 Flash-Lite（2026-07 GA）
// 注意：gemini-2.5-flash 在 2026-12-01 下架，呼叫會被自動轉到 gemini-3.5-flash-lite；gemini-2.5-pro 轉到 gemini-3.8-flash。
const AI_MODEL_DEFAULTS = ['smart' => 'gemini-3.8-flash', 'fast' => 'gemini-3.5-flash-lite'];
const AI_MODEL_TIERS = ['smart' => '出題與評分', 'fast' => '簡單工作'];

// 用輕量模型的方法（其餘都用 smart）
const AI_FAST_METHODS = ['tagGrammarLevels', 'tagSentenceVocab', 'classifyVerbForms'];

// 已下架、會被 Google 自動轉走的舊模型，config.php 裡寫的是這些就不用
function aiModelRetired($m) {
    return (bool)preg_match('/^gemini-(1\.|2\.0-|2\.5-pro$|2\.5-flash$)/', (string)$m);
}

function aiSettingsReady(?PDO $pdo) {
    static $ready = null;
    if ($ready !== null || !$pdo) return (bool)$ready;
    try { $pdo->query("SELECT 1 FROM app_settings LIMIT 1"); $ready = true; } catch (Exception $e) { $ready = false; }
    return $ready;
}

function aiSettingGet(?PDO $pdo, $key) {
    if (!aiSettingsReady($pdo)) return null;
    $st = $pdo->prepare("SELECT v FROM app_settings WHERE k = ?");
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function aiSettingSet(?PDO $pdo, $key, $value) {
    if (!aiSettingsReady($pdo)) return false;
    if ($value === null || $value === '') {
        $pdo->prepare("DELETE FROM app_settings WHERE k = ?")->execute([$key]);
    } else {
        $pdo->prepare("INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$key, (string)$value]);
    }
    return true;
}

// 回傳 ['smart' => [model, source], 'fast' => [model, source]]，source：db／config／default
function aiModels(array $config, ?PDO $pdo = null) {
    $out = [];
    foreach (array_keys(AI_MODEL_DEFAULTS) as $tier) {
        $db = aiSettingGet($pdo, 'model_' . $tier);
        $cfgKey = 'GEMINI_MODEL_' . strtoupper($tier);
        $cfg = $config[$cfgKey] ?? null;
        // 舊設定只有一個 GEMINI_MODEL：沒下架的話當成 smart 用
        if (!$cfg && $tier === 'smart' && !empty($config['GEMINI_MODEL']) && !aiModelRetired($config['GEMINI_MODEL'])) $cfg = $config['GEMINI_MODEL'];
        if ($db) $out[$tier] = [$db, 'db'];
        elseif ($cfg && !aiModelRetired($cfg)) $out[$tier] = [$cfg, 'config'];
        else $out[$tier] = [AI_MODEL_DEFAULTS[$tier], 'default'];
    }
    return $out;
}

function aiModelValid($m) {
    return (bool)preg_match('/^[a-z0-9][a-z0-9.\-]{2,80}$/', (string)$m);
}
