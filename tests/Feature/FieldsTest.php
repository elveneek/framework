<?php

use Elveneek\ActiveRecord;
use Elveneek\AdminMenu;
use Elveneek\Controls;
use Elveneek\Form;
use Elveneek\SimpleControl;
use Nyholm\Psr7\ServerRequest;

require_once dirname(__DIR__, 2) . '/core/view/View.php';
require_once dirname(__DIR__, 2) . '/core/view/boostrap.php';
require_once dirname(__DIR__, 2) . '/core/core.php';

beforeEach(function () {
    $this->previousApp = ElveneekCore::$instance ?? false;
    ElveneekCore::$instance = false;
    $this->views = dirname(__DIR__) . '/fixtures/forms';
    View::setTemplateRoot($this->views);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->views)) as $file) {
        if ($file->getExtension() === 'html') {
            View::addTemplate($file->getPathname());
        }
    }
    require ELVENEEKROOT . 'core/admin/controls/register.php';
    foreach (glob($this->views . '/admin/controls/*Control.php') as $class) {
        require_once $class;
    }
    require $this->views . '/admin/controls/register.php';
});

afterEach(function () {
    Controls::clear();
    AdminMenu::clear();
    ElveneekCore::$instance = $this->previousApp;
    View::$compiledTemplatesRegistry = [];
    View::$registeredTempates = [];
    View::$compileTemplates = [];
    View::$routesPaths = [];
    View::setTemplateRoot('');
});

it('renders multiline fields with literal labels, hints and escaped values for one record', function () {
    $form = Form::record('products', 23, [
        'title' => 'A & "B"',
        'text' => '</textarea><script>alert(1)</script>',
        'price' => 0,
        'active' => '1',
    ]);

    $html = View::partial('/fields/products/edit', compact('form'));
    expect($html)->toContain(
        '<h2>Product details</h2>',
        'Название &quot;товара&quot; &amp; артикул',
        'Кратко &lt; 100 символов',
        'name="data[products][23][title]" value="A &amp; &quot;B&quot;"',
        'name="data[products][23][text]">&lt;/textarea&gt;&lt;script&gt;alert(1)&lt;/script&gt;</textarea>',
        'type="number" aria-label="Цена со скидкой" name="data[products][23][price]" value="0"',
        'name="data[products][23][active]" value="0"',
        'name="data[products][23][active]" value="1" checked',
    )->not->toContain('<fields', '<form', '/admin/save', '<script>');

    $blank = View::partial('/fields/products/edit', ['form' => Form::record('products', 'new_a')]);
    expect($blank)->toContain('name="data[products][new_a][title]" value=""')
        ->not->toContain('[23]', ' checked', 'A &amp;');
});

it('supports independent forms, conditional PHP and fresh handler data per field and render', function () {
    $form = new Form(['title' => 'New', 'prefix' => 'A&B', 'code' => 5, 'label' => 8]);
    $html = View::partial('/custom', ['form' => $form, 'extra' => true]);
    expect($html)->toContain(
        '<form method="post" action="/custom">',
        'Product details',
        'name="title" value="New"',
        '<b data-name="code">Код товара:A&amp;B-5/A | B</b>',
        '<b data-name="label">Марка:A&amp;B-8/</b>',
    )->not->toContain('/admin/save', 'data[');

    $params = ['form' => new Form(['prefix' => 'B', 'code' => 0, 'label' => 1], 'filters')];
    expect(View::partial('/custom', $params + ['extra' => true]))
        ->toContain('<b data-name="filters[code]">Код товара:B-0/A | B</b>')
        ->and(View::partial('/custom', ['extra' => false]))->not->toContain('<b ');
});

