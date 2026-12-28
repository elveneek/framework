<?php

declare(strict_types=1);

namespace Elveneek;

use PDO;

/** Only the HTML admin endpoint interprets an empty string as an empty number or date. */
final class AdminInput
{
    private const TYPES = [
        'TINY', 'SHORT', 'LONG', 'LONGLONG', 'INT24', 'DECIMAL', 'NEWDECIMAL', 'FLOAT', 'DOUBLE',
        'BIT', 'YEAR', 'DATE', 'DATETIME', 'TIMESTAMP', 'TIME',
        'INTEGER', 'INT', 'SMALLINT', 'BIGINT', 'TINYINT', 'NUMERIC', 'REAL', 'BOOLEAN',
    ];

    public static function normalize(array $data, array $rules): array
    {
        $errors = [];
        foreach ($data as $table => $records) {
            if (!is_string($table) || !is_array($records) || !($allowed = AdminAccess::writable($table, $rules))) {
                continue;
            }
            $columns = null;
            foreach ($records as $key => $fields) {
                if (!is_array($fields)) {
                    continue;
                }
                foreach ($fields as $field => $value) {
                    if ($value !== '' || ($allowed !== true && !in_array($field, $allowed, true))) {
                        continue;
                    }
                    $columns ??= self::typedColumns($table);
                    if (!isset($columns[$field])) {
                        continue;
                    }
                    if ($columns[$field]) {
                        $data[$table][$key][$field] = null;
                    } else {
                        $errors[$table][$key][$field] = 'Заполните обязательное поле.';
                    }
                }
            }
        }
        if ($errors) {
            throw new InvalidRecords($errors);
        }
        return $data;
    }

    /** @return array<string, bool> Numeric/temporal column => nullable. */
    private static function typedColumns(string $table): array
    {
        $columns = [];
        $db = DB::connection();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            // SQLite PDO column metadata does not expose NOT NULL.
            $statement = $db->prepare('SELECT name, type, "notnull" FROM pragma_table_info(?)');
            $statement->execute([$table]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column) {
                $type = strtoupper(strtok($column['type'], '( ') ?: '');
                if (in_array($type, self::TYPES, true)) {
                    $columns[$column['name']] = !$column['notnull'];
                }
            }
        } else {
            foreach (ActiveRecord::schemaColumns($table) as $name => $column) {
                if (in_array($column['native_type'] ?? '', self::TYPES, true)) {
                    $columns[$name] = !in_array('not_null', $column['flags'] ?? [], true);
                }
            }
        }
        return $columns;
    }
}
