<?php

declare(strict_types=1);

namespace Elveneek;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use View;

final class Controls
{
    /** @var array<string, array{class-string<Control>, string, ?ReflectionMethod}> */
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

        // An optional method, deliberately absent from the interface: each signature is independent.
        $arguments = $class->hasMethod('arguments') ? $class->getMethod('arguments') : null;
        if ($arguments === null && is_a($handler, SimpleControl::class, true)) {
            $arguments = $class->getMethod('fieldArguments');
        }
        if ($arguments && !$arguments->isPublic()) {
            throw new InvalidArgumentException("$handler::arguments must be public");
        }
        View::addTemplate($path);
        self::$definitions[$name] = [$handler, $path, $arguments];
    }

    public static function render(string $name, array $params = [], ?Form $form = null): string
    {
        if (!isset(self::$definitions[$name])) {
            self::validateName($name);
            throw new InvalidArgumentException("Unknown control '$name'");
        }

        [$class, $template, $method] = self::$definitions[$name];
        $handler = new $class();
        $raw = [$name, ...$params];
        $input = $params;
        if ($form !== null || array_key_exists(0, $params) || $method?->getName() === 'arguments') {
            $positional = array_filter($params, 'is_int', ARRAY_FILTER_USE_KEY);
            $named = array_filter($params, 'is_string', ARRAY_FILTER_USE_KEY);
            if ($form !== null) {
                unset($named['form'], $named['record'], $named['meta'], $named['params'], $named['field']);
            }
            $mapped = $method ? self::bind($handler, $method, $positional, $named) : [];
            $input = $mapped + $named;
            if ($form !== null) {
                $input = [
                    'form' => $form, 'record' => $form->record,
                    'meta' => array_slice($positional, 2) + $named,
                ] + $input;
                if ($handler instanceof SimpleControl) {
                    $field = $input['field'] ?? '';
                    if (!is_string($field) || !preg_match('/^[a-zA-Z_]\w*$/D', $field)) {
                        throw new InvalidArgumentException("Invalid field for '$name'");
                    }
                    $input['name'] ??= $form->name($field);
                }
            }
        }
        $input['params'] = $raw;
        $data = $handler->prepareData($input);
        // Even a handler returning only computed values cannot lose the caller's arguments.
        return View::partial($template, ['params' => $raw] + $data + array_filter($input, 'is_string', ARRAY_FILTER_USE_KEY));
    }

    private static function bind(Control $handler, ReflectionMethod $method, array $args, array $named): array
    {
        // PHP handles required/default arguments, types and variadics. Keep unknown names for HTML.
        foreach ($method->getParameters() as $index => $parameter) {
            if ($parameter->isVariadic()) {
                $args += $named;
                break;
            }
            $key = $parameter->getName();
            if (array_key_exists($key, $named)) {
                $args[array_key_exists($index, $args) ? $index : $key] = $named[$key];
                unset($named[$key]);
            }
        }
        return $method->invokeArgs($handler, $args);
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