it('keeps form names and values together through nested loops and restores the display context', function () {
    $app = new class extends ElveneekCore {
        public function __construct() {}
    };
    ElveneekCore::$instance = $app;
    $app->locals = ['this' => ['title' => 'Original']];
    $form = Form::record('products', 23, (object) ['title' => 'Product']);
    $photos = [
        (object) ['table' => 'photos', 'id' => 8, 'title' => 'Photo', 'translations' => [
            ['table' => 'translations', 'id' => 5, 'title' => 'RU'],
            ['table' => 'translations', 'id' => 6, 'title' => 'EN'],
        ]],
        ['table' => 'photos', 'id' => 'new_x', 'title' => 'Other', 'translations' => []],
    ];

    $result = View::partial('/nested', compact('form', 'photos'));
    $product = 'data[products][23][title]=Product;';
    $photo = 'data[photos][8][title]=Photo;';
    $other = 'data[photos][new_x][title]=Other;';
    expect(preg_replace('/\s+/', '', $result))->toBe(
        $product . $photo
        . 'data[translations][5][title]=RU;' . $photo . $product . 'RU;'
        . 'data[translations][6][title]=EN;' . $photo . $product . 'EN;'
        . 'Photo;' . $photo . $other . 'Other;' . $other . $product . 'Original;'
    )->and($app->locals)->toBe(['this' => ['title' => 'Original']]);
});

it('accepts a model, a prepared form or ordinary values as an explicit source', function () {
    $model = ActiveRecord::fromTable('photos')->new(['id' => 12, 'title' => 'A&B']);
    foreach ([
        [$model, 'data[photos][12][title]=A&amp;B;'],
        [new Form(['title' => 'B'], 'items[0]'), 'items[0][title]=B;'],
        [(object) ['title' => 'C'], 'title=C;'],
        [['title' => 'D'], 'title=D;'],
    ] as [$item, $expected]) {
        expect(trim(View::partial('/explicit', compact('item'))))->toBe($expected);
    }
});

it('rejects a missing explicit context instead of falling back to the main record', function () {
    $form = Form::record('products', 23);
    expect(fn () => View::partial('/explicit', ['form' => $form]))
        ->toThrow(InvalidArgumentException::class, 'Expected a Form')
        ->and(fn () => View::partial('/explicit', ['item' => ['table' => 'photos']]))
        ->toThrow(InvalidArgumentException::class, 'Missing row id');
});

it('leaves PHP strings, ordinary tags and literal text alone', function () {
    $html = View::partial('/literal');
    expect($html)->toContain(
        '<fields>small name Literal</fields>',
        '<fieldset>',
        'L&#039;été &amp; $name',
        '&quot;текст&quot; &lt;b&gt; &amp; &#039;пример&#039; {{name label}} {title|h}',
    )->not->toContain('missing control');
});

it('requires explicit registration even for built-ins and ignores coincidentally named templates', function () {
    $form = new Form(['title' => 'Example']);
    View::setTemplateRoot($this->views . '/plugins/fancy/templates');
    expect(View::hasTemplate('/small.html'))->toBeTrue()
        ->and($form->field('small', 'title'))->toContain('type="text"');

    Controls::clear();
    View::setTemplateRoot($this->views);
    expect(View::hasTemplate('/admin/controls/price.html'))->toBeTrue();
    foreach (['small', 'big', 'date', 'checkbox', 'price'] as $name) {
        expect(fn () => $form->field($name, 'title'))->toThrow(InvalidArgumentException::class, "Unknown control '$name'");
    }
    Controls::add('small', SimpleControl::class, '../fixtures/forms/plugins/fancy/templates/small.html');
    expect($form->field('small', 'title', 'Name'))->toContain('<em>Name=Example');
});

it('overrides display defaults only for the current field in a compiled template', function () {
    foreach (['First', 'Second'] as $original) {
        $form = Form::record('products', 23, ['title' => $original, 'active' => true]);
        $html = View::partial('/overrides', compact('form'));
        expect($html)->toContain(
            'Запрос', 'Новая подсказка',
            'type="search" class="form-control" name="q" value="A &amp; &quot;B&quot;"',
            'name="data[products][23][title]" value=""',
            'name="data[products][23][title]" value="0"',
            'name="data[products][23][title]" value="' . $original . '"',
        )->not->toContain('Старая подсказка', 'Заголовок', ' checked')
            ->and(substr_count($html, 'type="search"'))->toBe(1)
            ->and($form->record['title'])->toBe($original);
    }
});

