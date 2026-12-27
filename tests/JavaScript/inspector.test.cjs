const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../assets/admin/js/inspector.js'), 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));

async function fixture(status = 200) {
    class Element {
        dataset = {};
        children = [];
        value = '';
        text = '';
        append(...nodes) {
            for (const child of nodes) child.parent = this;
            this.children.push(...nodes);
        }
        remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); }
        replaceChildren() { this.children = []; }
        setAttribute(name, value) { this[name] = value; }
        set textContent(value) { this.text = String(value); }
        get textContent() { return this.text + this.children.map(node => node.textContent).join(''); }
        set innerHTML(_) { throw Error('Unexpected HTML injection'); }
    }

    const elements = {}, sockets = [], calls = [], timers = new Map();
    const find = key => elements[key] ??= new Element();
    const tabs = ['all', 'error', 'dump'].map(type => {
        const tab = find(type);
        tab.dataset.type = type;
        return tab;
    });
    const root = {querySelector: find, querySelectorAll: () => tabs};
    class Socket {
        constructor(url) { this.url = url.href; sockets.push(this); }
        send(data) { this.sent = JSON.parse(data); }
        close(code = 1000) { this.closed = true; setImmediate(() => this.onclose({code})); }
        packet(packet) { this.onmessage({data: JSON.stringify(packet) + '\n'}); }
        open() { this.onopen(); this.packet({connect: {ttl: 60}}); }
        emit(type, message, request = 'abc') {
            this.packet({channel: 'events', pub: {data: {type, message, request, time: 1000, value: 'test'}}});
        }
    }

    vm.runInNewContext(source, {
        document: {querySelector: () => root, createElement: () => new Element()},
        location: new URL('http://localhost:8080/admin/logs/live'),
        window: {addEventListener() {}}, URL, WebSocket: Socket, AbortSignal,
        setTimeout(fn, delay) { timers.set(delay, fn); return delay; },
        clearTimeout(delay) { timers.delete(delay); },
        fetch: async (url, opts) => {
            calls.push([url, opts]);
            return {status, ok: status === 200, json: async () => ({token: 'temporary', channel: 'events', port: 8081})};
        },
    });
    await tick();
    return {find, calls, sockets, timers, reply: code => status = code};
}

test('Inspector authorizes before opening a socket and never sends the token in the URL', async () => {
    const blocked = await fixture(403);
    assert.equal(blocked.sockets.length, 0);
    assert.match(blocked.find('.ins-status').textContent, /Доступ закрыт/);
    const {calls, sockets} = await fixture();
    const [url, options] = calls[0];
    assert.equal(url, '/admin/logs/token');
    assert.equal(options.method, 'POST');
    assert.equal(options.headers['X-Elveneek-Inspector'], '1');
    assert.equal(sockets[0].url, 'ws://localhost:8081/connection/uni_websocket');
    sockets[0].open();
    assert.deepEqual(sockets[0].sent, {token: 'temporary'});
});

test('Inspector buffers on pause, filters, evicts old events and clears both queues', async () => {
    const {find, sockets: [ws]} = await fixture();
    ws.open();
    const feed = find('[data-events]'), pause = find('[data-pause]');
    ws.emit('error', '<img onerror=alert(1)>');
    assert.match(feed.textContent, /<img onerror=alert\(1\)>/);
    pause.onclick();
    for (let i = 0; i <= 500; ++i) ws.emit('dump', 'item-' + i);
    assert.equal(feed.children.length, 1);
    assert.match(find('[data-count]').textContent, /На паузе \+500 .*Вытеснено 1/);
    pause.onclick();
    assert.equal(feed.children.length, 500);
    assert.equal(feed.children[0].children[1].textContent, 'item-1');
    assert.equal(feed.children.at(-1).children[1].textContent, 'item-500');
    find('error').onclick();
    assert.equal(feed.children.every(el => el.hidden), true);
    ws.emit('error', 'problem');
    assert.equal(feed.children.at(-1).hidden, false);
    pause.onclick();
    ws.emit('error', 'new problem');
    find('[data-clear]').onclick();
    pause.onclick();
    assert.equal(feed.children.length, 0);
});

test('Inspector refreshes before expiry and clears private data on revocation or logout', async () => {
    for (const logout of [false, true]) {
        const {find, sockets, reply, timers} = await fixture();
        sockets[0].open();
        await timers.get(50000)();
        assert.equal(sockets[0].closed, undefined);
        sockets[1].open();
        await tick();
        assert.ok(sockets[0].closed);
        sockets[1].emit('dump', 'protected');
        assert.match(find('[data-events]').textContent, /protected/);
        if (logout) sockets[1].close(3503);
        else {
            reply(403);
            await timers.get(50000)();
        }
        await tick();
        assert.ok(sockets[1].closed);
        assert.equal(timers.size, 0);
        assert.equal(find('[data-events]').textContent, '');
        assert.match(find('.ins-status').textContent, /Доступ закрыт/);
    }
});
