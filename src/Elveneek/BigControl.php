<?php

declare(strict_types=1);

namespace Elveneek;

final class BigControl extends SimpleControl
{
    public function arguments(string $field, ?string $title = null, string $mode = 'plain', string $comment = ''): array
    {
        return $this->fieldArguments($field, $title, $comment) + ['mode' => $mode];
    }
}