it('honors explicit falsey values without reading the model and protects the field context', function () {
    $model = new class {
        public int $reads = 0;
        public function __get(string $field): string
        {
            $this->reads++;
            return $field . ' from model';
        }
    };
    $form = new Form($model, 'filters');
    foreach ([null, false, '', 0, '0'] as $value) {
        expect(trim($form->field('pair', 'q', meta: ['value' => $value])))
            ->toBe('filters[q]=' . $value . ';');
    }
    expect($model->reads)->toBe(0);
    $meta = ['record' => ['q' => 'different'], 'form' => null, 'field' => 'other', 'meta' => 1];
    expect(trim($form->field('pair', 'q', meta: $meta)))->toBe('filters[q]=q from model;')
        ->and($model->reads)->toBe(1);
});

it('uses the latest class and template even after compiling the parent view', function () {
    require_once $this->views . '/plugins/fancy/FancyControl.php';
    $form = new Form(['title' => 'Example']);
    $render = fn () => View::partial('/custom', ['form' => $form, 'extra' => false]);
    $template = $this->views . '/plugins/fancy/templates/small.html';
    $original = $render();
    expect($original)->toContain('type="text"', 'name="title" value="Example"');

    Controls::add('fancy_small', Tests\Forms\FancyControl::class, $template);
    expect($render())->toBe($original)
        ->and($form->field('fancy_small', 'title'))->toContain('<em>Fancy title=Example');

    Controls::add('small', Tests\Forms\FancyControl::class, $template);
    expect($render())->toContain('<em>Fancy Заголовок=Example')->not->toContain('type="text"');
    expect($form->field('date', 'day'))->toContain('type="date"')->not->toContain('Fancy');
    Controls::add('small', SimpleControl::class, $template);
    expect($render())->toContain('<em>Заголовок=Example')->not->toContain('Fancy');
    require ELVENEEKROOT . 'core/admin/controls/register.php';
    expect($render())->toBe($original)
        ->and($form->field('fancy_small', 'title'))->toContain('<em>Fancy title=Example');
});

it('passes positional and named arguments to controls and resets metadata on each render', function () {
    $form = Form::record('products', 23, [
        'categories' => [1 => 'A & B', 2 => 'C < D'], 'category_id' => '2',
        'brands' => [5 => 'First', 9 => 'Second'], 'brand_id' => 5,
    ]);
    $html = View::partial('/choices', compact('form'));
    expect($html)->toContain(
        '<label>Категория',
        '<select name="data[products][23][category_id]">',
        '<option value="1">A &amp; B</option>',
        '<option value="2" selected>C &lt; D</option>',
        '<label>Основной &quot;бренд&quot; | марка',
        '<select name="data[products][23][brand_id]">',
        '<option value="">Не выбрано | A &amp; B</option>',
        '<option value="5" selected>First</option>',
        '<small>Подсказка | к полю</small>',
        'Название товара',
    )->and(substr_count($html, ' selected'))->toBe(2)
        ->and(substr_count($html, 'Не выбрано'))->toBe(1);

    $blank = Form::record('products', 'new_a', ['categories' => [], 'brands' => [2 => 'New']]);
    expect(View::partial('/choices', ['form' => $blank]))
        ->toContain('data[products][new_a][category_id]', '<option value="2">New</option>')
        ->not->toContain(' selected', 'C &lt; D', '[23]');
});

it('uses the same metadata contract from PHP and preserves literal strings in compiled declarations', function () {
    $form = new Form(['categories' => [4 => 'Name'], 'category_id' => 4]);
    $html = $form->field('select_table', 'category_id', 'Category', meta: ['categories', 'placeholder' => '<Choose>']);
    expect($html)->toContain('&lt;Choose&gt;', '<option value="4" selected>Name</option>');

    $line = <<<'FIELDS'
price cost "Цена" usd "per item" precision: 2 prompt: "0" text: "$value {name} | x=y" empty: ""
FIELDS;
    $php = (new \Elveneek\FieldsCompiler())('', $line);
    expect($php)->toContain(var_export([
        1 => ['price', [
            'cost', 'Цена', 'usd', 'per item', 'precision' => '2', 'prompt' => '0', 'text' => '$value {name} | x=y', 'empty' => '',
        ]],
    ], true));
});

