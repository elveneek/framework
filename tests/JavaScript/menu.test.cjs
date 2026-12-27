const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, '../../assets/admin/js/menu.js'), 'utf8');

// Only the markup used by the search and disclosure controls, without a browser dependency.
function fixture(storage = new Map()) {
    const element = () => ({
        hidden: false,
        addEventListener(event, handler) { this[event] = handler; },
        setAttribute(name, value) { this[name] = value; },
    });
    const rows = [], folders = [], links = [];
    function row(parent) {
        const li = { ...element(), closest: () => parent };
        rows.push(li);
        return { parentElement: li, closest: () => parent };
    }
    function folder(path, parent, active = false) {
        const node = {
            ...row(parent), dataset: { folder: JSON.stringify(path) },
            querySelector: () => active ? {} : null,
        };
        folders.push(node);
        return node;
    }
    function link(textContent, parent) {
        const node = { ...row(parent), textContent };
        links.push(node);
        return node;
    }
    const catalog = folder(['Каталог'], null, true);
    const reviews = folder(['Каталог', 'Отзывы'], catalog);
    const mobile = folder(['Приложение']);
    link('Товары', catalog);
    link('Фотографии', reviews);
    link('Фотографии', mobile);
    link('Новости');

    const scroller = {
        ...element(), clientHeight: 450, scrollTop: 0,
        querySelectorAll: selector => ({ details: folders, a: links, li: rows })[selector],
        querySelector: () => null,
    };
    const search = element();
    const empty = { hidden: true };
    const fold = { ...element(), querySelector: element };
    const sidebar = {
        querySelectorAll: () => [],
        querySelector: selector => selector === '.menu-scroll' ? scroller
            : selector.startsWith('input') ? search : element(),
    };
    const window = element();
    vm.runInNewContext(source, {
        document: {
            ...element(),
            querySelector: selector => selector === '.left_part' ? sidebar : element(),
            getElementById: id => id === 'menu-fold' ? fold : empty,
        },
        localStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value) },
        matchMedia: element, window,
        setTimeout: fn => fn(), clearTimeout() {},
    });
    return {
        catalog, reviews, mobile, scroller, empty, fold,
        query(value) { search.value = value; search.input(); },
        visible: () => links.filter(link => !link.parentElement.hidden).map(link => link.textContent),
        leave: () => window.pagehide(),
    };
}

test('search includes every ancestor, hides empty branches and restores the original scroll and tree', () => {
    const menu = fixture();
    assert.ok(menu.catalog.open);
    assert.ok(!menu.reviews.open);
    menu.scroller.scrollTop = 137;
    menu.query('  ФОТО   катал  ');
    assert.deepEqual(menu.visible(), ['Фотографии']);
    assert.ok(menu.reviews.open && menu.mobile.parentElement.hidden);
    assert.equal(menu.scroller.scrollTop, 0);
    assert.ok(menu.fold.disabled);
    menu.query('нет совпадений');
    assert.deepEqual(menu.visible(), []);
    assert.equal(menu.empty.hidden, false);
    menu.query('');
    assert.equal(menu.scroller.scrollTop, 137);
    assert.ok(menu.catalog.open && !menu.reviews.open && !menu.mobile.open);
    assert.ok(menu.empty.hidden && !menu.fold.disabled);
    assert.ok(!menu.mobile.parentElement.hidden);
});

test('expand and collapse all work, search results never replace the saved folders on navigation', () => {
    const storage = new Map();
    const menu = fixture(storage);
    menu.fold.click();
    assert.ok(menu.catalog.open && menu.reviews.open && menu.mobile.open);
    menu.fold.click();
    assert.ok(!menu.catalog.open && !menu.reviews.open && !menu.mobile.open);
    menu.mobile.open = true;
    menu.scroller.scrollTop = 56;
    menu.scroller.toggle();
    menu.query('отзывы');
    assert.ok(menu.reviews.open);
    menu.leave();
    const next = fixture(storage);
    assert.ok(next.mobile.open && next.catalog.open && !next.reviews.open);
    assert.equal(next.scroller.scrollTop, 56);
});
