<?php

require_once dirname(__DIR__, 2) . '/core/view/View.php';
require_once dirname(__DIR__, 2) . '/core/view/boostrap.php';
require_once dirname(__DIR__, 2) . '/core/core.php';

beforeEach(function () {
    $this->previousApp = ElveneekCore::$instance ?? false;
    ElveneekCore::$instance = false;
    $this->views = dirname(__DIR__) . '/fixtures/views';
    View::setTemplateRoot($this->views);

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->views)) as $file) {
        if ($file->getExtension() === 'html') {
            View::addTemplate($file->getPathname());
        }
    }
});

afterEach(function () {
    ElveneekCore::$instance = $this->previousApp;
    View::$compiledTemplatesRegistry = [];
    View::$registeredTempates = [];
    View::$compileTemplates = [];
    View::setTemplateRoot('');
});

it('registers each template once and resolves root and absolute paths', function () {
    $path = $this->views . '/template_root.html';
    $templates = View::$compileTemplates;
    View::addTemplate($path);

    expect(View::$compileTemplates)->toBe($templates)
        ->and(View::getTemplateByFile('/template_root.html'))->toBe(str_replace('\\', '/', $path))
        ->and(View::partial('/template_root.html'))->toBe('template_root_value')
        ->and(View::partial($this->views . '\\template_root2.html'))->toBe('template_root_value2');
});

it('resolves paths relative to the caller or an explicit directory', function () {
    $directory = $this->views . '/anotherdirectory';
    expect(View::partial('../fixtures/views/template_root'))->toBe('template_root_value')
        ->and(View::partial('file_in_directory.html', relativePath: $directory))->toBe('file_in_directory_value')
        ->and(View::partial('file_in_directory', relativePath: $directory))->toBe('file_in_directory_value')
        ->and(View::partial('../template_root', relativePath: $directory))->toBe('template_root_value');
});

it('only renders external templates after registration', function () {
    $file = dirname(__DIR__) . '/fixtures/template3.html';
    expect(fn () => View::partial($file))->toThrow(Exception::class, 'Не удалось найти файл шаблона');

    View::addTemplate($file);
    expect(View::partial('../fixtures/template3.html'))->toBe('template_value3')
        ->and(View::render('../fixtures/template3'))->toBe('<main>template_value3</main>')
        ->and(View::render($file))->toBe('<main>template_value3</main>');
});

it('applies layouts only to full views', function ($template, $expected) {
    expect(View::render($template))->toBe($expected)
        ->and(View::partial($template))->toBe('template_root_value');
})->with([
    'default' => ['/template_root', '<main>template_root_value</main>'],
    'multiline' => ['/template_root_with_layout.html', "<header>\ntemplate_root_value\n</header>"],
    'one line' => ['/template_root_with_layout_oneline', '<header>template_root_value</header>'],
    'relative' => ['/template_root_with_layout_oneline2', '<header>template_root_value</header>'],
]);

it('keeps different default layouts separate in the cache and honors an explicit layout', function () {
    expect(View::render('/template_root'))->toBe('<main>template_root_value</main>')
        ->and(View::render('/template_root', defaultLayout: '/layout_oneline.html'))->toBe('<header>template_root_value</header>')
        ->and(View::render('/template_root_with_layout_oneline', defaultLayout: '/main.html'))->toBe('<header>template_root_value</header>')
        ->and(View::render('/template_root'))->toBe('<main>template_root_value</main>');
});

it('passes fresh parameters to a cached template', function () {
    expect(View::partial('/with_var', ['var1' => 'first']))->toBe('first')
        ->and(View::partial('/with_var', ['var1' => 'second']))->toBe('second');
});

it('resolves both kinds of include on the first and subsequent renders', function () {
    $expected = 'template_root_valuetemplate_root_valuetemplate_root_value2template_root_value2';
    expect(View::partial('/template_with_includes'))->toBe($expected)
        ->and(View::partial('/template_with_includes'))->toBe($expected);
});

it('restores the output buffer after a failed render', function () {
    $level = ob_get_level();
    expect(fn () => View::partial('/broken'))->toThrow(RuntimeException::class, 'Template error');
    expect(ob_get_level())->toBe($level)
        ->and(View::partial('/template_root'))->toBe('template_root_value');
});

