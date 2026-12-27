<?php

declare(strict_types=1);

namespace Elveneek;

use Closure;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

/** Ordered registrations only. Each build owns its tree and the output of its providers. */
final class AdminMenu
{
    private static array $definitions = [];
    private static bool $building = false;

    public static function add(string $target, string $title, string|array|null $group = null, mixed ...$meta): void
    {
        self::assertMutable();
        self::$definitions[] = self::item($target, $title, $group, ...$meta);
    }

    /** Each row is an argument list for add(), including optional named arguments. */
    public static function addMany(array $items, string|array|null $group = null): void
    {
        self::assertMutable();
        $rows = iterator_to_array(self::rows($items, self::path($group)));
        array_push(self::$definitions, ...$rows);
    }

    public static function group(string|array $group, array|callable $items): void
    {
        if (is_callable($items)) {
            self::defer($items, $group);
        } else {
            self::addMany($items, $group);
        }
    }

    /** A provider returns an iterable of argument lists, in place of its registration. */
    public static function defer(callable $provider, string|array|null $group = null): void
    {
        self::assertMutable();
        $prefix = self::path($group);
        self::$definitions[] = static function () use ($provider, $prefix): iterable {
            $items = $provider();
            if (!is_iterable($items)) {
                throw new UnexpectedValueException('An AdminMenu provider must return an iterable of rows.');
            }
            yield from self::rows($items, $prefix);
        };
    }

    /** @param null|callable(string):string $resolve
     *  @param null|callable(array):bool $filter
     *  @return list<array> Folders have children. Leaves have target, title, group, meta and optionally url.
     */
    public static function build(?callable $resolve = null, ?callable $filter = null): array
    {
        self::assertMutable();
        self::$building = true;
        try {
            $tree = [];
            foreach (self::$definitions as $definition) {
                foreach ($definition instanceof Closure ? $definition() : [$definition] as $item) {
                    if ($filter !== null && !$filter($item)) {
                        continue;
                    }
                    if ($resolve !== null) {
                        $item['url'] = $resolve($item['target']);
                    }

                    // String keys merge siblings; numeric keys keep even duplicate links in order.
                    $branch = &$tree;
                    foreach ($item['group'] as $title) {
                        $branch['/' . $title] ??= ['title' => $title, 'children' => []];
                        $branch = &$branch['/' . $title]['children'];
                    }
                    $branch[] = $item;
                    unset($branch);
                }
            }
            return self::toList($tree);
        } finally {
            self::$building = false;
        }
    }

    public static function clear(): void
    {
        self::assertMutable();
        self::$definitions = [];
    }

    private static function assertMutable(): void
    {
        if (self::$building) {
            throw new LogicException('Return or yield menu rows instead of modifying or rebuilding AdminMenu during build().');
        }
    }

    private static function rows(iterable $rows, array $prefix): iterable
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Each AdminMenu row must be an array of arguments for add().');
            }
            $item = self::item(...$row);
            $item['group'] = [...$prefix, ...$item['group']];
            yield $item;
        }
    }

    private static function item(string $target, string $title, string|array|null $group = null, mixed ...$meta): array
    {
        if (trim($target) === '' || trim($title) === '') {
            throw new InvalidArgumentException('Menu target and title cannot be empty.');
        }
        return ['target' => $target, 'title' => $title, 'group' => self::path($group), 'meta' => $meta];
    }

    private static function path(string|array|null $group): array
    {
        $path = (array) $group;
        foreach ($path as $title) {
            if (!is_string($title) || trim($title) === '') {
                throw new InvalidArgumentException('Menu group names must be non-empty strings.');
            }
        }
        return array_values($path);
    }

    private static function toList(array $branch): array
    {
        $list = [];
        foreach ($branch as $item) {
            if (isset($item['children'])) {
                $item['children'] = self::toList($item['children']);
            }
            $list[] = $item;
        }
        return $list;
    }
}
