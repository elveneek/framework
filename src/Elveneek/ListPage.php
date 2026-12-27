<?php

declare(strict_types=1);

namespace Elveneek;

/** A page already filtered, ordered and sliced by an external data source. */
final readonly class ListPage
{
    public function __construct(public iterable $rows, public int $total)
    {
        if ($total < 0) {
            throw new \InvalidArgumentException('List total cannot be negative.');
        }
    }
}
