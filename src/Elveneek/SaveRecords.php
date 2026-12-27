<?php

namespace Elveneek;

use Elveneek\Exception\ModelNotFoundException;
use Elveneek\Query\MySqlGrammar;
use PDO;
use RuntimeException;

final class SaveRecords
{
    /**
     * Save a trusted batch indexed by table and record key. Authorize input before calling.
     * @param array<string, string> $relations Overrides for non-standard foreign keys (table.field => table).
     * @return array<string, int|string> Temporary keys mapped to inserted IDs.
     */
    public static function call(array $data, array $relations = [], ?callable $validate = null, bool $allowSingleMyISAM = false): array
    {
        $rows = RecordPlan::build($data, $relations);
        if ($validate !== null) {
            $errors = [];
            foreach ($rows as $row) {
                $messages = $validate($row['table'], $row['key'], $row['fields']);
                if ($messages) {
                    $errors[$row['table']][$row['key']] = $messages;
                }
            }
            if ($errors) {
                throw new InvalidRecords($errors);
            }
        }

        $single = $allowSingleMyISAM && count($rows) === 1 && !DB::connection()->inTransaction();
        return DB::transaction(static function () use ($rows, $single): array {
            $columns = $existing = [];
            foreach ($rows as $index => ['table' => $table, 'key' => $key, 'fields' => $fields]) {
                // Never let schema evolution issue DDL in the middle of a batch.
                $columns[$table] ??= self::writableColumns($table, $key, $single);
                foreach ($fields as $field => $_) {
                    $column = $columns[$table][$field] ?? null;
                    if (!$column || in_array('primary_key', $column['flags'] ?? [], true)) {
                        throw InvalidRecords::field($table, $key, $field, 'Столбец отсутствует или защищён от записи.');
                    }
                }
                // A missing numeric key must not accidentally match a row inserted by this batch.
                if (is_int($key)) {
                    try {
                        $existing[$index] = ActiveRecord::fromTable($table)->find($key)->firstOrFail();
                    } catch (ModelNotFoundException) {
                        throw InvalidRecords::field($table, $key, '_record', 'Запись не найдена.');
                    }
                }
            }

            $ids = [];
            foreach ($rows as $index => ['table' => $table, 'key' => $key, 'fields' => $fields, 'references' => $references]) {
                foreach ($references as $field => $target) {
                    $fields[$field] = $ids[$target];
                }
                if (is_int($key)) {
                    $existing[$index]->fill($fields, array_keys($fields))->save();
                    continue;
                }

                $record = ActiveRecord::fromTable($table)->new($fields)->save();
                if (!$record->insert_id) {
                    throw new RuntimeException("No generated ID for $table");
                }
                $ids[$key] = $record->insert_id;
            }
            return $ids;
        });
    }

    private static function writableColumns(string $table, int|string $key, bool $single): array
    {
        $columns = ActiveRecord::schemaColumns($table, true);
        $db = DB::connection();
        if ($columns && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // SHOW CREATE also describes temporary tables, which information_schema omits.
            $ddl = $db->query('SHOW CREATE TABLE ' . MySqlGrammar::quoteIdentifier($table))->fetchColumn(1);
            if (!preg_match('/^\)\s+ENGINE=InnoDB\b/im', (string) $ddl)
                && !($single && preg_match('/^\)\s+ENGINE=MyISAM\b/im', (string) $ddl))) {
                throw InvalidRecords::field($table, $key, '_record', "Для сохранения таблицы $table требуется InnoDB.");
            }
        }
        return $columns;
    }
}
