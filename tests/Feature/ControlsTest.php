<?php

use Elveneek\Control;
use Elveneek\Controls;
use Elveneek\SimpleControl;

require_once dirname(__DIR__, 2) . '/core/view/View.php';
require_once dirname(__DIR__, 2) . '/core/view/boostrap.php';

final class CountingControl implements Control
{
    public static int $instances = 0;
    private int $calls = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public function prepareData(array $input): array
    {
        return ['caption' => ++$this->calls . '. ' . $input['text']];
    }
}

abstract class AbstractTestControl extends SimpleControl {}

final class RequiresArgumentControl extends SimpleControl
{
    public function __construct(string $arg) {}
}

afterEach(function () {
    Controls::clear();
    View::$compiledTemplatesRegistry = [];
    View::$registeredTempates = [];
    View::$compileTemplates = [];
    View::setTemplateRoot('');
});

it('resolves sibling templates from the registration file independently of cwd and the view root', function () {
    $cwd = getcwd();
    try {
        chdir(dirname(__DIR__));
        View::setTemplateRoot(__DIR__);
        require dirname(__DIR__, 2) . '/core/admin/controls/register.php';
    } finally {
        chdir($cwd);
    }

    View::setTemplateRoot(dirname(__DIR__) . '/fixtures/forms/plugins/fancy/templates');
    expect(Controls::render('small', ['name' => 'q', 'title' => 'Search', 'value' => 'A & B']))
        ->toContain('Search', 'type="text"', 'name="q" value="A &amp; B"')
        ->and(Controls::render('small', ['q', 'Search', 'Hint', 'value' => 'A & B']))
        ->toContain('Search', 'Hint', 'name="q" value="A &amp; B"')
        ->and(Controls::render('date', ['name' => 'since']))
        ->toContain('type="date"', 'name="since" value=""');
});

it('accepts a path to a template outside the view root without a second registration', function (string $path) {
    View::setTemplateRoot(__DIR__);
    Controls::add('filter', SimpleControl::class, $path);
    expect(trim(Controls::render('filter', ['name' => 'tag', 'value' => '<a>'])))->toBe('tag=&lt;a&gt;;');
})->with([
    'parent and child directories' => '../fixtures/forms/admin/controls/pair.html',
    'dot segments' => './../fixtures/./forms/fields/../admin/controls/pair.html',
    'backslashes' => '..\fixtures\forms\admin\controls\pair.html',
    'absolute' => __DIR__ . '/../fixtures/forms/admin/controls/pair.html',
    'native absolute' => realpath(__DIR__ . '/../fixtures/forms/admin/controls/pair.html'),
]);

it('creates a fresh handler only on render and supports data unrelated to forms', function () {
    CountingControl::$instances = 0;
    Controls::add('caption', CountingControl::class, '../fixtures/forms/admin/controls/prepared.html');
    expect(CountingControl::$instances)->toBe(0);
    expect(trim(Controls::render('caption', ['text' => 'A & B'])))->toBe('1. A &amp; B')
        ->and(trim(Controls::render('caption', ['text' => 'Other'])))->toBe('1. Other')
        ->and(CountingControl::$instances)->toBe(2);
});

it('requires both a handler class and a template', function () {
    expect(fn () => Controls::add('field', SimpleControl::class))->toThrow(ArgumentCountError::class)
        ->and(fn () => Controls::add('field', fn () => [], 'field.html'))->toThrow(TypeError::class)
        ->and(fn () => Controls::add('../field', SimpleControl::class, 'field.html'))
        ->toThrow(InvalidArgumentException::class, 'Invalid control name');
});

it('rejects invalid overrides without losing the previous registration', function (string $handler, string $template, string $message) {
    Controls::add('pair', SimpleControl::class, '../fixtures/forms/admin/controls/pair.html');
    expect(fn () => Controls::add('pair', $handler, $template))
        ->toThrow(InvalidArgumentException::class, $message)
        ->and(trim(Controls::render('pair', ['field' => 'a', 'value' => 0])))->toBe('a=0;');
})->with([
    'empty class' => ['', 'pair.html', 'must implement'],
    'unknown class' => ['UnknownControlForTests', 'pair.html', 'must implement'],
    'wrong class' => [stdClass::class, 'pair.html', 'must implement'],
    'abstract class' => [AbstractTestControl::class, 'pair.html', 'without arguments'],
    'required constructor argument' => [RequiresArgumentControl::class, 'pair.html', 'without arguments'],
    'missing template' => [SimpleControl::class, 'not-here.html', 'not-here.html'],
    'empty template' => [SimpleControl::class, '', '.html template'],
    'PHP source' => [SimpleControl::class, __FILE__, '.html template'],
]);
