<?php

declare(strict_types=1);

namespace Elveneek;

use InvalidArgumentException;
use ReflectionClass;
use View;

final class Controls
{
    /** @var array<string, array{class-string<Control>, string}> */
    private static array $definitions = [];

    /** @param class-string<Control> $handler */
    public static function add(string $name, string $handler, string $template): void
    {
        self::validateName($name);
        if ($handler === '' || !is_subclass_of($handler, Control::class)) {
            throw new InvalidArgumentException("Handler '$handler' for '$name' must implement " . Control::class);
        }
        $class = new ReflectionClass($handler);
        if (!$class->isInstantiable() || $class->getConstructor()?->getNumberOfRequiredParameters() > 0) {
            throw new InvalidArgumentException("Handler '$handler' for '$name' must be instantiable without arguments");
        }

        // Resolve once, while the registering PHP file is still on the stack.
        $template = str_replace('\\', '/', $template);
        if (!preg_match('~^(?:[a-zA-Z]:)?/~', $template)) {
            $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? null;
            if ($caller === null) {
                throw new InvalidArgumentException("Use an absolute template path for '$name' outside a PHP file");
            }
            $template = dirname($caller) . '/' . $template;
        }
        $path = realpath($template);
        if ($path === false || !str_ends_with($path, '.html') || !is_file($path)) {
            throw new InvalidArgumentException("Expected an existing .html template for '$name': $template");
        }

        View::addTemplate($path);
        self::$definitions[$name] = [$handler, $path];
    }

    public static function render(string $name, array $params = []): string
    {
        if (!isset(self::$definitions[$name])) {
            self::validateName($name);
            throw new InvalidArgumentException("Unknown control '$name'");
        }

        [$handler, $template] = self::$definitions[$name];
        return View::partial($template, (new $handler())->prepareData($params));
    }

    public static function clear(): void
    {
        self::$definitions = [];
    }

    private static function validateName(string $name): void
    {
        if (!preg_match('~^[a-zA-Z_][\w-]*$~D', $name)) {
            throw new InvalidArgumentException("Invalid control name: $name");
        }
    }
}
