/**
 * Show KRA justification fields only when the immediate head enters an altered
 * rating that differs from the employee's self-rating (|adjusted - self| >= 0.005).
 */
(function () {
    function isAlteredKraInput(input) {
        if (!input) return false;
        const raw = String(input.value || '').trim();
        if (raw === '') return false;
        const val = Number(raw);
        if (!Number.isFinite(val) || val < 1 || val > 4) return false;
        const selfRaw = input.dataset.submittedRating ?? input.dataset.selfRating ?? '';
        if (selfRaw === '') return true;
        const selfVal = Number(selfRaw);
        if (!Number.isFinite(selfVal)) return true;
        return Math.abs(val - selfVal) >= 0.005;
    }

    function resizeTextarea(textarea) {
        if (!textarea || textarea.hidden || textarea.disabled) return;
        textarea.style.height = '38px';
        if (textarea.scrollHeight > 40) {
            textarea.style.height = Math.min(textarea.scrollHeight, 110) + 'px';
            textarea.style.overflowY = textarea.scrollHeight > 110 ? 'auto' : 'hidden';
        } else {
            textarea.style.overflowY = 'hidden';
        }
    }

    function syncTable(table) {
        if (!table) return false;
        const rows = Array.from(table.querySelectorAll('tbody tr'));
        let anyAltered = false;

        rows.forEach((row) => {
            const input = row.querySelector('input[data-submitted-rating], input[data-self-rating]');
            const cell = row.querySelector('.kra-justification-cell');
            if (!input || !cell) return;
            const altered = isAlteredKraInput(input);
            if (altered) anyAltered = true;

            const textarea = cell.querySelector('textarea');
            const placeholder = cell.querySelector('.kra-justification-unchanged');
            if (textarea) {
                textarea.hidden = !altered;
                textarea.classList.toggle('d-none', !altered);
                textarea.disabled = !altered;
                if (altered) resizeTextarea(textarea);
            }
            if (placeholder) {
                placeholder.hidden = altered;
                placeholder.classList.toggle('d-none', altered);
            }
        });

        table.querySelectorAll('.kra-justification-col').forEach((el) => {
            el.hidden = !anyAltered;
            el.classList.toggle('d-none', !anyAltered);
        });

        return anyAltered;
    }

    function bindTable(table) {
        if (!table || table.dataset.kraJustifBound === '1') return;
        table.dataset.kraJustifBound = '1';
        const update = () => syncTable(table);
        table.querySelectorAll('input[data-submitted-rating], input[data-self-rating]').forEach((input) => {
            input.addEventListener('input', update);
            input.addEventListener('change', update);
            input.addEventListener('blur', update);
        });
        table.querySelectorAll('textarea.kra-justification-input').forEach((textarea) => {
            textarea.addEventListener('input', () => resizeTextarea(textarea));
        });
        syncTable(table);
    }

    function syncAll() {
        document.querySelectorAll('[data-kra-justification-table]').forEach((table) => {
            bindTable(table);
            syncTable(table);
        });
    }

    window.kraJustificationToggle = {
        isAlteredKraInput: isAlteredKraInput,
        syncTable: syncTable,
        bindTable: bindTable,
        syncAll: syncAll
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncAll, { once: true });
    } else {
        syncAll();
    }
})();
