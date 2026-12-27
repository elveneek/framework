<?php

declare(strict_types=1);

namespace Elveneek;

use ElveneekCore;
use Psr\Http\Message\ServerRequestInterface;
use UnexpectedValueException;

final class AdminLists
{
    /** @var array<string,ListDefinition> */
    private static array $definitions = [];

    public static function declare(string $name): ListDefinition
    {
        return self::$definitions[$name] ??= new ListDefinition($name);
    }

    public static function clear(): void
    {
        self::$definitions = [];
    }

    /** A request may customize its own copy without changing the next request on a worker. */
    public static function definition(string $name): ListDefinition
    {
        if (!AdminAccess::validName($name)) {
            throw new ListNotFound();
        }
        return isset(self::$definitions[$name]) ? clone self::$definitions[$name] : new ListDefinition($name);
    }

    public static function render(string $name, array $params = [], ?string $key = null, bool $editable = false,
        ?ServerRequestInterface $request = null): string
    {
        $request ??= ElveneekCore::$instance->locals['adminRequest'] ?? null;
        return self::build($name, $params, $request, $key ?? $name, $editable)->render();
    }

    public static function build(string $name, array $params = [], ?ServerRequestInterface $request = null,
        ?string $key = null, bool $editable = false): Listing
    {
        $definition = self::definition($name);
        $table = $definition->table;
        if (!AdminAccess::allows($table)) {
            throw new ListNotFound();
        }
        $schema = $definition->source ? [] : self::schema($table);
        $query = new ListQuery($definition, $params, $schema, $request, $key);
        if ($definition->source && $query->explicitOrder && !$definition->allowsOrder($query->sort)) {
            throw new InvalidListQuery('Sort column unavailable.');
        }
        $source = $definition->source ? ($definition->source)($query) : ActiveRecord::fromTable($table);
        if ($source instanceof ActiveRecord) {
            if ($source->table !== $table) {
                if ($table !== $name || !AdminAccess::allows($source->table)) {
                    throw new ListNotFound();
                }
                $definition->setTable($table = $source->table);
            }
            $schema = $schema ?: self::schema($table);
            if ($definition->source && !$definition->order && isset($schema['sort'])) {
                $query = new ListQuery($definition, $params, $schema, $request, $key);
            }
        } elseif (!$source instanceof ListPage) {
            throw new UnexpectedValueException("Source '$name' must return ActiveRecord or ListPage.");
        }

        $writable = AdminAccess::writable($table);
        if (!$writable || ($schema && !isset($schema['id'])) || (!$schema && $definition->table === $name)) {
            $definition->readOnly();
        } elseif (is_array($writable)) {
            $definition->hideDelete();
            if (!in_array($definition->reorder, $writable, true)) {
                $definition->reorderBy(null);
            }
        }
        if (!$definition->columns) {
            $title = isset($schema['title']) || !$schema ? 'title' : (isset($schema['id']) ? 'id' : array_key_first($schema));
            $definition->column($title, $title === 'title' ? 'Название' : $title);
        }
        foreach ($definition->columns as &$column) {
            $field = $column['field'];
            $sort = $column['sort'] === true ? $field : $column['sort'];
            if ($sort && AdminAccess::validName($sort) && (!$schema || isset($schema[$sort]))) {
                $column['sort'] = $sort;
            } else {
                $column['sort'] = false;
            }
            if (!$definition->edit || (is_array($writable) && !in_array($field, $writable, true))
                || !isset($schema[$field]) || $field === 'id') {
                $column['editor'] = null;
            }
        }
        unset($column);
        if ($query->explicitOrder && !$definition->allowsOrder($query->sort, $schema)) {
            throw new InvalidListQuery('Sort column unavailable.');
        }

        $page = $source instanceof ListPage ? $source : self::load($source, $schema, $query, $definition);
        return new Listing($definition, $query, $page, $editable);
    }

    private static function schema(string $table): array
    {
        return ActiveRecord::schemaColumns($table) ?: throw new ListNotFound();
    }

    private static function load(ActiveRecord $source, array $schema, ListQuery $query, ListDefinition $definition): ListPage
    {
        $records = $source->copy();
        foreach ($query->filters as $field => $value) {
            $apply = $definition->filters[$field] ?? null;
            if ($apply) {
                $records = $apply($records, $value, $query);
            } elseif (!isset($schema[$field])) {
                throw new InvalidListQuery("Unknown column: $field");
            } elseif ($value === null) {
                $records = $records->whereNull($field);
            } else {
                $records = $records->where($field, $value);
            }
        }
        if ($query->draft) {
            return new ListPage([], 0);
        }

        $records = $records->withoutOrder();
        if (isset($schema[$query->sort])) {
            $records = $records->orderBy($query->sort, $query->direction);
        } elseif ($query->explicitOrder || $definition->order) {
            throw new InvalidListQuery('Unknown sort column.');
        }
        if ($query->sort !== 'id' && isset($schema['id'])) {
            $records = $records->orderBy('id');
        }
        // HTTP pages start at one. ActiveRecord pages start at zero.
        $records->paginate($query->perPage, $query->page - 1);
        return new ListPage($records, $records->total());
    }
}