it('can infer controls from column metadata without fetching data or rendering keys and binary values', function () {
    $form = Form::record('products', 23, ['active' => '0', 'day' => '2026-02-02']);
    $html = $form->autoFields([
        'id' => [],
        'uuid' => ['flags' => ['primary_key']],
        'image' => ['native_type' => 'BLOB', 'flags' => ['binary']],
        'title' => ['native_type' => 'VAR_STRING'],
        'day' => ['native_type' => 'DATE'],
        'active' => ['native_type' => 'TINY', 'len' => 1],
        'sort' => ['native_type' => 'TINY', 'len' => 3],
        'description' => ['native_type' => 'BLOB'],
    ]);
    expect($html)->toContain(
        'type="text" class="form-control" name="data[products][23][title]"',
        'type="date" class="form-control" name="data[products][23][day]" value="2026-02-02"',
        'type="checkbox" class="form-check-input" name="data[products][23][active]"',
        'type="text" class="form-control" name="data[products][23][sort]"',
        '<textarea class="form-control" rows="5" name="data[products][23][description]"',
    )->not->toContain('[id]', '[uuid]', '[image]', ' checked');
});

it('reports malformed declarations while compiling the template', function (string $source, string $message) {
    expect(fn () => View::compileTemplateStringtoPHPString($source))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['<fields>', 'Unpaired directive'],
    ['</fields>', 'Unpaired directive'],
    ['<fields $item->get()>small title</fields>', 'Expected a variable'],
    ['<fields $item()></fields>', 'Expected a variable'],
    ["<fields>\nsmall title\nbroken \"oops\n</fields>", 'Invalid <fields> line 3'],
    ['<fields>../small title</fields>', 'Invalid <fields> line'],
    ['<fields>choice "Unclosed field options</fields>', 'Invalid <fields> line'],
    ['<fields>choice id "Title"bad options</fields>', 'Invalid <fields> line'],
    ['<fields>choice id "Title" options key: "unclosed</fields>', 'Invalid <fields> line'],
    ['<fields>choice id "Title" options key:</fields>', 'missing value'],
    ['<fields>choice id "Title" key: other: 1</fields>', 'missing value'],
    ['<fields>choice id "Title" key: value more</fields>', 'positional argument after named'],
    ['<fields>choice id "Title" key: a key: b</fields>', 'Duplicate argument'],
    ['<fields><fields>small title</fields></fields>', 'Invalid <fields> line'],
]);

it('distinguishes a quoted currency: from an argument name and exposes all original words to HTML', function () {
    $form = new Form([], 'filters');
    $raw = json_decode(View::partial('/arguments', compact('form')), true, flags: JSON_THROW_ON_ERROR);
    expect($raw)->toBe([
        'probe', 'image', 'currency:', null, 'Х: фото', 'currency:', 'currency:',
        ['Путь к фото', 'currency:', 12, 'filters[image]', 'currency:'],
        [
            'probe', 'image', 'Путь к фото', 'currency:', 'x = y', 'A "B" \z', '', 'две  строки', 'A|B',
            'currency' => 'руб.', 'value' => 'Х: фото', 'extra' => 'currency:', 'size' => '12',
        ],
    ]);
});

it('keeps the 300th positional argument and never invents named values when the record supplies defaults', function () {
    $form = new Form(['title' => 'From record']);
    $args = ['title', 'Caption', 'Third', '10', ...range(5, 300), 'extra' => 'other'];
    $html = $form->fields([['probe', $args]]);
    $result = json_decode($html, true, flags: JSON_THROW_ON_ERROR);
    expect($result[2])->toBe('Third')->and($result[3])->toBe(300)
        ->and($result[5])->toBe('other')->and($result[8])->not->toHaveKey('value');
    $next = json_decode($form->fields([['probe', ['title', 'Next']]]), true, flags: JSON_THROW_ON_ERROR);
    expect($next[7])->toBe(['Next', 'default', 5, 'title', null])
        ->and($next[8])->toBe(['probe', 'title', 'Next']);
});

