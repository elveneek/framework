<?php

namespace Elveneek;

use InvalidArgumentException;
use View;

/** Renders controls only. The caller owns the form element and submission. */
final readonly class Form
{
    public function __construct(public array|object $record = [], public string $prefix = '', public ?string $table = null)
    {
    }

    public static function record(string $table, int|string $id, array|object $record = []): self
    {
        return new self($record, "data[$table][$id]", $table);
    }

    public static function from(mixed $source): self
    {
        if ($source instanceof self) {
            return $source;
        }
        if (!is_array($source) && !is_object($source)) {
            throw new InvalidArgumentException('Expected a Form, array or object in <fields>');
        }

        $table = match (true) {
            $source instanceof ActiveRecord => $source->table,
            is_array($source) => $source['table'] ?? null,
            default => $source->table ?? null,
        };
        if ($table === null) {
            return new self($source);
        }
        $id = View::readPath($source, 'id');
        if ($id === null || $id === '') {
            throw new InvalidArgumentException("Missing row id for $table in <fields>");
        }
        return self::record($table, $id, $source);
    }

    public function fields(array $definitions): string
    {
        $html = '';
        foreach ($definitions as $line => [$control, $arguments]) {
            try {
                $html .= Controls::render($control, $arguments, $this);
            } catch (InvalidArgumentException|\TypeError $e) {
                throw new InvalidArgumentException("Invalid <fields> line $line ($control): " . $e->getMessage(), 0, $e);
            }
        }
        return $html;
    }

    /** Render a supplied subset of PDO column metadata, without querying the database. */
    public function autoFields(array $columns): string
    {
        $html = '';
        foreach ($columns as $name => $column) {
            $flags = $column['flags'] ?? [];
            if ($name === 'id' || in_array('primary_key', $flags, true) || in_array('binary', $flags, true)) {
                continue;
            }
            $control = match ($column['native_type'] ?? '') {
                'TINY' => ($column['len'] ?? 0) === 1 ? 'checkbox' : 'small',
                'BLOB', 'TINY_BLOB', 'MEDIUM_BLOB', 'LONG_BLOB' => 'big',
                'DATE' => 'date',
                default => 'small',
            };
            $html .= $this->field($control, $name);
        }
        return $html;
    }

    public function field(string $control, string $field, ?string $title = null, string $comment = '', array $meta = []): string
    {
        if ($comment !== '') {
            $meta['comment'] ??= $comment;
        }
        return Controls::render($control, [$field, $title ?? $field, ...$meta], $this);
    }

    public function name(string $field): string
    {
        return $this->prefix === '' ? $field : $this->prefix . "[$field]";
    }

    public function relatedTable(string $field): ?string
    {
        return RecordPlan::relatedTable($this->table, $field, \ElveneekCore::$instance->adminRelations ?? []);
    }
}
