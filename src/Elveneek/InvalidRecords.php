<?php

namespace Elveneek;

use InvalidArgumentException;

final class InvalidRecords extends InvalidArgumentException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Некорректные данные для сохранения.');
    }

    public static function field(string $table, int|string $key, string $field, string $message): self
    {
        return new self([$table => [$key => [$field => $message]]]);
    }
}
