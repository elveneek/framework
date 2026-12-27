<?php

namespace Tests\Forms;

use Elveneek\SimpleControl;
use UnexpectedValueException;

final class PreparedControl extends SimpleControl
{
    public function prepareData(array $input): array
    {
        $data = parent::prepareData($input);
        if ($data['value'] === null) {
            throw new UnexpectedValueException('Missing value for ' . $data['field']);
        }
        return ['caption' => implode('/', [
            $data['field'], $data['name'], $data['value'], $data['title'], $data['comment'],
        ])];
    }
}
