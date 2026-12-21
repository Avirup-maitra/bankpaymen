const pairSearch = document.getElementById('brs-pair-search');
if (pairSearch) {
    const allPairs = document.getElementById('brs-sug-select-all');
    const pairCount = document.getElementById('brs-pair-count');
    const pairForm = document.getElementById('brs-suggested-batch-form');
    const normalise = value => value.toLowerCase().replace(/[,₹]/g, '').replace(/\s+/g, ' ').trim();
    const pairs = Array.from(document.querySelectorAll('#brs-suggested-pairs-table tbody tr'), row => ({
        row, box: row.querySelector('.brs-sug-cb'),
        text: normalise(row.textContent + ' ' + (row.querySelector('[data-pair]')?.dataset.pair || ''))
    }));
    const onlyChosen = document.getElementById('brs-chosen-only');
    const clearPairs = document.getElementById('brs-clear-pairs');
    const draftKey = pairForm?.dataset.draftKey;
    let restored = false;
    if (draftKey && !pairs.some(p => p.box?.checked)) {
        try {
            const ids = new Set(JSON.parse(sessionStorage.getItem(draftKey) || '[]'));
            pairs.forEach(p => {
                if (p.box && ids.has(p.box.value)) {
                    p.box.checked = true;
                    restored = true;
                }
            });
        } catch (e) { /* Storage may be disabled on shared devices. */ }
    }
    const visible = () => pairs.filter(p => !p.row.hidden);
    const updateCount = () => {
        const shown = visible();
        const chosen = pairs.filter(p => p.box?.checked);
        const hidden = chosen.filter(p => p.row.hidden).length;
        const onScreen = chosen.length - hidden;
        pairCount.textContent = shown.length + ' of ' + pairs.length + ' shown';
        if (!allPairs) return;
        pairCount.textContent += ' · ' + chosen.length + ' selected' + (hidden ? ' (' + hidden + ' outside search)' : '');
        if (restored && chosen.length) pairCount.textContent += ' · Restored in this tab, still unsaved';
        clearPairs.disabled = !chosen.length;
        onlyChosen.disabled = !chosen.length && onlyChosen.getAttribute('aria-pressed') !== 'true';
        if (draftKey) {
            try {
                if (chosen.length) sessionStorage.setItem(draftKey, JSON.stringify(chosen.map(p => p.box.value)));
                else sessionStorage.removeItem(draftKey);
            } catch (e) { /* Keep selection usable without browser storage. */ }
        }
        allPairs.checked = shown.length > 0 && onScreen === shown.length;
        allPairs.indeterminate = onScreen > 0 && onScreen < shown.length;
        allPairs.disabled = !shown.length;
        if (chosen.length > 200) pairCount.textContent += ' · Save up to 200 at a time';
        pairForm.querySelectorAll('button[type="submit"]').forEach(btn => {
            btn.disabled = !chosen.length || chosen.length > 200;
        });
    };
    const priorOnly = document.getElementById('brs-prior-only');
    const filterPairs = () => {
        const terms = normalise(pairSearch.value).split(' ');
        const selectedView = onlyChosen?.getAttribute('aria-pressed') === 'true';
        pairs.forEach(p => {
            p.row.hidden = selectedView ? !p.box?.checked :
                (priorOnly?.checked && p.row.dataset.prior !== '1') || !terms.every(t => p.text.includes(t));
        });
        updateCount();
    };
    const selectedMode = enabled => {
        onlyChosen.setAttribute('aria-pressed', String(enabled));
        onlyChosen.textContent = enabled ? 'Back to suggestions' : 'Show selected';
        pairSearch.disabled = enabled;
        if (priorOnly) priorOnly.disabled = enabled;
        filterPairs();
    };
    onlyChosen?.addEventListener('click', () => selectedMode(onlyChosen.getAttribute('aria-pressed') !== 'true'));
    clearPairs?.addEventListener('click', () => {
        pairs.forEach(p => { if (p.box) p.box.checked = false; });
        restored = false;
        selectedMode(false);
    });
    pairSearch.addEventListener('input', filterPairs);
    priorOnly?.addEventListener('change', filterPairs);
    allPairs?.addEventListener('change', () => {
        visible().forEach(p => { if (p.box) p.box.checked = allPairs.checked; });
        restored = false;
        filterPairs();
    });
    pairs.forEach(p => p.box?.addEventListener('change', () => {
        restored = false;
        filterPairs();
    }));
    pairForm?.addEventListener('submit', event => {
        const hidden = pairs.filter(p => p.row.hidden && p.box?.checked).length;
        if (hidden && !window.confirm('Include ' + hidden + ' selected pairs outside the current search?')) {
            event.preventDefault();
        }
    });
    filterPairs();
    if (restored) document.getElementById('brs-suggested-pairs-card').open = true;
}

// Separate report actions include saved work only. Give the preparer a chance to save first.
const warnUnsaved = event => {
    const batch = document.querySelectorAll('.brs-sug-cb:checked').length;
    const manual = matchForm && (Object.keys(state.erp || {}).length || Object.keys(state.bank || {}).length);
    const note = document.querySelector('#brs-check-pair input[name="manual_note"]')?.value.trim();
    if ((batch || manual || note) && !window.confirm('You have unsaved selections. Continue with only the saved work in this report?')) {
        event.preventDefault();
    }
};
document.querySelectorAll('#review-pack form').forEach(form => form.addEventListener('submit', warnUnsaved));
document.querySelectorAll('#review-pack a[target="_blank"]').forEach(link => link.addEventListener('click', warnUnsaved));
