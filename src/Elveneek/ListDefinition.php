<?php

declare(strict_types=1);

namespace Elveneek;

use Closure;
use InvalidArgumentException;
use View;

/** Declarations live for the lifetime of a worker. Never store a request or a result here. */
final class ListDefinition
{
    public ?string $title = null;
    public string $table;
    public int $perPage = 50;
    public ?string $order = null;
    public string $direction = 'asc';
    public ?string $reorder = 'sort';
    public ?Closure $source = null;
    public string|Closure|null $template = null;
    public array $columns = [];
    public array $filters = [];
    public array $actions = [];
    public array $before = [];
    public array $after = [];
    public bool $add = true;
    public bool $edit = true;
    public bool $delete = true;

    public function __construct(public readonly string $name)
    {
        $this->setTable($name);
    }

    public function setTable(string $table): self
    {
        if (!AdminAccess::validName($table)) {
            throw new InvalidArgumentException("Invalid list or table name: $table");
        }
        $this->table = $table;
        return $this;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    public function setPerPage(int $size): self
    {
        if ($size < 1) {
            throw new InvalidArgumentException('Page size must be positive.');
        }
        $this->perPage = $size;
        return $this;
    }

    public function setOrder(string $field, string $direction = 'asc'): self
    {
        if (!AdminAccess::validName($field) || !in_array(strtolower($direction), ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Invalid default order.');
        }
        $this->order = $field;
        $this->direction = strtolower($direction);
        return $this;
    }

    public function reorderBy(?string $field): self
    {
        $this->reorder = $field;
        return $this;
    }

    public function allowsOrder(string $field, array $schema = []): bool
    {
        // The default order remains selectable even if it has no visible column.
        if ($field === ($this->order ?? (isset($schema['sort']) ? 'sort' : 'id'))) {
            return true;
        }
        if (!$schema && !$this->order && $field === 'sort') {
            return true;
        }
        if (!$this->columns) {
            return $field === 'title';
        }
        foreach ($this->columns as $column) {
            if (($column['sort'] === true ? $column['field'] : $column['sort']) === $field) {
                return true;
            }
        }
        return false;
    }

    public function setSource(callable $source): self
    {
        $this->source = Closure::fromCallable($source);
        return $this;
    }

    public function setTemplate(string|callable $template): self
    {
        if (is_string($template)) {
            $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? '';
            $template = str_replace('\\', '/', $template);
            $path = realpath(preg_match('~^(?:[a-zA-Z]:)?/~', $template) ? $template : dirname($caller) . '/' . $template);
            if (!$path || !is_file($path) || !str_ends_with($path, '.html')) {
                throw new InvalidArgumentException("Missing list template: $template");
            }
            View::addTemplate($path);
            $this->template = $path;
        } else {
            $this->template = Closure::fromCallable($template);
        }
        return $this;
    }

    public function column(string $field, string $title, string $control = 'text',
        string|bool $sort = true, ?string $editor = null, mixed ...$meta): self
    {
        $this->columns[] = compact('field', 'title', 'control', 'sort', 'editor', 'meta');
        return $this;
    }

    public function filter(string $key, ?callable $apply = null): self
    {
        if (!AdminAccess::validName($key) || in_array($key, ['page', 'sort', 'direction', 'lists'], true)) {
            throw new InvalidArgumentException("Invalid filter name: $key");
        }
        $this->filters[$key] = $apply === null ? null : Closure::fromCallable($apply);
        return $this;
    }

    public function action(string $title, string $url): self
    {
        $this->actions[] = ['title' => $title, 'url' => AdminNavigation::url($url)];
        return $this;
    }

    public function before(callable $render): self
    {
        $this->before[] = Closure::fromCallable($render);
        return $this;
    }

    public function after(callable $render): self
    {
        $this->after[] = Closure::fromCallable($render);
        return $this;
    }

    public function hideAdd(): self
    {
        $this->add = false;
        return $this;
    }

    public function hideEdit(): self
    {
        $this->edit = false;
        return $this;
    }

    public function hideDelete(): self
    {
        $this->delete = false;
        return $this;
    }

    public function readOnly(): self
    {
        return $this->hideAdd()->hideEdit()->hideDelete()->reorderBy(null);
    }
}
