<?php

declare(strict_types=1);

namespace Elveneek;

use View;

/** A single request's list. Also the view model available to project templates. */
final class Listing
{
    public readonly array $rows;
    public readonly array $columns;
    public readonly int $total;
    public readonly int $pages;
    public readonly array $filters;
    public readonly int $page;
    public readonly int $perPage;
    public readonly string $sort;
    public readonly string $direction;
    public readonly bool $canReorder;
    public readonly bool $hasEditors;

    public function __construct(
        public readonly ListDefinition $definition,
        public readonly ListQuery $query,
        private readonly ListPage $result,
        public readonly bool $editable = false,
    ) {
        $this->rows = is_array($result->rows) ? array_values($result->rows) : iterator_to_array($result->rows, false);
        $this->columns = $definition->columns;
        $this->total = $result->total;
        $this->filters = $query->filters;
        $this->page = $query->page;
        $this->perPage = $query->perPage;
        $this->pages = max(1, (int) ceil($result->total / $this->perPage));
        $this->sort = $query->sort;
        $this->direction = $query->direction;
        $this->canReorder = $result->rows instanceof ActiveRecord && $definition->reorder === $this->sort
            && $this->sort !== 'id' && count($this->rows) > 1;
        $this->hasEditors = (bool) array_filter(array_column($this->columns, 'editor'));
    }

    /** Reuse the same filtered query if equal ranks require normalization across page boundaries. */
    public function ranks(bool $wholeList = false): array
    {
        $query = $this->result->rows->copy()->withoutLimitOffset()->select('id', $this->sort);
        if (!$wholeList) {
            // Look one row past either edge to detect ties spanning two pages.
            $offset = ($this->page - 1) * $this->perPage;
            $query = $query->offset(max(0, $offset - 1))->limit($this->perPage + ($offset ? 2 : 1));
        }
        return $query->pluck($this->sort, 'id');
    }

    public function orderState(): string
    {
        $params = $this->filters + ['page' => $this->page, 'sort' => $this->sort, 'direction' => $this->direction];
        return json_encode(['name' => $this->definition->name, 'params' => $params], JSON_THROW_ON_ERROR);
    }

    public function render(): string
    {
        $html = '';
        foreach ($this->definition->before as $before) {
            $html .= $before($this);
        }
        $template = $this->definition->template;
        $html .= match (true) {
            $template === null => $this->table(),
            is_string($template) => View::partial($template, $this->params()),
            default => $template($this),
        };
        $html .= $this->pagination();
        foreach ($this->definition->after as $after) {
            $html .= $after($this);
        }
        return $html;
    }

    public function table(): string
    {
        return View::partial(dirname(__DIR__, 2) . '/core/admin/templates/table.html', $this->params());
    }

    private function params(): array
    {
        return ['list' => $this, 'rows' => $this->rows, 'columns' => $this->columns, 'filters' => $this->filters];
    }

    public function pagination(): string
    {
        return View::partial(dirname(__DIR__, 2) . '/core/admin/templates/pagination.html', $this->params());
    }

    public function editUrl(int|string $id): string
    {
        $params = $this->filters;
        if ($this->query->key === null) {
            if ($this->query->explicitOrder) {
                $params += ['sort' => $this->sort, 'direction' => $this->direction];
            }
            if ($this->page > 1) {
                $params['page'] = $this->page;
            }
        }
        if ($this->definition->name !== $this->definition->table) {
            $params['fromList'] = $this->definition->name;
        }
        return '/admin/' . $this->definition->table . '/edit/' . rawurlencode((string) $id) . ListQuery::encode($params);
    }

    public function cell(array|object $row, array|string $column, bool $editor = false): string
    {
        if (is_string($column)) {
            $column = array_find($this->columns, static fn ($col) => $col['field'] === $column)
                ?? throw new \InvalidArgumentException("Unknown column: $column");
        }
        $field = $column['field'];
        $id = View::readPath($row, 'id');
        if ($editor && $column['editor'] && $id !== null) {
            return Form::record($this->definition->table, $id, $row)
                ->field($column['editor'], $field, $column['title'], meta: $column['meta']);
        }

        $value = View::readPath($row, ...explode('.', $field));
        $control = $column['control'];
        if ($control === 'edit' && (!$this->definition->edit || $id === null)) {
            $control = 'text';
        }
        return Controls::render($control, [
            'record' => $row, 'field' => $field, 'value' => $value, 'title' => $column['title'],
            'meta' => $column['meta'], 'list' => $this, 'id' => $id,
        ] + $column['meta']);
    }

    public function actions(array|object $row): string
    {
        $links = [];
        foreach ($this->definition->actions as $action) {
            $url = preg_replace_callback('/\{([a-zA-Z_]\w*)\}/', static fn ($m) =>
                rawurlencode((string) View::readPath($row, $m[1])), $action['url']);
            $links[] = ['url' => $url, 'title' => $action['title']];
        }
        $id = View::readPath($row, 'id');
        return View::partial(dirname(__DIR__, 2) . '/core/admin/templates/actions.html',
            ['links' => $links, 'list' => $this, 'id' => $id]);
    }
}
