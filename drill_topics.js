// drill_topics.js
// 主題特訓的其他主題：形容詞變化、數字與量詞、日期與時間、家族稱謂
// 每個主題產生的題目格式都一樣：
//   { key, main, sub, cue, answer (顯示的正確答案), kana (念給你聽的讀音), wrongs (錯誤選項), rule (答完的說明),
//     listen: { answer, wrongs } (可選：聽音選答案時的選項，例如數字 3800) }

const DrillTopics = (() => {
    const uniq = (arr, exclude = []) => [...new Set(arr)].filter(x => x && !exclude.includes(x));
    const pick = arr => arr[Math.floor(Math.random() * arr.length)];
    const randInt = (a, b) => a + Math.floor(Math.random() * (b - a + 1));

    // =========================================================
    // 形容詞變化
    // =========================================================
    const ADJ_FORMS = {
        nai: { label: '否定', i: 'くない', na: 'じゃない' },
        ta: { label: '過去', i: 'かった', na: 'だった' },
        nakatta: { label: '過去否定', i: 'くなかった', na: 'じゃなかった' },
        te: { label: 'て形 (連接)', i: 'くて', na: 'で' },
        adv: { label: '副詞 (〜く／〜に)', i: 'く', na: 'に' },
    };

    // v = { id, word, reading, part_of_speech }
    function normalizeAdj(v) {
        const isI = v.part_of_speech === 'い形容詞';
        const strip = s => (s || '').trim().replace(/[（(]な[)）]$/, '').replace(/な$/, '');
        let word = isI ? (v.word || '').trim() : strip(v.word);
        let reading = isI ? (v.reading || '').trim() : strip(v.reading);
        if (!word) return null;
        if (!reading) reading = /^[぀-ゟ]+$/.test(word) ? word : '';
        if (isI && (!word.endsWith('い') || (reading && !reading.endsWith('い')))) return null;
        return { id: v.id, word, reading, isI };
    }

    // い形容詞：去い接變化 (いい 例外變成 よ)；な形容詞：直接接
    function conjAdj(a, form, asType = null) {
        const isI = asType === null ? a.isI : asType === 'i';
        const f = ADJ_FORMS[form];
        const conj = (base) => {
            if (!base) return '';
            if (isI) {
                if (!base.endsWith('い')) return base + f.i; // 把な形容詞當成い形容詞 (錯誤選項用)
                let stem = base.slice(0, -1);
                if (asType === null && (base === 'いい' || base.endsWith('いい')) ) stem = base.slice(0, -2) + 'よ';
                if (asType === null && base.endsWith('良い')) stem = base.slice(0, -1);
                return stem + f.i;
            }
            return base + f.na;
        };
        return { display: conj(a.word), kana: conj(a.reading || a.word) };
    }

    function adjItems(rawList, forms) {
        const items = [];
        rawList.forEach(raw => {
            const a = normalizeAdj(raw);
            if (!a) return;
            forms.forEach(form => {
                const ans = conjAdj(a, form);
                const wrongs = [];
                // 當成另一類形容詞變化 (例如 きれいくない、高いじゃない)
                wrongs.push(conjAdj(a, form, a.isI ? 'na' : 'i').display);
                if (a.isI) {
                    wrongs.push(a.word + ADJ_FORMS[form].i);                 // 沒去掉い：高いくない
                    if (a.word.endsWith('いい')) wrongs.push(a.word.slice(0, -1) + ADJ_FORMS[form].i); // いくない
                    if (form === 'ta') wrongs.push(a.word + 'でした');
                    if (form === 'nai') wrongs.push(a.word + 'ではない');
                } else {
                    if (a.word.endsWith('い')) wrongs.push(a.word.slice(0, -1) + ADJ_FORMS[form].i); // きれくない
                    if (form === 'ta') wrongs.push(a.word + 'かった');
                    if (form === 'te') wrongs.push(a.word + 'くて');
                }
                Object.keys(ADJ_FORMS).forEach(f2 => { if (f2 !== form) wrongs.push(conjAdj(a, f2).display); });
                const special = a.isI && a.word.endsWith('いい') ? ' 「いい」變化時要換成「よ」：よくない、よかった。' : '';
                const trap = !a.isI && a.word.endsWith('い') ? ` 注意：「${a.word}」雖然是い結尾，但它是な形容詞。` : '';
                items.push({
                    key: `adj:${a.id}:${form}`,
                    main: a.isI ? a.word : a.word + '(な)',
                    sub: a.reading,
                    cue: `→ ${ADJ_FORMS[form].label}`,
                    answer: ans.display,
                    kana: ans.kana,
                    wrongs: uniq(wrongs, [ans.display]),
                    rule: (a.isI ? `い形容詞：去掉「い」接「${ADJ_FORMS[form].i}」。` : `な形容詞：直接接「${ADJ_FORMS[form].na}」。`) + special + trap,
                });
            });
        });
        return items;
    }

    // =========================================================
    // 數字、價錢
    // =========================================================
    const DIGIT = ['', 'いち', 'に', 'さん', 'よん', 'ご', 'ろく', 'なな', 'はち', 'きゅう'];
    const HYAKU = { 1: 'ひゃく', 3: 'さんびゃく', 6: 'ろっぴゃく', 8: 'はっぴゃく' };
    const SEN = { 1: 'せん', 3: 'さんぜん', 8: 'はっせん' };

    // 回傳讀音片段：[{ ok: 正確念法, naive: 沒有音變的錯誤念法 }]
    function numberParts(n) {
        const parts = [];
        if (n >= 10000) {
            const man = Math.floor(n / 10000);
            numberParts(man).forEach(p => parts.push(p));
            parts.push({ ok: 'まん', naive: 'まん' });
            n %= 10000;
        }
        const s = Math.floor(n / 1000), h = Math.floor(n % 1000 / 100), t = Math.floor(n % 100 / 10), o = n % 10;
        if (s) parts.push({ ok: SEN[s] || DIGIT[s] + 'せん', naive: s === 1 ? 'いちせん' : DIGIT[s] + 'せん' });
        if (h) parts.push({ ok: HYAKU[h] || DIGIT[h] + 'ひゃく', naive: h === 1 ? 'いちひゃく' : DIGIT[h] + 'ひゃく' });
        if (t) parts.push({ ok: (t === 1 ? '' : DIGIT[t]) + 'じゅう', naive: (t === 1 ? 'いち' : DIGIT[t]) + 'じゅう' });
        if (o) parts.push({ ok: DIGIT[o], naive: { 4: 'し', 7: 'しち', 9: 'く' }[o] || DIGIT[o] });
        return parts;
    }
    const readNumber = n => n === 0 ? 'ゼロ' : numberParts(n).map(p => p.ok).join('');

    function numberWrongs(n, suffix = '') {
        const parts = numberParts(n);
        const out = [];
        parts.forEach((p, i) => {
            if (p.naive !== p.ok) out.push(parts.map((q, j) => j === i ? q.naive : q.ok).join('') + suffix);
        });
        out.push(parts.map(p => p.naive).join('') + suffix);
        return out;
    }

    // 聽力選項：數字長得像、念起來容易混的 (換一位數字、對調位數)
    function similarNumbers(n, count = 6) {
        const s = String(n);
        const out = new Set();
        const confuse = { '1': '7', '7': '1', '4': '7', '3': '8', '8': '3', '6': '9', '9': '6', '2': '5', '5': '2', '0': '1' };
        for (let i = 0; i < s.length; i++) {
            if (s[i] !== '0' || i > 0) out.add(Number(s.slice(0, i) + (confuse[s[i]] || '0') + s.slice(i + 1)));
        }
        if (s.length > 1) out.add(Number(s.slice(1, 2) + s[0] + s.slice(2)));
        while (out.size < count) out.add(n + randInt(-3, 3) * Math.pow(10, Math.max(0, s.length - 2)));
        out.delete(n);
        return [...out].filter(x => x > 0).slice(0, count);
    }
    const fmt = n => n.toLocaleString('en-US');

    function numberItem(n, kind) {
        const yen = kind === 'price';
        const suffix = yen ? 'えん' : '';
        let kana = readNumber(n) + suffix;
        let wrongs = numberWrongs(n, suffix);
        if (yen && n % 10 === 4) {
            kana = kana.replace(/よんえん$/, 'よえん');
            wrongs.push(readNumber(n) + 'えん');
        }
        if (yen && n % 10 === 9) wrongs.push(readNumber(n).replace(/きゅう$/, 'く') + 'えん');
        const similar = similarNumbers(n);
        // 沒有音變的數字 (例如 67000) 錯誤選項不夠，拿長得像的數字的念法補
        if (uniq(wrongs, [kana]).length < 3) similar.forEach(x => wrongs.push(readNumber(x) + suffix));
        const shown = yen ? `${fmt(n)}円` : fmt(n);
        const notes = [];
        if (/さんびゃく|ろっぴゃく|はっぴゃく/.test(kana)) notes.push('百：300 さんびゃく、600 ろっぴゃく、800 はっぴゃく');
        if (/さんぜん|はっせん/.test(kana)) notes.push('千：3000 さんぜん、8000 はっせん');
        if (/^せん|^ひゃく/.test(kana)) notes.push('100、1000 不念「いち」，10000 要念「いちまん」');
        if (/よえん$/.test(kana)) notes.push('4円 念「よえん」');
        return {
            key: `${kind}:${n}`,
            main: shown, sub: '', cue: '怎麼念？',
            answer: kana, kana,
            wrongs: uniq(wrongs, [kana]),
            rule: notes.join('；') || '照位數念：萬、千、百、十。',
            listen: { answer: shown, wrongs: similar.map(x => yen ? `${fmt(x)}円` : fmt(x)) },
        };
    }

    function numberItems(kinds, count) {
        const items = [];
        const gen = {
            small: () => randInt(11, 99),
            big: () => pick([randInt(1, 9) * 100, randInt(1, 9) * 1000 + randInt(0, 9) * 100, randInt(1, 9) * 1000, randInt(1, 99) * 100 + randInt(0, 99), randInt(1, 9) * 10000 + randInt(0, 9) * 1000]),
            price: () => pick([randInt(1, 9) * 100 + randInt(0, 9) * 10 + pick([0, 0, 4, 9, 5]), randInt(1, 9) * 1000 + randInt(0, 9) * 100, randInt(1, 30) * 100 + 80, randInt(1, 9) * 10000 + randInt(0, 9) * 1000]),
        };
        // 一定會出現的易錯數字
        const must = { big: [300, 600, 800, 3000, 8000, 1000, 10000], price: [4, 14, 300, 800, 3800], small: [14, 17, 19, 49, 77, 99] };
        kinds.filter(k => gen[k]).forEach(k => must[k].forEach(n => items.push(numberItem(n, k))));
        for (let i = 0; i < count * 2; i++) {
            const k = pick(kinds.filter(x => gen[x]));
            if (k) items.push(numberItem(gen[k](), k));
        }
        return items;
    }

    // =========================================================
    // 量詞 (1〜10)
    // =========================================================
    // r: 1〜10 的正確念法；alts: 也算對的念法；sounds: 量詞本身可能的音 (用來做錯誤選項)
    const COUNTERS = {
        tsu: { label: '〜つ (東西)', mark: 'つ', r: ['ひとつ', 'ふたつ', 'みっつ', 'よっつ', 'いつつ', 'むっつ', 'ななつ', 'やっつ', 'ここのつ', 'とお'], fixed: true, note: '〜つ 只數到 10，要整個背' },
        nin: { label: '〜人 (人)', mark: '人', r: ['ひとり', 'ふたり', 'さんにん', 'よにん', 'ごにん', 'ろくにん', 'ななにん', 'はちにん', 'きゅうにん', 'じゅうにん'], alts: { 7: ['しちにん'] }, sounds: ['にん'], note: '1、2 人是 ひとり、ふたり；4 人是 よにん' },
        hon: { label: '〜本 (細長)', mark: '本', r: ['いっぽん', 'にほん', 'さんぼん', 'よんほん', 'ごほん', 'ろっぽん', 'ななほん', 'はっぽん', 'きゅうほん', 'じゅっぽん'], alts: { 10: ['じっぽん'] }, sounds: ['ほん', 'ぼん', 'ぽん'], note: '1、6、8、10 → ぽん，3 → ぼん' },
        mai: { label: '〜枚 (薄平)', mark: '枚', r: ['いちまい', 'にまい', 'さんまい', 'よんまい', 'ごまい', 'ろくまい', 'ななまい', 'はちまい', 'きゅうまい', 'じゅうまい'], sounds: ['まい'], note: '〜枚 沒有音變，4 念 よん、7 念 なな、9 念 きゅう' },
        hiki: { label: '〜匹 (小動物)', mark: '匹', r: ['いっぴき', 'にひき', 'さんびき', 'よんひき', 'ごひき', 'ろっぴき', 'ななひき', 'はっぴき', 'きゅうひき', 'じゅっぴき'], alts: { 10: ['じっぴき'] }, sounds: ['ひき', 'びき', 'ぴき'], note: '1、6、8、10 → ぴき，3 → びき' },
        kai_floor: { label: '〜階 (樓層)', mark: '階', r: ['いっかい', 'にかい', 'さんがい', 'よんかい', 'ごかい', 'ろっかい', 'ななかい', 'はっかい', 'きゅうかい', 'じゅっかい'], alts: { 3: ['さんかい'], 10: ['じっかい'] }, sounds: ['かい', 'がい'], note: '3 階 念 さんがい' },
        kai_times: { label: '〜回 (次數)', mark: '回', r: ['いっかい', 'にかい', 'さんかい', 'よんかい', 'ごかい', 'ろっかい', 'ななかい', 'はっかい', 'きゅうかい', 'じゅっかい'], alts: { 10: ['じっかい'] }, sounds: ['かい', 'がい'], note: '1、6、8、10 促音化：いっかい、ろっかい、はっかい、じゅっかい' },
        sai: { label: '〜歳 (年齡)', mark: '歳', r: ['いっさい', 'にさい', 'さんさい', 'よんさい', 'ごさい', 'ろくさい', 'ななさい', 'はっさい', 'きゅうさい', 'じゅっさい'], alts: { 10: ['じっさい'] }, sounds: ['さい'], extra: [[20, 'はたち', '20 歲念 はたち']], note: '1、8、10 促音化；20 歲是 はたち' },
        satsu: { label: '〜冊 (書本)', mark: '冊', r: ['いっさつ', 'にさつ', 'さんさつ', 'よんさつ', 'ごさつ', 'ろくさつ', 'ななさつ', 'はっさつ', 'きゅうさつ', 'じゅっさつ'], alts: { 10: ['じっさつ'] }, sounds: ['さつ'], note: '1、8、10 促音化' },
        dai: { label: '〜台 (機器車輛)', mark: '台', r: ['いちだい', 'にだい', 'さんだい', 'よんだい', 'ごだい', 'ろくだい', 'ななだい', 'はちだい', 'きゅうだい', 'じゅうだい'], sounds: ['だい', 'たい'], note: '〜台 沒有音變' },
        ko: { label: '〜個 (小東西)', mark: '個', r: ['いっこ', 'にこ', 'さんこ', 'よんこ', 'ごこ', 'ろっこ', 'ななこ', 'はっこ', 'きゅうこ', 'じゅっこ'], alts: { 10: ['じっこ'] }, sounds: ['こ', 'ご'], note: '1、6、8、10 促音化' },
        hai: { label: '〜杯 (杯碗)', mark: '杯', r: ['いっぱい', 'にはい', 'さんばい', 'よんはい', 'ごはい', 'ろっぱい', 'ななはい', 'はっぱい', 'きゅうはい', 'じゅっぱい'], alts: { 10: ['じっぱい'] }, sounds: ['はい', 'ばい', 'ぱい'], note: '1、6、8、10 → ぱい，3 → ばい' },
        soku: { label: '〜足 (鞋襪)', mark: '足', r: ['いっそく', 'にそく', 'さんぞく', 'よんそく', 'ごそく', 'ろくそく', 'ななそく', 'はっそく', 'きゅうそく', 'じゅっそく'], alts: { 10: ['じっそく'] }, sounds: ['そく', 'ぞく'], note: '3 足 念 さんぞく' },
    };
    const NUM_PREFIX = { 1: ['いち', 'いっ'], 2: ['に'], 3: ['さん'], 4: ['よん', 'よ', 'し'], 5: ['ご'], 6: ['ろく', 'ろっ'], 7: ['なな', 'しち'], 8: ['はち', 'はっ'], 9: ['きゅう', 'く'], 10: ['じゅう', 'じゅっ'] };
    const KANSUJI = ['', '一', '二', '三', '四', '五', '六', '七', '八', '九', '十'];

    function counterItems(keys) {
        const items = [];
        keys.forEach(k => {
            const c = COUNTERS[k];
            if (!c) return;
            const all = c.r.map((ok, i) => ({ n: i + 1, ok }));
            (c.extra || []).forEach(([n, ok]) => all.push({ n, ok, note: true }));
            all.forEach(({ n, ok }) => {
                const alts = (c.alts && c.alts[n]) || [];
                let wrongs = [];
                if (n === 20 && c.fixed) return;
                if (c.fixed) {
                    wrongs = c.r.filter((_, i) => Math.abs(i + 1 - n) <= 3 && i + 1 !== n);
                    wrongs.push((NUM_PREFIX[n] || [''])[0] + 'つ');
                } else if (n <= 10) {
                    (NUM_PREFIX[n] || []).forEach(pre => (c.sounds || []).forEach(snd => {
                        let w = pre + snd;
                        // 促音 (っ) 後面只接 か/さ/た/は 行的半濁音或清音，其他組合不自然就跳過
                        if (/っ$/.test(pre) && /^[まなにだ]/.test(snd)) return;
                        wrongs.push(w);
                    }));
                    if (k === 'nin' && n <= 2) wrongs.push(['いちにん', 'ににん'][n - 1]);
                } else if (n === 20) {
                    wrongs = ['にじゅっさい', 'にじゅうさい', 'はつか', 'はたつ'];
                }
                // 錯誤選項不夠時，拿相鄰數字的念法補 (例如 3人 → よにん、ふたり)
                if (n <= 10) {
                    [n + 1, n - 1, n + 3, n - 3, n + 2].filter(x => x >= 1 && x <= 10).forEach(x => wrongs.push(c.r[x - 1]));
                    if (k === 'nin' && n === 4) wrongs.unshift('よんにん', 'しにん');
                }
                // 〜つ 用漢字數字顯示 (一つ、二つ…十)
                const markOf = x => c.fixed ? (x === 10 ? '十' : KANSUJI[x] + 'つ') : `${x}${c.mark}`;
                const shown = markOf(n);
                items.push({
                    key: `counter:${k}:${n}`,
                    main: shown, sub: c.label, cue: '怎麼念？',
                    answer: ok, kana: ok,
                    wrongs: uniq(wrongs, [ok, ...alts]),
                    rule: c.note + (alts.length ? `（${alts.join('、')} 也可以）` : ''),
                    listen: { answer: shown, wrongs: uniq([1, 3, 4, 6, 7, 8, 10].filter(x => x !== n).map(markOf)) },
                });
            });
        });
        return items;
    }

    // =========================================================
    // 日期、星期、時間
    // =========================================================
    const MONTH = ['', 'いちがつ', 'にがつ', 'さんがつ', 'しがつ', 'ごがつ', 'ろくがつ', 'しちがつ', 'はちがつ', 'くがつ', 'じゅうがつ', 'じゅういちがつ', 'じゅうにがつ'];
    const MONTH_WRONG = { 4: ['よんがつ', 'よがつ'], 7: ['なながつ'], 9: ['きゅうがつ'] };
    const DAY = ['', 'ついたち', 'ふつか', 'みっか', 'よっか', 'いつか', 'むいか', 'なのか', 'ようか', 'ここのか', 'とおか',
        'じゅういちにち', 'じゅうににち', 'じゅうさんにち', 'じゅうよっか', 'じゅうごにち', 'じゅうろくにち', 'じゅうしちにち', 'じゅうはちにち', 'じゅうくにち', 'はつか',
        'にじゅういちにち', 'にじゅうににち', 'にじゅうさんにち', 'にじゅうよっか', 'にじゅうごにち', 'にじゅうろくにち', 'にじゅうしちにち', 'にじゅうはちにち', 'にじゅうくにち', 'さんじゅうにち', 'さんじゅういちにち'];
    const DAY_WRONG = {
        1: ['いちにち', 'ついたつ', 'いっか'], 2: ['ににち', 'ふたか', 'ふっか'], 3: ['さんにち', 'みか', 'みつか'], 4: ['ようか', 'よんにち', 'よか'],
        5: ['ごにち', 'いつつか', 'ごか'], 6: ['むっか', 'ろくにち', 'むいにち'], 7: ['しちにち', 'ななにち', 'なのにち'], 8: ['よっか', 'はちにち', 'やっか'],
        9: ['くにち', 'きゅうにち', 'ここのつか'], 10: ['じゅうにち', 'とうか', 'とおにち'], 14: ['じゅうよんにち', 'じゅうようか', 'じゅうしにち'],
        19: ['じゅうきゅうにち', 'じゅうここのか'], 20: ['にじゅうにち', 'はたち', 'はつにち'], 24: ['にじゅうよんにち', 'にじゅうようか'], 29: ['にじゅうきゅうにち'],
    };
    const WEEK = [['日', 'にちようび'], ['月', 'げつようび'], ['火', 'かようび'], ['水', 'すいようび'], ['木', 'もくようび'], ['金', 'きんようび'], ['土', 'どようび']];
    const HOUR = ['', 'いちじ', 'にじ', 'さんじ', 'よじ', 'ごじ', 'ろくじ', 'しちじ', 'はちじ', 'くじ', 'じゅうじ', 'じゅういちじ', 'じゅうにじ'];
    const HOUR_WRONG = { 4: ['よんじ', 'しじ'], 7: ['ななじ'], 9: ['きゅうじ'] };
    const MIN_UNIT = ['', 'いっぷん', 'にふん', 'さんぷん', 'よんぷん', 'ごふん', 'ろっぷん', 'ななふん', 'はっぷん', 'きゅうふん'];
    const MIN_UNIT_WRONG = ['', 'いちふん', 'にぷん', 'さんふん', 'よんふん', 'ごぷん', 'ろくふん', 'ななぷん', 'はちふん', 'きゅうぷん'];
    const TENS = ['', 'じゅう', 'にじゅう', 'さんじゅう', 'よんじゅう', 'ごじゅう'];

    function minuteReading(m, wrong = false) {
        if (m === 0) return '';
        const t = Math.floor(m / 10), o = m % 10;
        if (o === 0) return TENS[t].replace(/う$/, '') + (wrong ? 'うふん' : 'っぷん'); // じゅっぷん、にじゅっぷん
        return TENS[t] + (wrong ? MIN_UNIT_WRONG[o] : MIN_UNIT[o]);
    }

    function dateItems(kinds) {
        const items = [];
        if (kinds.includes('month')) {
            for (let m = 1; m <= 12; m++) items.push({
                key: `month:${m}`, main: `${m}月`, sub: '', cue: '怎麼念？', answer: MONTH[m], kana: MONTH[m],
                wrongs: uniq([...(MONTH_WRONG[m] || []), MONTH[m === 12 ? 1 : m + 1], MONTH[m === 1 ? 12 : m - 1], MONTH[(m + 5) % 12 + 1]], [MONTH[m]]),
                rule: '4 月 しがつ、7 月 しちがつ、9 月 くがつ 是最容易錯的三個',
                listen: { answer: `${m}月`, wrongs: [4, 7, 9, 1, 8, 6].filter(x => x !== m).map(x => `${x}月`) },
            });
        }
        if (kinds.includes('day')) {
            for (let d = 1; d <= 31; d++) {
                const near = [d - 1, d + 1, d + 10, d - 10, d === 4 ? 8 : d === 8 ? 4 : d + 2, d - 2, d - 3].filter(x => x >= 1 && x <= 31).map(x => DAY[x]);
                items.push({
                    key: `day:${d}`, main: `${d}日`, sub: '', cue: '怎麼念？', answer: DAY[d], kana: DAY[d],
                    wrongs: uniq([...(DAY_WRONG[d] || []), ...near], [DAY[d]]),
                    rule: '1〜10 日、14 日、20 日、24 日是特殊念法（ついたち、ふつか…とおか、じゅうよっか、はつか、にじゅうよっか），其他是「數字＋にち」，9 念 く',
                    listen: { answer: `${d}日`, wrongs: [4, 8, 14, 24, 20, 2, 6, 7, 1].filter(x => x !== d).map(x => `${x}日`) },
                });
            }
        }
        if (kinds.includes('week')) {
            WEEK.forEach(([k, r], i) => items.push({
                key: `week:${i}`, main: `${k}曜日`, sub: '', cue: '怎麼念？', answer: r, kana: r,
                wrongs: uniq(WEEK.map(w => w[1]).concat(['きようび', 'つきようび', 'ひようび', 'みずようび', 'つちようび', 'にちようひ']), [r]),
                rule: '日月火水木金土：にち、げつ、か、すい、もく、きん、ど',
                listen: { answer: `${k}曜日`, wrongs: WEEK.filter((_, j) => j !== i).map(w => `${w[0]}曜日`) },
            }));
        }
        if (kinds.includes('fulldate')) {
            for (let i = 0; i < 25; i++) {
                const m = pick([4, 7, 9, randInt(1, 12)]), d = pick([1, 4, 8, 14, 20, 24, randInt(1, 31)]);
                const w = randInt(0, 6);
                const ans = `${MONTH[m]}${DAY[d]}${WEEK[w][1]}`;
                const wrongs = [];
                (MONTH_WRONG[m] || [MONTH[m === 12 ? 1 : m + 1]]).forEach(x => wrongs.push(`${x}${DAY[d]}${WEEK[w][1]}`));
                (DAY_WRONG[d] || [DAY[d === 31 ? 1 : d + 1]]).forEach(x => wrongs.push(`${MONTH[m]}${x}${WEEK[w][1]}`));
                wrongs.push(`${MONTH[m]}${DAY[d]}${WEEK[(w + 1) % 7][1]}`);
                items.push({
                    key: `fulldate:${m}-${d}`, main: `${m}月${d}日（${WEEK[w][0]}）`, sub: '', cue: '怎麼念？', answer: ans, kana: ans,
                    wrongs: uniq(wrongs, [ans]),
                    rule: `${m}月 ${MONTH[m]}、${d}日 ${DAY[d]}、${WEEK[w][0]}曜日 ${WEEK[w][1]}`,
                    listen: { answer: `${m}月${d}日`, wrongs: uniq([`${m}月${d === 4 ? 8 : d === 8 ? 4 : d + 1}日`, `${m === 4 ? 7 : m === 7 ? 4 : m + 1}月${d}日`, `${m}月${d === 20 ? 2 : 20}日`, `${m === 9 ? 1 : 9}月${d}日`], [`${m}月${d}日`]) },
                });
            }
        }
        if (kinds.includes('time')) {
            const mins = [0, 5, 10, 15, 20, 30, 40, 45, 50, 1, 3, 4, 6, 8, 9, 7, 14, 36, 48];
            for (let i = 0; i < 30; i++) {
                const h = pick([4, 7, 9, randInt(1, 12)]);
                const m = pick(mins);
                const half = m === 30 && Math.random() < 0.5;
                const ans = HOUR[h] + (half ? 'はん' : minuteReading(m));
                const wrongs = [];
                (HOUR_WRONG[h] || [HOUR[h % 12 + 1]]).forEach(x => wrongs.push(x + (half ? 'はん' : minuteReading(m))));
                if (m) wrongs.push(HOUR[h] + minuteReading(m, true));
                if (m % 10 === 0 && m) wrongs.push(HOUR[h] + TENS[m / 10] + 'ふん');
                if (m % 10 === 4) wrongs.push(HOUR[h] + TENS[Math.floor(m / 10)] + 'よんふん');
                // 選項不足時（例如整點），補上相鄰時刻的念法
                const tail = half ? 'はん' : minuteReading(m);
                [h % 12 + 1, h === 1 ? 12 : h - 1, (h + 1) % 12 + 1].forEach(x => { if (uniq(wrongs, [ans]).length < 3) wrongs.push(HOUR[x] + tail); });
                const shown = `${h}:${String(m).padStart(2, '0')}`;
                items.push({
                    key: `time:${h}:${m}`, main: half ? `${h}時半` : shown, sub: '', cue: '怎麼念？', answer: ans, kana: ans,
                    wrongs: uniq(wrongs, [ans]),
                    rule: '4 時 よじ、7 時 しちじ、9 時 くじ；分：1、3、4、6、8、10 → ぷん（いっぷん、さんぷん、よんぷん、ろっぷん、はっぷん、じゅっぷん），其他 → ふん',
                    listen: { answer: shown, wrongs: uniq([`${h}:${String((m + 10) % 60).padStart(2, '0')}`, `${h === 4 ? 7 : h === 7 ? 4 : h % 12 + 1}:${String(m).padStart(2, '0')}`, `${h}:${String(m === 4 ? 8 : m === 8 ? 4 : (m + 1) % 60).padStart(2, '0')}`, `${h === 9 ? 1 : 9}:${String(m).padStart(2, '0')}`], [shown]) },
                });
            }
        }
        return items;
    }

    // =========================================================
    // 家族稱謂
    // =========================================================
    // [中文, 自己家 (寫法, 讀音), 對方家 (寫法, 讀音)]
    const FAMILY = [
        ['祖父', '祖父', 'そふ', 'おじいさん', 'おじいさん'],
        ['祖母', '祖母', 'そぼ', 'おばあさん', 'おばあさん'],
        ['父親', '父', 'ちち', 'お父さん', 'おとうさん'],
        ['母親', '母', 'はは', 'お母さん', 'おかあさん'],
        ['哥哥', '兄', 'あに', 'お兄さん', 'おにいさん'],
        ['姊姊', '姉', 'あね', 'お姉さん', 'おねえさん'],
        ['弟弟', '弟', 'おとうと', '弟さん', 'おとうとさん'],
        ['妹妹', '妹', 'いもうと', '妹さん', 'いもうとさん'],
        ['丈夫', '主人', 'しゅじん', 'ご主人', 'ごしゅじん'],
        ['妻子', '家内', 'かない', '奥さん', 'おくさん'],
        ['小孩', '子供', 'こども', 'お子さん', 'おこさん'],
        ['兒子', '息子', 'むすこ', '息子さん', 'むすこさん'],
        ['女兒', '娘', 'むすめ', '娘さん', 'むすめさん'],
        ['兄弟姊妹', '兄弟', 'きょうだい', 'ご兄弟', 'ごきょうだい'],
        ['雙親', '両親', 'りょうしん', 'ご両親', 'ごりょうしん'],
        ['家人', '家族', 'かぞく', 'ご家族', 'ごかぞく'],
        ['伯叔舅', 'おじ', 'おじ', 'おじさん', 'おじさん'],
        ['姑姨嬸', 'おば', 'おば', 'おばさん', 'おばさん'],
    ];

    function familyItems(sides) {
        const items = [];
        FAMILY.forEach((row, i) => {
            const [zh, myW, myR, yourW, yourR] = row;
            const neighbors = FAMILY.filter((_, j) => j !== i && Math.abs(j - i) <= 2);
            const show = (w, r) => w === r ? w : `${w}（${r}）`;
            if (sides.includes('mine')) items.push({
                key: `family:${i}:mine`, main: `我的${zh}`, sub: '跟別人提到自己家人', cue: '怎麼說？',
                answer: show(myW, myR), kana: myR,
                wrongs: uniq([show(yourW, yourR), ...neighbors.map(n => show(n[1], n[2]))], [show(myW, myR)]),
                rule: `自己家人用謙稱：${show(myW, myR)}；對方的${zh}是 ${show(yourW, yourR)}。（直接叫自己家人時也用「お父さん」這類說法）`,
            });
            if (sides.includes('yours')) items.push({
                key: `family:${i}:yours`, main: `對方的${zh}`, sub: '提到別人的家人', cue: '怎麼說？',
                answer: show(yourW, yourR), kana: yourR,
                wrongs: uniq([show(myW, myR), ...neighbors.map(n => show(n[3], n[4]))], [show(yourW, yourR)]),
                rule: `別人的家人用尊稱：${show(yourW, yourR)}；自己的${zh}是 ${show(myW, myR)}。`,
            });
        });
        return items;
    }

    return {
        ADJ_FORMS, adjItems, normalizeAdj, conjAdj,
        readNumber, numberItems, numberItem,
        COUNTERS, counterItems,
        dateItems, minuteReading,
        FAMILY, familyItems,
    };
})();

if (typeof module !== 'undefined') module.exports = DrillTopics;