it('resolves related tables consistently with saving and only applies overrides for the owning table', function () {
    $form = Form::record('photos', 42);
    expect($form->relatedTable('category_id'))->toBe('categories')
        ->and($form->relatedTable('product_id'))->toBe('products')
        ->and($form->relatedTable('title'))->toBeNull();
    $app = new class extends ElveneekCore {
        public function __construct() {}
    };
    ElveneekCore::$instance = $app;
    $app->adminRelations['photos.product_id'] = 'catalog_products';
    expect($form->relatedTable('product_id'))->toBe('catalog_products')
        ->and(Form::record('orders', 42)->relatedTable('product_id'))->toBe('products');
});

it('renders variadic options, escapes attributes and scopes nested conditions to the current record', function () {
    $form = Form::record('products', 'new_a', ['layout' => 0, 'body' => '<a>']);
    $html = View::partial('/branch', compact('form'));
    expect($html)->toContain(
        'Изображение и HTML', 'name="data[products][new_a][layout]"',
        '<option value="">Выбор</option>', '<option value="html">HTML</option>',
        '<option value="image_link">Картинка со ссылкой</option>', '<option value="SVG">SVG</option>',
        '<option value="0" selected>Нет</option>', '<option value="x&lt;y">A &amp; B</option>',
        '<option value="more">Скобки (в тексте)</option>', 'Выберите формат',
        'data-show-if="data[products][new_a][layout]" data-expected="html" data-mode="omit" hidden disabled',
        'data-expected="image_link" data-mode="omit" hidden disabled',
        'data-show-if="data[products][new_a][advanced]" data-expected="1" data-mode="hide" hidden>',
        'rows="8" data-mode="html"', 'placeholder="https://example.org/?a=1&amp;b=2"',
    )->and(substr_count($html, '</fieldset>'))->toBe(3)
        ->and(substr_count($html, 'name="data[products][new_a][body]"'))->toBe(2)
        ->and(substr_count($html, '<option '))->toBe(7);
    $changed = View::partial('/branch', ['form' => Form::record('photos', 25, ['layout' => 'image_link'])]);
    expect($changed)->toContain('<option value="image_link" selected>', 'data[photos][25][layout]')
        ->not->toContain('[new_a]', 'value="0" selected');
});

it('supports hundreds of select options and excludes named overrides from the choices', function () {
    $args = ['status', 'Status'];
    foreach (range(1, 350) as $i) $args[] = "Label $i(id_$i)";
    $html = (new Form())->fields([['select', $args + ['value' => 'id_300', 'name' => 'custom', 'other' => 'x']]]);
    expect(substr_count($html, '<option '))->toBe(350)
        ->and($html)->toContain('name="custom"', '<option value="id_300" selected>Label 300</option>', 'Label 350')
        ->and(substr_count($html, ' selected'))->toBe(1);
});

it('validates fields and native parameters at render time and names the offending line', function () {
    $form = new Form();
    expect(fn () => $form->fields([3 => ['small', ['image path', 'name']]]))
        ->toThrow(InvalidArgumentException::class, 'line 3 (small)')
        ->and(fn () => $form->fields([4 => ['probe', ['title']]]))
        ->toThrow(InvalidArgumentException::class, 'line 4 (probe)')
        ->and(fn () => $form->fields([['show_if', ['flag', '1', 'delete_forever']]]))
        ->toThrow(InvalidArgumentException::class, 'hide or omit');
});

it('reports unknown controls and rejects path traversal through the PHP API', function () {
    $form = new Form();
    expect(fn () => $form->field('unknown', 'title'))->toThrow(InvalidArgumentException::class, 'unknown')
        ->and(fn () => $form->field('../big', 'text'))->toThrow(InvalidArgumentException::class, 'Invalid control');
});

