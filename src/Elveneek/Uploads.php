<?php

declare(strict_types=1);

namespace Elveneek;

use Psr\Http\Message\UploadedFileInterface;

final class Uploads
{
    private const LIMIT = 20 * 1024 * 1024;
    private const IMAGES = [
        'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG,
        'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP, 'avif' => IMAGETYPE_AVIF,
    ];
    private const DOCUMENTS = ['pdf' => 'application/pdf', 'txt' => 'text/plain', 'zip' => 'application/zip'];
    private static array $additional = [];
    private static ?string $directory = null;

    /** Files in this directory must be served as static content under /storage/. */
    public static function setDirectory(?string $path): void
    {
        self::$directory = $path;
    }

    public static function clear(): void
    {
        self::$directory = null;
        self::$additional = [];
    }

    public static function allowFile(string $extension, string $mime): void
    {
        $extension = strtolower(ltrim($extension, '.'));
        $mime = strtolower($mime);
        if (!preg_match('/^[a-z0-9]{1,12}$/D', $extension)
            || preg_match('/^(?:php.*|pht.*|phar|cgi|pl|py|asp.*|jsp.*|[sx]?html?|svgz?|xml|m?js|css|exe|bat|cmd|sh|ini|htaccess|config)$/D', $extension)
            || !preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~D', $mime)
            || in_array($mime, ['text/html', 'image/svg+xml', 'application/xhtml+xml', 'application/octet-stream'], true)
            || isset(self::IMAGES[$extension]) || isset(self::DOCUMENTS[$extension])) {
            throw new \InvalidArgumentException('Invalid or reserved upload type.');
        }
        self::$additional[$extension] = $mime;
    }

    public static function accept(bool $image): string
    {
        $types = $image ? self::IMAGES : self::DOCUMENTS + self::$additional;
        return '.' . implode(',.', array_keys($types));
    }

    public static function image(UploadedFileInterface $file, string $folder = ''): string
    {
        return self::store($file, $folder, true);
    }

    public static function file(UploadedFileInterface $file, string $folder = ''): string
    {
        return self::store($file, $folder, false);
    }

