<?php

namespace Elveneek;

use Elveneek\Exception\QueryException;
use JsonException;
use Nyholm\Psr7\Response;
use PDOException;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final class AdminSave
{
    public static function handle(ServerRequestInterface $request): Response
    {
        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0]));
        if ($type !== 'application/json') {
            return self::failure(415, 'Требуется application/json.');
        }

        try {
            $payload = json_decode((string) $request->getBody(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::failure(400, 'Некорректный JSON.');
        }
        if (!is_array($payload['data'] ?? $payload['order'] ?? null)) {
            return self::failure(400, 'Отсутствует объект data.');
        }

        try {
            $app = d();
            if (!$app->adminAuth || $app->adminAuth->isGuest()) {
                return self::failure(403, 'Войдите в админку для сохранения.');
            }
            if (isset($payload['order'])) {
                if (!is_array($payload['order']) || isset($payload['data'])) {
                    return self::failure(400, 'Ожидается только порядок записей.');
                }
                $ranks = ListOrder::save($payload['order'], $request);
                return self::json(200, ['success' => true, 'ranks' => $ranks]);
            }
            $data = AdminInput::normalize($payload['data'], $app->adminWriteFields);
            $ids = self::call($data, $app->adminWriteFields, $app->adminRelations, $app->validateAdminRecord);
            return self::json(200, ['success' => true, 'ids' => (object) $ids]);
        } catch (InvalidListQuery|ListNotFound $error) {
            return self::failure(409, 'Порядок записей недоступен или изменился. Обновите страницу.');
        } catch (InvalidRecords $error) {
            return self::json(422, ['success' => false, 'errors' => $error->errors]);
        } catch (Throwable $error) {
            Inspector::report($error);
            error_log('AdminSave: ' . $error::class . ' (' . $error->getCode() . ')');
            return self::failure(500, 'Не удалось сохранить данные.');
        }
    }

    public static function call(array $data, ?array $allowed = null, array $relations = [], ?callable $validate = null): array
    {
        return SaveRecords::call($data, $relations, static function ($table, $key, $fields) use ($allowed, $validate): array {
            $fieldsAllowed = AdminAccess::writable($table, $allowed);
            if (!$fieldsAllowed) {
                return ['_record' => 'Запись в таблицу запрещена.'];
            }
            $forbidden = $fieldsAllowed === true ? [] : array_diff(array_keys($fields), $fieldsAllowed);
            if ($forbidden) {
                return array_fill_keys($forbidden, 'Изменение поля запрещено.');
            }
            return $validate === null ? [] : $validate($table, $key, $fields);
        }, allowSingleMyISAM: true);
    }

    public static function delete(ServerRequestInterface $request): Response
    {
        if (!d()->adminAuth || d()->adminAuth->isGuest()) {
            return self::failure(403, 'Войдите в админку.');
        }
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0])) !== 'application/json') {
            return self::failure(415, 'Требуется application/json.');
        }
        $data = json_decode((string) $request->getBody(), true);
        $table = $data['table'] ?? null;
        $id = $data['id'] ?? null;
        if (!is_string($table) || (!is_int($id) && !is_string($id)) || !preg_match('/^[1-9]\d*$/D', (string) $id)) {
            return self::failure(400, 'Неверная таблица или ID.');
        }
        if (AdminAccess::writable($table) !== true) {
            return self::failure(403, 'Удаление запрещено.');
        }
        try {
            if (!isset(ActiveRecord::schemaColumns($table)['id'])) {
                return self::failure(404, 'Таблица не найдена.');
            }
            $row = ActiveRecord::fromTable($table)->find($id)->first();
            if (!$row) {
                return self::failure(404, 'Запись не найдена.');
            }
            $row->delete();
            return self::json(200, ['success' => true]);
        } catch (Throwable $error) {
            Inspector::report($error);
            $cause = $error instanceof QueryException ? $error->getPrevious() : $error;
            if ($cause instanceof PDOException && str_starts_with((string) $cause->getCode(), '23')) {
                return self::failure(409, 'Удаление запрещено ограничением целостности в базе данных.');
            }
            error_log('AdminDelete: ' . $cause::class . ' (' . $cause->getCode() . ')');
            return self::failure(500, 'Не удалось удалить запись.');
        }
    }

    private static function failure(int $status, string $message): Response
    {
        return self::json($status, ['success' => false, 'errors' => ['_form' => $message]]);
    }

    private static function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
