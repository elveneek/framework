<?php

declare(strict_types=1);

namespace Elveneek;

use InvalidArgumentException;

final class FieldsCompiler
{
    /** Tokens are literal strings. Only an unquoted, standalone identifier ending in ':' is a key. */
    private const TOKEN = '~\G\h*(?:"((?:[^"\\\\]++|\\\\.)*)"|([^\s"]+))(?=\h|$)~D';

    public function __invoke(string $argument, string $body): string
    {
        if ($argument !== '' && !preg_match('~^\$[a-zA-Z_]\w*$~D', $argument)) {
            throw new InvalidArgumentException("Expected a variable in <fields $argument>");
        }

        $fields = [];
        foreach (explode("\n", $body) as $index => $line) {
            $line = trim($line);
            if ($line !== '') {
                $fields[$index + 1] = self::parse($line, $index + 1);
            }
        }

        $source = $argument === '' ? '$form ?? []' : $argument . ' ?? null';
        return '<?= \Elveneek\Form::from(' . $source . ')->fields(' . var_export($fields, true) . ') ?>';
    }

    private static function parse(string $line, int $number): array
    {
        $error = "Invalid <fields> line $number";
        if (!preg_match('~^[a-zA-Z_][\w-]*(?=\h|$)~D', $line, $control)) {
            throw new InvalidArgumentException("$error: $line");
        }
        $offset = strlen($control[0]);
        $args = [];
        $named = false;
        $key = null;
        while ($offset < strlen($line)) {
            if (!preg_match(self::TOKEN, $line, $token, PREG_UNMATCHED_AS_NULL, $offset)) {
                throw new InvalidArgumentException("$error: " . substr($line, $offset));
            }
            $offset += strlen($token[0]);
            if ($token[2] !== null && preg_match('~^([a-zA-Z_]\w*):$~D', $token[2], $match)) {
                if ($key !== null) {
                    throw new InvalidArgumentException("$error: missing value for '$key'");
                }
                $key = $match[1];
                if (array_key_exists($key, $args)) {
                    throw new InvalidArgumentException("Duplicate argument '$key' in <fields> line $number");
                }
                $named = true;
                continue;
            }

            $value = $token[2] ?? strtr($token[1], ['\\"' => '"', '\\\\' => '\\']);
            if ($key !== null) {
                $args[$key] = $value;
                $key = null;
            } elseif ($named) {
                throw new InvalidArgumentException("$error: positional argument after named arguments");
            } else {
                $args[] = $value;
            }
        }
        if ($key !== null) {
            throw new InvalidArgumentException("$error: missing value for '$key'");
        }
        return [$control[0], $args];
    }
}
