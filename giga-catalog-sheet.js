(() => {
    const searchField = document.querySelector('.cinema-search-field');
    if (searchField) {
        const input = searchField.querySelector('input[type="search"]');
        const clear = searchField.querySelector('.cinema-search-clear');
        const syncClearButton = () => { clear.hidden = input.value.length === 0; };
        searchField.setAttribute('data-clear-ready', '');
        input.addEventListener('input', syncClearButton);
        window.addEventListener('pageshow', syncClearButton);
        clear.addEventListener('click', () => {
            input.value = '';
            input.focus();
            syncClearButton();
        });
        syncClearButton();
    }

    const grid = document.querySelector('.cinema-poster-grid');
    const searchTab = document.querySelector('[data-cinema-search-tab]');
    const currentUrl = new URL(location.href);
    const searchKey = 'giga-cinema-search';
    const query = currentUrl.searchParams.get('q');

    function rememberSearch() {
        if (!grid || !query) return;
        try {
            sessionStorage.setItem(searchKey, JSON.stringify({query, top: window.scrollY}));
        } catch {
            // The search and its links also work without browser storage.
        }
    }

    try {
        const saved = JSON.parse(sessionStorage.getItem(searchKey));
        if (saved && typeof saved.query === 'string') {
            const searchUrl = new URL(location.pathname, location.origin);
            searchUrl.searchParams.set('q', saved.query);
            if (grid && query === saved.query && currentUrl.searchParams.has('resume') && Number.isFinite(saved.top)) {
                requestAnimationFrame(() => window.scrollTo(0, saved.top));
            }
            if (searchTab && !searchTab.hasAttribute('aria-current')) {
                searchUrl.searchParams.set('resume', '1');
                searchTab.href = searchUrl;
            }
        }
    } catch {
        // The current navigation remains available.
    }
    if (grid) window.addEventListener('pagehide', rememberSearch);

    const sheet = document.querySelector('.cinema-sheet');
    if (!grid || !sheet || typeof sheet.showModal !== 'function') return;

    const body = sheet.querySelector('.cinema-sheet-body');
    const content = sheet.querySelector('.cinema-sheet-content');
    const title = sheet.querySelector('#cinema-sheet-title');
    const close = sheet.querySelector('.cinema-sheet-close');
    const handle = sheet.querySelector('.cinema-sheet-handle');
    let active = null;
    let pending = null;

    function message(text, role = 'status') {
        const node = document.createElement('p');
        node.className = role === 'alert' ? 'error' : 'secondary';
        node.setAttribute('role', role);
        node.textContent = text;
        return node;
    }

    function button(text, onClick, quiet = false) {
        const node = document.createElement('button');
        node.type = 'button';
        node.textContent = text;
        if (quiet) node.className = 'quiet';
        node.addEventListener('click', () => { if (!pending) onClick(); });
        return node;
    }

    function sameCinemaUrl(value) {
        const url = new URL(value, location.href);
        return url.origin === location.origin && url.pathname === location.pathname ? url : null;
    }

    function render(...nodes) {
        content.replaceChildren(...nodes);
        body.scrollTop = 0;
        close.focus({preventScroll: true});
    }

    function dismiss() {
        if (!active) return;
        const card = active.card;
        active = null;
        if (pending && !pending.mutation) {
            pending.controller.abort();
            pending = null;
        }
        sheet.close();
        card.focus({preventScroll: true});
    }

    function back() {
        if (pending?.mutation) return;
        if (history.state?.gigaCinemaSheet) history.back();
        else dismiss();
    }

    function showResults(result, card) {
        const badge = card.querySelector('.cinema-card-status');
        const queued = result.status === 'queued';
        badge.textContent = queued ? 'В очереди' : 'Уже в загрузках';
        badge.hidden = false;
        if (active?.card !== card || !sheet.open) return;
        const link = document.createElement('a');
        link.className = 'button';
        link.href = '?section=downloads';
        link.textContent = 'К загрузкам';
        render(message(queued ? 'В очереди. За ходом скачивания можно следить во вкладке «Загрузки».' :
            'Эта раздача уже есть во вкладке «Загрузки».'), link);
    }

    async function request(url, options = {}) {
        const selection = active;
        if (!url || !selection || pending) return;
        const mutation = options.method === 'POST';
        const task = {mutation, controller: new AbortController()};
        pending = task;
        content.setAttribute('aria-busy', 'true');
        close.disabled = mutation;
        const progress = mutation ? message('Отправляю запрос на Giga…') : null;
        if (progress) content.prepend(progress);
        try {
            const reply = await fetch(url, {
                ...options, credentials: 'same-origin', cache: 'no-store', signal: task.controller.signal,
                headers: {'X-Giga-Catalog-Sheet': '1'}
            });
            if (!reply.ok || !sameCinemaUrl(reply.url)) throw new Error();
            if (reply.headers.get('Content-Type')?.startsWith('application/json')) {
                const result = await reply.json();
                if (!['queued', 'already-added'].includes(result.status)) throw new Error();
                showResults(result, selection.card);
                return;
            }
            const documentCopy = new DOMParser().parseFromString(await reply.text(), 'text/html');
            if (selection !== active) return;
            const alert = documentCopy.querySelector('[role="alert"]');
            if (alert) {
                content.querySelector('[data-cinema-request-error]')?.remove();
                const error = message(alert.textContent, 'alert');
                error.dataset.cinemaRequestError = '';
                content.prepend(error);
                return;
            }
            if (documentCopy.querySelector('.family-login')) {
                const link = document.createElement('a');
                link.href = selection.url;
                link.textContent = 'Открыть страницу и проверить вход';
                render(message('Нужно подтвердить устройство.', 'alert'), link);
                return;
            }
            const episodes = documentCopy.querySelector('[data-cinema-episodes]');
            if (episodes) {
                const link = document.createElement('a');
                link.href = selection.releaseUrl;
                link.dataset.cinemaBack = '';
                link.textContent = 'К раздачам';
                const heading = document.createElement('h3');
                heading.textContent = 'Выберите эпизоды';
                render(link, heading, episodes);
                return;
            }
            const details = documentCopy.querySelectorAll('[data-cinema-detail]');
            if (!details.length) throw new Error();
            selection.releaseUrl = sameCinemaUrl(reply.url);
            render(...details);
        } catch {
            if (selection !== active) return;
            const link = document.createElement('a');
            link.href = mutation ? '?section=downloads' : url;
            link.textContent = mutation ? 'Проверить загрузки' : 'Открыть раздачи на странице';
            render(message(mutation ? 'Ответ от роутера не получен. Проверьте очередь перед повторной попыткой.' :
                'Не удалось открыть список раздач.', 'alert'), link);
        } finally {
            progress?.remove();
            if (pending === task) pending = null;
            if (!pending) {
                close.disabled = false;
                content.removeAttribute('aria-busy');
            }
        }
    }

    function confirmDownload(form, url, fields, count) {
        const previous = [...content.childNodes];
        const previousTop = body.scrollTop;
        const release = form.closest('.release');
        const heading = document.createElement('h3');
        heading.textContent = 'Подтвердите скачивание';
        const label = message(release?.querySelector('.release-name')?.textContent ||
            (count === null ? title.textContent : `Выбрано видеофайлов: ${count}`));
        const metadata = release?.querySelector('.secondary')?.textContent;
        const actions = document.createElement('div');
        actions.className = 'actions';
        actions.append(button('Скачать', () => request(url, {
            method: 'POST', body: new URLSearchParams(fields)
        })), button('Назад', () => {
            render(...previous);
            body.scrollTop = previousTop;
            (form.querySelector('button') || close).focus({preventScroll: true});
        }, true));
        render(heading, label, ...(metadata ? [message(metadata)] : []), actions);
    }

    grid.addEventListener('click', event => {
        const card = event.target.closest('.cinema-poster-card');
        if (!card || event.button !== 0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
        const url = sameCinemaUrl(card.href);
        if (!url || pending) return;
        event.preventDefault();
        rememberSearch();
        active = {card, url, releaseUrl: url};
        title.textContent = card.querySelector('.cinema-poster-title').textContent;
        try {
            history.pushState({gigaCinemaSheet: true}, '', location.href);
        } catch {
            // The close button can dismiss the panel without browser history.
        }
        sheet.showModal();
        render(message('Ищу раздачи…'));
        request(url);
    });

    sheet.addEventListener('click', event => {
        if (event.target === sheet) back();
        const link = event.target.closest('.catalog-release-sort a, [data-cinema-back], .catalog-releases a.button');
        if (!link || !active) return;
        const url = sameCinemaUrl(link.href);
        if (!url) return;
        event.preventDefault();
        request(url);
    });

    sheet.addEventListener('submit', event => {
        const form = event.target;
        const url = sameCinemaUrl(form.getAttribute('action') || location.href);
        if (!active || !url) return;
        event.preventDefault();
        if (pending) return;
        const fields = new FormData(form);
        const submitter = event.submitter;
        if (submitter?.name) fields.append(submitter.name, submitter.value);
        const action = fields.get('action');
        if (action === 'catalog-download' && fields.get('media_type') !== 'tv') {
            confirmDownload(form, url, fields, null);
            return;
        }
        if (action === 'download-files') {
            const count = fields.get('selection') === 'all' ? form.querySelectorAll('[name="files[]"]').length :
                fields.getAll('files[]').length;
            if (!count) {
                content.querySelector('[data-cinema-request-error]')?.remove();
                const error = message('Отметьте хотя бы один эпизод.', 'alert');
                error.dataset.cinemaRequestError = '';
                content.prepend(error);
                return;
            }
            confirmDownload(form, url, fields, count);
            return;
        }
        request(url, {method: 'POST', body: new URLSearchParams(fields)});
    });

    close.addEventListener('click', back);
    sheet.addEventListener('cancel', event => { event.preventDefault(); back(); });
    window.addEventListener('popstate', () => { if (!history.state?.gigaCinemaSheet) dismiss(); });

    if (handle) {
        let drag = null;
        function resetDrag() {
            drag = null;
            sheet.removeAttribute('data-dragging');
            sheet.style.removeProperty('--cinema-sheet-drag');
        }

        handle.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0 || drag || pending?.mutation) return;
            handle.setPointerCapture(event.pointerId);
            drag = {id: event.pointerId, x: event.clientX, y: event.clientY};
            sheet.setAttribute('data-dragging', '');
        });
        handle.addEventListener('pointermove', event => {
            if (event.pointerId !== drag?.id) return;
            const down = event.clientY - drag.y;
            const sideways = Math.abs(event.clientX - drag.x);
            sheet.style.setProperty('--cinema-sheet-drag', `${down > sideways ? down : 0}px`);
        });
        handle.addEventListener('pointerup', event => {
            if (event.pointerId !== drag?.id) return;
            const down = event.clientY - drag.y;
            const sideways = Math.abs(event.clientX - drag.x);
            resetDrag();
            if (down >= 72 && down > sideways) back();
        });
        handle.addEventListener('lostpointercapture', event => {
            if (event.pointerId === drag?.id) resetDrag();
        });
        handle.addEventListener('pointercancel', event => {
            if (event.pointerId === drag?.id) resetDrag();
        });
        sheet.addEventListener('close', resetDrag);
    }
})();
