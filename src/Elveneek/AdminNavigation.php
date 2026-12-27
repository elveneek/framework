<?php

declare(strict_types=1);

namespace Elveneek;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

/** URL conventions and active link selection belong to the admin UI. */
final readonly class AdminNavigation
{
    private function __construct(public array $items, public ?array $current)
    {
    }

    public static function url(string $target): string
    {
        if (preg_match('~^[a-zA-Z_][a-zA-Z0-9_]*$~D', $target)) {
            return "/admin/$target/list";
        }
        if (preg_match('~^(?:/(?!/)|https?://[^/])~i', $target) && !preg_match('~[\x00-\x1f\\\\]~', $target)) {
            return $target;
        }
        throw new InvalidArgumentException("Expected a table, absolute path or HTTP(S) URL in admin navigation: $target");
    }

    public static function forRequest(?ServerRequestInterface $request): self
    {
        $items = AdminMenu::build(self::url(...));
        $current = null;
        if ($request !== null) {
            $path = rtrim($request->getUri()->getPath(), '/');
            parse_str($request->getUri()->getQuery(), $params);
            $list = preg_match('~^(/admin/\w+)/edit(?:/[^/]+)?$~D', $path, $match) ? $match[1] . '/list' : null;
            $best = 0;
            foreach (self::links($items) as $item) {
                if (!str_starts_with($item['url'], '/')) {
                    continue;
                }
                $url = parse_url($item['url']);
                $candidate = rtrim($url['path'], '/');
                parse_str($url['query'] ?? '', $required);
                // Prefer a specific link over a general list, even with extra pagination parameters.
                if ($candidate === $path && array_replace($params, $required) === $params) {
                    $score = 2 + count($required);
                } elseif ($candidate === $list && !$required) {
                    $score = 1;
                } else {
                    continue;
                }
                if ($score > $best) {
                    $current = $item;
                    $best = $score;
                }
            }
        }
        return new self($items, $current);
    }

    private static function links(array $items): iterable
    {
        foreach ($items as $item) {
            if (isset($item['children'])) {
                yield from self::links($item['children']);
            } else {
                yield $item;
            }
        }
    }
}