it('passes form context to the handler and cleans up errors from preparation', function () {
    $form = new Form(['title' => 'A & B'], 'filters');
    $level = ob_get_level();
    expect(fn () => View::partial('/prepared', ['form' => $form, 'broken' => true]))
        ->toThrow(UnexpectedValueException::class, 'Missing value for missing')
        ->and(ob_get_level())->toBe($level)
        ->and(trim(View::partial('/prepared', ['form' => $form, 'broken' => false])))
        ->toBe('title/filters[title]/A &amp; B/Title/Hint');
});

it('renders upload controls as editable paths and keeps binary pickers out of the save payload', function () {
    $form = Form::record('products', 'new_p', ['cover' => 'a"b']);
    $html = View::partial('/upload', compact('form'));
    expect($html)->toContain('data-upload="image" data-folder="products/main"', 'Для каталога',
        'name="data[products][new_p][cover]" value="a&quot;b"', 'data-upload="file" data-folder="docs"',
        'name="extra[manual]" value="/storage/a.pdf"', 'role="alert"', 'data-browse')
        ->not->toContain('<img', ' multiple')
        ->and(substr_count($html, 'type="file"'))->toBe(2)
        ->and($html)->not->toMatch('/<input type="file"[^>]+name=/');
});

function checkUploadAccess(ElveneekCore $app): void
{
    $guestAuth = $app->adminAuth;
    $headers = ['X-Elveneek-Upload' => '1'];
    foreach (['image', 'file'] as $kind) {
        $uri = '/admin/upload/' . $kind;
        $guest = $app->dispachAll(new ServerRequest('POST', $uri, $headers));
        expect($guest->getStatusCode())->toBe(403)
            ->and(json_decode((string) $guest->getBody(), true)['error'])->toContain('войдите')
            ->and($app->dispachAll(new ServerRequest('GET', $uri))->getStatusCode())->toBe(404);
    }
    $app->adminAuth = new class extends AdminAuth {
        public function isGuest(): bool { return false; }
        public function isDeveloper(): bool { return false; }
    };
    foreach (['image', 'file'] as $kind) {
        $post = new ServerRequest('POST', '/admin/upload/' . $kind);
        $upload = $post->withHeader('X-Elveneek-Upload', '1');
        expect($app->dispachAll($post)->getStatusCode())->toBe(403)
            ->and($app->dispachAll($upload->withHeader('Sec-Fetch-Site', 'cross-site'))->getStatusCode())->toBe(403)
            ->and($app->dispachAll($upload)->getStatusCode())->toBe(400)
            ->and($app->dispachAll($upload->withUploadedFiles(['file' => []]))->getStatusCode())->toBe(400);
    }
    $app->adminAuth = $guestAuth;
}

function checkAdminAssets(ElveneekCore $app, string $html): void
{
    preg_match_all('~<(?:link|img|script)\b[^>]*\b(?:href|src)="(?!https?://)([^"]+)"~i', $html, $matches);
    $paths = array_unique($matches[1]);
    $base = '/vendor/elveneek/framework/assets/admin/';
    expect($paths)->toContain($base . 'css/main.css', $base . 'css/bootstrap.min.css',
        $base . 'icons/content.svg', $base . 'js/save.js', $base . 'js/uploads.js', $base . 'js/menu.js', $base . 'css/menu.css');

    foreach ($paths as $path) {
        $response = $app->dispachAll(new ServerRequest('GET', $path));
        $type = match (pathinfo($path, PATHINFO_EXTENSION)) {
            'css' => 'text/css',
            'svg' => 'image/svg+xml',
            'js' => 'text/javascript',
        };
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getHeaderLine('Content-Type'))->toStartWith($type)
            ->and((string) $response->getBody())->toBe(file_get_contents(ELVENEEKROOT . 'assets/admin/' . substr($path, strlen($base))));
    }

    $css = $base . 'css/main.css';
    $head = $app->dispachAll(new ServerRequest('HEAD', $css));
    $cached = $app->dispachAll(new ServerRequest('GET', $css, ['If-None-Match' => $head->getHeaderLine('ETag')]));
    expect($head->getStatusCode())->toBe(200)
        ->and((string) $head->getBody())->toBe('')
        ->and($head->getHeaderLine('ETag'))->not->toBeEmpty()
        ->and($cached->getStatusCode())->toBe(304)
        ->and((string) $cached->getBody())->toBe('')
        ->and($app->dispachAll(new ServerRequest('POST', $css))->getStatusCode())->toBe(404)
        ->and($app->dispachAll(new ServerRequest('GET', '/vendor/elveneek/framework/composer.json'))->getStatusCode())->toBe(404);
}

