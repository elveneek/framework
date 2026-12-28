const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../assets/admin/js/uploads.js'), 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));
const image = name => new File(['bytes'], name, {type: 'image/png'});

function page() {
    const events = {}, requests = [];
    class Request {
        upload = {};
        headers = {};
        open(method, url) { this.method = method; this.url = url; }
        setRequestHeader(name, value) { this.headers[name] = value; }
        send(body) { this.body = body; requests.push(this); }
        abort() { this.aborted = true; this.onabort(); this.onloadend(); }
        respond(status, response) {
            Object.assign(this, {status, response});
            this.onload();
            this.onloadend();
        }
    }
    const context = {
        File, FormData, AbortController, Event, DOMException, XMLHttpRequest: Request,
        document: {addEventListener(key, fn) { events[key] = fn; }},
    };
    vm.runInNewContext(source, context);
    return {events, requests, uploads: context.Uploads};
}

function row() {
    const paths = [];
    const alert = {hidden: true, querySelector: key => key === 'span' ? message : retry};
    const message = {}, retry = {}, label = {}, bar = {style: {}};
    const progress = {hidden: true, querySelector: key => key === 'small' ? label : bar};
    const input = {
        dataset: {}, value: '/storage/old.png', matches: key => key !== ':disabled',
        dispatchEvent: event => paths.push(event.type), closest: () => control,
    };
    const control = {
        isConnected: true, dataset: {upload: 'image', folder: 'products'},
        querySelector: key => ({
            '[data-path]': input, '[role=alert]': alert, '[data-upload-progress]': progress,
        })[key],
    };
    return {control, input, paths, progress, alert, message, bar};
}

test('standalone transport sends one multipart file, respects the folder and handles non-JSON limits', async () => {
    const {uploads, requests} = page();
    const result = uploads.file(new File(['hello'], 'notes.txt'), {folder: 'docs'});
    const [request] = requests;
    assert.equal(request.method, 'POST');
    assert.equal(request.url, '/admin/upload/file');
    assert.equal(request.headers['X-Elveneek-Upload'], '1');
    assert.equal(request.body.get('folder'), 'docs');
    assert.equal(request.body.get('file').name, 'notes.txt');
    request.respond(200, {path: '/storage/docs/notes.txt'});
    assert.equal(await result, '/storage/docs/notes.txt');

    const rejected = uploads.image(image('large.png'));
    requests[1].respond(413, null);
    await assert.rejects(rejected, /лимит/);
});

test('ten queued photos keep their individual paths when responses arrive out of order', async () => {
    const {uploads, requests} = page();
    const rows = Array.from({length: 10}, row);
    rows.forEach(({control}, i) => uploads.into(control, image(i + '.png')));
    assert.equal(requests.length, 3);
    assert.ok(rows.every(({input}) => input.dataset.uploadState === 'pending'));
    requests[0].upload.onprogress({lengthComputable: true, loaded: 2, total: 5});
    assert.equal(rows[0].bar.style.width, '40%');
    for (const i of [2, 1, 0, 4, 3, 5, 6, 8, 9, 7]) {
        const request = requests[i];
        assert.equal(request.url, '/admin/upload/image');
        assert.equal(request.body.get('file').name, i + '.png');
        request.respond(200, {path: '/storage/products/' + i + '.png'});
        await tick();
    }
    rows.forEach(({input, paths, progress}, i) => {
        assert.equal(input.value, '/storage/products/' + i + '.png');
        assert.equal(input.dataset.uploadState, undefined);
        assert.equal(progress.hidden, true);
        assert.deepEqual(paths, ['input', 'change']);
    });
});

test('failure leaves the previous value, retry reuses the file, manual edits cancel pending work', async () => {
    const {events, requests, uploads} = page();
    const {control, input, message, alert} = row();
    uploads.into(control, image('new.png'));
    requests[0].respond(500, {error: 'Нет прав на запись.'});
    await tick();
    assert.equal(input.value, '/storage/old.png');
    assert.equal(input.dataset.uploadState, 'failed');
    assert.equal(alert.hidden, false);
    assert.equal(message.textContent, 'Нет прав на запись.');
    events.click({target: {closest: key => key === '[data-upload]' ? control : key === '[data-retry]'}});
    assert.equal(requests[1].body.get('file').name, 'new.png');
    input.value = '/manual';
    events.input({target: input});
    assert.equal(requests[1].aborted, true);
    await tick();
    assert.equal(input.value, '/manual');
    assert.equal(input.dataset.uploadState, undefined);
    assert.equal(alert.hidden, true);
});

test('only an image paste intercepts the clipboard and sends the PNG as a blob', async () => {
    const {events, requests} = page();
    const {input} = row();
    let intercepted = 0;
    const paste = files => events.paste({target: input, clipboardData: {files}, preventDefault() { intercepted++; }});
    paste([]);
    paste([new File(['text'], 'text.txt', {type: 'text/plain'})]);
    assert.equal(intercepted, 0);
    paste([image('screenshot.png')]);
    assert.equal(intercepted, 1);
    assert.equal(requests[0].body.get('file').name, 'blob.png');
    requests[0].respond(200, {path: '/storage/screenshot.png'});
    await tick();
    assert.equal(input.value, '/storage/screenshot.png');
});
