const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../assets/admin/js/save.js'), 'utf8');
const conditions = readFileSync(join(__dirname, '../../assets/admin/js/conditions.js'), 'utf8');

// Feed the submit handler the same ordered entries as the browser's FormData.
function fixture(fetch) {
    let submit;
    const state = { status: {}, changes: [] };
    const handlers = {}, groups = [];
    const form = {
        dataset: { table: 'products', key: 'new_product' },
        action: '/admin/save',
        elements: [],
        addEventListener(event, handler, capture) {
            if (capture || event !== 'submit') handlers[event] = handler;
            else submit = handler;
        },
        hasAttribute: key => Object.hasOwn(form, key),
        setAttribute: (key, value) => form[key] = value,
        removeAttribute: key => delete form[key],
        querySelectorAll: selector => selector === 'fieldset[data-show-if]' ? groups : [],
        querySelector: selector => selector === '.buttons_footer output' ? state.status : null,
        dispatchEvent(event) { state.event = event; handlers[event.type]?.(); },
    };
    vm.runInNewContext(conditions, {
        document: {forms: [form]},
        MutationObserver: class { observe() {} },
        queueMicrotask,
    });
    vm.runInNewContext(source, {
        document: {
            querySelectorAll: () => [form],
            createElement: () => ({ dataset: {} }),
        },
        FormData: class {
            constructor(form) {
                return form.elements.filter(input => input.name && !input.matches(':disabled')
                    && (input.type !== 'checkbox' || input.checked)).map(input => [input.name, input.value]);
            }
        },
        history: { replaceState: (data, title, url) => state.changes.push(url) },
        location: { search: '', hash: '' },
        CustomEvent: class {
            constructor(type, options) { this.type = type; this.detail = options.detail; }
        },
        fetch,
    });
    state.group = (showIf, expected, mode = 'hide', parent) => {
        const group = {dataset: {showIf, expected, mode}, parent};
        groups.push(group);
        form.elements.push(group);
        return group;
    };
    state.add = (name, value, parent) => {
        const input = {
            name, value, parent,
            matches(selector) {
                assert.equal(selector, ':disabled');
                for (let node = this; node; node = node.parent) if (node.disabled) return true;
                return false;
            },
            classList: { add: cls => input.highlight = cls },
            after: hint => input.hint = hint.textContent,
        };
        form.elements.push(input);
        return input;
    };
    state.change = handlers.change;
    state.submit = () => {
        handlers.submit();
        return submit({ preventDefault() {} });
    };
    return state;
}

test('a second submit uses real IDs for every row and reference, never for titles or file paths', async () => {
    const requests = [];
    const ids = { new_product: 23 };
    const page = fixture(async (url, options) => {
        assert.equal(url, '/admin/save');
        requests.push(JSON.parse(options.body).data);
        return { ok: true, json: async () => ({ success: true, ids: requests.length === 1 ? ids : {} }) };
    });
    page.add('data[products][new_product][title]', 'new_product');
    page.add('data[products][new_product][active]', '0');
    page.add('data[products][new_product][active]', '1');
    for (let i = 1; i <= 10; ++i) {
        const prefix = 'data[photos][new_photo_' + i + ']';
        ids['new_photo_' + i] = 100 + i;
        page.add(prefix + '[product_id]', 'new_product');
        page.add(prefix + '[image]', '/storage/' + i + '.jpg');
    }

    await Promise.all([page.submit(), page.submit()]);
    assert.equal(requests.length, 1);
    assert.equal(page.event.type, 'admin:saved');
    assert.equal(page.event.detail.ids.new_product, 23);
    assert.equal(requests[0].photos.new_photo_10.product_id, 'new_product');
    assert.equal(requests[0].products.new_product.active, '1');
    await page.submit();
    assert.equal(requests.length, 2);
    assert.equal(requests[1].products[23].title, 'new_product');
    assert.equal(Object.keys(requests[1].photos).length, 10);
    for (let i = 1; i <= 10; ++i) {
        const photo = requests[1].photos[100 + i];
        assert.equal(photo.product_id, '23');
        assert.equal(photo.image, '/storage/' + i + '.jpg');
    }
    assert.deepEqual(page.changes, ['/admin/products/edit/23']);
});

