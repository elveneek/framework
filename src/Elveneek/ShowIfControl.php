<?php

declare(strict_types=1);

namespace Elveneek;

use InvalidArgumentException;

final class ShowIfControl implements Control
{
    public function arguments(string $watch, string $expected = '1', string $mode = 'hide'): array
    {
        if (!in_array($mode, ['hide', 'omit'], true)) {
            throw new InvalidArgumentException('show_if expects mode hide or omit');
        }
        return compact('watch', 'expected', 'mode');
    }

    public function prepareData(array $input): array
    {
        $input['watch'] = isset($input['form']) ? $input['form']->name($input['watch']) : $input['watch'];
        return $input;
    }
}