it('loads a plugin override at boot and renders the admin form with its local assets without a database', function () {
    require_once $this->views . '/FormApp.php';
    View::$registeredTempates = [];
    View::$compileTemplates = [];
    $app = new FormApp();
    checkUploadAccess($app);
    $guestAuth = $app->adminAuth;
    expect($app->dispachAll(new ServerRequest('GET', '/admin/products/edit/add'))->getStatusCode())->toBe(303);
    $app->adminAuth = new class extends AdminAuth {
        public function isGuest(): bool { return false; }
        public function isDeveloper(): bool { return true; }
    };
    $builds = 0;
    AdminMenu::group(['Shop & News', 'Stock'], function () use (&$builds) {
        yield ['products', 'Products <' . ++$builds . '>'];
        yield ['/admin/search?q=items&sort=name', 'Find'];
    });
    expect($builds)->toBe(0);
    $results = [];
    foreach (['/admin/products/edit/add', '/admin/products/edit'] as $uri) {
        $response = $app->dispachAll(new ServerRequest('GET', $uri));
        $html = (string) $response->getBody();
        expect($response->getStatusCode())->toBe(200)
            ->and(substr_count($html, '<form data-admin-save'))->toBe(1)
            ->and(substr_count($html, '</form>'))->toBe(1)
            ->and($html)->toContain('<!DOCTYPE html>', 'type="number"', 'Полное описание товара',
                '<em>Fancy Название &quot;товара&quot; &amp; артикул=',
                'Shop &amp; News', 'href="/admin/search?q=items&amp;sort=name"',
                'href="/admin/products/list" aria-current="page">Products &lt;' . $builds . '&gt;',
                'panel-content', 'panel-developer', 'panel-settings', 'panel-logs')
            ->and(substr_count($html, ' open>'))->toBe(2)
            ->and(substr_count($html, 'aria-current="page"'))->toBe(1)
            ->and($html)
            ->not->toContain('<fields', '#LAYOUT');
        preg_match_all('~name="data\[products\]\[(new_\w+)\]~', $html, $matches);
        $ids = array_unique($matches[1]);
        expect($ids)->toHaveCount(1);
        $results[] = $ids[0];
    }
    expect($results[0])->not->toBe($results[1])
        ->and($app->dispachAll(new ServerRequest('GET', '/admin/unknown/edit/add'))->getStatusCode())->toBe(404);

    checkAdminAssets($app, $html);
    $adminAuth = $app->adminAuth;
    $app->adminAuth = $guestAuth;
    $guest = $app->dispachAll(new ServerRequest('POST', '/admin/save',
        ['Content-Type' => 'application/json'], '{"data":{"products":{"new_x":{"title":"Example"}}}}'));
    expect($guest->getStatusCode())->toBe(403)
        ->and(json_decode((string) $guest->getBody(), true)['success'])->toBeFalse();

    $app->adminAuth = $adminAuth;
    $custom = $app->dispachAll(new ServerRequest('GET', '/admin/notes/edit/add'));
    expect((string) $custom->getBody())->toContain('<article><form action="/notes/submit"', 'name="data[notes][new_')
        ->not->toContain('js-admin-save', '/admin/save', '<form>');
    expect($builds)->toBe(2);
});
