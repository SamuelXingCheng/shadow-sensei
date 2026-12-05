// study_idle.js
// 學習時數的「閒置」判斷：鍵盤、滑鼠、觸控、捲動、音檔正在播放都算有在練。
// 距離上次操作超過 IDLE_SEC 秒的時間不算進學習時數（跟主題特訓一樣），避免停在頁面上待機也一直累積。
(function () {
    const IDLE_SEC = 90;
    let last = Date.now();
    const mark = () => { last = Date.now(); };
    ['keydown', 'pointerdown', 'touchstart', 'wheel', 'scroll'].forEach(ev => document.addEventListener(ev, mark, { capture: true, passive: true }));
    // 頁面上的 <audio> 播放中也算（連續聽的時候不用一直按）
    document.addEventListener('timeupdate', e => { if (e.target && !e.target.paused) mark(); }, true);
    window.StudyIdle = {
        IDLE_SEC,
        mark,
        idleSec: () => (Date.now() - last) / 1000,
        isIdle: () => (Date.now() - last) / 1000 > IDLE_SEC,
        // 計時器：start() 後每秒檢查一次，頁面看得到而且沒有閒置才累加；take() 取出累積秒數並歸零
        counter() {
            let sec = 0, running = false, id = null;
            const tick = () => { if (running && !document.hidden && (Date.now() - last) / 1000 <= IDLE_SEC) sec++; };
            return {
                start() { if (running) return; running = true; mark(); if (!id) id = setInterval(tick, 1000); },
                stop() { running = false; },
                take() { const s = sec; sec = 0; return s; },
                peek: () => sec,
                get running() { return running; },
            };
        },
    };
})();
