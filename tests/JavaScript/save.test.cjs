const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../assets/admin/js/save.js'), 'utf8');

// Feed the submit handler the same ordered entries as the browser's FormData.
function fixture(fetch) {
    let submit;
    const state = { status: {}, changes: [] };
    const form = {
        dataset: { table: 'products', key: 'new_product' },
        action: '/admin/save',
        elements: Object.assign([], { namedItem(name) { return this.find(el => el.name === name); } }),
        addEventListener(event, handler) {
            assert.equal(event, 'submit');
            submit = handler;
        },
        hasAttribute: key => Object.hasOwn(form, key),
        setAttribute: (key, value) => form[key] = value,
        removeAttribute: key => delete form[key],
        querySelectorAll: () => [],
        querySelector: selector => selector === '.buttons_footer output' ? state.status : null,
        dispatchEvent: event => state.event = event,
    };
    vm.runInNewContext(source, {
        document: {
            querySelectorAll: () => [form],
            createElement: () => ({ dataset: {} }),
        },
        FormData: class {
            constructor(form) {
                return form.elements.map(input => [input.name, input.value]);
            }
        },
        history: { replaceState: (data, title, url) => state.changes.push(url) },
        location: { search: '', hash: '' },
        CustomEvent: class {
            constructor(type, options) { this.type = type; this.detail = options.detail; }
        },
        fetch,
    });
    state.add = (name, value) => {
        const input = {
            name, value,
            classList: { add: cls => input.highlight = cls },
            after: hint => input.hint = hint.textContent,
        };
        form.elements.push(input);
        return input;
    };
    state.submit = () => submit({ preventDefault() {} });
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

test('only nullable controls send null when cleared and keep selected IDs on resubmit', async () => {
    const records = [];
    const page = fixture(async (_, request) => {
        records.push(JSON.parse(request.body).data.products[23]);
        return { ok: true, json: async () => ({ success: true, ids: {} }) };
    });
    const select = page.add('data[products][23][category_id]', '7');
    select.hasAttribute = name => name === 'data-empty-null';
    page.add('data[products][23][text]', '');
    await page.submit();
    select.value = '';
    await page.submit();
    assert.deepEqual(records, [{ category_id: '7', text: '' }, { category_id: null, text: '' }]);
});
