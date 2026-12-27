<?php

namespace Elveneek;

use InvalidArgumentException;

final class FieldsCompiler
{
    private const QUOTED = '"((?:[^"\\\\]++|\\\\.)*)"';

    public function __invoke(string $argument, string $body): string
    {
        if ($argument !== '' && !preg_match('~^\$[a-zA-Z_]\w*$~D', $argument)) {
            throw new InvalidArgumentException("Expected a variable in <fields $argument>");
        }

        $fields = [];
        foreach (explode("\n", $body) as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (preg_match('~^([a-zA-Z_][\w-]*)\h+' . self::QUOTED . '\h+([a-zA-Z_]\w*)(?=\h|\||$)~D', $line, $parts)) {
                [$comment, $meta] = self::arguments(substr($line, strlen($parts[0])), $index + 1);
                $fields[] = [$parts[1], $parts[3], self::unescape($parts[2]), $comment, $meta];
                continue;
            }

            // In field-first declarations the entire unquoted label is literal text.
            [$label, $comment] = array_pad(explode('|', $line, 2), 2, '');
            if (!preg_match('~^([a-zA-Z_][\w-]*)\h+([a-zA-Z_]\w*)(?:\h+(.+))?$~D', trim($label), $parts)) {
                throw new InvalidArgumentException('Invalid <fields> line ' . ($index + 1) . ": $line");
            }
            $fields[] = [$parts[1], $parts[2], $parts[3] ?? $parts[2], trim($comment)];
        }

        $source = $argument === '' ? '$form ?? []' : $argument . ' ?? null';
        return '<?= \Elveneek\Form::from(' . $source . ')->fields(' . var_export($fields, true) . ') ?>';
    }

    /** Positional and key=value arguments are strings, never PHP expressions. */
    private static function arguments(string $tail, int $line): array
    {
        $pattern = '~^(?:([a-zA-Z_][\w-]*)=)?(?:' . self::QUOTED . '|([^\s"|=]+))(?=\h|\||$)~D';
        $meta = [];
        $tail = ltrim($tail);
        while ($tail !== '' && $tail[0] !== '|') {
            if (!preg_match($pattern, $tail, $parts, PREG_UNMATCHED_AS_NULL)) {
                throw new InvalidArgumentException("Invalid <fields> line $line: $tail");
            }
            $key = $parts[1];
            $value = $parts[2] === null ? $parts[3] : self::unescape($parts[2]);
            if ($key === null) {
                $meta[] = $value;
            } elseif (isset($meta[$key])) {
                throw new InvalidArgumentException("Duplicate argument '$key' in <fields> line $line");
            } else {
                $meta[$key] = $value;
            }
            $tail = ltrim(substr($tail, strlen($parts[0])));
        }
        return [trim(substr($tail, 1)), $meta];
    }

    private static function unescape(string $text): string
    {
        return strtr($text, ['\\"' => '"', '\\\\' => '\\']);
    }
}
