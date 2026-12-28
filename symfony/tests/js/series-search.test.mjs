import assert from 'node:assert/strict';
import test from 'node:test';
import { bindSeriesSearch } from '../../assets/series_search.js';

function box(user = '1') {
    return Object.assign(new EventTarget(), { checked: false, dataset: { seriesSearchUser: user } });
}

function toggle(input) {
    input.checked = !input.checked;
    input.dispatchEvent(new Event('change'));
}

test('Quick Add and Series share both choices across visits, but not accounts', () => {
    const values = new Map();
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: {
        getItem: key => values.get(key),
        setItem: (key, value) => values.set(key, value),
    } });
    const quick = box(), series = box();
    bindSeriesSearch([quick, series]);
    assert.equal(quick.checked, false);
    toggle(series);
    assert.equal(quick.checked, true);

    const next = box(), otherUser = box('2');
    bindSeriesSearch([next]);
    bindSeriesSearch([otherUser]);
    assert.equal(next.checked, true);
    assert.equal(otherUser.checked, false);
    toggle(next);
    bindSeriesSearch([series]);
    assert.equal(series.checked, false);
});

test('blocked storage still allows both dialogs to stay in sync', () => {
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, get() { throw new Error('blocked'); } });
    const quick = box(), series = box();
    bindSeriesSearch([quick, series]);
    toggle(quick);
    assert.equal(series.checked, true);
});
