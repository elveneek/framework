<?php

declare(strict_types=1);

namespace Elveneek;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\VarDumper\VarDumper;
use Throwable;

/** One installation per process, one context per request. No server-side event history. */
final class Inspector
{
    private static ?Closure $publish = null;
    private static ?Closure $watching = null;
    private static ?Closure $previousDump = null;
    private static bool $installed = false;
    private static bool $busy = false;
    private static bool $shutdownRegistered = false;
    private static array $context = [];

    public static function install(?callable $publish = null, ?callable $watching = null): void
    {
        self::$publish = $publish ? Closure::fromCallable($publish) : null;
        self::$watching = $watching ? Closure::fromCallable($watching) : null;
        if (self::$installed) {
            return;
        }
        self::$installed = true;
        self::$previousDump = self::dumpHandler(self::dump(...));
        $previous = set_error_handler(static function (int $type, string $message, string $file, int $line) use (&$previous) {
            if (error_reporting() & $type) {
                self::send(static function () use ($type, $message, $file, $line) {
                    $level = match ($type) {
                        E_USER_DEPRECATED, E_DEPRECATED => 'deprecated',
                        E_USER_NOTICE, E_NOTICE => 'notice',
                        E_USER_ERROR, E_RECOVERABLE_ERROR => 'error',
                        default => 'warning',
                    };
                    return self::entry($level, $message, $file, $line, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 32));
                });
            }
            // Preserve the console and any error handler installed by the host.
            return $previous ? $previous($type, $message, $file, $line) : false;
        });
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function () {
                $last = error_get_last();
                if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                    self::send(static fn () => self::entry('error', $last['message'], $last['file'], $last['line']));
                }
            });
        }
    }

    private static function dumpHandler(?callable $handler): ?Closure
    {
        // VarDumper refuses an override when the CLI format is forced.
        $format = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;
        unset($_SERVER['VAR_DUMPER_FORMAT']);
        try {
            $old = VarDumper::setHandler($handler);
            return $old ? Closure::fromCallable($old) : null;
        } finally {
            if ($format !== null) {
                $_SERVER['VAR_DUMPER_FORMAT'] = $format;
            }
        }
    }

    public static function uninstall(): void
    {
        if (self::$installed) {
            restore_error_handler();
            self::dumpHandler(self::$previousDump);
        }
        self::$installed = false;
        self::$publish = self::$watching = self::$previousDump = null;
        self::end();
    }

    public static function begin(ServerRequestInterface $request): void
    {
        self::$context = [
            'request' => bin2hex(random_bytes(6)),
            'method' => $request->getMethod(),
            'path' => self::text($request->getUri()->getPath(), 400),
        ];
    }

    public static function end(): void
    {
        self::$context = [];
    }

    public static function report(Throwable $error): void
    {
        self::send(static function () use ($error) {
            $event = self::entry('error', $error::class . ': ' . $error->getMessage(),
                $error->getFile(), $error->getLine(), $error->getTrace());
            for ($cause = $error->getPrevious(), $n = 0; $cause && $n < 5; $cause = $cause->getPrevious(), $n++) {
                $event['causes'][] = self::text($cause::class . ': ' . $cause->getMessage());
            }
            return $event;
        });
    }

    public static function dump(mixed $value, ?string $label = null): void
    {
        self::send(static function () use ($value, $label) {
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20);
            $frame = $trace[0];
            foreach ($trace as $call) {
                if (($call['function'] ?? '') === 'dump' && isset($call['file'])) {
                    $frame = $call;
                    if (empty($call['class'])) {
                        break;
                    }
                }
            }
            $title = $label === null ? get_debug_type($value) : self::text($label, 120);
            $budget = 160;
            return self::entry('dump', $title, $frame['file'] ?? '', $frame['line'] ?? 0)
                + ['value' => self::describe($value, $label ?? '', $budget)];
        }, true);
    }

    public static function message(string $message): void
    {
        self::send(static function () use ($message) {
            $frame = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2] ?? [];
            return self::entry('message', $message, $frame['file'] ?? '', $frame['line'] ?? 0);
        });
    }

    private static function send(Closure $make, bool $dump = false): void
    {
        if (!self::$publish || self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            if ($dump && self::$watching && !(self::$watching)()) {
                return;
            }
            $event = $make() + self::$context + ['time' => (int) (microtime(true) * 1000), 'pid' => getmypid()];
            (self::$publish)($event);
        } catch (Throwable) {
            // Diagnostics must never replace a response or recurse into another diagnostic.
        } finally {
            self::$busy = false;
        }
    }

    private static function entry(string $type, string $message, string $file, int $line, array $trace = []): array
    {
        $stack = [];
        foreach (array_slice($trace, 0, 30) as $frame) {
            if (empty($frame['file']) || $frame['file'] === __FILE__) {
                continue;
            }
            $stack[] = self::path($frame['file']) . ':' . ($frame['line'] ?? 0) . ' '
                . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
        }
        return ['type' => $type, 'message' => self::text($message), 'file' => self::path($file),
            'line' => $line, 'stack' => $stack];
    }

    private static function path(string $file): string
    {
        return str_replace('\\', '/', defined('ROOT') && str_starts_with($file, ROOT . DIRECTORY_SEPARATOR)
            ? substr($file, strlen(ROOT) + 1) : $file);
    }

    private static function text(string $text, int $limit = 2000): string
    {
        $text = mb_strcut($text, 0, $limit, 'UTF-8');
        return preg_replace('~((?:password|passwd|secret|token|authorization|cookie|api[_-]?key)\b["\x27]?\s*[:=]\s*)(?:Bearer\s+)?(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;]+)~i',
            '$1[скрыто]', $text);
    }

    /** Bounded snapshots only. No serialization hooks, getters, stack arguments or recursive queries. */
    private static function describe(mixed $value, string $key, int &$budget, int $depth = 0): mixed
    {
        --$budget;
        if (preg_match('/passw|passwd|secret|token|cookie|authorization|api[_-]?key|session|(?:^|_)sid$|pepper/i', $key)
            || $value instanceof \SensitiveParameterValue || $value instanceof self || $value instanceof Centrifugo) {
            return '[скрыто]';
        }
        if (is_string($value)) {
            return self::text($value, 600) . (strlen($value) > 600 ? '…' : '');
        }
        if (!is_array($value) && !is_object($value)) {
            return is_resource($value) || (is_float($value) && !is_finite($value)) ? (string) $value : $value;
        }
        $type = is_object($value) ? $value::class : 'array(' . count($value) . ')';
        if ($depth >= 6) {
            return $type . ' …';
        }
        $items = [];
        foreach (is_array($value) ? $value : get_mangled_object_vars($value) as $field => $item) {
            if ($budget <= 0 || count($items) >= 60) {
                $items['…'] = 'Лимит просмотра';
                break;
            }
            // A private property of an anonymous class can contain several NULs in its prefix.
            $field = (string) $field;
            $separator = strrpos($field, "\0");
            $name = $separator === false ? $field : substr($field, $separator + 1);
            $items[self::text($name, 100)] = self::describe($item, $name, $budget, $depth + 1);
        }
        return ['type' => $type, 'items' => (object) $items];
    }
}
