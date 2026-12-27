<?php

declare(strict_types=1);

namespace Elveneek;

use Psr\Http\Message\ServerRequestInterface;

final readonly class ListQuery
{
    public array $filters;
    public string $sort;
    public string $direction;
    public int $page;
    public int $perPage;
    public bool $draft;
    public bool $explicitOrder;

    public function __construct(
        ListDefinition $definition,
        array $params,
        array $schema,
        public ?ServerRequestInterface $request,
        public ?string $key = null,
    ) {
        // Embedded lists own only their navigation. Never take the parent ID from the URL.
        if ($key !== null) {
            $state = self::params($request)['lists'][$key] ?? [];
            if (!AdminAccess::validName($key) || !is_array($state)) {
                throw new InvalidListQuery('Invalid list state.');
            }
            $params = array_intersect_key($state, array_flip(['page', 'sort', 'direction'])) + $params;
        }
        $this->perPage = $definition->perPage;
        $page = $params['page'] ?? 1;
        if ((!is_string($page) && !is_int($page)) || !preg_match('/^[1-9]\d{0,8}$/D', (string) $page)) {
            throw new InvalidListQuery('Invalid page number.');
        }
        $this->page = (int) $page;
        $this->explicitOrder = isset($params['sort']) || isset($params['direction']);
        $sort = $params['sort'] ?? $definition->order ?? (isset($schema['sort']) ? 'sort' : 'id');
        $direction = $params['direction'] ?? (isset($params['sort']) ? 'asc' : $definition->direction);
        if (!is_string($sort) || !AdminAccess::validName($sort) || !is_string($direction)
            || !in_array(strtolower($direction), ['asc', 'desc'], true)) {
            throw new InvalidListQuery('Invalid ordering.');
        }
        $this->sort = $sort;
        $this->direction = strtolower($direction);
        unset($params['page'], $params['sort'], $params['direction'], $params['lists']);

        $filters = [];
        $draft = false;
        foreach ($params as $field => $value) {
            if (!is_string($field)) {
                continue;
            }
            $foreign = str_ends_with($field, '_id');
            if (!$foreign && !array_key_exists($field, $definition->filters)) {
                continue;
            }
            if (!AdminAccess::validName($field) || ($value !== null && !is_scalar($value))) {
                throw new InvalidListQuery("Invalid filter: $field");
            }
            if ($foreign) {
                if ($value === null || $value === 'null') {
                    $value = null;
                } elseif ($key !== null && is_string($value) && preg_match('/^new_[\w-]+$/D', $value)) {
                    $draft = true;
                } elseif ((!is_int($value) && !is_string($value)) || !preg_match('/^\d+$/D', (string) $value)) {
                    throw new InvalidListQuery("Invalid foreign key: $field");
                }
            }
            $filters[$field] = $value;
        }
        $this->filters = $filters;
        $this->draft = $draft;
    }

    public static function params(?ServerRequestInterface $request): array
    {
        if (!$request) {
            return [];
        }
        parse_str($request->getUri()->getQuery(), $params);
        return $request->getQueryParams() + $params;
    }

    public static function encode(array $params): string
    {
        $params = array_map(static fn ($value) => $value ?? 'null', $params);
        return $params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '';
    }

    public function url(?int $page = null, ?string $sort = null): string
    {
        $state = [];
        if ($sort !== null) {
            $state = ['sort' => $sort, 'direction' => $this->sort === $sort && $this->direction === 'asc' ? 'desc' : 'asc'];
        } elseif ($this->explicitOrder) {
            $state = ['sort' => $this->sort, 'direction' => $this->direction];
        }
        if (($page ?? $this->page) > 1 && $sort === null) {
            $state['page'] = $page ?? $this->page;
        }
        $params = self::params($this->request);
        if ($this->key !== null) {
            $params['lists'] = is_array($params['lists'] ?? null) ? $params['lists'] : [];
            $params['lists'][$this->key] = $state;
            return (self::encode($params) ?: '?') . '#list-' . $this->key;
        }
        return self::encode($state + $this->filters) ?: '?';
    }
}
