// drill_topics_more.js
// 主題特訓第三批：時間詞（相對時間）、期間與頻率、こそあど與位置詞
// 題目格式同 drill_topics.js：{ key, main, sub, cue, answer, kana, wrongs, rule, listen? }

const DrillMore = (() => {
    const uniq = (arr, exclude = []) => [...new Set(arr)].filter(x => x && !exclude.includes(x));
    const show = (w, r) => (w === r ? w : `${w}（${r}）`);

    // ===== 時間詞 =====
    // 每一列：[中文, 漢字, 讀音]，同一組的前後位置就是時間先後
    const REL_TIME = {
        day: { label: '天（前天〜後天）', rows: [['前天', '一昨日', 'おととい'], ['昨天', '昨日', 'きのう'], ['今天', '今日', 'きょう'], ['明天', '明日', 'あした'], ['後天', '明後日', 'あさって']],
            traps: ['おとつい', 'きょうび', 'あす', 'みょうにち', 'こんにち', 'さくび'], rule: 'おととい → きのう → きょう → あした → あさって（あす、みょうにち 是比較正式的「明天」）' },
        week: { label: '週（上上週〜下下週）', rows: [['上上週', '先々週', 'せんせんしゅう'], ['上週', '先週', 'せんしゅう'], ['這週', '今週', 'こんしゅう'], ['下週', '来週', 'らいしゅう'], ['下下週', '再来週', 'さらいしゅう']],
            traps: ['ぜんしゅう', 'きょうしゅう', 'つぎしゅう', 'あとしゅう', 'さいらいしゅう'], rule: '先々週 → 先週 → 今週 → 来週 → 再来週；週、月都用 せん・こん・らい' },
        month: { label: '月（上上個月〜下下個月）', rows: [['上上個月', '先々月', 'せんせんげつ'], ['上個月', '先月', 'せんげつ'], ['這個月', '今月', 'こんげつ'], ['下個月', '来月', 'らいげつ'], ['下下個月', '再来月', 'さらいげつ']],
            traps: ['せんがつ', 'こんがつ', 'らいがつ', 'せんつき', 'こんつき', 'らいつき'], rule: '月份是「がつ」（しがつ），但先月、今月、来月念「げつ」' },
        year: { label: '年（前年〜後年）', rows: [['前年', '一昨年', 'おととし'], ['去年', '去年', 'きょねん'], ['今年', '今年', 'ことし'], ['明年', '来年', 'らいねん'], ['後年', '再来年', 'さらいねん']],
            traps: ['せんねん', 'こんねん', 'きょうねん', 'いまとし', 'らいとし', 'おとねん'], rule: '年是例外：おととし → きょねん → ことし（不是 こんねん）→ らいねん → さらいねん' },
        part: { label: '早上・晚上', rows: [['今天早上', '今朝', 'けさ'], ['今天晚上', '今晩', 'こんばん'], ['昨天晚上', '昨夜', 'ゆうべ'], ['明天早上', '明日の朝', 'あしたのあさ']],
            traps: ['こんあさ', 'きょうあさ', 'さくばん', 'きのうばん', 'こんや'], rule: '今朝 けさ、今晩 こんばん（今夜 こんや 也可以）、昨夜 ゆうべ' },
        every: { label: '每〜', rows: [['每天', '毎日', 'まいにち'], ['每週', '毎週', 'まいしゅう'], ['每個月', '毎月', 'まいつき'], ['每年', '毎年', 'まいとし'], ['每天早上', '毎朝', 'まいあさ'], ['每天晚上', '毎晩', 'まいばん']],
            alts: { 'まいつき': ['まいげつ'], 'まいとし': ['まいねん'] },
            traps: ['まいび', 'まいしゅうかん', 'まいがつ', 'まいあした', 'まいよる'], rule: '毎月 まいつき（也念 まいげつ）、毎年 まいとし（也念 まいねん）' },
    };

    function relTimeItems(groups) {
        const items = [];
        groups.forEach(g => {
            const set = REL_TIME[g];
            if (!set) return;
            const okAll = r => [r, ...((set.alts || {})[r] || [])];
            set.rows.forEach(([zh, w, r], i) => {
                const others = set.rows.filter((_, j) => j !== i).map(x => x[2]);
                const near = set.rows.filter((_, j) => j !== i && Math.abs(j - i) <= 1).map(x => x[2]);
                const ans = show(w, r);
                const wrongsKana = uniq([...near, ...set.traps.slice().sort(() => Math.random() - 0.5).slice(0, 2), ...others], okAll(r));
                items.push({
                    key: `rel:${g}:${i}`, main: zh, sub: '', cue: '日文怎麼說？',
                    answer: ans, kana: r,
                    // 錯誤選項的漢字：同組的就用它的漢字，陷阱只顯示假名
                    wrongs: wrongsKana.map(k => { const row = set.rows.find(x => x[2] === k); return row ? show(row[1], row[2]) : k; }),
                    rule: set.rule,
                    listen: { answer: zh, wrongs: set.rows.filter((_, j) => j !== i).map(x => x[0]) },
                });
            });
        });
        return items;
    }

    // ===== 期間與頻率 =====
    const NUM = ['', 'いち', 'に', 'さん', 'よん', 'ご', 'ろく', 'なな', 'はち', 'きゅう', 'じゅう', 'じゅういち', 'じゅうに'];
    const ZH = ['', '一', '兩', '三', '四', '五', '六', '七', '八', '九', '十', '十一', '十二'];
    const HOURS = ['', 'いちじかん', 'にじかん', 'さんじかん', 'よじかん', 'ごじかん', 'ろくじかん', 'ななじかん', 'はちじかん', 'くじかん', 'じゅうじかん', 'じゅういちじかん', 'じゅうにじかん'];
    const O_CLOCK = ['', 'いちじ', 'にじ', 'さんじ', 'よじ', 'ごじ', 'ろくじ', 'しちじ', 'はちじ', 'くじ', 'じゅうじ', 'じゅういちじ', 'じゅうにじ'];
    const DAYS = { 1: 'いちにち', 2: 'ふつかかん', 3: 'みっかかん', 4: 'よっかかん', 5: 'いつかかん', 6: 'むいかかん', 7: 'なのかかん', 10: 'とおかかん', 14: 'じゅうよっかかん' };
    const DAYS_WRONG = { 1: ['ついたち', 'いちび', 'いっか'], 2: ['ににちかん', 'ふたかかん'], 3: ['さんにちかん', 'みかかん'], 4: ['ようかかん', 'よんにちかん'], 5: ['ごにちかん', 'いつつかかん'],
        6: ['ろくにちかん', 'むっかかん'], 7: ['ななにちかん', 'しちにちかん'], 10: ['じゅうにちかん', 'とおにちかん', 'じゅっかかん'], 14: ['じゅうよんにちかん', 'じゅうようかかん'] };
    const sokuon = (n, head) => { // 1、6、8、10 遇到 か・こ・し・せ 這類音會變成促音
        if (n === 1) return 'いっ' + head;
        if (n === 6) return 'ろっ' + head;
        if (n === 8) return 'はっ' + head;
        if (n === 10) return 'じゅっ' + head;
        return NUM[n] + head;
    };
    const plain = (n, head) => NUM[n] + head;
    const WEEKS = n => sokuon(n, 'しゅうかん');
    const MONTHS = n => sokuon(n, 'かげつ');
    const YEARS = n => ({ 4: 'よねん', 7: 'ななねん', 9: 'きゅうねん' }[n] || NUM[n] + 'ねん');
    const TIMES = n => sokuon(n, 'かい');
    const ALT = { // 也算對的念法
        'はっかげつ': ['はちかげつ'], 'じゅっかげつ': ['じっかげつ'], 'じゅっしゅうかん': ['じっしゅうかん'], 'ななねん': ['しちねん'],
        'ななじかん': ['しちじかん'], 'はっかい': ['はちかい'], 'じゅっかい': ['じっかい'], 'いっかげつ': ['ひとつき'],
    };
    const okList = k => [k, ...(ALT[k] || [])];
    const pick = a => a[Math.floor(Math.random() * a.length)];

    const PERIOD_KINDS = {
        hour: { label: '〜時間（小時）', nums: [1, 2, 3, 4, 6, 7, 9, 10] },
        day: { label: '〜日（間）（天）', nums: [1, 2, 3, 4, 5, 6, 7, 10, 14] },
        week: { label: '〜週間（星期）', nums: [1, 2, 3, 4, 6, 8, 10] },
        month: { label: '〜か月（個月）', nums: [1, 2, 3, 4, 6, 8, 10] },
        year: { label: '〜年（間）（年）', nums: [1, 2, 3, 4, 5, 7, 9, 10] },
        freq: { label: '頻率（一週兩次）', nums: [1, 2, 3, 4, 6, 8, 10] },
    };
    const RULES = {
        hour: '〜時間：4 よじかん、7 ななじかん、9 くじかん（跟「〜時」一樣），注意 3時 さんじ 是三點、3時間 さんじかん 是三個小時',
        day: '天數跟日期念法一樣：ふつか、みっか…とおか，後面可加「かん」；但一天是 いちにち（ついたち 是一號）',
        week: '〜週間：1、6、8、10 變促音（いっしゅうかん、ろくしゅうかん、はっしゅうかん、じゅっしゅうかん），其他照數字念',
        month: '〜か月：1、6、8、10 變促音（いっかげつ、ろっかげつ、はっかげつ、じゅっかげつ）；一か月 ≠ 一月（いちがつ）',
        year: '〜年：4 よねん、7 ななねん、9 きゅうねん',
        freq: '「期間＋に＋次數」：1週間に2回（いっしゅうかんににかい）；回：いっかい、ろっかい、はっかい、じゅっかい',
    };
    const NOTATION = { hour: n => `${n}時間`, day: n => (n === 1 ? '1日' : `${n}日間`), week: n => `${n}週間`, month: n => `${n}か月`, year: n => `${n}年間` };
    const READ = { hour: n => HOURS[n], day: n => DAYS[n], week: WEEKS, month: MONTHS, year: n => YEARS(n) + (n ? 'かん' : '') };
    const ZH_UNIT = { hour: '個小時', day: '天', week: '個星期', month: '個月', year: '年' };

    function periodItems(kinds) {
        const items = [];
        kinds.forEach(kind => {
            const cfg = PERIOD_KINDS[kind];
            if (!cfg) return;
            if (kind === 'freq') {
                const units = [['day', '一天', '1日', 'いちにち'], ['week', '一週', '1週間', 'いっしゅうかん'], ['month', '一個月', '1か月', 'いっかげつ'], ['year', '一年', '1年', 'いちねん']];
                units.forEach(([u, uzh, uw, ur]) => cfg.nums.forEach(n => {
                    const ans = `${ur}に${TIMES(n)}`;
                    const wrongUnit = { day: 'ついたち', week: 'いちしゅうかん', month: 'いちかげつ', year: 'いっねん' }[u];
                    const wrongs = [
                        `${ur}に${plain(n, 'かい')}`, `${ur}で${TIMES(n)}`, `${wrongUnit}に${TIMES(n)}`,
                        `${ur}に${TIMES(n === 10 ? 1 : n + 1)}`,
                    ];
                    items.push({
                        key: `freq:${u}:${n}`, main: `${uzh}${ZH[n]}次`, sub: `${uw}に${n}回`, cue: '怎麼念？',
                        answer: ans, kana: ans,
                        wrongs: uniq(wrongs, okList(ans).concat(okList(TIMES(n)).map(t => `${ur}に${t}`))),
                        rule: RULES.freq,
                    });
                }));
                return;
            }
            cfg.nums.forEach(n => {
                const ans = READ[kind](n);
                const shown = NOTATION[kind](n);
                let wrongs = [];
                if (kind === 'hour') wrongs = [O_CLOCK[n], NUM[n] + 'じかん', n === 4 ? 'しじかん' : '', n === 9 ? 'きゅうじかん' : '', HOURS[n % 12 + 1]];
                if (kind === 'day') wrongs = [...(DAYS_WRONG[n] || []), n > 1 ? NUM[n] + 'にちかん' : ''];
                if (kind === 'week') wrongs = [plain(n, 'しゅうかん'), n === 4 ? 'よしゅうかん' : '', n === 9 ? 'くしゅうかん' : '', plain(n, 'しゅう')];
                if (kind === 'month') wrongs = [plain(n, 'かげつ'), plain(n, 'がつ'), n === 4 ? 'よかげつ' : '', n === 9 ? 'くかげつ' : '', plain(n, 'つき')];
                if (kind === 'year') wrongs = [n === 4 ? 'よんねんかん' : '', n === 4 ? 'しねんかん' : '', n === 9 ? 'くねんかん' : '', n === 1 ? 'いっねんかん' : '', NUM[n] + 'ねんせい', NUM[n] + 'さい'];
                wrongs = uniq(wrongs, okList(ans));
                // 不夠三個就補相鄰數字的念法
                for (const m of [n + 1, n - 1, n + 2, n - 2]) {
                    if (wrongs.length >= 3) break;
                    if (m >= 1 && READ[kind](m)) wrongs = uniq([...wrongs, READ[kind](m)], okList(ans));
                }
                const confusers = { hour: [`${n}時`, `${n}日間`, `${n}分`], day: [`${n}日`, `${n}週間`, `${n}時間`], week: [`${n}週間`, `${n}か月`, `${n}日間`], month: [`${n}月`, `${n}か月`, `${n}週間`], year: [`${n}年生`, `${n}歳`, `${n}か月`] }[kind];
                items.push({
                    key: `dur:${kind}:${n}`, main: shown, sub: `${ZH[n]}${ZH_UNIT[kind]}`, cue: '怎麼念？',
                    answer: ans, kana: ans,
                    wrongs,
                    rule: RULES[kind],
                    listen: { answer: shown, wrongs: uniq([...confusers, NOTATION[kind](n % 10 + 1)], [shown]) },
                });
            });
        });
        return items;
    }

    // ===== こそあど =====
    const DIST = [['ko', '靠近我（說話的人）'], ['so', '靠近對方'], ['a', '離兩個人都遠'], ['do', '問「哪一個」']];
    const KOSOADO = {
        thing: { label: 'これ・それ（東西）', zh: '東西（單獨用）', words: ['これ', 'それ', 'あれ', 'どれ'], ex: '___は何ですか。' },
        noun: { label: 'この・その（＋名詞）', zh: '後面接名詞', words: ['この', 'その', 'あの', 'どの'], ex: '___本は私のです。' },
        place: { label: 'ここ・そこ（地方）', zh: '地方', words: ['ここ', 'そこ', 'あそこ', 'どこ'], ex: 'トイレは___ですか。' },
        dir: { label: 'こちら・そちら（禮貌）', zh: '方向／人・地方的禮貌說法', words: ['こちら', 'そちら', 'あちら', 'どちら'], ex: '___は田中さんです。' },
        casual: { label: 'こっち・そっち（口語）', zh: '方向（口語）', words: ['こっち', 'そっち', 'あっち', 'どっち'], ex: '___に来て！' },
        kind: { label: 'こんな・そんな（這樣的）', zh: '這樣的〜（接名詞）', words: ['こんな', 'そんな', 'あんな', 'どんな'], ex: '___人が好きですか。' },
    };
    function kosoadoItems(groups) {
        const items = [];
        groups.forEach(g => {
            const set = KOSOADO[g];
            if (!set) return;
            set.words.forEach((w, i) => {
                const sameRow = set.words.filter((_, j) => j !== i);
                const sameCol = Object.entries(KOSOADO).filter(([k]) => k !== g).map(([, s]) => s.words[i]);
                const wrongs = uniq([...sameRow, ...sameCol.sort(() => Math.random() - 0.5).slice(0, 2), i === 2 ? 'あこ' : '', g === 'place' && i === 2 ? 'あれこ' : ''], [w]);
                items.push({
                    key: `ko:${g}:${DIST[i][0]}`, main: DIST[i][1], sub: set.zh, cue: `例：${set.ex}`,
                    answer: w, kana: w,
                    wrongs,
                    rule: `${set.zh}：${set.words.join('・')}（こ＝靠近我、そ＝靠近對方、あ＝都遠、ど＝疑問）${g === 'place' ? '；注意是 あそこ 不是 あこ' : ''}${g === 'noun' ? '；この・その 後面一定要接名詞，單獨用要說 これ・それ' : ''}`,
                });
            });
        });
        return items;
    }

    // ===== 位置詞 =====
    // [中文, 漢字, 讀音, 容易搞混的讀音...]
    const POSITION = [
        ['上面', '上', 'うえ', 'した', 'じょう', 'うわ'], ['下面', '下', 'した', 'うえ', 'しも', 'か'],
        ['前面', '前', 'まえ', 'うしろ', 'ぜん', 'さき'], ['後面', '後ろ', 'うしろ', 'あと', 'まえ', 'ご'],
        ['右邊', '右', 'みぎ', 'ひだり', 'う', 'ゆう'], ['左邊', '左', 'ひだり', 'みぎ', 'さ', 'ひたり'],
        ['裡面', '中', 'なか', 'そと', 'ちゅう', 'うち'], ['外面', '外', 'そと', 'なか', 'がい', 'ほか'],
        ['隔壁・旁邊（同類並排）', '隣', 'となり', 'よこ', 'そば', 'ちかく'], ['旁邊・側面', '横', 'よこ', 'となり', 'そば', 'おう'],
        ['附近', '近く', 'ちかく', 'となり', 'とおく', 'きんじょ'], ['中間・之間', '間', 'あいだ', 'なか', 'ま', 'かん'],
        ['對面・那一頭', '向こう', 'むこう', 'まえ', 'こう', 'むかい'],
    ];
    function positionItems(dirs) {
        const items = [];
        POSITION.forEach(([zh, w, r, ...conf], i) => {
            const near = POSITION.filter((_, j) => j !== i && Math.abs(j - i) <= (i < 2 ? 3 : 2));
            if (dirs.includes('say')) items.push({
                key: `pos:say:${i}`, main: zh, sub: '', cue: '日文怎麼說？',
                answer: show(w, r), kana: r,
                wrongs: uniq([...conf.filter(c => POSITION.some(p => p[2] === c)).map(c => { const p = POSITION.find(x => x[2] === c); return show(p[1], p[2]); }), ...near.map(p => show(p[1], p[2]))], [show(w, r)]),
                rule: positionRule(w, r),
            });
            if (dirs.includes('read')) items.push({
                key: `pos:read:${i}`, main: w, sub: zh, cue: '怎麼念？',
                answer: r, kana: r,
                wrongs: uniq([...conf, ...near.map(p => p[2])], [r]),
                rule: positionRule(w, r),
            });
        });
        return items;
    }
    function positionRule(w, r) {
        const extra = {
            '隣': '隣 となり 是同類並排（我家隔壁、旁邊的人），横 よこ 是單純的側邊',
            '横': '横 よこ 是側邊，隣 となり 是同類並排（我家隔壁）',
            '後ろ': '位置的「後面」是 後ろ うしろ；後 あと 是時間上的「之後」',
            '間': '「A と B の間」＝A 和 B 之間',
        }[w];
        return `${w}（${r}）。句型：「〜の${w}に あります／います」${extra ? '；' + extra : ''}`;
    }

    return { REL_TIME, relTimeItems, PERIOD_KINDS, periodItems, KOSOADO, kosoadoItems, POSITION, positionItems };
})();

if (typeof module !== 'undefined') module.exports = DrillMore;
