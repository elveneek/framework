const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../assets/admin/js/lists.js'), 'utf8');

function fixture() {
    const node = data => ({
        dataset: data,
        addEventListener(event, handler) { this[event] = handler; },
    });
    let rows = [];
    const makeRow = id => ({
        dataset: { id },
        replaceWith(next) { rows[rows.indexOf(this)] = next; },
        querySelector() { return null; },
    });
    rows = ['3', '4', '6'].map(makeRow);
    const fields = [];
    const body = Object.assign(node(), {
        querySelectorAll: () => rows,
        append(...original) { rows = original; },
    });
    const commit = node(), cancel = node(), status = {};
    const edit = node({ mode: 'edit' }), order = node({ mode: 'order' });
    const table = Object.assign(node({
        reorder: JSON.stringify({name: 'photos', params: {product_id: '12', page: 2}}),
    }), {
        closest: () => ({}),
        querySelector: key => ({tbody: body, output: status, '[data-commit]': commit, '[data-revert]': cancel})[key],
        querySelectorAll: key => ({
            'button[data-mode]': [edit, order],
            '[data-editor] [name]': fields,
        })[key] || [],
    });
    const calls = [];
    vm.runInNewContext(source, {
        document: {querySelectorAll: () => [table], createComment: () => makeRow('placeholder')},
        location: {reload() {}},
        fetch: async (url, options) => {
            calls.push([url, JSON.parse(options.body)]);
            return {ok: true, json: async () => ({success: true, ranks: {3: 40, 4: 30, 6: 90}})};
        },
    });
    function field(key, value, type = 'text') {
        const input = {name: 'data[photos][3][' + key + ']', type, value, hasAttribute: () => key === 'price'};
        fields.push(input);
        return input;
    }
    function down() {
        rows[0].nextElementSibling = rows[1];
        const shift = {closest: () => rows[0],
            dataset: {shift: '1'}, focus() {}};
        return body.click({target: {closest: () => shift}});
    }
    return {field, edit, order, cancel, commit, down, calls, status, rows: () => rows};
}

test('editing sends only changed cells and handles nullable input and both checkbox values', async () => {
    const f = fixture();
    f.field('title', 'Same');
    const price = f.field('price', '240');
    f.field('published', '0', 'hidden');
    const published = f.field('published', '1', 'checkbox');
    f.field('visible', '0', 'hidden');
    const visible = f.field('visible', '1', 'checkbox');
    visible.checked = true;
    f.edit.click();
    price.value = '';
    published.checked = true;
    visible.checked = false;
    await f.commit.click();
    assert.deepEqual(f.calls, [['/admin/save', {data: {photos: {3: {price: null, published: '1', visible: '0'}}}}]]);
});

test('cancel restores the original values and an unchanged page never posts', async () => {
    const f = fixture();
    const title = f.field('title', 'Original');
    f.edit.click();
    title.value = 'Changed';
    f.cancel.click();
    assert.equal(title.value, 'Original');
    f.edit.click();
    await f.commit.click();
    assert.equal(f.calls.length, 0);
});

test('order changes stay local until commit and preserve the parent filter and page', async () => {
    const f = fixture();
    f.order.click();
    await f.down();
    assert.equal(f.calls.length, 0);
    f.cancel.click();
    assert.deepEqual(f.rows().map(row => row.dataset.id), ['3', '4', '6']);
    f.order.click();
    await f.down();
    await f.commit.click();
    assert.deepEqual(f.calls, [['/admin/save', {order: {
        name: 'photos', params: {product_id: '12', page: 2},
        before: ['3', '4', '6'], after: ['4', '3', '6'],
    }}]]);
    assert.deepEqual(f.rows().map(row => row.dataset.rank), [30, 40, 90]);
});
