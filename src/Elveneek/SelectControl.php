<?php

declare(strict_types=1);

namespace Elveneek;

final class SelectControl extends SimpleControl
{
    public function arguments(string $field, string $title, mixed ...$choices): array
    {
        $options = [];
        foreach ($choices as $key => $choice) {
            if (!is_int($key)) {
                continue;
            }
            $choice = $label = $value = (string) $choice;
            if (preg_match('/^(.+)\(([^()]*)\)$/uD', $choice, $match)) {
                $label = rtrim($match[1]);
                $value = $match[2];
            }
            $options[] = compact('label', 'value');
        }
        return compact('field', 'title', 'options');
    }
}