function viewTestApp(array $locals): ElveneekCore
{
    // Use real d() and magic properties without discovering a project or opening a DB.
    $app = new class extends ElveneekCore {
        public function __construct() {}

        public function renderBadge(): string
        {
            return '[' . $this->this->title . ']';
        }

        public function upper(string $value): string
        {
            return strtoupper($value);
        }
    };
    $app->locals = $locals;
    return ElveneekCore::$instance = $app;
}

it('keeps explicit parameters separate from d() and reads mixed array and object paths', function () {
    viewTestApp([
        'title' => 'global',
        'page' => (object) ['title' => 'global page'],
        'this' => ['title' => 'current'],
        'missing' => 'must not leak',
    ]);
    $params = ['title' => 'local', 'page' => ['author' => (object) ['profile' => ['name' => 'Anna']]]];

    expect(trim(View::partial('/syntax/variables', $params)))
        ->toBe('global|local|global page|Anna|current||local');
});

it('escapes only filtered output, including quotes and invalid UTF-8', function () {
    $text = 'Ж <b>"x" & \'y\'</b>' . "\xFF";
    $expected = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = "<h2>$expected</h2>|$expected|$text";

    foreach ([['title' => $text], (object) ['title' => $text]] as $product) {
        expect(trim(View::partial('/syntax/escape', ['product' => $product, 'title' => $text])))->toBe($html);
    }
});

it('renders local collections and nested aliases without a running application', function () {
    $categories = [
        ['title' => 'Books', 'products' => new ArrayIterator([(object) ['title' => 'A & B'], ['title' => 'C']])],
        (object) ['title' => 'Empty', 'products' => []],
    ];
    $result = View::render('/syntax/categories', compact('categories'));

    expect(trim($result))->toBe("<main>Books[Books:A &amp; B;Books:C;]Books;Empty[]Empty;</main>");
});

it('restores three levels of context, keys, and shadowed PHP aliases after each loop', function () {
    $locals = ['this' => (object) ['title' => 'root'], 'key' => 'top', 'override' => 'original'];
    $app = viewTestApp($locals);
    $items = ['a' => ['title' => 'one', 'children' => [
        'b' => (object) ['title' => 'two', 'children' => ['c' => ['title' => 'three']]],
    ]]];
    $params = ['items' => $items, 'item' => ['title' => 'parameter']];

    expect(trim(View::partial('/syntax/three_levels', $params)))
        ->toBe('root:top|one:a|two:b|three:c|two:b|one:a|root:top|parameter|parameter')
        ->and($app->locals)->toBe($locals)
        ->and($app->_this_cache)->toBe([]);
});

it('keeps old named loops and filters working around a local loop', function () {
    $locals = [
        'categories' => [
            'first' => ['title' => 'A&B', 'extra' => 'one'],
            'second' => (object) ['title' => 'C'],
        ],
        'category' => ['title' => 'before'],
        'this' => ['title' => 'root'],
    ];
    $app = viewTestApp($locals);
    $params = ['products' => [['title' => '<a>']], 'category' => 'local'];

    expect(trim(View::partial('/syntax/mixed', $params)))
        ->toBe('A&amp;B[A&B/local/&lt;a&gt;]A&B:first;C[C/local/&lt;a&gt;]C:second;before|root')
        ->and($app->locals)->toBe($locals);
});

it('restores missing and null bindings, including on an empty inner loop', function () {
    $app = viewTestApp(['key' => null, 'override' => null, 'rows' => [['title' => 'row']]]);
    $before = $app->locals;
    expect(trim(View::partial('/syntax/empty', ['empty' => []])))->toBe('row|row|unset')
        ->and($app->locals)->toBe($before);
});

it('restores the original context on exceptions and on subsequent cached renders', function () {
    $before = ['this' => ['title' => 'original'], 'key' => 7, 'groups' => [['title' => 'group']]];
    $app = viewTestApp($before);
    $level = ob_get_level();
    expect(fn () => View::partial('/syntax/exception', ['rows' => [['title' => 'bad']]]))
        ->toThrow(RuntimeException::class, 'bad');
    expect($app->locals)->toBe($before)
        ->and(ob_get_level())->toBe($level)
        ->and(trim(View::partial('/syntax/exception', ['rows' => []])))->toBe('group|original')
        ->and($app->locals)->toBe($before);
});

