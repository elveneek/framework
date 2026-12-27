<?php

declare(strict_types=1);

namespace Elveneek;

interface Control
{
    /** Return the local variables for this instance of the template. */
    public function prepareData(array $input): array;
}
