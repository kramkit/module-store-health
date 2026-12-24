define([], function () {
    'use strict';

    return function (config, root) {
        const one = selector => root.querySelector(selector);
        const scan = one('.kkh-scan');

        if (scan) {
            scan.addEventListener('submit', function () {
                const button = scan.querySelector('button');
                button.disabled = true;
                button.textContent = button.dataset.wait;
            });
        }
        if (!one('.kkh-list')) {
            return;
        }
        const rows = Array.from(root.querySelectorAll('.kkh-row'));
        const buttons = Array.from(root.querySelectorAll('[data-status]'));
        const fields = ['scope', 'group', 'search', 'view'].map(name => one('[data-' + name + ']'));
        const [scope, group, search, view] = fields;
        const count = one('[data-count]');
        const toggle = one('[data-toggle]');
        const index = rows.map(row => [row.querySelector('summary').textContent,
            row.querySelector('.kkh-action p').textContent, row.querySelector('code').textContent
        ].join(' ').toLocaleLowerCase());
        const list = one('.kkh-list');
        const scans = JSON.parse(list.dataset.scans || '{}');
        const labels = JSON.parse(list.dataset.labels || '{}');
        let status = 'all';

        function revealHistory(row) {
            const holder = row.querySelector('[data-points]');
            if (!row.open || !holder) {
                return;
            }
            const points = JSON.parse(holder.dataset.points);
            delete holder.dataset.points;
            points.forEach(([id, state, value, unit]) => {
                if (!scans[id] || !labels[state]) {
                    return;
                }
                const link = document.createElement('a');
                const number = document.createElement('small');
                const caption = value === null ? labels[state] : Number(value.toFixed(2)) + ' ' + unit;
                number.textContent = '#' + id;
                link.className = 'kkh-' + state;
                link.href = scans[id][1];
                link.title = ['#' + id, scans[id][0] + ' UTC', labels[state], caption].join(' · ');
                link.setAttribute('aria-label', link.title);
                link.append(number, document.createTextNode(caption));
                holder.append(link);
            });
        }

        function enableCopy(row) {
            const copy = row.querySelector('.kkh-copy');
            if (!copy || !navigator.clipboard) {
                return;
            }
            copy.hidden = false;
            copy.addEventListener('click', async () => {
                const selectors = ['.kkh-eyebrow', '.kkh-badge', '.kkh-name b', '.kkh-name small',
                    '.kkh-evidence', '.kkh-action p', 'code'];
                const text = selectors.map((selector, i) => (i ? row : root).querySelector(selector).textContent.trim());
                try {
                    await navigator.clipboard.writeText(text.join('\n'));
                    copy.textContent = copy.dataset.copied;
                } catch {
                    copy.textContent = copy.dataset.error;
                }
                setTimeout(() => { copy.textContent = copy.dataset.copy; }, 2500);
            });
        }

        const tools = one('template[data-tools]');
        const sort = one('[data-sort]');
        const compact = one('[data-compact]');
        const picker = Array.from(root.querySelectorAll('[data-pick]'));
        const handoff = one('[data-handoff]');
        const print = one('[data-print]');
        const feedback = one('.kkh-feedback');
        const original = rows.slice();
        const pinsKey = 'kramkit.storeHealth.pins.v1';
        const id = row => row.querySelector('code').textContent.trim();
        const label = row => row.querySelector('.kkh-name b').textContent.trim();
        const pinned = new Set();
        let noticeTimer;
        let toggleFrame;
        let currentOrder = original;
        let lastSort;

        function notice(text) {
            if (!feedback || !text) {
                return;
            }
            feedback.textContent = text;
            feedback.hidden = false;
            clearTimeout(noticeTimer);
            noticeTimer = setTimeout(() => { feedback.hidden = true; }, 5000);
        }

        function markPin(row) {
            const selected = pinned.has(id(row));
            row.classList.toggle('is-pinned', selected);
            const star = row.querySelector('.kkh-star');
            if (star) {
                star.textContent = selected ? star.dataset.unpin : star.dataset.pin;
                star.setAttribute('aria-pressed', String(selected));
            }
        }

        function actions(row) {
            if (!row.open || !tools || row.querySelector('.kkh-rowtools')) {
                return;
            }
            const bar = document.createElement('div');
            bar.className = 'kkh-rowtools';
            bar.append(tools.content.cloneNode(true));
            const mute = bar.querySelector('.kkh-mute');
            const review = bar.querySelector('.kkh-review');
            if (review && !row.dataset.incident) {
                review.remove();
            } else if (review) {
                const button = review.querySelector('button');
                const reviewed = row.dataset.review === 'reviewed';
                review.elements.incident.value = row.dataset.incident;
                button.value = reviewed ? '0' : '1';
                button.textContent = reviewed ? button.dataset.no : button.dataset.yes;
            }
            if (mute) {
                mute.elements.signal.value = id(row);
                if (row.dataset.muted === '1') {
                    const hours = document.createElement('input');
                    hours.type = 'hidden';
                    hours.name = 'hours';
                    hours.value = '0';
                    mute.elements.hours.replaceWith(hours);
                    const button = mute.querySelector('button');
                    button.textContent = button.dataset.resume;
                }
            }
            row.querySelector('.kkh-action').append(bar);
            enableCopy(row);
            markPin(row);
            bar.querySelector('.kkh-star').addEventListener('click', () => {
                const key = id(row);
                if (!pinned.delete(key)) {
                    pinned.add(key);
                }
                try {
                    localStorage.setItem(pinsKey, JSON.stringify(Array.from(pinned)));
                } catch {
                    notice(list.dataset.memory);
                }
                markPin(row);
                lastSort = null;
                update();
                if (row.hidden) {
                    view.focus();
                }
            });
        }

        function labelToggle() {
            const closed = rows.some(row => !row.hidden && !row.open);
            toggle.textContent = closed ? toggle.dataset.open : toggle.dataset.close;
        }

        function orderRows() {
            if (!sort || lastSort === sort.value) {
                return;
            }
            const order = sort.value;
            currentOrder = original.slice();
            if (order === 'name') {
                const collator = new Intl.Collator(undefined, {numeric: true, sensitivity: 'base'});
                currentOrder.sort((a, b) => collator.compare(label(a), label(b)));
            } else if (order === 'streak') {
                currentOrder.sort((a, b) => Number(b.dataset.streak) - Number(a.dataset.streak));
            } else if (order === 'pinned') {
                currentOrder.sort((a, b) => Number(b.classList.contains('is-pinned')) - Number(a.classList.contains('is-pinned')));
            }
            if (lastSort !== undefined || order !== 'priority') {
                const fragment = document.createDocumentFragment();
                currentOrder.forEach(row => fragment.append(row));
                list.insertBefore(fragment, one('[data-empty]'));
            }
            lastSort = order;
        }

        function update() {
            orderRows();
            let shown = 0;
            const totals = {all: 0, critical: 0, warning: 0, unknown: 0, pass: 0};
            const terms = search.value.toLocaleLowerCase().trim().split(/\s+/);
            buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.status === status)));
            picker.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.pick === scope.value)));
            rows.forEach(function (row, i) {
                const data = row.dataset;
                const exclude = (scope.value !== '' && scope.value !== data.store) ||
                    (group.value !== '' && group.value !== data.area) ||
                    (view.value === 'pinned' && !row.classList.contains('is-pinned')) ||
                    (['waiting', 'reviewed'].includes(view.value) && data.review !== view.value) ||
                    (view.value === 'issues' && !['critical', 'warning'].includes(data.state)) ||
                    (view.value === 'changed' && data.changed !== '1') ||
                    (['worse', 'recovered'].includes(view.value) && view.value !== data.change) ||
                    (view.value === 'slower' && data.slower !== '1') ||
                    (view.value === 'recurring' && Number(data.streak || 0) < 3) ||
                    (view.value === 'muted' && data.muted !== '1') || !terms.every(term => index[i].includes(term));
                if (!exclude) {
                    totals[data.state]++;
                    totals.all++;
                }
                const hide = exclude || (status !== 'all' && status !== data.state);
                if (hide !== row.hidden) {
                    row.hidden = hide;
                }
                if (!hide) {
                    shown++;
                }
            });
            buttons.forEach(button => {
                button.querySelector('strong').textContent = String(totals[button.dataset.status]);
            });
            count.textContent = count.dataset.format.replace('%1', String(shown));
            one('[data-empty]').hidden = shown > 0;
            toggle.hidden = !shown;
            if (handoff) {
                handoff.hidden = !shown || !navigator.clipboard;
            }
            if (print) {
                print.disabled = !shown;
            }
            labelToggle();
        }

        function reset() {
            fields.forEach(field => { field.value = ''; });
            status = 'all';
            if (sort) {
                sort.value = 'priority';
            }
        }

        function openRow(row) {
            if (!row) {
                return;
            }
            reset();
            update();
            row.open = true;
            actions(row);
            revealHistory(row);
            row.querySelector('summary').focus({preventScroll: true});
            row.scrollIntoView({block: 'center'});
        }

        if (tools) {
            try {
                const saved = JSON.parse(localStorage.getItem(pinsKey) || '[]');
                if (Array.isArray(saved)) {
                    saved.filter(key => typeof key === 'string' && /^\d+:[a-z][a-z0-9_]{0,62}$/.test(key))
                        .forEach(key => pinned.add(key));
                }
            } catch {
                // Storage may be disabled in the Admin browser.
            }
        }
        fields.forEach(field => field.addEventListener(field === search ? 'input' : 'change', update));
        buttons.forEach(button => button.addEventListener('click', () => {
            status = button.dataset.status;
            update();
        }));
        picker.forEach(button => button.addEventListener('click', () => {
            const value = scope.value === button.dataset.pick ? '' : button.dataset.pick;
            reset();
            scope.value = value;
            update();
        }));
        one('[data-reset]').addEventListener('click', () => {
            reset();
            update();
        });
        toggle.addEventListener('click', () => {
            const expand = rows.some(row => !row.hidden && !row.open);
            rows.forEach(row => {
                if (!row.hidden) {
                    row.open = expand;
                }
            });
        });
        root.querySelectorAll('[data-focus]').forEach(button => button.addEventListener('click', () => {
            reset();
            view.value = button.dataset.focus;
            update();
            view.focus();
        }));
        root.querySelectorAll('[data-jump]').forEach(button => button.addEventListener('click', () => {
            openRow(rows.find(row => id(row) === button.dataset.jump));
        }));
        if (sort) {
            sort.addEventListener('change', update);
        }
        if (compact) {
            compact.addEventListener('click', () => {
                compact.setAttribute('aria-pressed', String(root.classList.toggle('is-compact')));
            });
        }
        if (handoff) {
            handoff.addEventListener('click', async () => {
                const lines = currentOrder.filter(row => !row.hidden).map(row =>
                    ['.kkh-badge', '.kkh-name b', '.kkh-name small', '.kkh-evidence', '.kkh-action p', 'code']
                        .map(selector => row.querySelector(selector).textContent.trim()).join(' · ')
                );
                try {
                    await navigator.clipboard.writeText([one('.kkh-eyebrow').textContent.trim(), ...lines].join('\n\n'));
                    notice(list.dataset.success);
                } catch {
                    notice(list.dataset.failure);
                }
            });
        }
        if (print) {
            print.addEventListener('click', () => {
                const closed = rows.filter(row => !row.hidden && !row.open);
                closed.forEach(row => { row.open = true; });
                window.addEventListener('afterprint', () => {
                    closed.forEach(row => { row.open = false; });
                }, {once: true});
                window.print();
            });
        }
        list.addEventListener('keydown', event => {
            if (!event.target.matches('summary') || !['ArrowDown', 'ArrowUp'].includes(event.key)) {
                return;
            }
            const visible = currentOrder.filter(row => !row.hidden);
            const position = visible.indexOf(event.target.closest('details'));
            const next = visible[position + (event.key === 'ArrowDown' ? 1 : -1)];
            if (next) {
                event.preventDefault();
                next.querySelector('summary').focus();
            }
        });
        root.addEventListener('keydown', event => {
            if (event.key === '/' && !event.altKey && !event.metaKey && !event.ctrlKey &&
                !event.target.matches('input,select,textarea,[contenteditable=true]')) {
                event.preventDefault();
                search.focus();
            }
            if (event.key === 'Escape' && event.target === search) {
                search.value = '';
                update();
            }
        });
        rows.forEach(row => {
            if (pinned.size) {
                markPin(row);
            }
            actions(row);
            revealHistory(row);
        });
        list.addEventListener('toggle', event => {
            if (!event.target.classList.contains('kkh-row')) {
                return;
            }
            actions(event.target);
            revealHistory(event.target);
            if (!toggleFrame) {
                toggleFrame = requestAnimationFrame(() => {
                    toggleFrame = null;
                    labelToggle();
                });
            }
        }, true);
        update();
        if (location.hash.startsWith('#signal-')) {
            const target = document.getElementById(location.hash.slice(1).replace(/%3A/ig, ':'));
            if (target && rows.includes(target)) {
                openRow(target);
            }
        }
    };
});
