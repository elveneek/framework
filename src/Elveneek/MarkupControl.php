<?php

declare(strict_types=1);

namespace Elveneek;

/** A template with no field binding, e.g. a heading or closing tag. */
final class MarkupControl implements Control
{
    public function prepareData(array $input): array
    {
        return $input;
    }
}
