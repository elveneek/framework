<?php

namespace Elveneek;

use InvalidArgumentException;
use PhpToken;

final class ViewCompiler
{
    private const PATH = '(?:\$?[a-zA-Z_]\w*|\.\w+)(?:\.\w+)*';
    private const TAG = '~<foreach\s+(?<loop>(?:->|"[^"]*"|\'[^\']*\'|[^>"\'])+)>|</foreach>'
        . '|\{(?<path>' . self::PATH . ')(?<filters>(?:\|[a-zA-Z_]\w*)*)\}~';

    /** @var list<string> Closing PHP for each open loop, innermost last. */
    private array $endings = [];

    public function compile(string $source, array $directives = [], ?callable $markup = null): string
    {
        $markup ??= $this->compileTags(...);
        $compiled = '';
        $offset = 0;
        // A directive owns its literal body. Its generated PHP must never be
        // rewritten by the legacy patterns for helpers, filters or includes.
        foreach ($this->blocks($source, $directives) as [$start, $length, $php]) {
            $compiled .= $markup(substr($source, $offset, $start - $offset)) . $php;
            $offset = $start + $length;
        }
        $compiled .= $markup(substr($source, $offset));
        if ($this->endings) {
            throw new InvalidArgumentException('Missing </foreach>');
        }
        return $compiled;
    }

    private function blocks(string $source, array $directives): \Generator
    {
        $names = implode('|', array_keys($directives));
        if (!$directives || !preg_match('~</?(?:' . $names . ')(?=[\s/>]|$)~', $source)) {
            return;
        }
        $pattern = '~<(' . $names . ')(?=[\s>])([^>]*)>(.*?)</\1\s*>'
            . '|</?(?:' . $names . ')(?=[\s/>]|$)[^>]*>?~s';
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->id !== T_INLINE_HTML) {
                continue;
            }
            preg_match_all($pattern, $token->text, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($blocks as $block) {
                [$tag, $offset] = $block[0];
                if (!isset($block[1])) {
                    throw new InvalidArgumentException("Unpaired directive: $tag");
                }
                $compiler = $directives[$block[1][0]];
                yield [$token->pos + $offset, strlen($tag), $compiler(trim($block[2][0]), $block[3][0])];
            }
        }
    }

    public function compileTags(string $source): string
    {
        $compiled = '';
        // PHP interpolation such as "Hello {$name}" must stay inside the PHP block.
        foreach (PhpToken::tokenize($source) as $token) {
            $compiled .= $token->id === T_INLINE_HTML
                ? preg_replace_callback(self::TAG, $this->compileTag(...), $token->text)
                : $token->text;
        }
        return $compiled;
    }

    private function compileTag(array $match): string
    {
        if ($match[0] === '</foreach>') {
            return array_pop($this->endings) ?? throw new InvalidArgumentException('Unexpected </foreach>');
        }
        if (isset($match['loop']) && $match['loop'] !== '') {
            return $this->openLoop(trim($match['loop']));
        }

        $path = $match['path'];
        $value = $this->expression($path);
        // Historically {page.title|filter} calls a function, while {title|filter}
        // and {.title|filter} call methods on the application.
        $function = preg_match('~^\w+\.\w+$~D', $path) && substr_count($match['filters'], '|') === 1;
        foreach (array_slice(explode('|', $match['filters']), 1) as $filter) {
            $value = match (true) {
                $filter === 'h' => "htmlspecialchars((string) ($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')",
                $function => "$filter($value)",
                default => '$d->' . $filter . '(' . $value . ')',
            };
        }
        return '<?php echo ' . $value . '; ?>';
    }

    private function expression(string $path): string
    {
        $parts = explode('.', $path);
        $root = array_shift($parts);
        $value = match (true) {
            str_starts_with($root, '$') => '(' . $root . ' ?? null)',
            $root === '', $root === 'this' => '($__viewScope["this"] ?? null)',
            $root === 'key' => '($__viewScope["key"] ?? null)',
            default => '$d?->' . $root,
        };
        return $parts ? "View::readPath($value, '" . implode("', '", $parts) . "')" : $value;
    }

    private function openLoop(string $source): string
    {
        $alias = null;
        if (preg_match('~^(.+?)\s+as\s+(\$?[a-zA-Z_][a-zA-Z0-9_]*)$~sD', $source, $matches)) {
            [, $source, $alias] = $matches;
        }

        $local = str_starts_with($source, '$');
        if (preg_match('~^' . self::PATH . '$~D', $source)) {
            $items = $this->expression($source);
        } elseif (!$local) {
            // Legacy templates allow expressions such as <foreach Product->limit(10)>.
            $items = '$d->' . $source;
        } else {
            throw new InvalidArgumentException("Invalid foreach source: $source");
        }

        $variable = '$__viewItem';
        $before = $after = '';
        if ($alias !== null && str_starts_with($alias, '$')) {
            if (in_array($alias, ['$this', '$d', '$GLOBALS', '$currentTemplateDirectory', '$viewTemplateParams'], true)
                || preg_match('~^\$_(?:GET|POST|REQUEST|COOKIE|FILES|SESSION|ENV|SERVER)$~D', $alias)
                || str_starts_with($alias, '$__view')) {
                throw new InvalidArgumentException("Reserved foreach alias: $alias");
            }
            $variable = $alias;
            $alias = null;
            // Keep the alias usable in embedded PHP and restore shadowed variables.
            $name = substr($variable, 1);
            $before = '$__viewAliases[] = [array_key_exists("' . $name . '", get_defined_vars()), ' . $variable . ' ?? null]; try { ';
            $after = ' } finally { [$__viewWasDefined, ' . $variable . '] = array_pop($__viewAliases);'
                . ' if (!$__viewWasDefined) unset(' . $variable . '); }';
        }

        $this->endings[] = '<?php }' . $after . ' ?>';
        $arguments = $items . ', $__viewScope, ' . var_export($alias, true) . ', ' . ($local ? 'false' : 'true');
        return '<?php ' . $before . 'foreach (View::iterate(' . $arguments . ') as ' . $variable . ') { ?>';
    }
}
