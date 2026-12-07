// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// SHARED SCRIPT: dialogs, searchable resident box, page numbers
// Used by the Certificates, Documents and Non-Residents pages.
// Everything lives inside window.BMS so it cannot clash with the
// variables used by each page's own script.
// ============================================================

(function () {
    'use strict';

    // ========================================================
    // DIALOGS
    // ========================================================

    var openStack = [];

    function focusable(modal) {
        return Array.prototype.slice.call(
            modal.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
            )
        ).filter(function (element) {
            return element.offsetParent !== null;
        });
    }

    function openModal(id) {
        var overlay = document.getElementById(id);
        if (!overlay) { return; }

        overlay.hidden = false;
        document.body.classList.add('bms-modal-open');
        openStack.push({ overlay: overlay, opener: document.activeElement });

        var first = overlay.querySelector('[data-autofocus]') || focusable(overlay.querySelector('.bms-modal'))[0];
        if (first) {
            window.setTimeout(function () { first.focus(); }, 30);
        }
    }

    function closeModal(overlay) {
        if (typeof overlay === 'string') { overlay = document.getElementById(overlay); }
        if (!overlay || overlay.hidden) { return; }

        overlay.hidden = true;
        overlay.dispatchEvent(new CustomEvent('bms-modal-close'));

        var index = -1;
        openStack.forEach(function (entry, i) { if (entry.overlay === overlay) { index = i; } });
        if (index > -1) {
            var opener = openStack[index].opener;
            openStack.splice(index, 1);
            if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
                opener.focus();
            }
        }
        if (!openStack.length) {
            document.body.classList.remove('bms-modal-open');
        }
    }

    document.addEventListener('click', function (event) {
        var closer = event.target.closest('[data-modal-close]');
        if (closer) {
            closeModal(closer.closest('.bms-modal-overlay'));
            return;
        }

        var opener = event.target.closest('[data-modal-open]');
        if (opener) {
            openModal(opener.getAttribute('data-modal-open'));
            return;
        }

        var dismiss = event.target.closest('.bms-alert-close');
        if (dismiss && dismiss.parentElement) {
            dismiss.parentElement.remove();
        }
    });

    // Clicking the dark area outside a dialog closes it (only if the press also started there).
    var pressStartedOnOverlay = null;
    document.addEventListener('mousedown', function (event) {
        pressStartedOnOverlay = event.target.classList && event.target.classList.contains('bms-modal-overlay') ? event.target : null;
    });
    document.addEventListener('mouseup', function (event) {
        if (pressStartedOnOverlay && event.target === pressStartedOnOverlay) {
            closeModal(pressStartedOnOverlay);
        }
        pressStartedOnOverlay = null;
    });

    document.addEventListener('keydown', function (event) {
        if (!openStack.length) { return; }
        var top = openStack[openStack.length - 1].overlay;

        if (event.key === 'Escape') {
            event.preventDefault();
            closeModal(top);
            return;
        }

        if (event.key === 'Tab') {
            var items = focusable(top.querySelector('.bms-modal'));
            if (!items.length) { return; }
            var firstItem = items[0];
            var lastItem = items[items.length - 1];
            if (event.shiftKey && document.activeElement === firstItem) {
                event.preventDefault();
                lastItem.focus();
            } else if (!event.shiftKey && document.activeElement === lastItem) {
                event.preventDefault();
                firstItem.focus();
            }
        }
    });


    // ========================================================
    // STOP DOUBLE SUBMITS
    // After a form is sent, its save button is switched off so a second click
    // cannot save the same record twice.
    // ========================================================

    document.addEventListener('submit', function (event) {
        var form = event.target;

        if (!form || !form.classList || !(form.classList.contains('bms-modal-form') || form.classList.contains('bms-inline-form'))) {
            return;
        }
        if (event.defaultPrevented) {
            return;
        }

        var button = form.querySelector('button[type="submit"]');
        if (!button) {
            return;
        }

        window.setTimeout(function () {
            button.setAttribute('data-original-text', button.textContent);
            button.disabled = true;
            button.textContent = button.getAttribute('data-busy-text') || 'Saving…';
        }, 0);
    });

    // Coming back with the browser's Back button: make the buttons usable again.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) {
            return;
        }
        document.querySelectorAll('button[type="submit"][data-original-text]').forEach(function (button) {
            button.disabled = false;
            button.textContent = button.getAttribute('data-original-text');
        });
    });


    // ========================================================
    // SEARCHABLE RESIDENT BOX
    // Markup: <div class="bms-picker" data-bms-picker data-source="idOfJsonScript">
    //   <input data-picker-input> <input type="hidden" data-picker-value name="...">
    //   <div data-picker-results hidden></div> <small data-picker-message hidden></small>
    // </div>
    // ========================================================

    function normalise(value) {
        return String(value || '').toLocaleLowerCase().trim();
    }

    function initPicker(root) {
        var input = root.querySelector('[data-picker-input]');
        var hidden = root.querySelector('[data-picker-value]');
        var results = root.querySelector('[data-picker-results]');
        var message = root.querySelector('[data-picker-message]');
        var form = root.closest('form');
        var sourceElement = document.getElementById(root.getAttribute('data-source'));

        if (!input || !hidden || !results || !form || !sourceElement) { return; }

        var options = [];
        try { options = JSON.parse(sourceElement.textContent || '[]'); } catch (error) { options = []; }

        var committedLabel = '';
        var activeIndex = -1;
        var visible = [];

        function labelFor(option) {
            return option.name + ' (' + option.code + ')';
        }

        function close() {
            results.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            activeIndex = -1;
        }

        function commit(option) {
            hidden.value = String(option.id);
            committedLabel = labelFor(option);
            input.value = committedLabel;
            if (message) { message.hidden = true; }
            close();
            root.dispatchEvent(new CustomEvent('bms-picker-change', { bubbles: true, detail: option }));
        }

        function render(term) {
            var needle = normalise(term);
            visible = options.filter(function (option) {
                return needle === '' || normalise(option.name + ' ' + option.code + ' ' + option.purok).indexOf(needle) !== -1;
            }).slice(0, 50);

            results.innerHTML = '';

            if (!visible.length) {
                var empty = document.createElement('div');
                empty.className = 'bms-picker-empty';
                empty.textContent = options.length ? 'No active resident matches that search.' : 'There are no active residents yet.';
                results.appendChild(empty);
            }

            visible.forEach(function (option, index) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'bms-picker-option';
                button.setAttribute('role', 'option');
                var name = document.createElement('strong');
                name.textContent = option.name;
                var meta = document.createElement('span');
                meta.textContent = option.code + (option.purok ? '  •  ' + option.purok : '');
                button.appendChild(name);
                button.appendChild(meta);
                button.addEventListener('mousedown', function (event) { event.preventDefault(); });
                button.addEventListener('click', function () { commit(option); input.focus(); });
                button.dataset.index = String(index);
                results.appendChild(button);
            });

            activeIndex = -1;
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }

        function highlight(index) {
            var buttons = results.querySelectorAll('.bms-picker-option');
            buttons.forEach(function (button) { button.classList.remove('active'); });
            if (index >= 0 && buttons[index]) {
                buttons[index].classList.add('active');
                buttons[index].scrollIntoView({ block: 'nearest' });
            }
            activeIndex = index;
        }

        input.addEventListener('focus', function () { render(hidden.value ? '' : input.value); });
        input.addEventListener('click', function () { if (results.hidden) { render(hidden.value ? '' : input.value); } });
        input.addEventListener('input', function () {
            hidden.value = '';
            committedLabel = '';
            if (message) { message.hidden = true; }
            render(input.value);
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (results.hidden) { render(input.value); }
                highlight(Math.min(activeIndex + 1, visible.length - 1));
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                highlight(Math.max(activeIndex - 1, 0));
            } else if (event.key === 'Enter' && !results.hidden) {
                event.preventDefault();
                var chosen = visible[activeIndex > -1 ? activeIndex : 0];
                if (chosen) { commit(chosen); }
            } else if (event.key === 'Escape' && !results.hidden) {
                event.stopPropagation();
                close();
            }
        });
        input.addEventListener('blur', function () {
            window.setTimeout(close, 120);
        });

        form.addEventListener('submit', function (event) {
            if (!hidden.value) {
                event.preventDefault();
                if (message) { message.hidden = false; }
                input.focus();
            }
        });

        // Public helpers used by the page scripts.
        root.bmsPicker = {
            clear: function () {
                hidden.value = '';
                input.value = '';
                committedLabel = '';
                if (message) { message.hidden = true; }
                close();
            },
            setValue: function (id) {
                var found = options.filter(function (option) { return String(option.id) === String(id); })[0];
                if (found) { commit(found); input.blur(); close(); } else { this.clear(); }
            }
        };

        // Show the old choice again when the page reloads after a validation error.
        if (hidden.value) {
            root.bmsPicker.setValue(hidden.value);
        }
    }

    function initPickers() {
        document.querySelectorAll('[data-bms-picker]').forEach(initPicker);
    }


    // ========================================================
    // PAGE NUMBERS (works together with each page's search / filters)
    //
    //   var pager = BMS.createPager({
    //       paginationElement, countElement, noResultsElement, noun: 'certificates', pageSize: 10
    //   });
    //   pager.update(arrayOfRowsThatMatchTheFilters);
    // ========================================================

    function createPager(config) {
        var pageSize = config.pageSize || 10;
        var current = 1;
        var matching = [];
        var allRows = config.rows;

        function pageButtons(total) {
            var pages = [];
            if (total <= 7) {
                for (var i = 1; i <= total; i++) { pages.push(i); }
                return pages;
            }
            pages.push(1);
            if (current > 3) { pages.push('…'); }
            for (var p = Math.max(2, current - 1); p <= Math.min(total - 1, current + 1); p++) { pages.push(p); }
            if (current < total - 2) { pages.push('…'); }
            pages.push(total);
            return pages;
        }

        function makeButton(label, onClick, options) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'pagination-button' + (options && options.active ? ' active-page' : '') + (options && options.disabled ? ' disabled' : '');
            button.textContent = label;
            if (options && options.aria) { button.setAttribute('aria-label', options.aria); }
            if (options && options.active) { button.setAttribute('aria-current', 'page'); }
            if (options && options.disabled) { button.disabled = true; }
            if (onClick) { button.addEventListener('click', onClick); }
            return button;
        }

        function render() {
            var total = Math.max(1, Math.ceil(matching.length / pageSize));
            if (current > total) { current = total; }

            var start = (current - 1) * pageSize;
            var end = start + pageSize;

            allRows.forEach(function (row) { row.style.display = 'none'; });
            matching.forEach(function (row, index) {
                if (index >= start && index < end) { row.style.display = ''; }
            });

            if (config.noResultsElement) {
                config.noResultsElement.style.display = matching.length === 0 ? 'block' : 'none';
            }

            if (config.countElement) {
                var noun = (matching.length === 1 && config.nounSingular) ? config.nounSingular : config.noun;
                if (matching.length > pageSize) {
                    config.countElement.textContent = 'Showing ' + (start + 1) + '–' + Math.min(end, matching.length) +
                        ' of ' + matching.length + ' ' + noun;
                } else {
                    config.countElement.textContent = 'Showing ' + matching.length + ' ' + noun;
                }
            }

            var holder = config.paginationElement;
            if (!holder) { return; }
            holder.innerHTML = '';
            holder.appendChild(makeButton('←', function () { current--; render(); }, { disabled: current <= 1, aria: 'Previous page' }));
            pageButtons(total).forEach(function (page) {
                if (page === '…') {
                    var gap = makeButton('…', null, { disabled: true });
                    holder.appendChild(gap);
                } else {
                    holder.appendChild(makeButton(String(page), function () { current = page; render(); }, { active: page === current, aria: 'Page ' + page }));
                }
            });
            holder.appendChild(makeButton('→', function () { current++; render(); }, { disabled: current >= total, aria: 'Next page' }));
        }

        return {
            update: function (rows, keepPage) {
                matching = rows;
                if (!keepPage) { current = 1; }
                render();
            }
        };
    }


    // ========================================================
    // START
    // ========================================================

    function start() {
        initPickers();
        document.querySelectorAll('.bms-modal-overlay[data-open-on-load]').forEach(function (overlay) {
            openModal(overlay.id);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    // The Dashboard quick actions open a page with ?new=1 so the "add" form
    // is already open when the page appears.
    function openFromQuery(buttonId) {
        if (!/[?&]new=1(&|$)/.test(window.location.search)) {
            return;
        }

        function run() {
            var button = document.getElementById(buttonId);

            if (!button || document.querySelector('.bms-modal-overlay:not([hidden])')) {
                return;
            }

            try {
                window.history.replaceState(null, '', window.location.pathname);
            } catch (error) {
                // The address bar simply keeps ?new=1.
            }

            button.click();
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', run);
        } else {
            run();
        }
    }

    window.BMS = {
        openModal: openModal,
        closeModal: closeModal,
        createPager: createPager,
        openFromQuery: openFromQuery,
        pickerFor: function (id) {
            var element = document.getElementById(id);
            return element ? element.bmsPicker : null;
        }
    };
})();
