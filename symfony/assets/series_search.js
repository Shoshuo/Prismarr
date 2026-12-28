// Quick Add and the Series page share one preference per user in this browser.
export function bindSeriesSearch(boxes) {
    const user = boxes[0]?.dataset.seriesSearchUser;
    if (!user) return;

    const key = 'prismarr_search_missing_' + user;
    let saved;
    try { saved = localStorage.getItem(key); } catch { /* Storage may be blocked. */ }

    for (const box of boxes) {
        if (saved === '1' || saved === '0') box.checked = saved === '1';
        box.addEventListener('change', () => {
            for (const other of boxes) other.checked = box.checked;
            try { localStorage.setItem(key, box.checked ? '1' : '0'); } catch { /* Keep the in-page choice. */ }
        });
    }
}
