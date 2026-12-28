<?php

namespace Tests\Forms;

use Elveneek\SimpleControl;

final class SelectControl extends SimpleControl
{
    public function arguments(string $field, string $title, string $table, string $comment = ''): array
    {
        return compact('field', 'title', 'table', 'comment');
    }

    public function prepareData(array $input): array
    {
        $data = parent::prepareData($input);
        // A local lookup keeps the framework suite independent of the playground database.
        $data['options'] = $data['record'][$data['table']];
        return $data;
    }
}
