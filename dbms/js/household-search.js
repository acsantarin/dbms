(function () {
    'use strict';

    const selectors = document.querySelectorAll('[data-household-search]');

    selectors.forEach((root) => {
        const input = root.querySelector('[data-household-input]');
        const hiddenValue = root.querySelector('[data-household-value]');
        const results = root.querySelector('[data-household-results]');
        const options = Array.from(root.querySelectorAll('[data-household-option]'));
        const emptyMessage = root.querySelector('[data-household-empty]');
        const validationMessage = root.querySelector('[data-household-message]');
        const form = root.closest('form');

        if (!input || !hiddenValue || !results || !form) return;

        let committedId = hiddenValue.value;
        let committedLabel = input.value || 'Not assigned';
        let selectionConfirmed = true;
        let suppressNextFocus = false;

        const normalise = (value) => String(value || '').toLocaleLowerCase().trim();

        function closeResults() {
            results.hidden = true;
            input.setAttribute('aria-expanded', 'false');
        }

        function showResults(query) {
            const term = normalise(query);
            let visibleCount = 0;
            options.forEach((option) => {
                const haystack = normalise((option.dataset.search || '') + ' ' + (option.dataset.label || ''));
                const matches = term === '' || haystack.includes(term);
                option.hidden = !matches;
                if (matches) visibleCount++;
            });
            if (emptyMessage) emptyMessage.hidden = visibleCount > 0;
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        function commitOption(option) {
            committedId = option.dataset.householdId || '';
            committedLabel = option.dataset.label || 'Not assigned';
            hiddenValue.value = committedId;
            input.value = committedLabel;
            selectionConfirmed = true;
            if (validationMessage) validationMessage.hidden = true;
            options.forEach((item) => item.setAttribute('aria-selected', item === option ? 'true' : 'false'));
            closeResults();
        }

        function restoreCommittedSelection() {
            hiddenValue.value = committedId;
            input.value = committedLabel;
            selectionConfirmed = true;
            if (validationMessage) validationMessage.hidden = true;
            closeResults();
        }

        input.addEventListener('focus', () => {
            if (suppressNextFocus) {
                suppressNextFocus = false;
                return;
            }
            // The input doubles as the search field; selecting its contents makes
            // typing immediately replace the currently displayed household label.
            if (selectionConfirmed && input.value !== '') input.select();
            showResults(selectionConfirmed ? '' : input.value);
        });

        input.addEventListener('click', () => {
            if (results.hidden) showResults(selectionConfirmed ? '' : input.value);
        });

        input.addEventListener('input', () => {
            hiddenValue.value = '';
            selectionConfirmed = false;
            if (validationMessage) validationMessage.hidden = true;
            showResults(input.value);
        });

        input.addEventListener('keydown', (event) => {
            const visibleOptions = options.filter((option) => !option.hidden);
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (results.hidden) showResults(selectionConfirmed ? '' : input.value);
                const first = visibleOptions[0];
                if (first) first.focus();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                restoreCommittedSelection();
                input.blur();
            } else if (event.key === 'Enter' && !results.hidden) {
                event.preventDefault();
                if (visibleOptions[0]) commitOption(visibleOptions[0]);
            }
        });

        options.forEach((option, index) => {
            option.addEventListener('click', () => {
                commitOption(option);
                suppressNextFocus = true;
                input.focus({ preventScroll: true });
                input.setSelectionRange(input.value.length, input.value.length);
            });
            option.addEventListener('keydown', (event) => {
                const visibleOptions = options.filter((item) => !item.hidden);
                const currentIndex = visibleOptions.indexOf(option);
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    visibleOptions[Math.min(currentIndex + 1, visibleOptions.length - 1)]?.focus();
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    if (currentIndex <= 0) input.focus();
                    else visibleOptions[currentIndex - 1]?.focus();
                } else if (event.key === 'Escape') {
                    event.preventDefault();
                    restoreCommittedSelection();
                    input.focus();
                }
            });
        });

        document.addEventListener('click', (event) => {
            if (!root.contains(event.target)) {
                closeResults();
            }
        });

        form.addEventListener('submit', (event) => {
            // Do not treat arbitrary search text as a household selection.
            if (!selectionConfirmed || input.value !== committedLabel) {
                event.preventDefault();
                if (validationMessage) validationMessage.hidden = false;
                input.focus();
                showResults(input.value);
            }
        });
    });
})();
