<?php

declare(strict_types=1);

namespace Elveneek;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final class AdminUpload
{
    public static function image(ServerRequestInterface $request): Response
    {
        return self::handle($request, Uploads::image(...));
    }

    public static function file(ServerRequestInterface $request): Response
    {
        return self::handle($request, Uploads::file(...));
    }

    private static function handle(ServerRequestInterface $request, callable $upload): Response
    {
        if (!d()->adminAuth || d()->adminAuth->isGuest()) {
            return self::json(403, ['error' => 'Для загрузки войдите в админку.']);
        }
        // A cross-origin HTML form cannot supply this header.
        if ($request->getHeaderLine('X-Elveneek-Upload') !== '1'
            || $request->getHeaderLine('Sec-Fetch-Site') === 'cross-site') {
            return self::json(403, ['error' => 'Запрос загрузки отклонён. Обновите страницу.']);
        }
        $files = $request->getUploadedFiles();
        $body = (array) $request->getParsedBody();
        $folder = $body['folder'] ?? '';
        if (count($files) !== 1 || !(($files['file'] ?? null) instanceof UploadedFileInterface) || !is_string($folder)) {
            return self::json(400, ['error' => 'Нужен один файл. Проверьте размер файла и лимит запроса на сервере.']);
        }
        try {
            return self::json(200, ['path' => $upload($files['file'], $folder)]);
        } catch (UploadException $e) {
            return self::json($e->status, ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Inspector::report($e);
            return self::json(500, ['error' => 'Не удалось сохранить файл. Проверьте журнал ошибок сервера.']);
        }
    }

    private static function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
