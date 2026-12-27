<?php

namespace Tests\Forms;

use Elveneek\SimpleControl;

final class SelectControl extends SimpleControl
{
    public function prepareData(array $input): array
    {
        $data = parent::prepareData($input);
        // A local lookup keeps the framework suite independent of the playground database.
        $data['options'] = $data['record'][$data['meta'][0]];
        return $data;
    }
}
