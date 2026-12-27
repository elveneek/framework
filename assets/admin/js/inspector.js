(() => {
    'use strict';
    const root = document.querySelector('[data-inspector]');
    if (!root) return;
    const find = selector => root.querySelector(selector);
    const status = find('.ins-status');
    const pause = find('[data-pause]');
    const probe = find('[data-probe]');
    const search = find('input[type=search]');
    const follow = find('input[type=checkbox]');
    const request = find('[data-request]');
    const events = find('[data-events]');
    const screen = find('.ins-screen');
    const tabs = root.querySelectorAll('[data-type]');
    const limit = 500;
    const rows = [], pending = [];
    let paused = false, lost = 0, filter = 'all', selected = '';
    let socket, connecting, retry, running = true, delay = 1000;

    // Everything from the application (including PHP and database errors) is untrusted text.
    function node(tag, text, cls) {
        const el = document.createElement(tag);
        if (text !== undefined) el.textContent = text;
        if (cls) el.className = cls;
        return el;
    }
    function tree(value, prefix = '', open = true) {
        if (!value || typeof value !== 'object') return node('div', prefix + JSON.stringify(value), 'ins-tree');
        const branch = node('details', undefined, 'ins-tree');
        branch.append(node('summary', prefix + value.type));
        for (const [key, item] of Object.entries(value.items)) {
            branch.append(tree(item, key + ' = ', false));
        }
        branch.open = open;
        return branch;
    }
    function card(event) {
        const el = node('article', undefined, 'ins-event');
        el.dataset.kind = event.type;
        const meta = node('div', undefined, 'ins-meta');
        const date = new Date(event.time);
        meta.append(node('time', date.toTimeString().slice(0, 8) + '.' + String(date.getMilliseconds()).padStart(3, '0')),
            node('b', event.type.toUpperCase()), node('span', event.request ? event.method + ' ' + event.path : 'Запуск воркера'),
            node('span', 'PID ' + event.pid));
        if (event.request) {
            const id = node('button', '#' + event.request);
            id.title = 'Показать только этот запрос';
            id.onclick = () => selectRequest(event.request);
            meta.append(id);
        }
        el.append(meta, node('h2', event.message));
        if (event.type === 'dump') el.append(tree(event.value));
        for (const cause of event.causes || []) el.append(node('pre', cause));
        if (event.file) el.append(node('div', event.file + ':' + event.line, 'ins-origin'));
        if (event.stack?.length) {
            const trace = node('details');
            trace.append(node('summary', 'Стек вызовов · ' + event.stack.length), node('pre', event.stack.join('\n')));
            el.append(trace);
        }
        return el;
    }

    function visible(row) {
        const type = row.event.type === 'notice' ? 'warning' : row.event.type;
        return (filter === 'all' || type === filter) && (!selected || row.event.request === selected)
            && row.text.includes(search.value.trim().toLowerCase());
    }
    function refresh() {
        const count = rows.reduce((sum, row) => sum + Number(!row.el.hidden), 0);
        find('.ins-empty').hidden = count > 0;
        find('.ins-empty strong').textContent = rows.length ? 'Совпадений нет' : 'Ожидание событий';
        find('.ins-empty span').textContent = rows.length ? 'Измените поиск или фильтр.' :
            'Здесь появятся ошибки PHP и вызовы dump() из всех воркеров.';
        find('[data-count]').textContent = 'Показано ' + count + ' из ' + rows.length
            + (pending.length ? ' · На паузе +' + pending.length : '') + (lost ? ' · Вытеснено ' + lost : '');
        if (follow.checked && !paused) screen.scrollTop = screen.scrollHeight;
    }
    function refilter() {
        for (const row of rows) row.el.hidden = !visible(row);
        refresh();
    }
    function selectRequest(id) {
        selected = id;
        request.hidden = !id;
        request.textContent = '#' + id + ' ×';
        refilter();
    }
    function add(event) {
        if (paused) {
            pending.push(event);
            if (pending.length > limit) { pending.shift(); lost++; }
            return;
        }
        const el = card(event);
        const row = {el, event, text: el.textContent.toLowerCase()};
        el.hidden = !visible(row);
        rows.push(row);
        events.append(el);
        if (rows.length > limit) rows.shift().el.remove();
    }
    function clear() {
        rows.length = pending.length = lost = 0;
        events.replaceChildren();
        selectRequest('');
    }
    for (const tab of tabs) tab.onclick = () => {
        filter = tab.dataset.type;
        for (const item of tabs) item.setAttribute('aria-pressed', String(tab === item));
        refilter();
    };
    search.oninput = refilter;
    follow.onchange = refresh;
    request.onclick = () => selectRequest('');
    pause.onclick = () => {
        paused = !paused;
        pause.setAttribute('aria-pressed', String(paused));
        pause.textContent = paused ? '▶  Продолжить' : 'Ⅱ  Пауза';
        if (!paused) for (const event of pending.splice(0)) add(event);
        refresh();
    };
    find('[data-clear]').onclick = clear;
    const popout = find('[data-popout]');
    if (popout) popout.onclick = event => {
        event.preventDefault();
        window.open(popout.href, '_blank', 'popup,noopener,noreferrer,width=1060,height=740');
    };

    function state(name, text) {
        status.dataset.state = name;
        status.textContent = text;
        probe.disabled = name !== 'live';
    }
    function post(endpoint) {
        return fetch('/admin/logs/' + endpoint, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: {'X-Elveneek-Inspector': '1'}, signal: AbortSignal.timeout(7000),
        });
    }
    function stop() {
        running = false;
        clearTimeout(retry);
        socket?.close();
        connecting?.close();
        connecting = socket = null;
    }
    function deny() {
        stop();
        clear();
        state('error', 'Доступ закрыт. Войдите как разработчик.');
    }
    probe.onclick = async () => {
        try {
            const response = await post('probe');
            if (response.status === 403) return deny();
            if (!response.ok) throw new Error();
        } catch { state('error', 'Не удалось отправить тестовое событие'); }
    };
    function reconnect() {
        if (!running || connecting) return;
        clearTimeout(retry);
        if (!socket) state('waiting', 'Нет связи · повторное подключение…');
        retry = setTimeout(connect, delay);
        delay = Math.min(delay * 2, 15000);
    }
    async function connect() {
        if (!running) return;
        try {
            const response = await post('token');
            if (!running) return;
            if (response.status === 403) return deny();
            if (response.status === 503) {
                state('error', 'Эфир недоступен. Проверьте установку и запуск RoadRunner.');
                return;
            }
            if (!response.ok) throw new Error();
            const {token, port, channel} = await response.json();
            if (!running) return;
            const url = new URL('/connection/uni_websocket', location.href);
            url.protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
            if (url.protocol === 'ws:') url.port = String(port);
            const ws = connecting = new WebSocket(url);
            const timeout = setTimeout(() => ws.close(), 8000);
            ws.onopen = () => ws.send(JSON.stringify({token}));
            ws.onclose = ({code}) => {
                clearTimeout(timeout);
                if (connecting === ws) connecting = null;
                else if (socket === ws) socket = null;
                else return;
                // The server explicitly disconnects this session on logout.
                if (code === 3503) return deny();
                reconnect();
            };
            ws.onmessage = ({data}) => {
                if (!running) return;
                for (const line of data.split('\n')) {
                    if (!line) continue;
                    const packet = JSON.parse(line);
                    if (packet.connect && ws === connecting) {
                        clearTimeout(timeout);
                        socket?.close();
                        socket = ws;
                        connecting = null;
                        delay = 1000;
                        state('live', 'Подключено');
                        // Renew with a fresh session check before this connection expires.
                        clearTimeout(retry);
                        retry = setTimeout(connect, Math.max(5, (packet.connect.ttl || 60) - 10) * 1000);
                    }
                    if (ws === socket && packet.channel === channel && packet.pub?.data) {
                        add(packet.pub.data);
                        refresh();
                    }
                }
            };
        } catch { reconnect(); }
    }
    window.addEventListener('pagehide', stop);
    window.addEventListener('pageshow', event => { if (event.persisted) { running = true; clear(); connect(); } });
    connect();
})();
