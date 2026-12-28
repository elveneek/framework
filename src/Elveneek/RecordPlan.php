<?php

namespace Elveneek;

/** @internal Validate the complete batch and order it before opening a transaction. */
final class RecordPlan
{
    private const NAME = '/^[a-zA-Z_][a-zA-Z0-9_]*$/D';
    private const TEMPORARY = '/^new_[a-zA-Z0-9][a-zA-Z0-9_-]*$/D';

    /**
     * @param array<string, string> $relations Explicit targets, e.g. ['categories.parent_id' => 'categories'].
     * @return list<array{table: string, key: int|string, fields: array, references: array<string, string>}>
     */
    public static function build(array $data, array $relations = []): array
    {
        if (!$data) {
            throw new InvalidRecords(['_form' => 'Нет записей для сохранения.']);
        }

        $rows = $targets = [];
        foreach ($data as $table => $records) {
            if (!is_string($table) || !preg_match(self::NAME, $table) || !is_array($records) || !$records) {
                throw new InvalidRecords(['_form' => 'Некорректная таблица или набор записей.']);
            }
            foreach ($records as $key => $fields) {
                // PHP converts canonical integer array keys (including JSON object keys) to int.
                if (is_int($key) ? $key <= 0 : !preg_match(self::TEMPORARY, $key)) {
                    throw InvalidRecords::field($table, $key, '_record', 'Нужен положительный ID или ключ new_…');
                }
                if (is_string($key)) {
                    if (isset($targets[$key])) {
                        throw InvalidRecords::field($table, $key, '_record', 'Временный ключ уже используется.');
                    }
                    $targets[$key] = $table;
                }
                if (!is_array($fields) || !$fields) {
                    throw InvalidRecords::field($table, $key, '_record', 'Не указаны поля записи.');
                }

                $references = [];
                foreach ($fields as $field => $value) {
                    if (!is_string($field) || !preg_match(self::NAME, $field) || strtolower($field) === 'id') {
                        throw InvalidRecords::field($table, $key, (string) $field, 'Недопустимое поле.');
                    }
                    if ($value !== null && !is_scalar($value)) {
                        throw InvalidRecords::field($table, $key, $field, 'Ожидается скалярное значение или null.');
                    }
                    if (str_ends_with($field, '_id') && is_string($value) && str_starts_with($value, 'new_')) {
                        $references[$field] = $value;
                    }
                }
                $rows[] = compact('table', 'key', 'fields', 'references');
            }
        }

        $ready = $pending = $dependents = [];
        foreach ($rows as $index => $row) {
            foreach ($row['references'] as $field => $target) {
                $table = $row['table'];
                $expected = self::relatedTable($table, $field, $relations);
                if (($targets[$target] ?? null) !== $expected) {
                    throw InvalidRecords::field($table, $row['key'], $field, "Нет записи $expected с таким временным ключом.");
                }
                $dependents[$target][] = $index;
            }
            $pending[$index] = count($row['references']);
            if ($pending[$index] === 0) {
                $ready[] = $index;
            }
        }

        // Each resolved reference unblocks exactly one edge, including repeated references to a parent.
        $ordered = [];
        for ($i = 0; $i < count($ready); $i++) {
            $row = $rows[$ready[$i]];
            $ordered[] = $row;
            foreach ($dependents[$row['key']] ?? [] as $child) {
                if (--$pending[$child] === 0) {
                    $ready[] = $child;
                }
            }
        }
        if (count($ordered) !== count($rows)) {
            $errors = [];
            foreach ($pending as $index => $count) {
                if ($count > 0) {
                    $row = $rows[$index];
                    $errors[$row['table']][$row['key']]['_record'] = 'Запись зависит от циклической ссылки.';
                }
            }
            throw new InvalidRecords($errors);
        }
        return $ordered;
    }

    public static function relatedTable(?string $table, string $field, array $relations = []): ?string
    {
        return $relations["$table.$field"] ?? (str_ends_with($field, '_id')
            ? ActiveRecord::one_to_plural(substr($field, 0, -3)) : null);
    }
}
