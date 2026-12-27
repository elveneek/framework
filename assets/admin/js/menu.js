(() => {
    const sidebar = document.querySelector('.left_part');
    if (!sidebar) return;

    const buttons = sidebar.querySelectorAll('button[aria-controls]');
    const shade = document.querySelector('.menu-shade');
    const narrow = matchMedia('(max-width: 999px)');
    const scroller = sidebar.querySelector('.menu-scroll');
    const search = sidebar.querySelector('input[type="search"]');
    const fold = document.getElementById('menu-fold');
    const folders = Array.from(scroller.querySelectorAll('details'));
    const links = Array.from(scroller.querySelectorAll('a'));
    const empty = document.getElementById('menu-empty');
    const storageKey = 'elveneek.admin.content';
    const openPaths = () => folders.filter(node => node.open).map(node => node.dataset.folder);
    let beforeSearch = null;
    let saveTimer;
    let restored = false;

    function save() {
        if (beforeSearch || !scroller.clientHeight) return;
        try {
            localStorage.setItem(storageKey, JSON.stringify({open: openPaths(), top: scroller.scrollTop}));
        } catch { /* Storage may be disabled. */ }
    }

    function restore() {
        if (restored || !scroller.clientHeight) return;
        restored = true;
        let state;
        try { state = JSON.parse(localStorage.getItem(storageKey)); } catch {}
        const open = new Set(Array.isArray(state?.open) ? state.open : []);
        for (const folder of folders) {
            folder.open = open.has(folder.dataset.folder) || !!folder.querySelector('[aria-current]');
        }
        scroller.scrollTop = Number(state?.top) || 0;
        scroller.querySelector('[aria-current]')?.scrollIntoView({block: 'nearest'});
    }

    function updateFold() {
        const expand = folders.some(folder => !folder.open);
        fold.title = expand ? 'Развернуть все папки' : 'Свернуть все папки';
        fold.setAttribute('aria-label', fold.title);
        fold.querySelector('path').setAttribute('d', expand
            ? 'm6 7 4-4 4 4m-8 6 4 4 4-4'
            : 'm6 3 4 4 4-4m-8 14 4-4 4 4');
    }

    fold.hidden = folders.length === 0;
    fold.addEventListener('click', () => {
        const expand = folders.some(folder => !folder.open);
        for (const folder of folders) folder.open = expand;
    });
    function scheduleSave() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 120);
    }
    scroller.addEventListener('toggle', () => {
        updateFold();
        scheduleSave();
    }, true);
    scroller.addEventListener('scroll', scheduleSave);
    window.addEventListener('pagehide', save);

    // Include ancestor names so "Каталог отзывы" finds items in a nested folder.
    const entries = links.map(link => ({
        link,
        text: [...JSON.parse(link.closest('details')?.dataset.folder || '[]'), link.textContent].join(' ').toLowerCase(),
    }));
    function applySearch() {
        const query = search.value.trim().toLowerCase();
        fold.disabled = !!query;
        if (!query) {
            if (!beforeSearch) return;
            for (const node of scroller.querySelectorAll('li')) node.hidden = false;
            for (const folder of folders) folder.open = beforeSearch.open.has(folder.dataset.folder);
            scroller.scrollTop = beforeSearch.top;
            beforeSearch = null;
            empty.hidden = links.length > 0;
            return;
        }
        beforeSearch ??= {open: new Set(openPaths()), top: scroller.scrollTop};
        const words = query.split(/\s+/);
        for (const node of scroller.querySelectorAll('li')) node.hidden = true;
        let found = false;
        for (const {link, text} of entries) {
            if (!words.every(word => text.includes(word))) continue;
            found = true;
            link.parentElement.hidden = false;
            for (let folder = link.closest('details'); folder; folder = folder.parentElement.closest('details')) {
                folder.open = true;
                folder.parentElement.hidden = false;
            }
        }
        empty.hidden = found;
        scroller.scrollTop = 0;
    }
    search.addEventListener('input', applySearch);

    function drawer(open) {
        const visible = narrow.matches && open;
        sidebar.classList.toggle('is-open', visible);
        shade.hidden = !visible;
        document.querySelector('.content_part').inert = visible;
        if (!narrow.matches) restore();
    }
    function select(button) {
        const opening = !sidebar.classList.contains('is-open') || button.getAttribute('aria-pressed') !== 'true';
        if (!opening) save();
        for (const item of buttons) {
            item.setAttribute('aria-pressed', String(item === button));
            document.getElementById(item.getAttribute('aria-controls')).hidden = item !== button;
        }
        if (narrow.matches) drawer(opening);
        if (button === buttons[0]) restore();
    }
    function close() {
        save();
        drawer(false);
        sidebar.querySelector('[aria-pressed="true"]').focus();
    }
    for (const button of buttons) button.addEventListener('click', () => select(button));
    sidebar.querySelector('.menu-close').addEventListener('click', close);
    shade.addEventListener('click', close);
    narrow.addEventListener('change', () => drawer(false));
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.code === 'KeyK') {
            event.preventDefault();
            if (!scroller.clientHeight) select(buttons[0]);
            search.focus();
            search.select();
        } else if (event.key === 'Escape' && search.value && document.activeElement === search) {
            event.preventDefault();
            search.value = '';
            applySearch();
        } else if (event.key === 'Escape' && !shade.hidden) {
            close();
        }
    });

    if (!narrow.matches) restore();
    updateFold();
})();
