<?php require_once 'review_data.php'; ?>
<!DOCTYPE html>
<html lang="zh-TW">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>智能複習 - 語言加強中心</title>
    <style>
        :root {
            --primary-color: #0052cc; --primary-hover: #0047b3;
            --success-color: #00875a; --danger-color: #de350b;  
            --bg-color: #f4f5f7; --card-bg: #ffffff;
            --text-main: #172b4d; --text-muted: #5e6c84;
            --border-color: #dfe1e6;
            --btn-again: #de350b; --btn-hard: #ff991f;   
            --btn-good: #00875a; --btn-easy: #00b8d9;   
            --light-bg-1: #ebecf0; --light-bg-2: #fafbfc;
            --badge-bg: #e9f2ff; --skip-hover: #ebecf0;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --primary-color: #4c9aff; --primary-hover: #357adb;
                --success-color: #36b37e; --danger-color: #ff5630;
                --bg-color: #121212; --card-bg: #1e1e1e;
                --text-main: #e0e0e0; --text-muted: #9e9e9e;
                --border-color: #333333;
                --btn-again: #ff5630; --btn-hard: #ffab00;
                --btn-good: #36b37e; --btn-easy: #00c7e6;
                --light-bg-1: #2c2c2c; --light-bg-2: #181818;
                --badge-bg: rgba(76, 154, 255, 0.15); --skip-hover: #333333;
            }
        }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: var(--bg-color); color: var(--text-main); margin: 0; padding: 0; display: flex; flex-direction: column; min-height: 100vh; -webkit-tap-highlight-color: transparent; }
        .navbar { background-color: var(--card-bg); border-bottom: 1px solid var(--border-color); padding: 12px 24px; display: flex; justify-content: space-between; align-items: flex-start; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05); flex-shrink: 0; }
        .navbar-brand { font-size: 1.25rem; font-weight: 600; color: var(--text-main); letter-spacing: 0.02em; display: flex; align-items: center; margin-top: 6px; }
        .navbar-nav { display: grid; grid-template-columns: repeat(3, auto); gap: 10px 24px; align-items: center; }
        .nav-link { color: var(--text-muted); text-decoration: none; font-weight: 500; font-size: 0.95rem; transition: color 0.2s; padding: 4px 0; }
        .badge { background-color: var(--badge-bg); color: var(--primary-color); padding: 2px 8px; border-radius: 12px; font-size: 0.8rem; font-weight: 600; margin-left: 6px; }
        .container { max-width: 650px; margin: 0 auto; padding: 24px 20px; flex-grow: 1; display: flex; flex-direction: column; width: 100%; box-sizing: border-box; }
        .goal-panel { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; padding: 16px 20px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05); }
        .goal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
        .goal-title { font-size: 0.95rem; font-weight: 600; color: var(--text-main); }
        .goal-stats { font-size: 0.85rem; color: var(--text-muted); font-weight: 600; }
        .goal-progress-track { width: 100%; height: 10px; background: var(--light-bg-1); border-radius: 6px; overflow: hidden; }
        .goal-progress-fill { height: 100%; background: linear-gradient(90deg, var(--primary-color), var(--btn-easy)); border-radius: 6px; transition: width 1s ease-in-out; }
        /* 時數計畫圖表 */
        .sp-stage-now { margin-top: 12px; padding: 10px 12px; background: var(--light-bg-2); border: 1px solid var(--border-color); border-radius: 6px; font-size: 0.85rem; line-height: 1.6; }
        .sp-stage-now .lvl { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 4px; background: var(--badge-bg); color: var(--primary-color); font-size: 0.72rem; font-weight: 600; }
        .sp-stage-now .next { color: var(--text-muted); font-size: 0.8rem; }
        .sp-sent { margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--border-color); display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline; }
        .sp-sent span { color: var(--text-muted); font-size: 0.8rem; }
        .sp-sent a { margin-left: auto; color: var(--primary-color); font-size: 0.8rem; text-decoration: none; font-weight: 600; }
        .sp-stage-track { position: relative; height: 6px; background: var(--light-bg-1); border-radius: 3px; margin: 8px 0 4px; overflow: hidden; }
        .sp-stage-track div { height: 100%; background: var(--primary-color); border-radius: 3px; }
        .sp-stack-wrap { position: relative; }
        .sp-mark { position: absolute; top: -3px; bottom: -3px; width: 2px; background: var(--text-muted); border-radius: 1px; pointer-events: none; opacity: 0.6; }
        .sp-mark.passed { background: var(--text-main); opacity: 0.9; }
        .sp-stages { margin-top: 12px; font-size: 0.85rem; }
        .sp-stages summary { cursor: pointer; color: var(--primary-color); font-weight: 600; user-select: none; }
        #spStages { margin-top: 10px; border-left: 2px solid var(--border-color); margin-left: 6px; }
        .sp-st { position: relative; padding: 0 0 12px 18px; color: var(--text-muted); }
        .sp-st::before { content: ''; position: absolute; left: -7px; top: 3px; width: 12px; height: 12px; border-radius: 50%; background: var(--card-bg); border: 2px solid var(--border-color); box-sizing: border-box; }
        .sp-st.done::before { background: var(--success-color); border-color: var(--success-color); }
        .sp-st.now::before { background: var(--primary-color); border-color: var(--primary-color); box-shadow: 0 0 0 4px var(--badge-bg); }
        .sp-st-head { font-weight: 600; color: var(--text-main); }
        .sp-st.later .sp-st-head { color: var(--text-muted); }
        .sp-st-head small { font-weight: 500; color: var(--text-muted); margin-left: 6px; }
        .sp-st ul { margin: 4px 0 0; padding-left: 18px; line-height: 1.6; }
        .sp-st.done ul, .sp-st.now ul { color: var(--text-main); }
        .sp-st .tag { display: inline-block; margin-left: 6px; font-size: 0.7rem; padding: 0 6px; border-radius: 4px; font-weight: 600; }
        .sp-st.now .tag { background: var(--badge-bg); color: var(--primary-color); }
        .sp-st .tag.exam { background: rgba(255,171,0,0.15); color: var(--warn-color, #ffab00); }
        .sp-stage-note { font-size: 0.75rem; color: var(--text-muted); line-height: 1.6; margin-top: 4px; }
        #studyPanel { position: relative; }
        .sp-hero { display: flex; align-items: baseline; gap: 6px; margin: 2px 0 10px; }
        .sp-big { font-size: 2rem; font-weight: 800; color: var(--text-main); line-height: 1; font-variant-numeric: tabular-nums; }
        .sp-unit { font-size: 0.9rem; color: var(--text-muted); font-weight: 600; }
        .sp-stack { position: relative; display: flex; gap: 2px; height: 14px; background: var(--light-bg-1); border-radius: 4px; overflow: hidden; }
        .sp-seg { height: 100%; cursor: pointer; }
        .sp-seg:last-of-type { border-radius: 0 4px 4px 0; }
        .sp-tick { position: absolute; top: 0; bottom: 0; width: 1px; background: var(--card-bg); opacity: 0.8; pointer-events: none; }
        .sp-legend { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 8px; font-size: 0.78rem; color: var(--text-muted); }
        .sp-legend i, .sp-tip-row i { display: inline-block; width: 9px; height: 9px; border-radius: 2px; margin-right: 5px; vertical-align: 0; }
        .sp-legend b { color: var(--text-main); font-weight: 600; }
        .sp-pace { margin-top: 10px; font-size: 0.85rem; color: var(--text-muted); line-height: 1.6; }
        .sp-pace strong { color: var(--text-main); }
        .sp-section-title { display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 4px; margin: 18px 0 8px; font-size: 0.85rem; font-weight: 600; color: var(--text-main); }
        .sp-streak, .sp-week { font-size: 0.78rem; color: var(--text-muted); font-weight: 500; }
        .sp-heat { display: grid; grid-template-columns: repeat(26, minmax(0, 1fr)); gap: 3px; }
        .sp-col { min-width: 0; display: grid; grid-template-rows: 14px repeat(7, auto); gap: 3px; }
        .sp-month { width: 0; font-size: 0.65rem; color: var(--text-muted); white-space: nowrap; overflow: visible; line-height: 14px; }
        .sp-heat i, .sp-heat-scale i { display: block; aspect-ratio: 1; border-radius: 2px; cursor: pointer; }
        .sp-heat i.future { background: transparent; cursor: default; }
        .sp-heat i.today { outline: 1px solid var(--text-main); outline-offset: 1px; }
        .h0 { background: var(--light-bg-1); }
        .h1 { background: #1757ac; } .h2 { background: #2370cd; } .h3 { background: #519ced; } .h4 { background: #9dc8f7; }
        .sp-heat-scale { display: flex; align-items: center; justify-content: flex-end; gap: 3px; margin-top: 6px; font-size: 0.7rem; color: var(--text-muted); }
        .sp-heat-scale i { width: 10px; cursor: default; }
        .sp-heat-scale span { margin: 0 3px; }
        .sp-bars { display: grid; grid-template-columns: repeat(14, minmax(0, 1fr)); gap: 4px; height: 110px; padding-top: 14px; }
        .sp-bar { display: flex; flex-direction: column; cursor: pointer; min-width: 0; }
        .sp-bar-plot { flex: 1; position: relative; display: flex; align-items: flex-end; border-bottom: 1px solid var(--border-color); }
        .sp-bar-fill { width: 100%; display: flex; flex-direction: column; gap: 2px; border-radius: 4px 4px 0 0; overflow: hidden; }
        .sp-bar-fill div { min-height: 2px; }
        .sp-bar-val { position: absolute; left: 0; right: 0; text-align: center; font-size: 0.62rem; color: var(--text-muted); margin-bottom: 2px; }
        .sp-bar-lbl { text-align: center; font-size: 0.65rem; color: var(--text-muted); margin-top: 4px; white-space: nowrap; }
        .sp-bar-lbl.today { color: var(--text-main); font-weight: 700; }
        .sp-tip { position: absolute; z-index: 20; background: #2c2c2c; border: 1px solid var(--border-color); border-radius: 6px; padding: 8px 10px; font-size: 0.78rem; color: var(--text-main); box-shadow: 0 4px 12px rgba(0,0,0,0.4); pointer-events: none; min-width: 120px; }
        .sp-tip-date { color: var(--text-muted); margin-bottom: 2px; }
        .sp-tip-total { font-weight: 700; margin-bottom: 4px; }
        .sp-tip-row { display: flex; align-items: center; gap: 2px; }
        .sp-tip-row b { margin-left: auto; padding-left: 12px; font-weight: 600; }
        .mission-panel { display: flex; gap: 12px; margin-bottom: 24px; flex-wrap: wrap; }
        .mission-box { flex: 1; min-width: 150px; background: var(--card-bg); border: 1px solid var(--border-color); padding: 12px 16px; border-radius: 6px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); transition: border-color 0.3s; }
        .mission-label { display: flex; justify-content: space-between; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 8px; }
        .stats-panel { display: flex; background: var(--card-bg); padding: 16px; border-radius: 6px; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05); justify-content: space-between; text-align: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
        .stat-item { flex: 1; min-width: 80px; }
        .stat-num { font-size: 1.25rem; font-weight: 700; color: var(--primary-color); }
        .stat-lbl { font-size: 0.75rem; color: var(--text-muted); font-weight: 600; margin-top: 4px; }
        .header { margin-bottom: 20px; display: flex; justify-content: space-between; align-items: flex-end; }
        .header h2 { margin: 0; font-size: 1.25rem; display: flex; align-items: center; gap: 12px; }
        .progress-badge { font-size: 0.85rem; font-weight: 600; background: var(--badge-bg); color: var(--primary-color); padding: 4px 10px; border-radius: 12px; }
        .filters { display: flex; gap: 10px; margin-bottom: 20px; }
        .mode-switch { display: flex; background: var(--light-bg-1); border-radius: 6px; padding: 4px; flex: 1; }
        .mode-btn { flex: 1; text-align: center; padding: 8px 0; font-size: 0.95rem; font-weight: 600; color: var(--text-muted); text-decoration: none; border-radius: 4px; transition: 0.2s; user-select: none; }
        .mode-btn.active { background: var(--card-bg); color: var(--primary-color); box-shadow: 0 1px 2px rgba(0,0,0,0.1); pointer-events: none; }
        .flashcard { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; flex-grow: 1; display: flex; flex-direction: column; justify-content: center; align-items: center; cursor: pointer; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.05); padding: 40px 30px; text-align: center; position: relative; transition: all 0.2s ease; -webkit-tap-highlight-color: transparent; min-height: 280px; }
        .instruction { position: absolute; top: 16px; left: 20px; font-size: 0.85rem; color: #a5adba; font-weight: 600; letter-spacing: 0.05em; pointer-events: none; }
        .history-badge { position: absolute; top: 16px; right: 20px; font-size: 0.8rem; background: var(--light-bg-1); color: var(--text-muted); padding: 4px 8px; border-radius: 4px; font-weight: 600; pointer-events: none; }
        .content-jp-plain { font-size: 2rem; font-weight: 600; margin-bottom: 15px; color: var(--text-main); display: none; }
        .content-jp-html { font-size: 2rem; font-weight: 600; margin-bottom: 15px; display: none; }
        .content-tw { font-size: 1.1rem; color: var(--text-muted); margin-top: 20px; display: none; border-top: 1px dashed var(--border-color); padding-top: 20px; width: 100%; }
        ruby { ruby-position: over; margin-right: 0.05em; }
        rt { font-size: 0.5em; font-weight: 500; color: var(--primary-color); letter-spacing: 0; }
        .dictation-wrapper { position: relative; width: 100%; max-width: 400px; margin-top: 20px; display: none; margin-left: auto; margin-right: auto; }
        .dictation-box { width: 100%; box-sizing: border-box; padding: 12px 40px 12px 12px; font-size: 1.1rem; border: 1px dashed var(--border-color); border-radius: 4px; resize: none; text-align: center; outline: none; transition: 0.2s; background: var(--light-bg-2); margin-top: 0; color: var(--text-main); }
        .dictation-box:focus { border-color: var(--primary-color); background: var(--card-bg); }
        .clear-btn { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: var(--light-bg-1); border: none; border-radius: 50%; width: 24px; height: 24px; color: var(--text-muted); cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 1rem; line-height: 1; transition: 0.2s; padding: 0; -webkit-tap-highlight-color: transparent;}
        .tool-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 30px; justify-content: center; width: 100%; z-index: 10; }
        .btn-tool { background: var(--card-bg); border: 1px solid var(--border-color); padding: 8px 16px; border-radius: 4px; color: var(--text-main); cursor: pointer; font-size: 0.9rem; font-weight: 600; transition: transform 0.1s, filter 0.1s, background 0.2s; -webkit-tap-highlight-color: transparent;}
        .btn-record { border-color: var(--primary-color); color: var(--primary-color); background: var(--badge-bg); }
        .btn-record.recording { background: var(--danger-color); color: white; border-color: var(--danger-color); animation: pulse 1.5s infinite; }
        @keyframes pulse { 0% { opacity: 1; } 50% { opacity: 0.7; } 100% { opacity: 1; } }
        .segment-container { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; justify-content: center; width: 100%; display: none; z-index: 10; }
        .btn-segment { background: var(--light-bg-2); border: 1px dashed var(--border-color); padding: 6px 14px; border-radius: 4px; color: var(--text-muted); font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: transform 0.1s, filter 0.1s, background 0.2s; -webkit-tap-highlight-color: transparent;}
        .dictation-toggle-panel { margin-top: 24px; margin-bottom: 12px; display: flex; justify-content: center; display: none; }
        .dictation-toggle-group { display: inline-flex; border: 1px solid var(--border-color); border-radius: 4px; overflow: hidden; }
        .dictation-toggle-btn { padding: 8px 16px; border: none; background: var(--card-bg); color: var(--text-muted); font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: transform 0.1s, filter 0.1s, background 0.2s; -webkit-tap-highlight-color: transparent;}
        .dictation-toggle-btn:first-child { border-right: 1px solid var(--border-color); }
        .dictation-toggle-btn.active.pass { background: var(--success-color); color: white; }
        .dictation-toggle-btn.active.fail { background: var(--danger-color); color: white; }
        .srs-panel { margin-top: 10px; display: flex; gap: 10px; justify-content: space-between; display: none; }
        .out-timer { display: none; text-align: center; font-size: 1.6rem; font-weight: 700; color: var(--text-muted); margin: 10px 0 4px; font-variant-numeric: tabular-nums; }
        .out-timer.slow { color: var(--btn-hard); }
        .out-timer small { display: block; font-size: 0.85rem; font-weight: 500; color: var(--text-muted); margin-top: 2px; }
        .out-judge { display: none; margin: 12px auto 0; max-width: 560px; text-align: left; }
        .oj-row { display: flex; gap: 6px; flex-wrap: wrap; }
        .oj-row input { flex: 1 1 200px; min-width: 0; padding: 8px 10px; border-radius: 6px; border: 1px solid var(--border-color); background: var(--light-bg-1); color: var(--text-main); font-size: 0.9rem; font-family: inherit; }
        .oj-btn { padding: 8px 12px; border-radius: 6px; border: 1px solid var(--border-color); background: transparent; color: var(--text-main); font-size: 0.85rem; cursor: pointer; white-space: nowrap; font-family: inherit; }
        .oj-btn.recording { border-color: var(--danger-color); color: var(--danger-color); }
        #oj-result { font-size: 0.88rem; line-height: 1.7; margin-top: 8px; }
        #oj-result .v { font-weight: 700; }
        #oj-result .v.correct { color: #57d9a3; } #oj-result .v.ok { color: var(--btn-hard); } #oj-result .v.wrong { color: var(--danger-color); }
        #oj-result .m { color: var(--text-muted); }
        #oj-result .tip { margin-top: 6px; font-weight: 700; color: var(--text-main); }
        .out-orig { display: none; text-align: center; font-size: 0.85rem; color: var(--text-muted); margin-top: 6px; }
        .srs-btn.sug { outline: 3px solid var(--text-main); outline-offset: 2px; }
        .srs-panel.out-mode .srs-btn { flex: 1 1 0; }
        .srs-btn small { display: block; font-size: 0.7rem; font-weight: 500; opacity: 0.8; margin-top: 2px; }
        .srs-btn { flex: 1; padding: 14px 0; border: none; border-radius: 4px; color: white; font-weight: 600; font-size: 0.95rem; cursor: pointer; transition: transform 0.1s, filter 0.1s; -webkit-tap-highlight-color: transparent;}
        .btn-again { background-color: var(--btn-again); }
        .btn-hard { background-color: var(--btn-hard); }
        .btn-good { background-color: var(--btn-good); }
        .btn-easy { background-color: var(--btn-easy); }
        .skip-panel { margin-top: 12px; display: flex; justify-content: center; flex-wrap: wrap; gap: 4px; }
        .coach-card { background: var(--card-bg); border: 1px solid var(--border-color); border-left: 4px solid var(--primary-color); border-radius: 6px; padding: 14px 16px; margin-bottom: 16px; }
        .coach-label { font-size: 0.75rem; font-weight: 700; color: var(--text-muted); margin-bottom: 4px; }
        .coach-main { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .coach-title { font-size: 1.05rem; font-weight: 700; }
        .coach-why { font-size: 0.85rem; color: var(--text-muted); margin-top: 2px; line-height: 1.6; }
        .coach-btn { flex-shrink: 0; background: var(--primary-color); color: #fff; text-decoration: none; padding: 8px 14px; border-radius: 6px; font-weight: 600; font-size: 0.9rem; }
        .coach-note { font-size: 0.82rem; color: var(--btn-hard, #ffab00); margin-top: 8px; }
        .coach-more { font-size: 0.85rem; padding: 4px 0; display: flex; flex-direction: column; }
        .coach-more a { color: var(--primary-color); font-weight: 600; text-decoration: none; }
        .coach-more span { color: var(--text-muted); font-size: 0.8rem; }
        .coach-modes { margin-top: 10px; font-size: 0.85rem; }
        .coach-modes summary { cursor: pointer; color: var(--text-muted); font-size: 0.8rem; }
        .coach-row { display: flex; gap: 10px; padding: 4px 0; border-top: 1px solid var(--border-color); }
        .coach-row b { width: 36px; flex-shrink: 0; }
        .coach-row span { color: var(--text-muted); }
        .archive-toast { position: fixed; left: 50%; top: 16px; transform: translateX(-50%); background: #172b4d; color: #fff; padding: 10px 16px; border-radius: 6px; font-size: 0.9rem; display: none; align-items: center; gap: 12px; z-index: 9000; box-shadow: 0 4px 12px rgba(0,0,0,0.3); max-width: calc(100% - 32px); }
        .archive-toast button { background: transparent; border: 1px solid #fff; color: #fff; border-radius: 4px; padding: 4px 10px; font-weight: 600; cursor: pointer; flex-shrink: 0; }
        .reason-backdrop { display: none; position: fixed; inset: 0; background: rgba(9, 30, 66, 0.45); z-index: 9500; align-items: flex-end; justify-content: center; }
        .reason-sheet { background: var(--card-bg); width: 100%; max-width: 560px; border-radius: 12px 12px 0 0; padding: 18px 16px 22px; box-sizing: border-box; box-shadow: 0 -4px 16px rgba(0,0,0,0.2); max-height: 85vh; overflow-y: auto; }
        .reason-title { font-weight: 700; color: var(--text-main); margin-bottom: 4px; }
        .reason-sub { font-size: 0.8rem; color: var(--text-muted); margin-bottom: 12px; }
        .reason-chips { display: flex; flex-wrap: wrap; gap: 8px; }
        .reason-chip { border: 1px solid var(--border-color); background: var(--card-bg); color: var(--text-main); border-radius: 18px; padding: 8px 14px; font-size: 0.95rem; cursor: pointer; -webkit-tap-highlight-color: transparent; }
        .reason-chip.on { background: var(--primary-color); border-color: var(--primary-color); color: #fff; font-weight: 600; }
        .reason-words { margin-top: 14px; border-top: 1px dashed var(--border-color); padding-top: 12px; display: none; }
        .reason-words input { width: 100%; box-sizing: border-box; margin-top: 10px; padding: 9px 10px; border: 1px solid var(--border-color); border-radius: 4px; font-size: 0.95rem; background: var(--card-bg); color: var(--text-main); }
        .reason-actions { display: flex; gap: 10px; margin-top: 16px; }
        .reason-actions button { flex: 1; padding: 12px 0; border-radius: 4px; font-weight: 600; font-size: 0.95rem; cursor: pointer; border: 1px solid var(--border-color); background: var(--card-bg); color: var(--text-muted); }
        .reason-actions button.primary { background: var(--primary-color); border-color: var(--primary-color); color: #fff; }
        .new-card-notice { font-size: 0.75rem; color: var(--btn-hard); margin-top: 6px; line-height: 1.4; }
        .btn-skip { background: transparent; border: none; color: #a5adba; font-size: 0.85rem; font-weight: 600; cursor: pointer; padding: 6px 16px; border-radius: 4px; transition: transform 0.1s, color 0.2s; -webkit-tap-highlight-color: transparent; }
        .end-screen { display: none; flex-direction: column; align-items: center; justify-content: center; height: 100%; text-align: center; }
        .btn-primary { background: var(--primary-color); color: white; padding: 12px 24px; border: none; border-radius: 4px; font-weight: 600; font-size: 1rem; cursor: pointer; text-decoration: none; margin-top: 20px; transition: transform 0.1s, filter 0.1s; -webkit-tap-highlight-color: transparent;}
        .inline-timer { display: flex; align-items: center; gap: 12px; background: var(--card-bg); padding: 6px 12px; border-radius: 24px; border: 1px solid var(--border-color); box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05); transition: transform 0.3s, border-color 0.3s; }
        .timer-display { font-size: 1.15rem; font-weight: 700; color: var(--text-main); font-family: monospace; font-variant-numeric: tabular-nums; width: 95px; text-align: center; }
        .timer-btn { border: none; border-radius: 16px; padding: 4px 14px; font-weight: 600; font-size: 0.85rem; cursor: pointer; color: #fff; transition: transform 0.1s, filter 0.1s; outline: none; -webkit-tap-highlight-color: transparent;}
        .btn-start { background: var(--success-color); display: block; }
        .btn-pause { background: #ff991f; display: none; }
        .btn-stop { background: var(--danger-color); display: none; }
        .btn-discard { background: #5e6c84; color: #fff; display: none; }
        .status-dot { width: 10px; height: 10px; background: #ccc; border-radius: 50%; display: inline-block; }
        .status-dot.active { background: var(--danger-color); animation: pulse 1.5s infinite; }
        @media (hover: hover) {
            .nav-link:hover { color: var(--primary-color); font-weight: 600; }
            .mode-btn:hover:not(.active) { background: var(--border-color); }
            .flashcard:hover { border-color: var(--primary-color); }
            .clear-btn:hover { background: var(--danger-color); color: white; }
            .btn-tool:hover { background: var(--light-bg-2); border-color: var(--text-muted); }
            .btn-segment:hover { border-color: var(--primary-color); color: var(--primary-color); background: var(--card-bg); }
            .srs-btn:hover { filter: brightness(0.9); }
            .dictation-toggle-btn:hover { filter: brightness(0.95); }
            .btn-skip:hover { color: var(--text-main); background: var(--skip-hover); }
            .btn-primary:hover { background: var(--primary-hover); }
            .btn-start:hover { background: #006644; }
            .btn-pause:hover { background: #e2871b; }
            .btn-stop:hover { background: #bf2600; }
            .btn-discard:hover { background: var(--danger-color); }
        }
        .srs-btn:active, .dictation-toggle-btn:active, .btn-tool:active, .btn-segment:active, .btn-primary:active, .timer-btn:active, .clear-btn:active, .btn-skip:active { transform: scale(0.95); filter: brightness(0.85); }
        @media (max-width: 768px) {
            .navbar { flex-direction: column; padding: 15px 10px; gap: 15px; align-items: stretch; }
            .navbar-brand { justify-content: center; margin-bottom: 5px; }
            .navbar-nav { grid-template-columns: repeat(3, 1fr); text-align: center; gap: 10px 5px; }
            .nav-link { font-size: 0.85rem; padding: 4px 0; }
            .filters { flex-direction: column; }
            .srs-panel { flex-wrap: wrap; }
            .srs-btn { flex: 1 1 calc(50% - 10px); }
            .header { flex-direction: column; align-items: flex-start; gap: 16px; }
            .inline-timer { align-self: flex-start; flex-wrap: wrap; }
            .mission-panel { flex-direction: column; }
            .instruction { position: static; margin-bottom: 10px; text-align: center; }
            .history-badge { position: static; display: inline-block; margin-bottom: 15px; }
        }
        /* --- 深度解析彈出視窗的專屬美化 --- */
        #grammarContent {
            line-height: 1.7;
            font-size: 0.95rem;
            color: var(--text-main);
        }
        /* 標題加上底線與顏色，區分段落 */
        #grammarContent h1, #grammarContent h2, #grammarContent h3, #grammarContent h4 {
            color: var(--primary-color);
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 6px;
            margin-top: 1.5em;
            margin-bottom: 0.8em;
            font-size: 1.1rem;
        }
        /* 讓 AI 標註的粗體字自動變成主色調，一眼抓出重點 */
        #grammarContent strong {
            color: var(--primary-color);
            font-weight: 700;
        }
        /* 調整清單的縮排與間距，避免文字擠在一起 */
        #grammarContent ul, #grammarContent ol {
            padding-left: 24px;
            margin-bottom: 1em;
        }
        #grammarContent li {
            margin-bottom: 8px;
        }
        /* 針對日文單字可能出現的引號或反白做處理 */
        #grammarContent code {
            background: var(--light-bg-1);
            color: var(--danger-color);
            padding: 2px 6px;
            border-radius: 4px;
            font-family: inherit;
            font-size: 0.9em;
        }

        /* --- 深度解析彈出視窗的專屬美化 --- */
        #analysisContent { line-height: 1.7; font-size: 0.95rem; color: var(--text-main); }
        #analysisContent h1, #analysisContent h2, #analysisContent h3, #analysisContent h4 { color: var(--primary-color); border-bottom: 1px solid var(--border-color); padding-bottom: 6px; margin-top: 1.5em; margin-bottom: 0.8em; font-size: 1.1rem; }
        #analysisContent strong { color: var(--primary-color); font-weight: 700; }
        #analysisContent ul, #analysisContent ol { padding-left: 24px; margin-bottom: 1em; }
        #analysisContent li { margin-bottom: 8px; }
        #analysisContent code { background: #2c2c2c; color: var(--danger-color); padding: 2px 6px; border-radius: 4px; font-family: inherit; font-size: 0.9em; }
    </style>
    <link rel="stylesheet" href="theme.css">
</head>
<body ontouchstart=""> 

    <?php include 'nav.php'; ?>

    <div class="container">
        
        <div class="goal-panel" id="studyPanel">
            <div class="goal-header">
                <span class="goal-title"><?= (int)($targetHours ?? 600) ?> 小時計畫</span>
                <span class="goal-stats"><?= $progressPercent ?>%</span>
            </div>
            <div class="sp-hero">
                <span class="sp-big"><?= number_format($overallTotalHoursRaw ?? 0, 1) ?></span>
                <span class="sp-unit">/ <?= (int)($targetHours ?? 600) ?> 小時</span>
            </div>
            <?php if (!empty($studyChart)): ?>
            <div class="sp-stack-wrap"><div class="sp-stack" id="spStack" role="img" aria-label="各模式時數佔 <?= (int)($targetHours ?? 600) ?> 小時的比例"></div></div>
            <div class="sp-legend" id="spLegend"></div>
            <div class="sp-stage-now" id="spStageNow"></div>
            <div class="sp-pace">
                <?php if ($avgDailyMin > 0): ?>
                    最近 30 天平均每天 <strong><?= $avgDailyMin ?> 分鐘</strong><?php if ($etaDate): ?>，照這個速度 <strong><?= date('Y 年 n', strtotime($etaDate . '-01')) ?> 月</strong>達標<?php endif; ?>。
                <?php else: ?>
                    最近 30 天還沒有學習紀錄，從今天開始累積吧。
                <?php endif; ?>
            </div>

            <details class="sp-stages">
                <summary><?= (int)($targetHours ?? 600) ?> 小時的能力階段</summary>
                <div id="spStages"></div>
                <div class="sp-stage-note"><?= CURRENT_LANG === 'ja' ? '時數參考有漢字背景的學習者各級建議累積時數（N5 約 180、N4 約 360、N3 約 660、N2 約 960 小時，含上課，Coto Academy 整理）。各家估計差很多，這是方向，不是測驗結果。研究時數含上課，所以學校的課請在下面「上課時數」加進來，才比得準。' : '起點是你考過的多益 725（約 B1）。Cambridge 的建議累積學習時數是 B1 約 350–400、B2 約 500–600、C1 約 700–800、C2 約 1,000–1,200 小時（含上課和有指導的自修），所以從這裡到 C1 大約還要 400 小時、到 C2 大約 700 小時。聽說讀寫都要到這個程度，閱讀和寫作的時間也要算進來。這是方向，不是測驗結果；研究報告、英文課的時間也可以用下面的「上課時數」加進來。' ?></div>
            </details>

            <details class="sp-stages" id="classBox">
                <summary>上課時數<?php $classSec = (int)($studyChart['modeSeconds']['class'] ?? 0); if ($classSec): ?>（已加 <?= number_format($classSec / 3600, 1) ?> 小時）<?php endif; ?></summary>
                <div class="muted" style="font-size: 0.8rem; color: var(--text-muted); margin: 6px 0;">學校的日文課也算學習時數。可以每次上完課加一筆，也可以一次補以前累積的（日期選大概的那天）。</div>
                <form onsubmit="return addClassTime(event)" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 0.85rem;">
                    <input type="date" name="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" style="padding: 3px 4px; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); border-radius: 4px;">
                    <input type="number" name="hours" min="0" max="2000" step="1" value="1" style="width: 64px; padding: 3px 4px; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); border-radius: 4px;"> 小時
                    <input type="number" name="minutes" min="0" max="59" step="5" value="30" style="width: 56px; padding: 3px 4px; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); border-radius: 4px;"> 分
                    <button type="submit" style="padding: 4px 12px; border-radius: 4px; border: 1px solid var(--primary-color); background: var(--primary-color); color: #fff; cursor: pointer;">加上去</button>
                </form>
                <?php if (!empty($classRows)): ?>
                    <div style="margin-top: 8px; font-size: 0.8rem; color: var(--text-muted);">
                        <?php foreach ($classRows as $cr): ?>
                            <div style="display: flex; justify-content: space-between; gap: 8px; padding: 3px 0; border-top: 1px solid var(--border-color);">
                                <span><?= htmlspecialchars($cr['d']) ?>：<?= floor($cr['duration_sec'] / 3600) ? floor($cr['duration_sec'] / 3600) . ' 小時 ' : '' ?><?= round(($cr['duration_sec'] % 3600) / 60) ?> 分</span>
                                <a href="#" onclick="return deleteClassTime(<?= (int)$cr['id'] ?>)" style="color: var(--text-muted);">刪除</a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </details>

            <div class="sp-section-title">
                <span>最近半年每天的學習時間</span>
                <span class="sp-streak" id="spStreak"></span>
            </div>
            <div class="sp-heat-wrap">
                <div class="sp-heat" id="spHeat"></div>
                <div class="sp-heat-scale"><span>少</span><i class="h0"></i><i class="h1"></i><i class="h2"></i><i class="h3"></i><i class="h4"></i><span>多</span></div>
            </div>

            <div class="sp-section-title">
                <span>最近 14 天</span>
                <span class="sp-week" id="spWeek"></span>
            </div>
            <div class="sp-bars" id="spBars"></div>
            <div class="sp-tip" id="spTip" hidden></div>
            <script>window.STUDY_CHART = <?= json_encode($studyChart, JSON_UNESCAPED_UNICODE) ?>;</script>
            <?php endif; ?>
        </div>

        <div class="mission-panel">
            <div class="mission-box">
                <div class="mission-label">
                    <span>本日特訓：學習新句</span>
                    <span id="goal-new-text" style="color: <?= $todayNewCount >= 5 ? 'var(--success-color)' : 'var(--text-main)' ?>;">
                        <?= min(5, $todayNewCount) ?> / 5 <?= $todayNewCount >= 5 ? ' [已達標]' : '' ?>
                    </span>
                </div>
                <div class="goal-progress-track" style="background: var(--light-bg-1);">
                    <div id="goal-new-bar" class="goal-progress-fill" style="width: <?= min(100, ($todayNewCount/5)*100) ?>%; background: <?= $todayNewCount >= 5 ? 'var(--success-color)' : 'var(--primary-color)' ?>;"></div>
                </div>
            </div>
            <div class="mission-box">
                <div class="mission-label">
                    <span>本日特訓：舊句複習</span>
                    <span id="goal-rev-text" style="color: <?= $todayRevCount >= 15 ? 'var(--success-color)' : 'var(--text-main)' ?>;">
                        <?= min(15, $todayRevCount) ?> / 15 <?= $todayRevCount >= 15 ? ' [已達標]' : '' ?>
                    </span>
                </div>
                <div class="goal-progress-track" style="background: var(--light-bg-1);">
                    <div id="goal-rev-bar" class="goal-progress-fill" style="width: <?= min(100, ($todayRevCount/15)*100) ?>%; background: <?= $todayRevCount >= 15 ? 'var(--success-color)' : 'var(--primary-color)' ?>;"></div>
                </div>
            </div>
            <div class="mission-box" id="streak-box" style="<?= $currentStreak > 0 ? 'border-color: var(--success-color);' : '' ?>">
                <div class="mission-label">
                    <span id="streak-title" style="<?= $currentStreak > 0 ? 'color: var(--success-color);' : '' ?>">連續達標 (20句)</span>
                    <span id="streak-text" style="color: var(--text-main); font-weight: 700;"><?= $currentStreak ?> 天 (總計 <?= $totalAchievedDays ?> 天)</span>
                </div>
                <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 4px;">目前 <?= $modeNameTw ?> 模式專屬紀錄</div>
            </div>

            <div class="mission-box">
                <div class="mission-label">
                    <span><?= $modeNameTw ?>進度 (<?= empty($filterLessonIds) ? '全部' : '多課混合' ?>)</span>
                    <span id="lesson-progress-text" style="color: var(--primary-color); font-weight: 700;">
                        <?= $lessonReviewedCount ?? 0 ?> / <?= $lessonTotalCount ?? 0 ?>
                    </span>
                </div>
                <div class="goal-progress-track" style="background: var(--light-bg-1);">
                    <div id="lesson-progress-bar" class="goal-progress-fill" style="width: <?= (!empty($lessonTotalCount) && $lessonTotalCount > 0) ? ($lessonReviewedCount / $lessonTotalCount * 100) : 0 ?>%; background: var(--btn-easy);"></div>
                </div>
                <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 6px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 4px;">
                    <span>新卡 <strong id="lesson-new-left" style="color: var(--danger-color);"><?= $lessonNewRemaining ?? 0 ?></strong> 張</span>
                    <span>待複習 <strong id="lesson-due-left" style="color: var(--btn-hard);"><?= $dueReviewCount ?? 0 ?></strong> 句</span>
                    <a href="audio_manager.php?<?= http_build_query(array_filter(['archive_filter' => $currentMode, 'lesson' => count($filterLessonIds) === 1 ? reset($filterLessonIds) : null])) ?>" title="在句子管理查看、取消封存" style="color: inherit; text-decoration: none;">封存 <strong id="lesson-archived" style="color: var(--text-main);"><?= (int)($archivedCount ?? 0) ?></strong> 句</a><?php if (in_array($currentMode, ['speaking', 'output'], true)): ?> <a href="triage.php?mode=<?= $currentMode ?>" title="快速過一遍句子，已經會的直接封存" style="color: var(--primary-color); margin-left: 6px;">清理熟悉題</a><?php endif; ?>
                    <span>已學 <?= round((!empty($lessonTotalCount) && $lessonTotalCount > 0 ? $lessonReviewedCount/$lessonTotalCount : 0)*100, 1) ?>%</span>
                </div>
                <?php if (!empty($newCardNotice)): ?>
                    <div class="new-card-notice"><?= htmlspecialchars($newCardNotice) ?></div>
                <?php endif; ?>
            </div>

            <div class="mission-box" style="border-left: 4px solid var(--btn-hard);">
                <div class="mission-label">
                    <span>今日累計學習時數</span>
                    <span style="color: var(--btn-hard); font-weight: 800; font-size: 1.1rem;"><?= $todayTotalTimeDisplay ?? '00:00:00' ?></span>
                </div>
                <?php $tmNames = ['listening' => '聽力', 'speaking' => '口說', 'output' => '輸出', 'fsi' => 'FSI', 'drill' => '特訓', 'speech' => '一段話', 'vocab' => '單字', 'class' => '上課']; $tmBy = $todayByMode ?? []; ?>
                <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 4px;">
                    <?= implode('・', array_map(fn($k) => $tmNames[$k] . ' ' . round(($tmBy[$k] ?? 0) / 60) . ' 分', array_keys($tmNames))) ?>
                    <a href="#" onclick="document.getElementById('tm-edit').hidden = !document.getElementById('tm-edit').hidden; return false;" style="color: var(--primary-color); margin-left: 6px;">修改</a>
                </div>
                <form id="tm-edit" hidden onsubmit="return saveTodayTime(event)" style="margin-top: 8px; font-size: 0.85rem;">
                    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 6px;">
                        <?php foreach ($tmNames as $k => $n): ?>
                            <label style="display: flex; align-items: center; gap: 4px;"><?= $n ?>
                                <input type="number" name="<?= $k ?>" min="0" max="720" step="1" value="<?= round(($tmBy[$k] ?? 0) / 60) ?>" style="width: 56px; padding: 3px 4px; background: var(--light-bg-1); color: var(--text-main); border: 1px solid var(--border-color); border-radius: 4px;"> 分</label>
                        <?php endforeach; ?>
                    </div>
                    <div style="margin-top: 6px; display: flex; gap: 8px; align-items: center;">
                        <button type="submit" style="padding: 4px 12px; border-radius: 4px; border: 1px solid var(--primary-color); background: var(--primary-color); color: #fff; cursor: pointer;">儲存</button>
                        <span style="color: var(--text-muted);">只改今天的時數，改好會重新整理。</span>
                    </div>
                </form>
            </div>
        </div>

        <?php if (!empty($coach)): $cd = $coachD; $hc = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); ?>
        <div class="coach-card">
            <div class="coach-label">現在先做</div>
            <div class="coach-main">
                <div>
                    <div class="coach-title"><?= $hc($coach['main']['title']) ?></div>
                    <div class="coach-why"><?= $hc($coach['main']['why']) ?></div>
                </div>
                <a class="coach-btn" href="<?= $hc($coach['main']['href']) ?>"><?= $hc($coach['main']['btn']) ?></a>
            </div>
            <?php if ($coach['balance']): ?><div class="coach-note"><?= $hc($coach['balance']) ?></div><?php endif; ?>
            <?php if ($coach['more']): ?>
                <div class="coach-label" style="margin-top: 10px;">接著可以</div>
                <?php foreach ($coach['more'] as $t): ?>
                    <div class="coach-more"><a href="<?= $hc($t['href']) ?>"><?= $hc($t['title']) ?></a><span><?= $hc($t['why']) ?></span></div>
                <?php endforeach; ?>
            <?php endif; ?>
            <details class="coach-modes">
                <summary>各模式狀況</summary>
                <div class="coach-row"><b>口說</b><span>待複習 <?= $cd['speaking']['due'] ?>・沒練過 <?= $cd['speaking']['new'] ?>・今天 <?= $cd['speaking']['today'] ?> 句・<?= $cd['speaking']['min'] ?> 分</span></div>
                <div class="coach-row"><b>輸出</b><span>待複習 <?= $cd['output']['due'] ?>・可練新句 <?= $cd['output']['new'] ?>・今天 <?= $cd['output']['today'] ?> 句・<?= $cd['output']['min'] ?> 分</span></div>
                <div class="coach-row"><b>FSI</b><span>今天 <?= $cd['fsi']['today'] ?> 個提示・<?= $cd['fsi']['min'] ?> 分<?= $cd['fsi']['weak'] ? '・最不順：' . $hc($cd['fsi']['weak']) : '' ?></span></div>
                <div class="coach-row"><b>聽解</b><span>今天 <?= $cd['listening']['today'] ?> 題・<?= $cd['listening']['min'] ?> 分<?= $cd['listening']['level'] ? '・聽力程度 ' . $hc($cd['listening']['level']) : '' ?><?= $cd['listening']['variants'] ? '・變化題 ' . $cd['listening']['variants'] . ' 題' : '' ?></span></div>
                <div class="coach-row"><b>特訓</b><span>今天 <?= $cd['drill']['min'] ?> 分<?= $cd['drill']['weak'] ? '・最弱：' . $hc($cd['drill']['weak']) . ' ' . $cd['drill']['weakRate'] . '%' : '' ?></span></div>
            </details>
        </div>
        <?php endif; ?>

        <div class="stats-panel" style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px;">
            <div class="stat-item">
                <div class="stat-num"><?= $statTotal ?></div>
                <div class="stat-lbl">總庫存句子（含 FSI）</div>
            </div>
            <div class="stat-item">
                <div class="stat-num"><?= $statHist ?></div>
                <div class="stat-lbl">歷史已複習（全部模式）</div>
            </div>
            <div class="stat-item">
                <div class="stat-num" id="stat-today-l"><?= $statTodayL ?></div>
                <div class="stat-lbl">今日聽力數</div>
            </div>
            <div class="stat-item">
                <div class="stat-num" id="stat-today-s"><?= $statTodayS ?></div>
                <div class="stat-lbl">今日口說數</div>
            </div>
            <div class="stat-item">
                <div class="stat-num" id="stat-today-o"><?= $statTodayO ?? 0 ?></div>
                <div class="stat-lbl">今日輸出數</div>
            </div>
            <div class="stat-item">
                <div class="stat-num" id="stat-today-f"><?= $statTodayF ?? 0 ?></div>
                <div class="stat-lbl">今日FSI數</div>
            </div>
        </div>

        <div class="header">
            <div>
                <h2>
                    特訓場
                    <span class="progress-badge" id="progress-indicator">今日已練: <?= $statTodayTotal ?> 句</span>
                </h2>
                <div style="font-size: 0.85rem; color: var(--primary-color); font-weight: 600; margin-top: 6px;">
                    <?= $modeNameTw ?>歷史總時數：<?= $modeTotalTimeDisplay ?>
                </div>
            </div>
            
            <div class="inline-timer" id="inlineTimer">
                <span id="statusDot" class="status-dot"></span>
                <span id="timerDisplay" class="timer-display">00:00:00</span>
                <button id="btnStartTimer" class="timer-btn btn-start" onclick="startTimer()">開始</button>
                <button id="btnPauseTimer" class="timer-btn btn-pause" onclick="pauseTimer()">暫停</button>
                <button id="btnStopTimer" class="timer-btn btn-stop" onclick="stopAndSaveTimer()">結算</button>
                <button id="btnDiscardTimer" class="timer-btn btn-discard" onclick="discardTimer()">放棄</button>
            </div>
        </div>

        <div class="filters" style="flex-direction: column; gap: 12px; margin-bottom: 20px;">
            <div class="mode-switch">
                <a href="listen.php" class="mode-btn" title="會話與廣播的聽解練習，每題有訓練目的，答對率用來判斷聽力程度">聽解</a>
                <a href="?<?= http_build_query(array_merge($queryParams ?? [], ['mode' => 'speaking'])) ?>" class="mode-btn <?= $currentMode === 'speaking' ? 'active' : '' ?>">口說</a>
                <a href="?<?= http_build_query(array_merge($queryParams ?? [], ['mode' => 'output'])) ?>" class="mode-btn <?= $currentMode === 'output' ? 'active' : '' ?>" style="<?= $currentMode === 'output' ? '' : 'color: var(--danger-color);' ?>">輸出</a>
                <a href="fsi.php" class="mode-btn" style="color: var(--btn-hard);" title="一個母句連續變換 5 次，記錄秒數">FSI</a>
                <a href="speech.php" class="mode-btn" title="給題目講 1–2 分鐘，錄音直接給 AI 依 CEFR 評分">一段話</a>
                <a href="vocab.php" class="mode-btn" title="刷單字：先看單字，點一下看例句，再點一下看中文；不熟的單字優先">單字</a>
            </div>
            
            <details style="background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 6px; overflow: hidden; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
                <summary style="padding: 12px 16px; font-size: 0.95rem; font-weight: 600; cursor: pointer; user-select: none; outline: none; background: var(--light-bg-1); color: var(--text-main);">
                    篩選範圍 (<?= empty($filterLessonIds) ? '全部課程' : '已選定 ' . count($filterLessonIds) . ' 課' ?>) ▾
                </summary>
                <div style="padding: 16px; border-top: 1px solid var(--border-color);">
                    <form method="GET">
                        <input type="hidden" name="mode" value="<?= htmlspecialchars($currentMode) ?>">
                        <div style="display: flex; flex-wrap: wrap; gap: 10px; max-height: 200px; overflow-y: auto; margin-bottom: 16px; padding-bottom: 4px;">
                            <label style="display: inline-flex; align-items: center; background: var(--light-bg-2); border: 1px solid var(--border-color); padding: 8px 14px; border-radius: 20px; font-size: 0.85rem; cursor: pointer; color: var(--text-main);">
                                <input type="checkbox" name="lesson_ids[]" value="0" <?= empty($filterLessonIds) ? 'checked' : '' ?> onchange="if(this.checked) document.querySelectorAll('.lesson-chk').forEach(c => c.checked = false);" style="margin-right: 8px; transform: scale(1.2);"> 
                                混合全部課程
                            </label>
                            <?php foreach ($lessons as $lesson): ?>
                                <label style="display: inline-flex; align-items: center; background: var(--light-bg-2); border: 1px solid var(--border-color); padding: 8px 14px; border-radius: 20px; font-size: 0.85rem; cursor: pointer; color: var(--text-main);">
                                    <input type="checkbox" class="lesson-chk" name="lesson_ids[]" value="<?= $lesson['id'] ?>" <?= in_array($lesson['id'], $filterLessonIds ?? []) ? 'checked' : '' ?> onchange="if(this.checked) document.querySelector('input[value=\'0\']').checked = false;" style="margin-right: 8px; transform: scale(1.2);">
                                    <?= htmlspecialchars($lesson['title']) ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: 100%; padding: 12px; font-size: 1rem;">套用課程過濾</button>
                    </form>
                </div>
            </details>
        </div>

        <div class="flashcard end-screen" id="end-screen">
            <h2 style="margin: 0; color: var(--text-main);">此回合訓練完成！</h2>
            <p style="color: var(--text-muted); margin-bottom: 0;">演算法已更新您的記憶曲線。</p>
            <a href="?<?= $queryString ?? '' ?>" class="btn-primary">再來一組 (繼續學習 20 句)</a>
        </div>

        <div class="flashcard" id="card-area" onclick="advanceCardState(event)">
            <div class="instruction" id="instruction-text">系統載入中...</div>
            <div class="history-badge" id="historical-status">新卡片</div>
            
            <div class="content-jp-plain" id="ui-jp-plain"></div>
            <div class="content-jp-html" id="ui-jp-html"></div>
            
            <div class="dictation-wrapper" id="dictation-wrapper">
                <textarea id="dictation-box" class="dictation-box" rows="2" placeholder="請輸入您聽到的<?= $langName ?>..." onclick="event.stopPropagation()"></textarea>
                <button class="clear-btn" onclick="clearDictation(event)">&times;</button>
            </div>
            
            <div class="content-tw" id="ui-tw"></div>
            <div class="out-orig" id="out-orig"></div>
            <div class="out-timer" id="out-timer"></div>
            <div class="out-judge" id="out-judge" onclick="event.stopPropagation()">
                <div class="oj-row">
                    <input type="text" id="oj-text" placeholder="打出你的說法給 AI 判斷" oninput="ojTyping()" onkeydown="if (event.key === 'Enter') { event.preventDefault(); event.stopPropagation(); judgeOutput(); }">
                    <button type="button" class="oj-btn" onclick="judgeOutput()">判斷</button>
                    <button type="button" class="oj-btn" id="oj-rec" onclick="judgeRecord()">錄音判斷</button>
                </div>
                <div id="oj-result"></div>
            </div>
            
            <div class="tool-bar" onclick="event.stopPropagation()">
                
                
                <button class="btn-tool" onclick="playAudio(1.0)">原音播放</button>
                <button class="btn-tool" onclick="playAudio(0.75)">慢速播放</button>
                <button class="btn-tool btn-record" id="btn-record" onclick="toggleRecord()">開始錄音</button>
                <button class="btn-tool" onclick="triggerGrammarAnalysis(event)" style="border-color: var(--primary-color); color: var(--primary-color);">深度解析</button>
                <?php if (CURRENT_LANG === 'ja'): ?><button class="btn-tool" onclick="openPronFixHere()">讀音不對</button><?php endif; ?>
            </div>

            <div id="segment-container" class="segment-container" onclick="event.stopPropagation()"></div>
        </div>

        <div id="dictation-toggle-panel" class="dictation-toggle-panel">
            <div class="dictation-toggle-group">
                <button type="button" id="btn-dict-pass" class="dictation-toggle-btn active pass" onclick="setDictationState(1)">2 錯字以內 (通過)</button>
                <button type="button" id="btn-dict-fail" class="dictation-toggle-btn" onclick="setDictationState(0)">3 錯字以上 (失敗)</button>
            </div>
        </div>

        <div class="srs-panel" id="srs-panel">
            <button class="srs-btn btn-again" onclick="submitRating(1)">困難</button>
            <button class="srs-btn btn-hard"  onclick="submitRating(2)">勉強</button>
            <button class="srs-btn btn-good"  onclick="submitRating(3)">流利</button>
            <button class="srs-btn btn-easy"  onclick="submitRating(4)">太簡單</button>
        </div>

        <div class="skip-panel" id="skip-panel">
            <button class="btn-skip" onclick="skipCard(event)">跳過此題 (不計入紀錄)</button>
            <button class="btn-skip btn-archive" onclick="archiveCard(event)" title="只封存目前這個模式，其他模式照常出現。可到「句子管理」取消封存">太簡單，在<?= $modeNameTw ?>模式封存這句</button>
        </div>
    </div>
    <div class="archive-toast" id="archive-toast">
        <span id="archive-toast-text">已封存，之後不會再出現</span>
        <button type="button" id="archive-undo-btn" onclick="undoArchive()">復原</button>
    </div>
    <div class="reason-backdrop" id="reason-backdrop" onclick="confirmReasons(false)">
        <div class="reason-sheet" onclick="event.stopPropagation()">
            <div class="reason-title">卡在哪？</div>
            <div class="reason-sub">可以複選；不想選就直接按「跳過」。這會用在之後的弱點分析。</div>
            <div class="reason-chips" id="reason-chips">
                <button type="button" class="reason-chip" data-r="vocab" onclick="toggleReason(this)">單字不熟</button>
                <button type="button" class="reason-chip" data-r="listening" onclick="toggleReason(this)">聽不懂</button>
                <button type="button" class="reason-chip" data-r="shadowing" onclick="toggleReason(this)">跟讀卡卡</button>
                <button type="button" class="reason-chip" data-r="recall" onclick="toggleReason(this)">想不出來</button>
                <button type="button" class="reason-chip" data-r="grammar" onclick="toggleReason(this)">文法／變化不會</button>
            </div>
            <div class="reason-words" id="reason-words">
                <div class="reason-sub" style="margin-bottom: 8px;">點選不熟的單字：</div>
                <div class="reason-chips" id="reason-word-chips"></div>
                <input type="text" id="reason-word-input" placeholder="其他不熟的單字 (可輸入多個，用空白分隔)">
            </div>
            <div class="reason-actions">
                <button type="button" onclick="confirmReasons(false)">跳過</button>
                <button type="button" class="primary" onclick="confirmReasons(true)">送出</button>
            </div>
        </div>
    </div>
    <div id="grammarModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.7); z-index:9999; align-items:center; justify-content:center; backdrop-filter: blur(3px);" onclick="closeGrammarModal()">
        <div style="background:var(--card-bg); width:90%; max-width:650px; max-height:85vh; border-radius:8px; padding:24px; overflow-y:auto; border: 1px solid var(--border-color); box-shadow:0 10px 25px rgba(0,0,0,0.5);" onclick="event.stopPropagation()">
            <h3 style="margin-top:0; color:var(--primary-color); border-bottom:1px dashed var(--border-color); padding-bottom:12px;">深度文法解析</h3>
            
            <div id="grammarContent" style="line-height:1.8; color:var(--text-main); font-size:0.95rem; margin-bottom: 20px;">
                載入中...
            </div>
            
            <button onclick="closeGrammarModal()" style="width:100%; padding:12px; background:var(--primary-color); color:#fff; border:none; border-radius:4px; cursor:pointer; font-weight:bold; font-size: 1rem; transition: filter 0.2s;">
                關閉解析
            </button>
        </div>
    </div>

    <script>
        const AppConfig = {
            sentences: <?= json_encode($sentences) ?>,
            currentMode: "<?= $currentMode ?>",
            currentLang: "<?= CURRENT_LANG ?>",
            todayPracticedCount: <?= $statTodayTotal ?>,
            todayLCount: <?= $statTodayL ?>,
            todaySCount: <?= $statTodayS ?>,
            todayOCount: <?= $statTodayO ?? 0 ?>, // 新增
            todayFCount: <?= $statTodayF ?? 0 ?>, // 新增
            todayNewCount: <?= $todayNewCount ?>,
            todayRevCount: <?= $todayRevCount ?>,
            currentStreak: <?= $currentStreak ?>,
            totalAchievedDays: <?= $totalAchievedDays ?>,
            todayAchieved: <?= $todayAchieved ? 'true' : 'false' ?>,
            ttsLangCode: "<?= TTS_LANG_CODE ?>",
            lessonTotal: <?= $lessonTotalCount ?? 0 ?>,
            lessonReviewed: <?= $lessonReviewedCount ?? 0 ?>,
            lessonNewLeft: <?= $lessonNewRemaining ?? 0 ?>,
            lessonDueLeft: <?= $dueReviewCount ?? 0 ?>,
            outputVariants: <?= !empty($outputReady) ? 'true' : 'false' ?>
        };
        // ================== 新增的 JS 函數開始 ==================
        
        // 用來記錄「打開解析前，計時器是否正在運作」
        let isTimerAutoPaused = false;

        // 關閉解析視窗
        function closeGrammarModal() {
            document.getElementById('grammarModal').style.display = 'none';
            
            // 如果剛才是系統自動幫您暫停的，關閉視窗時就自動恢復計時
            if (isTimerAutoPaused && typeof startTimer === 'function') {
                startTimer();
                isTimerAutoPaused = false;
            }
        }

        // 觸發並取得深度文法解析
        async function triggerGrammarAnalysis(event) {
            if (event) event.stopPropagation(); // 防止點擊事件穿透翻轉卡片
            
            // 判斷目前的計時器是否正在運作中 (檢查暫停按鈕是否顯示)
            const btnPause = document.getElementById('btnPauseTimer');
            if (btnPause && window.getComputedStyle(btnPause).display !== 'none') {
                isTimerAutoPaused = true;
                if (typeof pauseTimer === 'function') pauseTimer();
            } else {
                isTimerAutoPaused = false;
            }
            
            // 從全域變數取得當前卡片的 ID
            let idx = typeof currentIndex !== 'undefined' ? currentIndex : 0;
            if (!AppConfig.sentences || AppConfig.sentences.length === 0) return;
            
            const sentenceId = AppConfig.sentences[idx].id;
            
            const modal = document.getElementById('grammarModal');
            const contentDiv = document.getElementById('grammarContent');
            
            modal.style.display = 'flex';
            contentDiv.innerHTML = '<div style="text-align:center; padding:30px; color:var(--text-muted);">系統正在為您調閱解析...<br>(首次生成約需 5 至 10 秒，後續將瞬間讀取)</div>';

            const formData = new FormData();
            formData.append('action', 'get_grammar_analysis');
            formData.append('sentence_id', sentenceId);

            try {
                const res = await fetch('api.php', { method: 'POST', body: formData });
                const data = await res.json();
                
                if (data.success) {
                    contentDiv.innerHTML = data.analysis;
                } else {
                    contentDiv.innerHTML = `<div style="color:var(--danger-color); text-align:center;">生成失敗：${data.error}</div>`;
                }
            } catch (err) {
                contentDiv.innerHTML = `<div style="color:var(--danger-color); text-align:center;">通訊異常，請檢查網路連線。</div>`;
                console.error(err);
            }
        }
    </script>
    <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
    <script src="study_chart.js?v=<?= time() ?>"></script>
    <script>
    async function addClassTime(e) {
        e.preventDefault();
        const f = e.target, fd = new FormData(f);
        fd.append('action', 'add_class');
        try {
            const j = await (await fetch('review.php', { method: 'POST', body: fd })).json();
            if (!j.success) throw new Error(j.error || '儲存失敗');
            location.reload();
        } catch (err) { alert(err.message); }
        return false;
    }
    async function deleteClassTime(id) {
        if (!confirm('刪除這筆上課時數？')) return false;
        const fd = new FormData(); fd.append('action', 'delete_class'); fd.append('id', id);
        try {
            const j = await (await fetch('review.php', { method: 'POST', body: fd })).json();
            if (!j.success) throw new Error(j.error || '刪除失敗');
            location.reload();
        } catch (err) { alert(err.message); }
        return false;
    }
    async function saveTodayTime(e) {
        e.preventDefault();
        const f = e.target, m = {};
        f.querySelectorAll('input[type=number]').forEach(i => { if (i.value !== i.defaultValue) m[i.name] = i.value || 0; }); // 只送有改的，沒改的保留原本的秒數
        const fd = new FormData(); fd.append('action', 'adjust_time'); fd.append('minutes', JSON.stringify(m));
        try {
            const j = await (await fetch('review.php', { method: 'POST', body: fd })).json();
            if (!j.success) throw new Error(j.error || '儲存失敗');
            location.reload();
        } catch (err) { alert(err.message); }
        return false;
    }
    </script>
    <script src="pron_fix.js?v=<?= time() ?>"></script>
    <script src="study_idle.js?v=<?= time() ?>"></script>
    <script src="review.js?v=<?= time() ?>"></script>
</body>
</html>