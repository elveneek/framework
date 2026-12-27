<?php

use Elveneek\AdminMenu;
use Elveneek\AdminNavigation;
use Nyholm\Psr7\ServerRequest;

beforeEach(fn () => AdminMenu::clear());
afterEach(fn () => AdminMenu::clear());

it('retains the first position of every group and merges only siblings at the same path', function () {
    AdminMenu::add('orders', 'Заказы');
    AdminMenu::add('replies', 'Ответы', ['Каталог', 'Отзывы', 'Модерация']);
    AdminMenu::add('pages', 'Страницы');
    AdminMenu::group('Каталог', [
        ['products', 'Товары'],
        ['reviews', 'Все отзывы', 'group' => 'Отзывы'],
        ['title' => 'Бренды', 'target' => 'brands'],
    ]);
    AdminMenu::group(['Магазины', 'Отзывы'], [['store_reviews', 'О магазинах']]);
    AdminMenu::add('pending', 'Новые', group: ['Каталог', 'Отзывы', 'Модерация']);
    AdminMenu::addMany([['help', 'Помощь'], ['orders', 'Заказы ещё раз']]);

    $tree = AdminMenu::build();
    expect(array_column($tree, 'title'))->toBe(['Заказы', 'Каталог', 'Страницы', 'Магазины', 'Помощь', 'Заказы ещё раз'])
        ->and(array_column($tree[1]['children'], 'title'))->toBe(['Отзывы', 'Товары', 'Бренды'])
        ->and(array_column($tree[1]['children'][0]['children'], 'title'))->toBe(['Модерация', 'Все отзывы'])
        ->and(array_column($tree[1]['children'][0]['children'][0]['children'], 'target'))->toBe(['replies', 'pending'])
        ->and($tree[3]['children'][0]['children'][0]['target'])->toBe('store_reviews')
        ->and($tree[5]['target'])->toBe('orders')
        ->and(AdminMenu::build())->toBe($tree);
});

it('preserves arbitrary metadata and raw targets until a caller supplies a resolver', function () {
    $badge = static fn () => 10;
    AdminMenu::add(target: 'products', title: 'Products', badge: $badge, extra: ['color' => 'blue']);
    AdminMenu::addMany([['news', 'News', 'custom' => 42]], group: 'Articles');

    $tree = AdminMenu::build();
    expect($tree[0])->not->toHaveKey('url')
        ->and($tree[0]['target'])->toBe('products')
        ->and($tree[0]['meta'])->toBe(['badge' => $badge, 'extra' => ['color' => 'blue']])
        ->and($tree[1]['children'][0]['meta'])->toBe(['custom' => 42])
        ->and(AdminMenu::build(fn ($key) => "/shop/$key")[0]['url'])->toBe('/shop/products')
        ->and(AdminMenu::build())->toBe($tree);
});

it('expands providers in order, exactly once per build, without caching a previous request', function () {
    $calls = [];
    $city = 'Омск';
    AdminMenu::add('before', 'До');
    AdminMenu::defer(function () use (&$calls, &$city) {
        $calls[] = 'first';
        yield ['city', $city, 'group' => 'Города', 'count' => 3];
        yield ['second', 'Второй'];
    });
    AdminMenu::add('after', 'После');
    AdminMenu::group('Города', function () use (&$calls) {
        $calls[] = 'second';
        return [['new', 'Новый'], ['archive', 'Архив', 'group' => 'Ещё']];
    });
    AdminMenu::group('Пусто', fn () => []);
    AdminMenu::defer(fn () => [['last', 'Последний']]);
    expect($calls)->toBe([]);

    $first = AdminMenu::build();
    expect(array_column($first, 'title'))->toBe(['До', 'Города', 'Второй', 'После', 'Последний'])
        ->and(array_column($first[1]['children'], 'title'))->toBe(['Омск', 'Новый', 'Ещё'])
        ->and($first[1]['children'][0]['meta']['count'])->toBe(3)
        ->and($first[1]['children'][2]['children'][0]['group'])->toBe(['Города', 'Ещё'])
        ->and($calls)->toBe(['first', 'second']);

    $city = 'Казань';
    $next = AdminMenu::build();
    expect($next)->toHaveCount(5)
        ->and(array_column($next[1]['children'], 'title'))->toBe(['Казань', 'Новый', 'Ещё'])
        ->and($first[1]['children'][0]['title'])->toBe('Омск')
        ->and($calls)->toBe(['first', 'second', 'first', 'second']);
});

it('filters before creating folders and keeps the first visible position for each build', function () {
    AdminMenu::add('a', 'A', ['Parent', 'Hidden']);
    AdminMenu::add('b', 'B');
    AdminMenu::add('c', 'C', 'Parent');
    $tree = AdminMenu::build(filter: fn ($item) => $item['target'] !== 'a');
    expect(array_column($tree, 'title'))->toBe(['B', 'Parent'])
        ->and(array_column($tree[1]['children'], 'title'))->toBe(['C'])
        ->and(AdminMenu::build()[0]['title'])->toBe('Parent');
});

it('keeps the registry usable after a failed provider and rejects mutations during a build', function () {
    $fail = true;
    AdminMenu::defer(function () use (&$fail) {
        yield ['before', 'Before'];
        if ($fail) {
            AdminMenu::add('leak', 'Leak');
        }
    });
    expect(fn () => AdminMenu::build())->toThrow(LogicException::class);
    $fail = false;
    AdminMenu::add('next', 'Next');
    expect(array_column(AdminMenu::build(), 'target'))->toBe(['before', 'next']);
    AdminMenu::clear();
    expect(AdminMenu::build())->toBe([]);
    AdminMenu::defer(fn () => null);
    expect(fn () => AdminMenu::build())->toThrow(UnexpectedValueException::class);
});

it('rejects invalid groups or malformed batches without partial registration', function () {
    expect(fn () => AdminMenu::add('a', 'A', ['Valid', ' ']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AdminMenu::addMany([['a', 'A'], 'oops']))->toThrow(InvalidArgumentException::class)
        ->and(AdminMenu::build())->toBe([]);
});

it('resolves tables only in the admin and selects the most specific active link', function () {
    AdminMenu::group('Shop', [
        ['products', 'All'],
        ['/admin/products/list?state=draft', 'Drafts'],
        ['/admin/products/list?state=draft&new=1', 'New'],
        ['/admin/products/edit/add', 'Add'],
        ['https://example.org/admin/products/list', 'External'],
    ]);
    $nav = fn ($uri) => AdminNavigation::forRequest(new ServerRequest('GET', $uri));
    expect($nav('/admin/products/edit/23')->current['url'])->toBe('/admin/products/list')
        ->and($nav('/admin/products/edit/add')->current['title'])->toBe('Add')
        ->and($nav('/admin/products/list/?state=draft&page=2')->current['title'])->toBe('Drafts')
        ->and($nav('/admin/products/list?new=1&state=draft')->current['title'])->toBe('New')
        ->and($nav('/admin/products/list?state=other')->current['title'])->toBe('All')
        ->and($nav('/admin/products_x/edit/add')->current)->toBeNull()
        ->and($nav('/')->items[0]['children'][4]['url'])->toBe('https://example.org/admin/products/list')
        ->and(AdminNavigation::url('/admin/search?sort=quantity&x=1'))->toBe('/admin/search?sort=quantity&x=1');
});

it('excludes unsafe link schemes from admin URLs', function (string $target) {
    expect(fn () => AdminNavigation::url($target))->toThrow(InvalidArgumentException::class);
})->with(['javascript:alert(1)', '//outside.example', '/\\outside.example', "data:text/html,test"]);
