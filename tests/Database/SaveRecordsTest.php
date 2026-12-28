<?php

use Elveneek\ActiveRecord;
use Elveneek\AdminSave;
use Elveneek\AdminUpload;
use Elveneek\Uploads;
use Elveneek\DB;
use Elveneek\Exception\QueryException;
use Elveneek\InvalidRecords;
use Elveneek\SaveRecords;
use Elveneek\SessionsMiddleware;
use Nyholm\Psr7\ServerRequest;
use Symfony\Component\Process\Process;

// Some CLI installations ship pdo_sqlite but leave it disabled in php.ini.
// Load it only for this suite, leaving the developer's PHP configuration alone.
if (!extension_loaded('pdo_sqlite')) {
    it('runs the SaveRecords integration suite with the CLI SQLite driver', function () {
        $root = dirname(__DIR__, 2);
        $php = [PHP_BINARY, '-d', 'extension=pdo_sqlite'];
        $probe = new Process([...$php, '-r', 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'], $root);
        if ($probe->run() !== 0) {
            $this->markTestSkipped('Install pdo_sqlite to run the database suite.');
        }
        $suite = new Process([...$php, 'vendor/bin/pest', __FILE__, '--colors=never'], $root);
        $suite->mustRun();
        expect($suite->getOutput())->toContain('passed');
    });
    return;
}

require_once dirname(__DIR__, 2) . '/core/core.php';
require_once dirname(__DIR__, 2) . '/core/view/View.php';
require_once dirname(__DIR__, 2) . '/core/admin/AdminAuth.php';
require_once dirname(__DIR__, 2) . '/core/admin/Admin_session.php';

beforeEach(function () {
    $this->db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->db->exec('
        PRAGMA foreign_keys = ON;
        CREATE TABLE countries (id INTEGER PRIMARY KEY, title TEXT NOT NULL);
        CREATE TABLE manufacturers (id INTEGER PRIMARY KEY, country_id INTEGER REFERENCES countries, title TEXT);
        CREATE TABLE products (id INTEGER PRIMARY KEY, manufacturer_id INTEGER REFERENCES manufacturers, title TEXT NOT NULL);
        CREATE TABLE photos (
            id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products,
            image TEXT NOT NULL UNIQUE, title TEXT, sort INTEGER
        );
    ');
    DB::setConnection($this->db);
    DB::flushQueryLog();
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
});

function productWithPhotos(): array
{
    $photos = [];
    for ($i = 1; $i <= 10; ++$i) {
        $photos["new_photo-$i"] = [
            'image' => "/storage/folder/photo-$i.jpg",
            'title' => 'new_product',
            'product_id' => 'new_product',
            'sort' => $i,
        ];
    }
    return [
        'photos' => $photos,
        'products' => ['new_product' => ['manufacturer_id' => 'new_brand', 'title' => 'Bicycle']],
        'manufacturers' => ['new_brand' => ['country_id' => 'new_country', 'title' => 'Factory']],
        'countries' => ['new_country' => ['title' => 'Country']],
    ];
}

it('saves four levels in reverse order and returns every real ID including ten photos', function () {
    $this->db->exec("INSERT INTO countries VALUES (100, 'Existing'); INSERT INTO products VALUES (40, NULL, 'Old')");
    $ids = SaveRecords::call(productWithPhotos());
    expect($ids)->toHaveCount(13)
        ->and($ids['new_country'])->toBe(101)
        ->and($ids['new_product'])->toBe(41);

    $rows = $this->db->query('
        SELECT photos.*, products.manufacturer_id, manufacturers.country_id
        FROM photos JOIN products ON products.id = photos.product_id
        JOIN manufacturers ON manufacturers.id = products.manufacturer_id
        ORDER BY photos.sort
    ')->fetchAll(PDO::FETCH_ASSOC);
    expect($rows)->toHaveCount(10);
    foreach ($rows as $offset => $row) {
        $i = $offset + 1;
        expect($row['id'])->toBe($ids["new_photo-$i"])
            ->and($row['product_id'])->toBe($ids['new_product'])
            ->and($row['manufacturer_id'])->toBe($ids['new_brand'])
            ->and($row['country_id'])->toBe($ids['new_country'])
            ->and($row['title'])->toBe('new_product')
            ->and($row['image'])->toBe("/storage/folder/photo-$i.jpg");
    }
    expect($this->db->inTransaction())->toBeFalse();
});

it('rolls back earlier updates and all twelve inserts when the tenth photo violates a unique constraint', function () {
    $this->db->exec("INSERT INTO products VALUES (7, NULL, 'Original')");
    $data = productWithPhotos();
    $data['products'][7] = ['title' => 'Changed'];
    $data['photos']['new_photo-10']['image'] = $data['photos']['new_photo-1']['image'];
    expect(fn () => SaveRecords::call($data))->toThrow(QueryException::class, 'UNIQUE');

    $writes = array_column(DB::queryLog(), 'sql');
    expect(count(preg_grep('/^INSERT INTO /', $writes)))->toBe(12)
        ->and(count(preg_grep('/^UPDATE /', $writes)))->toBe(1)
        ->and($this->db->inTransaction())->toBeFalse()
        ->and($this->db->query('SELECT title FROM products')->fetchAll(PDO::FETCH_COLUMN))->toBe(['Original'])
        ->and(ActiveRecord::fromTable('products')->find(7)->firstOrFail()->title)->toBe('Original');
    foreach (['countries', 'manufacturers', 'photos'] as $table) {
        expect($this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn())->toBe(0);
    }
    // Same keys can be used again in a subsequent request on the same worker.
    expect(SaveRecords::call(productWithPhotos()))->toHaveCount(13);
});

it('updates existing children to point at new parents, preserving numeric links and ordinary text', function () {
    $this->db->exec("INSERT INTO products VALUES (3, NULL, 'Old');
        INSERT INTO photos (id, product_id, image) VALUES (9, 3, '/storage/original.jpg')");
    $ids = SaveRecords::call([
        'photos' => [
            9 => ['product_id' => 'new_product', 'title' => 'new_product'],
            'new_extra' => ['product_id' => '3', 'image' => '/storage/sdasdasd.jpg'],
        ],
        'products' => ['new_product' => ['title' => 'Another']],
    ]);
    expect($ids)->toHaveCount(2)
        ->and($this->db->query('SELECT product_id FROM photos WHERE id = 9')->fetchColumn())->toBe($ids['new_product'])
        ->and($this->db->query('SELECT title FROM photos WHERE id = 9')->fetchColumn())->toBe('new_product')
        ->and($this->db->query('SELECT product_id FROM photos WHERE id != 9')->fetchColumn())->toBe(3)
        ->and(SaveRecords::call(['photos' => [9 => ['title' => 'Updated']]]))->toBe([])
        ->and($this->db->query('SELECT COUNT(*) FROM photos')->fetchColumn())->toBe(2);
});

it('never creates records for missing numeric IDs or alters the schema for unknown fields', function () {
    expect(fn () => SaveRecords::call(['products' => ['new_a' => ['title' => 'A'], 1 => ['title' => 'B']]]))
        ->toThrow(InvalidRecords::class)
        ->and(fn () => SaveRecords::call(['products' => ['new_a' => ['missing' => 'test']]]))
        ->toThrow(InvalidRecords::class)
        ->and($this->db->query('SELECT COUNT(*) FROM products')->fetchColumn())->toBe(0)
        ->and(array_keys(ActiveRecord::schemaColumns('products')))->not->toContain('missing');
});

it('uses a savepoint inside an outer transaction and respects its rollback', function () {
    expect(fn () => DB::transaction(function () {
        $ids = SaveRecords::call(productWithPhotos());
        expect($ids)->toHaveCount(13)->and($this->db->inTransaction())->toBeTrue();
        throw new RuntimeException('outer rollback');
    }))->toThrow(RuntimeException::class, 'outer rollback');
    expect($this->db->query('SELECT COUNT(*) FROM photos')->fetchColumn())->toBe(0)
        ->and($this->db->query('SELECT COUNT(*) FROM products')->fetchColumn())->toBe(0);
});

it('rolls a failed batch back to its savepoint and lets the outer transaction continue', function () {
    DB::transaction(function () {
        $this->db->exec("INSERT INTO products VALUES (7, NULL, 'Before batch')");
        $data = productWithPhotos();
        $data['products'][7] = ['title' => 'Inside failed batch'];
        $data['photos']['new_photo-10']['image'] = $data['photos']['new_photo-1']['image'];

        expect(fn () => SaveRecords::call($data))->toThrow(QueryException::class, 'UNIQUE')
            ->and($this->db->inTransaction())->toBeTrue()
            ->and($this->db->query('SELECT title FROM products')->fetchAll(PDO::FETCH_COLUMN))->toBe(['Before batch']);
        $this->db->exec("INSERT INTO products VALUES (8, NULL, 'After batch')");
    });

    expect($this->db->inTransaction())->toBeFalse()
        ->and($this->db->query('SELECT title FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))
        ->toBe(['Before batch', 'After batch']);
    foreach (['countries', 'manufacturers', 'photos'] as $table) {
        expect($this->db->query("SELECT COUNT(*) FROM $table")->fetchColumn())->toBe(0);
    }
});

it('uploads multiple photos before the product exists, then saves only their paths with the new parent', function () {
    $this->db->exec("CREATE TABLE admin_sessions (id INTEGER PRIMARY KEY, sid TEXT, is_active INTEGER, login TEXT);
        INSERT INTO admin_sessions VALUES (1, 'editor-key', 1, 'editor'), (2, 'expired', 0, 'old')");
    $app = new class extends ElveneekCore {
        public function __construct()
        {
            self::$instance = $this;
            $this->adminAuth = new AdminAuth();
            $this->currentIncludedFilename = __FILE__;
            $this->middlewaresCollection = [new SessionsMiddleware($this), $this];
            $this->post('/admin/upload/image', AdminUpload::image(...));
            $this->post('/admin/upload/file', AdminUpload::file(...));
            $this->post('/admin/save', AdminSave::handle(...));
        }
    };
    $root = sys_get_temp_dir() . '/elve-' . bin2hex(random_bytes(8));
    Uploads::setDirectory($root);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC');
    $post = static function ($kind, $filename, $bytes, $key = 'editor-key') use ($app) {
        $file = new Nyholm\Psr7\UploadedFile(Nyholm\Psr7\Stream::create($bytes), strlen($bytes), UPLOAD_ERR_OK, $filename);
        $request = (new ServerRequest('POST', '/admin/upload/' . $kind, ['X-Elveneek-Upload' => '1']))
            ->withCookieParams($key ? ['ELVSID' => $key] : [])->withParsedBody(['folder' => 'products'])
            ->withUploadedFiles(['file' => $file]);
        $response = $app->dispachAll($request);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    };
    try {
        $data = ['products' => ['new_p' => ['title' => 'Bike']]];
        for ($i = 1; $i <= 10; ++$i) {
            [$code, $result] = $post('image', "photo-$i.png", $png);
            expect($code)->toBe(200)->and($result)->toBe(['path' => "/storage/products/photo-$i.png"])
                ->and(file_get_contents("$root/products/photo-$i.png"))->toBe($png);
            $data['photos']["new_$i"] = ['product_id' => 'new_p', 'sort' => $i, 'image' => $result['path']];
        }
        expect($this->db->query('SELECT COUNT(*) FROM products')->fetchColumn())->toBe(0)
            ->and($this->db->query('SELECT COUNT(*) FROM photos')->fetchColumn())->toBe(0)
            ->and($post('file', 'guide.txt', 'ok')[0])->toBe(200)
            ->and($post('image', 'fake.png', 'fake')[0])->toBe(422)
            ->and($post('file', 'test.php', 'code')[0])->toBe(422)
            ->and($post('image', 'guest.png', $png, null)[0])->toBe(403)
            ->and($post('file', 'guest.txt', 'ok', 'expired')[0])->toBe(403)
            ->and(scandir("$root/products"))->toHaveCount(13);

        $save = (new ServerRequest('POST', '/admin/save', ['Content-Type' => 'application/json'], json_encode(compact('data'))))
            ->withCookieParams(['ELVSID' => 'editor-key']);
        $response = $app->dispachAll($save);
        $ids = json_decode((string) $response->getBody(), true)['ids'];
        $photos = $this->db->query('SELECT * FROM photos ORDER BY sort')->fetchAll(PDO::FETCH_ASSOC);
        expect($response->getStatusCode())->toBe(200)->and($ids)->toHaveCount(11)
            ->and(array_column($photos, 'product_id'))->toBe(array_fill(0, 10, $ids['new_p']))
            ->and(array_column($photos, 'image'))->toBe(array_column($data['photos'], 'image'));
    } finally {
        Uploads::setDirectory(null);
        if (is_dir("$root/products")) {
            foreach (glob("$root/products/*") as $path) unlink($path);
            rmdir("$root/products");
        }
        if (is_dir($root)) rmdir($root);
        ElveneekCore::$instance = false;
        View::$routesPaths = [];
    }
});

it('serves JSON for an authorized admin and keeps write permissions scoped to each request', function () {
    $this->db->exec("CREATE TABLE admin_sessions (id INTEGER PRIMARY KEY, sid TEXT, is_active INTEGER, login TEXT);
        INSERT INTO admin_sessions VALUES (1, 'fixture-session', 1, 'editor')");
    $app = new class extends ElveneekCore {
        public function __construct()
        {
            self::$instance = $this;
            $this->adminAuth = new AdminAuth();
            $this->currentIncludedFilename = __FILE__;
            $this->middlewaresCollection = [new SessionsMiddleware($this), $this];
            $this->post('/admin/save', AdminSave::handle(...));
        }
    };
    $app->adminWriteFields = [
        'products' => ['title'],
        'photos' => ['image', 'product_id', 'title', 'sort'],
    ];
    $app->validateAdminRecord = static function ($table, $key, $fields) {
        if ($table === 'products' && empty($fields['title'])) {
            return ['title' => 'Введите название.'];
        }
        return [];
    };
    $post = static function (string $body, bool $guest = false, string $type = 'application/json; charset=utf-8') use ($app) {
        $request = new ServerRequest('POST', '/admin/save', ['Content-Type' => $type], $body);
        $response = $app->dispachAll($guest ? $request : $request->withCookieParams(['ELVSID' => 'fixture-session']));
        expect($response->getHeaderLine('Content-Type'))->toStartWith('application/json');
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
    };
    try {
        $batch = productWithPhotos();
        $batch['products']['new_product'] = ['title' => ''];
        unset($batch['countries'], $batch['manufacturers']);
        [$status, $result] = $post(json_encode(['data' => $batch]));
        expect($status)->toBe(422)
            ->and($result['errors']['products']['new_product']['title'])->toBe('Введите название.')
            ->and($this->db->query('SELECT COUNT(*) FROM products')->fetchColumn())->toBe(0);

        $batch['products']['new_product']['title'] = 'Valid';
        [$status, $result] = $post(json_encode(['data' => $batch]));
        expect($status)->toBe(200)
            ->and($result['success'])->toBeTrue()
            ->and($result['ids'])->toHaveCount(11)
            ->and($this->db->query('SELECT COUNT(*) FROM photos')->fetchColumn())->toBe(10);

        $id = $result['ids']['new_product'];
        $edit = json_encode(['data' => ['products' => [$id => ['title' => 'Edited']]]]);
        expect($post($edit, guest: true)[0])->toBe(403)
            ->and($this->db->query('SELECT title FROM products')->fetchColumn())->toBe('Valid')
            ->and($post($edit))->toBe([200, ['success' => true, 'ids' => []]])
            ->and($this->db->query('SELECT title FROM products')->fetchColumn())->toBe('Edited')
            ->and($post('{"data":{"products":{"1":{"manufacturer_id":2}}}}')[0])->toBe(422)
            ->and($post('{"data":{"admin_sessions":{"1":{"login":"test"}}}}')[0])->toBe(422)
            ->and($post('{')[0])->toBe(400)
            ->and($post('{}')[0])->toBe(400)
            ->and($post('{}', type: 'text/plain')[0])->toBe(415);
    } finally {
        ElveneekCore::$instance = false;
        View::$routesPaths = [];
    }
});
