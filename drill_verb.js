// drill_verb.js
// 動詞變化規則引擎：依「第幾類動詞」把動詞變成各種形，並產生容易混淆的錯誤選項
// 所有變化都用假名計算；有漢字時再把漢字接回去顯示

const VerbDrill = (() => {
    const I_TO_U = { 'い': 'う', 'き': 'く', 'ぎ': 'ぐ', 'し': 'す', 'ち': 'つ', 'に': 'ぬ', 'び': 'ぶ', 'み': 'む', 'り': 'る' };
    const U_TO_I = Object.fromEntries(Object.entries(I_TO_U).map(([i, u]) => [u, i]));
    const U_TO_A = { 'う': 'わ', 'く': 'か', 'ぐ': 'が', 'す': 'さ', 'つ': 'た', 'ぬ': 'な', 'ぶ': 'ば', 'む': 'ま', 'る': 'ら' };
    const U_TO_E = { 'う': 'え', 'く': 'け', 'ぐ': 'げ', 'す': 'せ', 'つ': 'て', 'ぬ': 'ね', 'ぶ': 'べ', 'む': 'め', 'る': 'れ' };
    const U_TO_O = { 'う': 'お', 'く': 'こ', 'ぐ': 'ご', 'す': 'そ', 'つ': 'と', 'ぬ': 'の', 'ぶ': 'ぼ', 'む': 'も', 'る': 'ろ' };

    const FORMS = {
        masu: { label: 'ます形', example: '書きます' },
        dict: { label: '辭書形', example: '書く' },
        te: { label: 'て形', example: '書いて' },
        ta: { label: 'た形', example: '書いた' },
        nai: { label: 'ない形', example: '書かない' },
        nakatta: { label: 'なかった形', example: '書かなかった' },
        potential: { label: '可能形', example: '書ける' },
        volitional: { label: '意向形', example: '書こう' },
    };

    const isKana = ch => /[぀-ゟ]/.test(ch);

    // 把課本上的寫法整理成：辭書形假名、類別、漢字部分
    // v = { word, reading, verb_group, dict_form }
    function normalize(v) {
        const group = parseInt(v.verb_group, 10);
        let reading = (v.reading || '').trim();
        if (![1, 2, 3].includes(group) || !reading) return null;
        let dictKana;
        if (reading.endsWith('ます')) {
            const stem = reading.slice(0, -2);
            if (!stem) return null;
            if (group === 1) {
                const last = stem.slice(-1);
                if (!I_TO_U[last]) return null;
                dictKana = stem.slice(0, -1) + I_TO_U[last];
            } else if (group === 2) {
                dictKana = stem + 'る';
            } else {
                if (stem.endsWith('し')) dictKana = stem.slice(0, -1) + 'する';
                else if (stem.endsWith('き')) dictKana = stem.slice(0, -1) + 'くる';
                else return null;
            }
        } else {
            dictKana = reading; // 課本直接寫辭書形
        }
        if (group === 3 && !(dictKana.endsWith('する') || dictKana.endsWith('くる'))) return null;
        if (group === 2 && !dictKana.endsWith('る')) return null;
        if (group === 1 && !U_TO_A[dictKana.slice(-1)]) return null;

        // 漢字顯示用：辭書形 (例如 書く) 拆成漢字部分與送假名，算出漢字的讀音
        let dictForm = (v.dict_form || '').trim();
        if (!dictForm) dictForm = (v.word || '').endsWith('ます') ? '' : (v.word || '').trim();
        let kanjiPart = '', kanjiReading = '';
        if (dictForm && !isKana(dictForm[0])) {
            let i = dictForm.length;
            while (i > 0 && isKana(dictForm[i - 1])) i--;
            const okuri = dictForm.slice(i);
            kanjiPart = dictForm.slice(0, i);
            if (dictKana.endsWith(okuri) && dictKana.length > okuri.length) {
                kanjiReading = dictKana.slice(0, dictKana.length - okuri.length);
            } else {
                kanjiPart = '';
            }
        }
        return { word: v.word, group, dictKana, kanjiPart, kanjiReading, id: v.id };
    }

    // 依類別把辭書形 (假名) 變成指定的形
    // 「ある」沒有可能形、意向形 (練習時跳過)
    function supports(v, form) {
        if (v.dictKana === 'ある' && (form === 'potential' || form === 'volitional')) return false;
        return true;
    }

    function conjugate(dictKana, group, form) {
        const last = dictKana.slice(-1);
        const base = dictKana.slice(0, -1);
        if (group === 3) {
            const isKuru = dictKana.endsWith('くる');
            const pre = dictKana.slice(0, -2);
            const table = isKuru
                ? { masu: 'きます', dict: 'くる', te: 'きて', ta: 'きた', nai: 'こない', nakatta: 'こなかった', potential: 'こられる', volitional: 'こよう' }
                : { masu: 'します', dict: 'する', te: 'して', ta: 'した', nai: 'しない', nakatta: 'しなかった', potential: 'できる', volitional: 'しよう' };
            return pre + table[form];
        }
        if (group === 2) {
            const table = { masu: 'ます', dict: 'る', te: 'て', ta: 'た', nai: 'ない', nakatta: 'なかった', potential: 'られる', volitional: 'よう' };
            return base + table[form];
        }
        // 第一類
        switch (form) {
            case 'masu': return base + U_TO_I[last] + 'ます';
            case 'dict': return dictKana;
            case 'te':
            case 'ta': {
                const t = form === 'te' ? 'て' : 'た';
                const d = form === 'te' ? 'で' : 'だ';
                if (dictKana === 'いく') return 'いっ' + t;
                if (['う', 'つ', 'る'].includes(last)) return base + 'っ' + t;
                if (['む', 'ぶ', 'ぬ'].includes(last)) return base + 'ん' + d;
                if (last === 'く') return base + 'い' + t;
                if (last === 'ぐ') return base + 'い' + d;
                if (last === 'す') return base + 'し' + t;
                return null;
            }
            case 'nai': return dictKana === 'ある' ? 'ない' : base + U_TO_A[last] + 'ない';
            case 'nakatta': return dictKana === 'ある' ? 'なかった' : base + U_TO_A[last] + 'なかった';
            case 'potential': return base + U_TO_E[last] + 'る';
            case 'volitional': return base + U_TO_O[last] + 'う';
        }
        return null;
    }

    // 假名答案接回漢字，例如 かいて → 書いて；接不回去 (例如 来る→こない) 就只顯示假名
    function withKanji(v, kana) {
        // 来る：漢字讀音會變 (き/く/こ)，固定把「来」放在くる那一段的第一個假名位置
        if (v.group === 3 && v.dictKana.endsWith('くる') && v.kanjiPart.endsWith('来')) {
            const pre = v.dictKana.slice(0, -2);
            const preKanji = v.kanjiPart.slice(0, -1);
            if (kana.startsWith(pre) && (preKanji === '' || v.kanjiReading.startsWith(pre))) {
                return (preKanji || pre) + '来' + kana.slice(pre.length + 1);
            }
        }
        if (v.kanjiPart && v.kanjiReading && kana.startsWith(v.kanjiReading)) {
            return v.kanjiPart + kana.slice(v.kanjiReading.length);
        }
        return kana;
    }

    // 容易混淆的錯誤選項：當成別的類別變化、用錯音便、て/た 混用等
    function distractors(v, form, answer) {
        const set = new Set();
        const add = k => { if (k && k !== answer) set.add(k); };
        for (const g of [1, 2, 3]) {
            if (g === v.group) continue;
            if (g === 3 && !(v.dictKana.endsWith('する') || v.dictKana.endsWith('くる'))) continue;
            if (g === 2 && !v.dictKana.endsWith('る')) continue;
            add(conjugate(v.dictKana, g, form));
        }
        const last = v.dictKana.slice(-1);
        const base = v.dictKana.slice(0, -1);
        if ((form === 'te' || form === 'ta') && v.group === 1) {
            const t = form === 'te' ? 'て' : 'た';
            const d = form === 'te' ? 'で' : 'だ';
            [base + 'っ' + t, base + 'ん' + d, base + 'い' + t, base + 'い' + d, base + 'し' + t, base + U_TO_I[last] + t].forEach(add);
        }
        if (form === 'te' || form === 'ta') {
            const other = form === 'te' ? 'ta' : 'te';
            add(conjugate(v.dictKana, v.group, other));
        }
        if (form === 'nai' || form === 'nakatta') {
            const suffix = form === 'nai' ? 'ない' : 'なかった';
            if (v.group === 1 && last === 'う') add(base + 'あ' + suffix);
            if (v.group === 1) add(base + U_TO_I[last] + suffix);
            add(conjugate(v.dictKana, v.group, form === 'nai' ? 'nakatta' : 'nai'));
        }
        if (form === 'potential' && v.group === 2) add(v.dictKana.slice(0, -1) + 'れる');
        if (form === 'potential' && v.group === 1) add(base + U_TO_A[last] + 'れる');
        if (form === 'volitional') add(v.dictKana.slice(0, -1) + (v.group === 1 ? U_TO_A[last] + 'う' : 'ろう'));
        // 還不夠就拿其他形補
        for (const f of Object.keys(FORMS)) {
            if (set.size >= 6) break;
            add(conjugate(v.dictKana, v.group, f));
        }
        return [...set];
    }

    const GROUP_RULE = {
        1: '第一類 (五段)：語尾在う段，變化時語尾在あ/い/う/え/お段之間換。て形音便：う・つ・る→って、む・ぶ・ぬ→んで、く→いて (行く→行って)、ぐ→いで、す→して',
        2: '第二類 (一段)：去掉「る」再接變化，例如 食べる→食べて、食べない',
        3: '第三類：する、くる (来る) 不規則，要整個背',
    };

    return { FORMS, normalize, conjugate, withKanji, distractors, supports, GROUP_RULE };
})();

if (typeof module !== 'undefined') module.exports = VerbDrill;
