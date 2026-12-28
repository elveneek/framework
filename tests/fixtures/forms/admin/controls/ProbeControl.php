<?php

namespace Tests\Forms;

use Elveneek\SimpleControl;

final class ProbeControl extends SimpleControl
{
    // No variadic catch-all or declared "extra" parameter.
    public function arguments(string $field, string $title, string $hint = 'default', int $size = 5): array
    {
        return compact('field', 'title', 'hint', 'size');
    }

    public function prepareData(array $input): array
    {
        // A computed-only return value must not lose $params in HTML.
        return ['caption' => [$input['title'], $input['hint'], $input['size'], $input['name'], $input['extra'] ?? null]];
    }
}
