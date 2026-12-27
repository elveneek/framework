<?php

use Elveneek\AdminSave;
use Elveneek\InvalidRecords;
use Elveneek\RecordPlan;
use Elveneek\SaveRecords;

it('orders a deep chain without relying on the order of the input or recursion', function () {
    $nodes = [];
    for ($i = 499; $i > 0; --$i) {
        $nodes["new_$i"] = ['parent_id' => 'new_' . ($i - 1)];
    }
    $nodes['new_0'] = ['title' => 'new_499'];
    $rows = RecordPlan::build(['nodes' => $nodes], ['nodes.parent_id' => 'nodes']);
    expect(array_column($rows, 'key'))->toBe(array_map(fn ($i) => "new_$i", range(0, 499)))
        ->and($rows[0]['references'])->toBe([])
        ->and($rows[499]['references'])->toBe(['parent_id' => 'new_498']);
});

it('waits for all parents and permits two references to the same parent', function () {
    $rows = RecordPlan::build([
        'photos' => [9 => ['product_id' => 'new_p', 'owner_id' => 'new_person', 'editor_id' => 'new_person']],
        'people' => ['new_person' => ['name' => 'Ann']],
        'products' => ['new_p' => ['category_id' => 'new_c']],
        'categories' => ['new_c' => ['name' => 'A']],
    ], ['photos.owner_id' => 'people', 'photos.editor_id' => 'people']);
    expect(array_column($rows, 'key'))->toBe(['new_person', 'new_c', 'new_p', 9])
        ->and($rows[3]['references'])->toHaveCount(3);
});

it('rejects invalid IDs before accessing the database', function ($key) {
    expect(fn () => SaveRecords::call(['products' => [$key => ['title' => 'A']]]))
        ->toThrow(InvalidRecords::class);
})->with([0, -1, '01', '1e2', '1.2', 'new_', 'new_a b', 'abc', '23abc', '']);

it('rejects malformed or ambiguous batches before opening a transaction', function (array $data) {
    expect(fn () => SaveRecords::call($data))->toThrow(InvalidRecords::class);
})->with([
    'empty' => [[]],
    'no rows' => [['products' => []]],
    'invalid table' => [['a.b' => [5 => ['title' => 'A']]]],
    'invalid record' => [['products' => [1 => 'A']]],
    'empty row' => [['products' => [1 => []]]],
    'invalid field' => [['products' => [1 => ['a b' => 1]]]],
    'primary key' => [['products' => ['new_p' => ['id' => 5]]]],
    'nested data' => [['products' => [1 => ['title' => ['a']]]]],
    'duplicate key' => [['products' => ['new_x' => ['title' => 'A']], 'photos' => ['new_x' => ['title' => 'B']]]],
    'self reference' => [['products' => ['new_a' => ['product_id' => 'new_a']]]],
    'cycle' => [[
        'products' => ['new_p' => ['photo_id' => 'new_photo']],
        'photos' => ['new_photo' => ['product_id' => 'new_p']],
    ]],
    'wrong target table' => [[
        'products' => ['new_p' => ['title' => 'A']],
        'photos' => ['new_photo' => ['category_id' => 'new_p']],
    ]],
]);

it('associates a missing reference with the exact input', function () {
    try {
        SaveRecords::call(['photos' => ['new_x' => ['product_id' => 'new_unknown']]]);
        $this->fail('Missing reference was accepted');
    } catch (InvalidRecords $error) {
        expect($error->errors['photos']['new_x']['product_id'])->toContain('products');
    }
});

it('checks write rules and collects field errors across the whole form', function () {
    $data = [
        'products' => ['new_p' => ['title' => ''], 2 => ['is_admin' => 1]],
        'photos' => ['new_x' => ['image' => '/storage/a.jpg']],
    ];
    try {
        AdminSave::call($data, ['products' => ['title']], validate: static fn () => ['title' => 'Введите название.']);
        $this->fail('Invalid form was accepted');
    } catch (InvalidRecords $error) {
        expect($error->errors['products']['new_p']['title'])->toBe('Введите название.')
            ->and($error->errors['products'][2]['is_admin'])->toContain('запрещено')
            ->and($error->errors['photos']['new_x']['_record'])->toContain('запрещена');
    }
});
