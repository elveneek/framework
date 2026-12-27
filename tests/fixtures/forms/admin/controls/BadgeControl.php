<?php

namespace Tests\Forms;

use Elveneek\SimpleControl;

final class BadgeControl extends SimpleControl
{
    public function prepareData(array $input): array
    {
        $data = parent::prepareData($input);
        $data['caption'] = $data['record']['prefix'] . '-' . $data['value'];
        return $data;
    }
}