it('keeps legacy method calls, literal strings, overrides, and application filters', function () {
    $source = new class {
        public function limit(int $count): array
        {
            return array_slice(['prefix', (object) ['override' => 'renderBadge', 'title' => 'badge'],
                (object) ['title' => 'a&b'], 'excluded'], 0, $count);
        }
    };
    $app = viewTestApp(['source' => $source]);
    expect(trim(View::partial('/syntax/legacy')))->toBe('prefix[badge]A&amp;B')
        ->and($app->locals)->toBe(['source' => $source]);
});

it('handles strings in local named loops and restores aliases after break and continue', function () {
    $app = viewTestApp(['this' => ['title' => 'end']]);
    $params = ['tags' => ['skip', '<x>', 'stop', 'no'], 'tag' => 'outside'];
    expect(trim(View::partial('/syntax/control', $params)))->toBe('&lt;x&gt;|outside|end')
        ->and($app->locals)->toBe(['this' => ['title' => 'end']]);
});

it('leaves PHP string interpolation and template comments alone', function () {
    expect(trim(View::partial('/syntax/php', ['title' => 'World'])))->toBe('Hello World|World');
});

it('restores legacy aliases and keys after a nested legacy loop reuses the same name', function () {
    $locals = [
        'this' => ['title' => 'current'],
        'row' => (object) ['title' => 'before'],
        'key' => 'root',
        'groups' => ['outer' => ['title' => 'group', 'children' => ['inner' => ['title' => '<child>']]]],
    ];
    $app = viewTestApp($locals);

    expect(trim(View::partial('/syntax/legacy_nested')))
        ->toBe('group:&lt;child&gt;/&lt;child&gt;/inner;group/group/outer|before/current/root')
        ->and($app->locals)->toBe($locals);
});

it('restores both loops on early return without discarding unrelated writes to d()', function () {
    $locals = ['groups' => [['title' => 'outer']], 'this' => ['title' => 'root']];
    $app = viewTestApp($locals);
    $item = ['title' => 'inner'];

    expect(View::partial('/syntax/return', ['items' => [$item]]))->toBe('inner')
        ->and($app->locals)->toBe($locals + ['seen' => $item]);
});

it('makes local aliases available to PHP and preserves the difference between absent and null', function () {
    $params = ['products' => [(object) ['title' => 'A & B']]];
    $prefix = '<h2>A &amp; B</h2>A & B|';

    expect(trim(View::partial('/syntax/product_list', $params)))->toBe($prefix . 'absent|')
        ->and(trim(View::partial('/syntax/product_list', $params + ['product' => null])))->toBe($prefix . 'present|')
        ->and(trim(View::partial('/syntax/product_list', $params + ['product' => ['title' => 'old']])))->toBe($prefix . 'present|old');
});

it('reads lazy model attributes without requiring them to be loaded in __isset', function () {
    $page = new class {
        public function __isset(string $name): bool { return false; }
        public function __get(string $name): string { return '<' . $name . '>'; }
    };
    viewTestApp(['page' => $page, 'this' => $page]);

    expect(trim(View::partial('/syntax/lazy', compact('page'))))
        ->toBe('<title>|&lt;title&gt;|&lt;title&gt;|&lt;title&gt;');
});

it('shares local aliases and the current row with inline includes on cached renders', function () {
    $first = ['products' => ['a' => ['title' => 'A&B']]];
    $second = ['products' => ['b' => (object) ['title' => 'B']]];

    expect(trim(View::partial('/syntax/include_loop', $first)))->toBe('A&amp;B/A&amp;B/a;')
        ->and(trim(View::partial('/syntax/include_loop', $second)))->toBe('B/B/b;');
});

it('reports malformed loops without caching invalid PHP', function (string $template, string $message) {
    expect(fn () => View::compileTemplateStringtoPHPString($template))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['<foreach $products>', 'Missing </foreach>'],
    ['</foreach>', 'Unexpected </foreach>'],
    ['<foreach $products as $this></foreach>', 'Reserved foreach alias'],
    ['<foreach $products as $_GET></foreach>', 'Reserved foreach alias'],
    ['<foreach $products()></foreach>', 'Invalid foreach source'],
]);