    private static function store(UploadedFileInterface $file, string $folder, bool $image): string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => new UploadException('Файл превышает лимит сервера.', 413),
                UPLOAD_ERR_NO_FILE => new UploadException('Выберите файл.'),
                UPLOAD_ERR_PARTIAL => new UploadException('Файл загружен не полностью. Попробуйте ещё раз.'),
                default => new UploadException('Сервер не смог принять файл. Проверьте временную папку PHP.', 500),
            };
        }
        if ($file->getSize() > self::LIMIT) {
            throw new UploadException('Размер файла превышает 20 МБ.', 413);
        }
        $parts = $folder === '' ? [] : explode('/', $folder);
        if (strlen($folder) > 160 || count($parts) > 12) {
            throw new UploadException('Слишком длинный путь к папке.');
        }
        foreach ($parts as $part) {
            if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $part) || self::reserved($part)) {
                throw new UploadException('Недопустимая папка загрузки.');
            }
        }
        $name = basename(str_replace('\\', '/', (string) $file->getClientFilename()));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($image ? !isset(self::IMAGES[$extension]) : !isset((self::DOCUMENTS + self::$additional)[$extension])) {
            throw new UploadException($image
                ? 'Выберите изображение JPEG, PNG, GIF, WebP или AVIF.'
                : 'Этот тип файла не разрешён. Допустимые расширения — ' . self::accept(false) . '.');
        }

        // Validate outside the web root, including the actual size after the PSR-7 move.
        $tmp = @tempnam(sys_get_temp_dir(), 'elv');
        if ($tmp === false) {
            throw new UploadException('Не удалось создать временный файл на сервере.', 500);
        }
        try {
            try {
                $file->moveTo($tmp);
            } catch (\RuntimeException) {
                throw new UploadException('Не удалось записать временный файл на сервере.', 500);
            }
            clearstatcache(true, $tmp);
            $size = filesize($tmp);
            if ($size > self::LIMIT) {
                throw new UploadException('Размер файла превышает 20 МБ.', 413);
            }
            if (!$size || ($file->getSize() !== null && $size !== $file->getSize())) {
                throw new UploadException('Файл пуст или загружен не полностью.');
            }
            if ($image) {
                self::checkImage($tmp, $extension);
            } else {
                self::checkDocument($tmp, $extension);
            }
            $url = '/storage/' . ($folder === '' ? '' : $folder . '/');
            $directory = self::directory($parts, $url);

            $hash = hash_file('sha256', $tmp);
            $base = self::slug(pathinfo($name, PATHINFO_FILENAME));
            if ($base === '' || $base === 'blob' || self::reserved($base)) {
                $base = substr($hash, 0, 32);
            }
            return self::publish($tmp, $directory, $url, $base, $extension, $hash, $size);
        } finally {
            @unlink($tmp);
        }
    }

    private static function directory(array $parts, string $url): string
    {
        $directory = self::$directory ?? ROOT . '/public/storage';
        $parent = null;
        foreach (['', ...$parts] as $part) {
            if ($parent !== null) {
                $directory = $parent . '/' . $part;
            }
            clearstatcache(true, $directory);
            if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory))) {
                throw self::writeError($url);
            }
            $resolved = realpath($directory);
            if ($resolved === false || ($parent !== null && dirname($resolved) !== $parent)) {
                throw self::writeError($url);
            }
            $parent = $resolved;
        }
        return $parent;
    }

    private static function checkImage(string $tmp, string $extension): void
    {
        $info = @getimagesize($tmp);
        if (!$info || $info[2] !== self::IMAGES[$extension] || !$info[0] || !$info[1]) {
            throw new UploadException('Файл повреждён или формат изображения не совпадает с расширением.');
        }
        if ($info[0] * $info[1] > 40000000 || max($info[0], $info[1]) > 20000) {
            throw new UploadException('Слишком большое изображение. Максимум 40 Мп и 20 000 пикселей по стороне.');
        }
        $decoder = 'imagecreatefrom' . ($extension === 'jpg' ? 'jpeg' : $extension);
        if (!function_exists($decoder)) {
            throw new UploadException('Серверу требуется GD с поддержкой формата ' . strtoupper($extension) . '.', 500);
        }
        if (!@$decoder($tmp)) {
            throw new UploadException('Не удалось прочитать изображение. Проверьте целостность файла.');
        }
    }

    private static function checkDocument(string $tmp, string $extension): void
    {
        $mime = (self::DOCUMENTS + self::$additional)[$extension];
        $header = file_get_contents($tmp, false, null, 0, 8);
        $valid = match ($mime) {
            'application/pdf' => str_starts_with($header, '%PDF-')
                && str_contains(file_get_contents($tmp, false, null, max(0, filesize($tmp) - 1024)), '%%EOF'),
            'application/zip' => self::isZip($tmp),
            'text/plain' => self::isText($tmp),
            default => self::matchesMime($tmp, $mime),
        };
        if (!$valid) {
            throw new UploadException('Содержимое файла не соответствует его расширению.');
        }
    }

    private static function isText(string $tmp): bool
    {
        $text = file_get_contents($tmp);
        return mb_check_encoding($text, 'UTF-8') && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text);
    }

    private static function isZip(string $tmp): bool
    {
        if (!class_exists(\ZipArchive::class)) {
            return self::matchesMime($tmp, 'application/zip');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        $zip->close();
        return true;
    }

    private static function matchesMime(string $tmp, string $mime): bool
    {
        if (!class_exists(\finfo::class)) {
            throw new UploadException('Для проверки этого формата включите расширение PHP fileinfo.', 500);
        }
        return (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) === $mime;
    }

    private static function reserved(string $name): bool
    {
        return (bool) preg_match('/^(?:con|prn|aux|nul|com\d|lpt\d)$/iD', $name);
    }

    private static function slug(string $stem): string
    {
        $stem = strtr(mb_strtolower($stem), [
            'а'=>'a', 'б'=>'b', 'в'=>'v', 'г'=>'g', 'д'=>'d', 'е'=>'e', 'ё'=>'e', 'ж'=>'zh',
            'з'=>'z', 'и'=>'i', 'й'=>'y', 'к'=>'k', 'л'=>'l', 'м'=>'m', 'н'=>'n', 'о'=>'o',
            'п'=>'p', 'р'=>'r', 'с'=>'s', 'т'=>'t', 'у'=>'u', 'ф'=>'f', 'х'=>'kh', 'ц'=>'ts',
            'ч'=>'ch', 'ш'=>'sh', 'щ'=>'shch', 'ъ'=>'', 'ы'=>'y', 'ь'=>'', 'э'=>'e', 'ю'=>'yu', 'я'=>'ya',
        ]);
        return trim(substr(preg_replace('/[^a-z0-9_-]+/', '-', $stem), 0, 90), '-_');
    }

    private static function writeError(string $url): UploadException
    {
        return new UploadException("Не удалось записать файл в папку «{$url}». Проверьте права на запись и свободное место.", 500);
    }

    private static function publish(string $tmp, string $directory, string $url, string $base, string $extension, string $hash, int $size): string
    {
        // Exclusive creation protects existing files even when two workers choose the same name.
        for ($i = 0; $i < 1000; ++$i) {
            $name = $base . ($i ? "-$i" : '') . '.' . $extension;
            $path = $directory . '/' . $name;
            $out = @fopen($path, 'xb');
            if ($out === false) {
                if (is_link($path)) {
                    throw self::writeError($url);
                }
                if (!is_file($path)) {
                    throw self::writeError($url);
                }
                if (filesize($path) === $size && hash_file('sha256', $path) === $hash) {
                    return $url . $name;
                }
                continue;
            }
            $in = @fopen($tmp, 'rb');
            $written = $in ? @stream_copy_to_stream($in, $out) : false;
            if ($in) {
                fclose($in);
            }
            if (!@fclose($out) || $written !== $size) {
                @unlink($path);
                throw self::writeError($url);
            }
            return $url . $name;
        }
        throw new UploadException('Слишком много одноимённых файлов. Переименуйте файл.');
    }
}
