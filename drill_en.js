// drill_en.js
// 主題特訓（英文）：不規則動詞、形容詞比較級・最高級、-ed／-ing 形容詞、介系詞 in・on・at、顏色與常用形容詞
// 題目格式同 drill_topics.js：{ key, main, sub, cue, answer, kana(念出來的英文), wrongs, rule }

const DrillEn = (() => {
    const uniq = (arr, exclude = []) => [...new Set(arr)].filter(x => x && !exclude.includes(x));
    const shuffle = a => a.slice().sort(() => Math.random() - 0.5);

    // ===== 不規則動詞 =====
    // [原形, 過去式, 過去分詞, 中文]
    const IRR = [
        ['be', 'was/were', 'been', '是'], ['become', 'became', 'become', '變成'], ['begin', 'began', 'begun', '開始'], ['break', 'broke', 'broken', '打破'],
        ['bring', 'brought', 'brought', '帶來'], ['build', 'built', 'built', '建造'], ['buy', 'bought', 'bought', '買'], ['catch', 'caught', 'caught', '抓住'],
        ['choose', 'chose', 'chosen', '選擇'], ['come', 'came', 'come', '來'], ['cost', 'cost', 'cost', '花費'], ['cut', 'cut', 'cut', '切'],
        ['do', 'did', 'done', '做'], ['draw', 'drew', 'drawn', '畫'], ['drink', 'drank', 'drunk', '喝'], ['drive', 'drove', 'driven', '開車'],
        ['eat', 'ate', 'eaten', '吃'], ['fall', 'fell', 'fallen', '掉落'], ['feel', 'felt', 'felt', '感覺'], ['find', 'found', 'found', '找到'],
        ['fly', 'flew', 'flown', '飛'], ['forget', 'forgot', 'forgotten', '忘記'], ['get', 'got', 'gotten', '得到'], ['give', 'gave', 'given', '給'],
        ['go', 'went', 'gone', '去'], ['grow', 'grew', 'grown', '成長'], ['have', 'had', 'had', '有'], ['hear', 'heard', 'heard', '聽到'],
        ['hold', 'held', 'held', '握著、舉辦'], ['keep', 'kept', 'kept', '保持'], ['know', 'knew', 'known', '知道'], ['leave', 'left', 'left', '離開'],
        ['lend', 'lent', 'lent', '借出'], ['let', 'let', 'let', '讓'], ['lose', 'lost', 'lost', '失去'], ['make', 'made', 'made', '做'],
        ['mean', 'meant', 'meant', '意思是'], ['meet', 'met', 'met', '遇見'], ['pay', 'paid', 'paid', '付錢'], ['put', 'put', 'put', '放'],
        ['read', 'read', 'read', '讀'], ['ride', 'rode', 'ridden', '騎'], ['rise', 'rose', 'risen', '上升'], ['run', 'ran', 'run', '跑'],
        ['say', 'said', 'said', '說'], ['see', 'saw', 'seen', '看見'], ['sell', 'sold', 'sold', '賣'], ['send', 'sent', 'sent', '寄'],
        ['set', 'set', 'set', '設定'], ['show', 'showed', 'shown', '展示'], ['sing', 'sang', 'sung', '唱'], ['sit', 'sat', 'sat', '坐'],
        ['sleep', 'slept', 'slept', '睡'], ['speak', 'spoke', 'spoken', '說話'], ['spend', 'spent', 'spent', '花（時間、錢）'], ['stand', 'stood', 'stood', '站'],
        ['steal', 'stole', 'stolen', '偷'], ['swim', 'swam', 'swum', '游泳'], ['take', 'took', 'taken', '拿'], ['teach', 'taught', 'taught', '教'],
        ['tell', 'told', 'told', '告訴'], ['think', 'thought', 'thought', '想'], ['throw', 'threw', 'thrown', '丟'], ['understand', 'understood', 'understood', '理解'],
        ['wake', 'woke', 'woken', '醒來'], ['wear', 'wore', 'worn', '穿'], ['win', 'won', 'won', '贏'], ['write', 'wrote', 'written', '寫'],
        ['lie', 'lay', 'lain', '躺'], ['lay', 'laid', 'laid', '放置、下蛋'], ['seek', 'sought', 'sought', '尋求'], ['bear', 'bore', 'borne', '承受'],
    ];
    const IRR_FORMS = { past: { label: '過去式' }, pp: { label: '過去分詞' } };
    const ed = b => (b.endsWith('e') ? b + 'd' : b + 'ed');

    function irrItems(forms) {
        const items = [];
        IRR.forEach(([b, p, pp, zh], i) => {
            forms.forEach(f => {
                const right = f === 'past' ? p : pp;
                const other = f === 'past' ? pp : p;
                const sameRow = IRR.filter(x => x !== IRR[i]);
                // 容易混的：規則變化、另一個形、看起來像的形
                // 也算對的形不能當錯誤選項（shown／showed、gotten／got）
                const okAlso = { 'show:pp': ['showed'], 'get:pp': ['got'] }[`${b}:${f}`] || [];
                const wrongs = uniq([ed(b), other, b + 'en', f === 'past' ? pp : p.replace(/\/.*/, ''), ...shuffle(sameRow).slice(0, 2).map(x => f === 'past' ? x[1] : x[2])], [right, ...okAlso]);
                items.push({
                    key: `enirr:${f}:${b}`, main: b, sub: zh, cue: `→ ${IRR_FORMS[f].label}`,
                    answer: right, kana: right.replace('/', ' or '),
                    wrongs, rule: `${b} - ${p} - ${pp}` + (okAlso.length ? `（${okAlso.join('、')} 也可以）` : ''),
                });
            });
        });
        return items;
    }

    // ===== 形容詞比較級・最高級 =====
    // [原級, 比較級, 最高級, 中文]
    const CMP = [
        ['big', 'bigger', 'biggest', '大'], ['hot', 'hotter', 'hottest', '熱'], ['thin', 'thinner', 'thinnest', '瘦'], ['fat', 'fatter', 'fattest', '胖'],
        ['tall', 'taller', 'tallest', '高'], ['small', 'smaller', 'smallest', '小'], ['cheap', 'cheaper', 'cheapest', '便宜'], ['old', 'older', 'oldest', '老、舊'],
        ['large', 'larger', 'largest', '大'], ['nice', 'nicer', 'nicest', '好'], ['safe', 'safer', 'safest', '安全'], ['wide', 'wider', 'widest', '寬'],
        ['easy', 'easier', 'easiest', '簡單'], ['busy', 'busier', 'busiest', '忙'], ['happy', 'happier', 'happiest', '快樂'], ['early', 'earlier', 'earliest', '早'],
        ['heavy', 'heavier', 'heaviest', '重'], ['pretty', 'prettier', 'prettiest', '漂亮'], ['quiet', 'quieter', 'quietest', '安靜'], ['simple', 'simpler', 'simplest', '簡單'],
        ['good', 'better', 'best', '好'], ['bad', 'worse', 'worst', '壞'], ['far', 'farther', 'farthest', '遠'], ['many', 'more', 'most', '多（可數）'],
        ['much', 'more', 'most', '多（不可數）'], ['little', 'less', 'least', '少（不可數）'], ['well', 'better', 'best', '好地'],
        ['important', 'more important', 'most important', '重要'], ['expensive', 'more expensive', 'most expensive', '貴'], ['beautiful', 'more beautiful', 'most beautiful', '美'],
        ['difficult', 'more difficult', 'most difficult', '難'], ['interesting', 'more interesting', 'most interesting', '有趣'], ['careful', 'more careful', 'most careful', '小心'],
        ['useful', 'more useful', 'most useful', '有用'], ['famous', 'more famous', 'most famous', '有名'], ['modern', 'more modern', 'most modern', '現代'],
        ['tired', 'more tired', 'most tired', '累'], ['fun', 'more fun', 'most fun', '好玩'], ['real', 'more real', 'most real', '真實'],
    ];
    const CMP_FORMS = { comp: { label: '比較級' }, sup: { label: '最高級' } };
    const cmpRule = (b, c) => {
        if (c.startsWith('more ')) return '三個音節以上，以及 -ful、-ous、-ed、-ing 結尾等多數兩音節形容詞，用 more / most。';
        if (/^(good|bad|far|many|much|little|well)$/.test(b)) return '不規則變化，要背。';
        if (/y$/.test(b)) return '子音＋y 結尾：y 改 i 再加 -er / -est。';
        if (c.length === b.length + 3) return '短母音＋單子音結尾：重複字尾再加 -er / -est（big → bigger）。';
        if (b.endsWith('e')) return 'e 結尾只加 -r / -st。';
        return '單音節加 -er / -est。';
    };

    function cmpItems(forms) {
        const items = [];
        CMP.forEach(([b, c, s, zh]) => {
            const more = c.startsWith('more ');
            forms.forEach(f => {
                const right = f === 'comp' ? c : s;
                let wrongs;
                if (f === 'comp') wrongs = more ? [b + 'er', 'most ' + b, b + 'ier', 'more ' + b + 'er'] : [`more ${b}`, s, b + 'er', b.replace(/y$/, 'i') + 'er', (/[^aeiouyw]$/.test(b) ? b + b.slice(-1) + 'er' : ''), 'more ' + c];
                else wrongs = more ? [b + 'est', 'more ' + b, 'the ' + b + 'est', 'most ' + b + 'est'] : [`most ${b}`, c, b + 'est', b.replace(/y$/, 'i') + 'est', (/[^aeiouyw]$/.test(b) ? b + b.slice(-1) + 'est' : ''), 'most ' + s];
                items.push({
                    key: `encmp:${f}:${b}`, main: b, sub: zh, cue: `→ ${CMP_FORMS[f].label}`,
                    answer: right, kana: right,
                    // 不規則的（many → more）去掉「more more」這種重複的選項，改放照規則變的錯誤形
                    wrongs: uniq([...wrongs.filter(w => !/^(more|most) (more|most|less|least|better|best|worse|worst|farther|farthest)$/.test(w)), b + (f === 'comp' ? 'er' : 'est')], [right]),
                    rule: `${b} - ${c} - ${s}。${cmpRule(b, c)}`,
                });
            });
        });
        return items;
    }

    // ===== -ed／-ing 形容詞 =====
    // [字根, 中文, 例句（___ 填 -ed 或 -ing）, 答案是 ed 還是 ing]
    const EMO = [
        ['bor', '無聊', 'The lecture was so ___ that I fell asleep.', 'ing'], ['bor', '無聊', 'I was ___ during the long meeting.', 'ed'],
        ['interest', '有興趣', "I'm very ___ in Japanese history.", 'ed'], ['interest', '有趣', 'That was an ___ talk.', 'ing'],
        ['excit', '興奮', 'The kids were ___ about the trip.', 'ed'], ['excit', '刺激', 'The final match was really ___.', 'ing'],
        ['tir', '累', 'After work I felt really ___.', 'ed'], ['tir', '累人', 'Moving house is a ___ job.', 'ing'],
        ['confus', '困惑', "I'm ___ about the new rules.", 'ed'], ['confus', '令人困惑', 'The instructions were ___.', 'ing'],
        ['surpris', '驚訝', 'She was ___ to see me there.', 'ed'], ['surpris', '令人驚訝', 'The results were ___.', 'ing'],
        ['disappoint', '失望', 'We were ___ with the hotel.', 'ed'], ['disappoint', '令人失望', 'The ending of the movie was ___.', 'ing'],
        ['embarrass', '尷尬', 'I felt ___ when I forgot her name.', 'ed'], ['embarrass', '令人尷尬', 'That was an ___ mistake.', 'ing'],
        ['satisfi', '滿意', 'Are you ___ with the service?', 'ed'], ['satisfy', '令人滿意', 'The answer was not very ___.', 'ing'],
        ['annoy', '煩躁', 'He gets ___ when people are late.', 'ed'], ['annoy', '惱人', 'That noise is really ___.', 'ing'],
        ['frighten', '害怕', 'The child was ___ of the dark.', 'ed'], ['frighten', '可怕', 'It was a ___ experience.', 'ing'],
        ['worri', '擔心', "I'm ___ about the exam.", 'ed'], ['worry', '令人擔心', 'The news is a little ___.', 'ing'],
        ['amaz', '驚嘆', 'I was ___ by the view.', 'ed'], ['amaz', '令人驚嘆', 'The view from the top is ___.', 'ing'],
    ];
    const EMO_FIX = { 'bor': ['bored', 'boring'], 'excit': ['excited', 'exciting'], 'tir': ['tired', 'tiring'], 'confus': ['confused', 'confusing'], 'surpris': ['surprised', 'surprising'],
        'satisfi': ['satisfied', 'satisfying'], 'satisfy': ['satisfied', 'satisfying'], 'worri': ['worried', 'worrying'], 'worry': ['worried', 'worrying'], 'amaz': ['amazed', 'amazing'] };
    const emoForms = root => EMO_FIX[root] || [root + 'ed', root + 'ing'];

    function emoItems() {
        return EMO.map(([root, zh, sent, k], i) => {
            const [e, g] = emoForms(root);
            const right = k === 'ed' ? e : g, other = k === 'ed' ? g : e;
            return {
                key: `enemo:${i}`, main: sent, sub: zh, cue: '空格填哪一個？',
                answer: right, kana: sent.replace('___', right),
                wrongs: [other],
                rule: '-ed 是「人覺得」（I am bored），-ing 是「事情讓人覺得」（the class is boring）。',
            };
        });
    }

    // ===== 介系詞 in／on／at =====
    // [片語（___ 是介系詞）, 答案, 中文, 規則]
    const PREP = [
        ['___ Monday', 'on', '在星期一', '星期幾、日期用 on'], ['___ July 4th', 'on', '在七月四日', '日期用 on'], ['___ my birthday', 'on', '在我生日那天', '特定的某一天用 on'],
        ['___ the weekend', 'on', '在週末（美式）', '美式 on the weekend，英式 at the weekend'], ['___ Monday morning', 'on', '在星期一早上', '某一天的早上也是 on'],
        ['___ July', 'in', '在七月', '月份用 in'], ['___ 2027', 'in', '在 2027 年', '年份用 in'], ['___ the morning', 'in', '在早上', 'in the morning / afternoon / evening'],
        ['___ summer', 'in', '在夏天', '季節用 in'], ['___ the 1990s', 'in', '在九〇年代', '年代、世紀用 in'], ['___ two weeks', 'in', '兩週後', '「多久之後」用 in'],
        ['___ 7 p.m.', 'at', '在晚上七點', '時刻用 at'], ['___ night', 'at', '在晚上', 'at night 是固定說法'], ['___ noon', 'at', '在中午', 'at noon / midnight'],
        ['___ the moment', 'at', '目前', 'at the moment 是固定說法'], ['___ the end of the month', 'at', '在月底', 'at the end of ~（時間點）'],
        ['___ Tokyo', 'in', '在東京', '城市、國家用 in'], ['___ the room', 'in', '在房間裡', '在空間裡面用 in'], ['___ the car', 'in', '在車裡', '小車子用 in，公車、火車、飛機用 on'],
        ['___ the bus', 'on', '在公車上', '公車、火車、飛機用 on'], ['___ the wall', 'on', '在牆上', '貼在表面用 on'], ['___ the second floor', 'on', '在二樓', '樓層用 on'],
        ['___ the station', 'at', '在車站', '某個地點（當作一個點）用 at'], ['___ the door', 'at', '在門口', '在某個點用 at'], ['___ home', 'at', '在家', 'at home / at work / at school'],
        ['___ the corner of the street', 'on', '在街角', '街角（表面）用 on，在建築物轉角處用 at'], ['___ the internet', 'on', '在網路上', 'on the internet / on TV / on the phone'],
        ['___ the picture', 'in', '在照片裡', '照片、書裡面用 in'], ['___ a meeting', 'in', '在開會', 'in a meeting 是固定說法'], ['___ the airport', 'at', '在機場', '地點當作一個點用 at'],
    ];

    function prepItems() {
        return PREP.map(([p, a, zh, rule], i) => ({
            key: `enprep:${i}`, main: p, sub: zh, cue: '填哪一個？',
            answer: a, kana: p.replace('___', a),
            wrongs: ['in', 'on', 'at'].filter(x => x !== a),
            rule,
        }));
    }

    // ===== 顏色與常用形容詞（中文 → 英文） =====
    // [中文, 英文, 反義詞]
    const WORDS = [
        ['紅色', 'red', ''], ['藍色', 'blue', ''], ['黃色', 'yellow', ''], ['綠色', 'green', ''], ['紫色', 'purple', ''], ['橘色', 'orange', ''], ['粉紅色', 'pink', ''],
        ['咖啡色', 'brown', ''], ['灰色', 'gray', ''], ['深藍色', 'navy', ''], ['米色', 'beige', ''], ['金色', 'gold', ''], ['銀色', 'silver', ''],
        ['淺藍色', 'light blue', ''], ['深綠色', 'dark green', ''],
        ['寬的', 'wide', 'narrow'], ['窄的', 'narrow', 'wide'], ['厚的', 'thick', 'thin'], ['重的', 'heavy', 'light'], ['輕的', 'light', 'heavy'],
        ['吵的', 'noisy', 'quiet'], ['安靜的', 'quiet', 'noisy'], ['乾淨的', 'clean', 'dirty'], ['髒的', 'dirty', 'clean'], ['安全的', 'safe', 'dangerous'], ['危險的', 'dangerous', 'safe'],
        ['淺的', 'shallow', 'deep'], ['深的', 'deep', 'shallow'], ['粗糙的', 'rough', 'smooth'], ['光滑的', 'smooth', 'rough'], ['緊的', 'tight', 'loose'], ['鬆的', 'loose', 'tight'],
        ['有禮貌的', 'polite', 'rude'], ['沒禮貌的', 'rude', 'polite'], ['慷慨的', 'generous', 'stingy'], ['小氣的', 'stingy', 'generous'], ['勇敢的', 'brave', 'cowardly'],
        ['害羞的', 'shy', 'outgoing'], ['外向的', 'outgoing', 'shy'], ['有耐心的', 'patient', 'impatient'], ['謙虛的', 'modest', 'arrogant'], ['驕傲自大的', 'arrogant', 'modest'],
        ['方便的', 'convenient', 'inconvenient'], ['必要的', 'necessary', 'unnecessary'], ['可能的', 'possible', 'impossible'], ['正確的', 'correct', 'wrong'],
        ['普通的', 'ordinary', 'special'], ['特別的', 'special', 'ordinary'], ['新鮮的', 'fresh', 'stale'], ['空的', 'empty', 'full'], ['滿的', 'full', 'empty'],
    ];
    const WORD_KINDS = { color: { label: '顏色' }, meaning: { label: '形容詞：看中文說英文' }, opposite: { label: '形容詞：反義詞' } };

    function wordItems(kinds) {
        const items = [];
        const colors = WORDS.filter(w => !w[2] && !/的$/.test(w[0]));
        const adjs = WORDS.filter(w => /的$/.test(w[0]));
        WORDS.forEach(([zh, en, opp], i) => {
            const isColor = colors.includes(WORDS[i]);
            const group = isColor ? colors : adjs;
            const others = group.filter(x => x[1] !== en);
            if ((isColor && kinds.includes('color')) || (!isColor && kinds.includes('meaning'))) items.push({
                key: `enword:${isColor ? 'color' : 'meaning'}:${en}`, main: zh, sub: '', cue: '英文怎麼說？',
                answer: en, kana: en, wrongs: shuffle(others).slice(0, 5).map(x => x[1]),
                rule: opp ? `${en} ↔ ${opp}` : '',
            });
            if (!isColor && opp && kinds.includes('opposite')) items.push({
                key: `enword:opp:${en}`, main: en, sub: zh, cue: '反義詞是？',
                answer: opp, kana: opp, wrongs: shuffle(others.filter(x => x[1] !== opp)).slice(0, 5).map(x => x[1]),
                rule: `${en} ↔ ${opp}`,
            });
        });
        return items;
    }

    return { IRR_FORMS, irrItems, CMP_FORMS, cmpItems, emoItems, prepItems, WORD_KINDS, wordItems };
})();
