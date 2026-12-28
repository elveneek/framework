<?php

declare(strict_types=1);

namespace Elveneek;

use View;

class SimpleControl implements Control
{
    public function fieldArguments(string $field, ?string $title = null, string $comment = ''): array
    {
        return ['field' => $field, 'title' => $title ?? $field, 'comment' => $comment];
    }

    public function prepareData(array $input): array
    {
        $field = $input['field'] ?? $input['name'] ?? '';
        $input += [
            'field' => $field,
            'name' => $field,
            'title' => $field,
            'comment' => '',
            'meta' => [],
            'record' => [],
        ];

        // An explicit null also overrides the record. Don't touch lazy models in this case.
        if (!array_key_exists('value', $input)) {
            $record = $input['record'];
            $input['value'] = $record instanceof ActiveRecord
                ? $record->get($field)
                : View::readPath($record, $field);
        }
        return $input;
    }
}
