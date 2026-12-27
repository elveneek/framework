<?php

use Elveneek\Inspector;
use Nyholm\Psr7\ServerRequest;

afterEach(function () {
    Inspector::uninstall();
});

it('captures named Symfony dumps without modifying HTML, JSON, or the return value even with a forced HTML format', function () {
    $old = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;
    $_SERVER['VAR_DUMPER_FORMAT'] = 'html';
    $events = [];
    $level = ob_get_level();
    ob_start();
    try {
        Inspector::install(static function ($event) use (&$events) { $events[] = $event; });
        Inspector::begin(new ServerRequest('POST', '/shop/7?token=forbidden', ['Cookie' => 'sensitive']));
        echo '{"ok":';
        $value = dump('hello');
        dump(product: ['title' => 'T', 'password' => 'hidden', 'options' => ['api_key' => 'hidden']]);
        echo 'true}';
        $output = ob_get_contents();
    } finally {
        while (ob_get_level() > $level) ob_end_clean();
        if ($old === null) unset($_SERVER['VAR_DUMPER_FORMAT']);
        else $_SERVER['VAR_DUMPER_FORMAT'] = $old;
    }
    expect($value)->toBe('hello')->and($output)->toBe('{"ok":true}')
        ->and($events)->toHaveCount(2)
        ->and($events[0]['type'])->toBe('dump')->and($events[0]['value'])->toBe('hello')
        ->and($events[1]['message'])->toBe('product')->and($events[1]['path'])->toBe('/shop/7')
        ->and($events[1]['file'])->toEndWith('InspectorTest.php')
        ->and($events[1]['request'])->toBe($events[0]['request'])
        ->and(json_encode($events))->not->toContain('forbidden', 'hidden', 'sensitive');
});

it('skips dumps without subscribers, isolates failures and never falls back to printing', function () {
    $calls = 0;
    $publish = static function () use (&$calls) {
        ++$calls;
        dump('recursive');
        throw new RuntimeException('offline');
    };
    ob_start();
    try {
        Inspector::install($publish, fn () => false);
        dump('unobserved');
        Inspector::install($publish, fn () => true);
        dump('observed');
        Inspector::message('Hello');
        Inspector::install();
        dump('without a server');
        $out = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    expect($calls)->toBe(2)->and($out)->toBe('');
});

it('reports warnings, exceptions and causes without stack arguments or stale request context', function () {
    $events = [];
    $console = [];
    $reporting = error_reporting(E_ALL);
    set_error_handler(static function ($type, $message) use (&$console) {
        $console[] = $message;
        return true;
    });
    try {
        Inspector::install(static function ($e) use (&$events) { $events[] = $e; });
        Inspector::begin(new ServerRequest('GET', '/one'));
        trigger_error('visible', E_USER_WARNING);
        @trigger_error('suppressed', E_USER_WARNING);
        trigger_error('old', E_USER_DEPRECATED);
        Inspector::report(new RuntimeException('token=secret-value', 0, new LogicException('root cause')));
        Inspector::end();
        Inspector::message('boot');
        Inspector::begin(new ServerRequest('POST', '/two'));
        trigger_error('notice', E_USER_NOTICE);
    } finally {
        Inspector::uninstall();
        restore_error_handler();
        error_reporting($reporting);
    }
    expect(array_column($events, 'type'))->toBe(['warning', 'deprecated', 'error', 'message', 'notice'])
        ->and($console)->toContain('visible', 'old')
        ->and($events[2]['causes'])->toBe(['LogicException: root cause'])
        ->and($events[2]['message'])->not->toContain('secret-value')
        ->and($events[3])->not->toHaveKey('request')
        ->and($events[4]['request'])->not->toBe($events[0]['request'])
        ->and($events[4]['path'])->toBe('/two');
});

it('bounds large and circular objects without invoking magic methods', function () {
    $events = [];
    Inspector::install(static function ($event) use (&$events) { $events[] = $event; });
    $object = new class {
        public $self;
        private string $accessToken = 'forbidden';
        public function __debugInfo() { throw new Exception('side effect'); }
    };
    $object->self = $object;
    dump($object, array_fill(0, 1000, str_repeat('a', 2000)));
    expect($events)->toHaveCount(2)
        ->and(json_encode($events))->not->toContain('forbidden')
        ->and(strlen(json_encode($events)))->toBeLessThan(50000);
});
