<?php

namespace Tests\Forms;

use Elveneek\SimpleControl;

final class FancyControl extends SimpleControl
{
    public function prepareData(array $input): array
    {
        $data = parent::prepareData($input);
        $data['title'] = 'Fancy ' . $data['title'];
        return $data;
    }
}
