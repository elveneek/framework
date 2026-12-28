<?php

declare(strict_types=1);

namespace Elveneek;

final class UploadControl extends SimpleControl
{
    public function arguments(string $field, ?string $title = null, string $folder = '', string $comment = ''): array
    {
        return $this->fieldArguments($field, $title, $comment) + ['folder' => $folder];
    }

    public function prepareData(array $input): array
    {
        $kind = $input['params'][0] === 'file' ? 'file' : 'image';
        return ['kind' => $kind, 'accept' => Uploads::accept($kind === 'image')] + parent::prepareData($input);
    }
}