test('a validation error keeps the original keys, values and address', async () => {
    const errors = { photos: { new_photo: { image: 'Нет пути' } } };
    const page = fixture(async () => ({ ok: false, json: async () => ({ success: false, errors }) }));
    const input = page.add('data[photos][new_photo][image]', '');
    await page.submit();
    assert.equal(input.name, 'data[photos][new_photo][image]');
    assert.equal(input.value, '');
    assert.equal(input.highlight, 'is-invalid');
    assert.equal(input.hint, 'Нет пути');
    assert.deepEqual(page.changes, []);
});

test('the server receives the actual empty values and selected IDs on resubmit', async () => {
    const records = [];
    const page = fixture(async (_, request) => {
        records.push(JSON.parse(request.body).data.products[23]);
        return { ok: true, json: async () => ({ success: true, ids: {} }) };
    });
    const select = page.add('data[products][23][category_id]', '7');
    page.add('data[products][23][text]', '');
    await page.submit();
    select.value = '';
    await page.submit();
    assert.deepEqual(records, [{ category_id: '7', text: '' }, { category_id: '', text: '' }]);
});

test('show_if hides visually by default and omits only inactive branches, including duplicate names', async () => {
    const requests = [];
    const page = fixture(async (_, request) => {
        requests.push(JSON.parse(request.body).data);
        return {ok: true, json: async () => ({success: true, ids: {new_product: 23}})};
    });
    const field = key => 'data[products][new_product][' + key + ']';
    const mode = page.add(field('layout'), 'html');
    const html = page.group(mode.name, 'html', 'omit');
    const link = page.group(mode.name, 'link', 'omit');
    const visual = page.group(mode.name, 'link');
    const first = page.add(field('body'), 'HTML value', html);
    const second = page.add(field('body'), 'Link value', link);
    page.add(field('color'), 'blue', visual);
    const nested = page.group(mode.name, 'html', 'omit', link);
    page.add(field('nested'), 'excluded with parent', nested);
    const other = page.add('data[products][90][layout]', 'link');
    page.add('data[products][90][body]', 'different row', page.group(other.name, 'link', 'omit'));
    page.change();
    assert.ok(!html.hidden && link.hidden && link.disabled && visual.hidden && !visual.disabled);
    await page.submit();
    assert.deepEqual(requests[0].products.new_product, {layout: 'html', body: 'HTML value', color: 'blue'});
    assert.equal(requests[0].products[90].body, 'different row');
    assert.equal(link.dataset.showIf, 'data[products][23][layout]');
    mode.value = 'link';
    await page.submit(); // re-evaluate even without a change event
    assert.deepEqual(requests[1].products[23], {layout: 'link', body: 'Link value', color: 'blue'});
    assert.ok(html.disabled && !link.disabled && nested.disabled);
    assert.equal(first.value, 'HTML value');
    assert.equal(second.value, 'Link value');
});

test('show_if uses the checked checkbox over its hidden zero, preserves disabled inputs and points errors at the live branch', async () => {
    const page = fixture(async () => ({ok: false, json: async () => ({errors: {products: {1: {body: 'required'}}}})}));
    const flag = 'data[products][1][active]';
    page.add(flag, '0').type = 'hidden';
    const checkbox = page.add(flag, '1');
    checkbox.type = 'checkbox';
    const no = page.group(flag, '0', 'omit'), yes = page.group(flag, '1', 'omit');
    const inactive = page.add('data[products][1][body]', 'A', no);
    const active = page.add('data[products][1][body]', 'B', yes);
    const locked = page.add('data[products][1][locked]', 'C', yes);
    locked.disabled = true;
    page.change();
    assert.ok(!no.hidden && yes.disabled);
    checkbox.checked = true;
    page.change();
    assert.ok(no.disabled && !yes.hidden && !yes.disabled && locked.disabled);
    await page.submit();
    assert.equal(active.hint, 'required');
    assert.equal(inactive.hint, undefined);
});
