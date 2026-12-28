<?php

use Elveneek\UploadException;
use Elveneek\Uploads;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;

function sampleUpload(string $name, string $contents, string $type = 'image/jpeg'): UploadedFile
{
    return new UploadedFile(Stream::create($contents), strlen($contents), UPLOAD_ERR_OK, $name, $type);
}

beforeEach(function () {
    $this->storage = sys_get_temp_dir() . '/elv-test-' . bin2hex(random_bytes(8));
    Uploads::setDirectory($this->storage);
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
});

afterEach(function () {
    Uploads::clear();
    if (!is_dir($this->storage)) return;
    $files = new RecursiveDirectoryIterator($this->storage, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($this->storage);
});

it('keeps the original bytes, transliterates names, reuses identical files and never overwrites a collision', function () {
    $second = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAEAAAFAAKgUGx4AAAAAElFTkSuQmCC');
    $store = fn ($bytes) => Uploads::image(sampleUpload('Красное кресло.PNG', $bytes), 'products/main');
    $url = '/storage/products/main/krasnoe-kreslo.png';
    expect($store($this->png))->toBe($url)
        ->and($store($this->png))->toBe($url)
        ->and($store($second))->toBe('/storage/products/main/krasnoe-kreslo-1.png')
        ->and($store($second))->toBe('/storage/products/main/krasnoe-kreslo-1.png')
        ->and(file_get_contents($this->storage . '/products/main/krasnoe-kreslo.png'))->toBe($this->png)
        ->and(scandir($this->storage . '/products/main'))->toHaveCount(4)
        ->and(Uploads::image(sampleUpload('blob.png', $this->png)))->toMatch('~^/storage/[a-f0-9]{32}\.png$~');
});

it('preserves the original bytes of each supported image format', function (string $extension) {
    $write = 'image' . $extension;
    if (!function_exists($write)) {
        $this->markTestSkipped("GD does not support $extension");
    }
    $image = imagecreatetruecolor(8, 8);
    ob_start();
    try {
        $write($image);
        $bytes = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $path = Uploads::image(sampleUpload("original.$extension", $bytes));
    expect($path)->toBe("/storage/original.$extension")
        ->and(file_get_contents($this->storage . "/original.$extension"))->toBe($bytes);
})->with(['jpeg', 'png', 'gif', 'webp', 'avif']);

it('checks image bytes and extension even with a convincing client MIME type', function (string $name, string $kind) {
    $bytes = match ($kind) {
        'png' => $this->png,
        'truncated' => substr($this->png, 0, 33),
        default => '<svg onload="alert(1)"/>',
    };
    expect(fn () => Uploads::image(sampleUpload($name, $bytes, 'image/png')))->toThrow(UploadException::class)
        ->and(file_exists($this->storage))->toBeFalse();
})->with([
    ['fake.png', 'svg'], ['bad.png', 'truncated'], ['cover.jpg', 'png'],
    ['cover.png.php', 'png'], ['cover.svg', 'svg'], ['cover', 'png'], ['style.html', 'png'],
]);

it('rejects invalid folders before creating directories', function ($folder) {
    expect(fn () => Uploads::file(sampleUpload('ok.txt', 'ok'), $folder))->toThrow(UploadException::class)
        ->and(file_exists($this->storage))->toBeFalse();
})->with(['..', 'a/../b', '/absolute', 'folder/', 'a//b', 'C:\tmp', 'a\b', '.hidden', '%2e%2e', "a\0b", 'aux']);

it('accepts documents and extensible text types but rejects disguised or executable files', function () {
    expect(Uploads::file(sampleUpload('readme.txt', 'Привет')))->toBe('/storage/readme.txt')
        ->and(Uploads::file(sampleUpload('guide.pdf', "%PDF-1.7\n%%EOF"), 'manuals'))->toBe('/storage/manuals/guide.pdf')
        ->and(fn () => Uploads::file(sampleUpload('guide.pdf', 'not a pdf', 'application/pdf')))->toThrow(UploadException::class)
        ->and(fn () => Uploads::file(sampleUpload('image.txt', $this->png, 'text/plain')))->toThrow(UploadException::class)
        ->and(fn () => Uploads::file(sampleUpload('bad.zip', 'invalid')))->toThrow(UploadException::class)
        ->and(fn () => Uploads::file(sampleUpload('code.php', 'code')))->toThrow(UploadException::class)
        ->and(fn () => Uploads::allowFile('php', 'text/plain'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Uploads::allowFile('svg', 'image/svg+xml'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Uploads::file(sampleUpload('lamp.ies', 'IESNA')))->toThrow(UploadException::class);
    Uploads::allowFile('ies', 'text/plain');
    expect(Uploads::file(sampleUpload('lamp.ies', 'IESNA')))->toBe('/storage/lamp.ies')
        ->and(Uploads::accept(false))->toContain('.ies')
        ->and(fn () => Uploads::image(sampleUpload('lamp.ies', 'IESNA')))->toThrow(UploadException::class);
});

it('verifies registered MIME types on the server and fails closed if fileinfo is unavailable', function () {
    Uploads::allowFile('pic', 'image/png');
    $file = sampleUpload('example.pic', $this->png, 'application/octet-stream');
    if (!extension_loaded('fileinfo')) {
        expect(fn () => Uploads::file($file))->toThrow(UploadException::class, 'fileinfo');
        return;
    }
    expect(Uploads::file($file))->toBe('/storage/example.pic')
        ->and(fn () => Uploads::file(sampleUpload('bad.pic', 'plain text', 'image/png')))
        ->toThrow(UploadException::class, 'Содержимое');
});

it('reports transport, size and storage failures without leaking local paths', function () {
    $partial = new UploadedFile('', 0, UPLOAD_ERR_PARTIAL);
    $large = new UploadedFile(Stream::create('x'), 21 * 1024 * 1024, UPLOAD_ERR_OK, 'big.txt');
    expect(fn () => Uploads::image($partial))->toThrow(UploadException::class, 'не полностью')
        ->and(fn () => Uploads::file($large))->toThrow(UploadException::class, '20 МБ');
    mkdir($this->storage);
    file_put_contents($this->storage . '/blocked', 'existing');
    try {
        Uploads::file(sampleUpload('ok.txt', 'text'), 'blocked');
        $this->fail('Storage error expected');
    } catch (UploadException $error) {
        expect($error->status)->toBe(500)
            ->and($error->getMessage())->toContain('/storage/blocked/', 'права')->not->toContain($this->storage)
            ->and(file_get_contents($this->storage . '/blocked'))->toBe('existing');
    }
});
