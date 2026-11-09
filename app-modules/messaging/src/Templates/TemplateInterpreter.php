<?php

declare(strict_types=1);

namespace Konventix\Messaging\Templates;

use ArrayAccess;
use ArrayObject;
use Closure;
use Illuminate\Support\Facades\View;
use Konventix\Messaging\Exceptions\UnsafeTemplateException;
use RuntimeException;
use Traversable;

/**
 * Runs a brand's template override without compiling it to anything (#745,
 * operator decision 2026-11-06, follow-up to #691).
 *
 * `TemplateOverrideGuard` has to predict what Blade will do with user text,
 * because Blade turns that text into PHP and then runs it; five holes in a
 * row (#691) were places where the prediction and Blade disagreed. This
 * class has no such gap: it reads the same grammar the guard allows and
 * evaluates it itself, so the only things a template can reach are the
 * payload it is rendered with. It never produces PHP and never calls
 * Blade. The default templates in code stay Blade.
 *
 * The grammar, identical to the guard's: plain text; `{{ $field }}` and
 * `{{ $field ?? 'literal' }}` (HTML-escaped like Blade's `e()`);
 * `{{ __($field) }}` / `{{ __($field, $field) }}`; `@if`/`@elseif`/`@unless`
 * on a field with an optional `!` and at most one comparison against a
 * scalar literal; `@isset($name)` / `@empty($name)`; `@foreach ($name as
 * $item)`; `@else` and the `@end…` closers. A field is `$name` with quoted
 * indexes (`$line['label']`). Anything else is refused at parse time.
 *
 * Output is meant to be byte-identical to what Blade produces for the same
 * accepted template, including its two whitespace quirks: a newline right
 * after a directive is swallowed (PHP eats it after `?>`), and `@@` /
 * `@{{` print the directive or echo literally. Where Blade would crash on a
 * missing field (undefined variable or array key, a non-iterable in
 * `@foreach`) so does this, because a bad payload has to fail visibly in the
 * delivery log rather than send a half-empty mail. The differences that
 * remain are listed in `TemplateInterpreterEqualityTest`.
 *
 * Text-level refusals the guard makes only because Blade would compile them
 * (component tags, `wire:key`, PHP tags, `{!!`, a known directive glued to a
 * word, the variables every view shares) are kept, so a template that one
 * engine accepts the other accepts too and the switch can be flipped back.
 */
final class TemplateInterpreter
{
    /** Config switch: `blade` (today's guarded Blade) or `interpreter`. */
    public const string CONFIG_KEY = 'messaging.templates.engine';

    private const int MAX_DEPTH = 64;

    private const string FIELD = '\$[a-zA-Z_][a-zA-Z0-9_]*(?:\[\'[a-zA-Z0-9_-]+\'\]|\[\"[a-zA-Z0-9_-]+\"\])*';

    private const string COMPARISON = '(?:===|!==|<=|>=|<|>)';

    private const string LITERAL = '\'[^\'\\\\]*\'|-?\d+|true|false|null';

    private const array KNOWN_DIRECTIVES = [
        'if', 'elseif', 'unless', 'isset', 'empty', 'foreach',
        'else', 'endif', 'endunless', 'endisset', 'endempty', 'endforeach',
    ];

    private const array CLOSERS = ['endif', 'endunless', 'endisset', 'endempty'];

    public static function enabled(): bool
    {
        return config(self::CONFIG_KEY) === 'interpreter';
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws UnsafeTemplateException when the template is outside the grammar
     */
    public function render(string $template, array $data): string
    {
        $program = $this->parse($template);
        $scope = new ArrayObject($data);

        // Blade's PHP engine ltrims what a view prints, so a template that opens
        // with a newline or a directive and a space starts at its first word.
        return ltrim($this->run($program, $scope));
    }

    /**
     * Parses a template and discards the result: the save and preview checks
     * only need to know it is inside the grammar and well formed.
     *
     * @return list<Closure(ArrayObject<string, mixed>): string>
     *
     * @throws UnsafeTemplateException
     */
    public function parse(string $template): array
    {
        $this->assertTextIsAllowed($template);

        $tokens = $this->tokenize($template);
        $index = 0;
        [$program, $stop] = $this->parseBody($tokens, $index, 0);

        if ($stop !== null) {
            throw new UnsafeTemplateException($stop['fragment'], $stop['offset']);
        }

        return $program;
    }

    /**
     * What Blade would have compiled or refused before the grammar even
     * applies. Kept so the two engines accept the same set of templates.
     */
    private function assertTextIsAllowed(string $template): void
    {
        foreach (['<?', '?>', '{!!'] as $forbidden) {
            $position = mb_strpos($template, $forbidden);

            if ($position !== false) {
                throw new UnsafeTemplateException($forbidden, $position);
            }
        }

        foreach (['/<\s*\/?\s*(?:x|livewire|flux)[-:]/i', '/wire\s*:\s*key/i'] as $pattern) {
            if (preg_match($pattern, $template, $match, PREG_OFFSET_CAPTURE) === 1) {
                throw new UnsafeTemplateException($match[0][0], $match[0][1]);
            }
        }

        // Blade lifts `@verbatim … @endverbatim` and `@php … @endphp` out before
        // anything else, even glued to a word, so neither is text here.
        if (preg_match('/(?<!@)@(?:verbatim.*?@endverbatim|php\b.*?@endphp)/s', $template, $match, PREG_OFFSET_CAPTURE) === 1) {
            throw new UnsafeTemplateException($match[0][0], $match[0][1]);
        }

        // A known directive glued to the end of a word is the silent-failure
        // trap (`bezahlt@else`); `info@example.com` stays text.
        if (preg_match_all('/@([a-zA-Z]+)/', $template, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as $i => [$fragment, $offset]) {
                $before = $offset > 0 ? $template[$offset - 1] : '';

                if (preg_match('/[a-zA-Z0-9_]/', $before) === 1 && in_array($matches[1][$i][0], self::KNOWN_DIRECTIVES, true)) {
                    throw new UnsafeTemplateException($fragment, $offset);
                }
            }
        }
    }

    /**
     * Splits the template into text, echoes and directives with the same
     * regexes Blade uses, so both read a string the same way.
     *
     * @return list<array{type: string, offset: int, fragment: string, text?: string, escaped?: bool, expression?: string, name?: string, args?: string|null, ws?: string}>
     */
    private function tokenize(string $template): array
    {
        $echo = '/(@)?\{\{\s*(.+?)\s*\}\}(\r?\n)?/s';
        $directive = '/\B@(@?\w+(?:::\w+)?)([ \t]*)(\((?:[^()]++|(?3))*+\))?/';

        $tokens = [];
        $position = 0;
        $length = strlen($template);
        // PHP eats one newline right after a closing tag: the text after a
        // directive that Blade compiled to a bare tag loses its first one.
        $swallow = false;

        while ($position < $length) {
            $nextEcho = preg_match($echo, $template, $e, PREG_OFFSET_CAPTURE, $position) === 1 ? $e : null;
            $nextDirective = preg_match($directive, $template, $d, PREG_OFFSET_CAPTURE, $position) === 1 ? $d : null;

            if ($nextEcho === null && $nextDirective === null) {
                break;
            }

            $useEcho = $nextEcho !== null && ($nextDirective === null || $nextEcho[0][1] <= $nextDirective[0][1]);
            $match = $useEcho ? $nextEcho : $nextDirective;
            $start = $match[0][1];

            if ($start > $position) {
                $text = substr($template, $position, $start - $position);
                $tokens[] = ['type' => 'text', 'offset' => $position, 'fragment' => $text, 'text' => $this->swallowNewline($text, $swallow)];
            }

            $swallow = false;
            $whole = $match[0][0];

            if ($useEcho) {
                if ($match[1][0] === '@') {
                    // `@{{ … }}`: Blade prints the echo literally, newline and all.
                    $this->assertEchoIsAllowed(substr($whole, 1), $start + 1);
                    $tokens[] = ['type' => 'text', 'offset' => $start, 'fragment' => $whole, 'text' => substr($whole, 1), 'escaped' => true];
                } else {
                    $source = substr($whole, 0, strlen($whole) - strlen($match[3][0] ?? ''));
                    $this->assertEchoIsAllowed($source, $start);
                    $tokens[] = ['type' => 'echo', 'offset' => $start, 'fragment' => $source, 'expression' => $match[2][0], 'text' => $match[3][0] ?? ''];
                }
            } else {
                $name = $match[1][0];

                // `@1`, `@_x`: the guard never reads these as directives and
                // Blade leaves unknown ones alone, so they are text.
                if (preg_match('/^[a-zA-Z]/', $name) !== 1 && ! str_starts_with($name, '@')) {
                    $tokens[] = ['type' => 'text', 'offset' => $start, 'fragment' => $whole, 'text' => $whole, 'escaped' => true];
                    $position = $start + strlen($whole);

                    continue;
                }

                $args = isset($match[3]) && $match[3][0] !== '' ? $match[3][0] : null;
                $ws = $match[2][0];

                // A directive glued to the next word (`@if($a)x`) is refused, as the guard does.
                $end = $args !== null ? $start + strlen($whole) : $start + 1 + strlen($name);

                if (isset($template[$end]) && preg_match('/[a-zA-Z0-9_]/', $template[$end]) === 1) {
                    throw new UnsafeTemplateException(substr($whole, 0, $end - $start), $start);
                }

                if (str_starts_with($name, '@')) {
                    // `@@if(…)`: Blade drops the first `@` and prints the rest, spacing aside.
                    if (preg_match('/^@[a-zA-Z]/', $name) === 1) {
                        $this->assertDirectiveIsAllowed(substr($name, 1), $args, $whole, $start + 1);
                    }

                    $tokens[] = ['type' => 'text', 'offset' => $start, 'fragment' => $whole, 'text' => $args !== null ? $name.$args : $name.$ws, 'escaped' => true];
                } else {
                    $tokens[] = ['type' => 'directive', 'offset' => $start, 'fragment' => $whole, 'name' => $name, 'args' => $args, 'ws' => $ws];
                    $swallow = $args !== null || $ws === '';

                    // Blade puts the spaces after a bare directive back behind its tag.
                    if ($args === null && $ws !== '') {
                        $tokens[] = ['type' => 'text', 'offset' => $start, 'fragment' => $ws, 'text' => $ws];
                    }
                }
            }

            $position = $start + strlen($whole);
        }

        if ($position < $length) {
            $text = substr($template, $position);
            $tokens[] = ['type' => 'text', 'offset' => $position, 'fragment' => $text, 'text' => $this->swallowNewline($text, $swallow)];
        }

        foreach ($tokens as $token) {
            if ($token['type'] === 'text' && ($at = strpos($token['text'], '{{')) !== false && empty($token['escaped'])) {
                throw new UnsafeTemplateException('{{', $token['offset'] + $at);
            }
        }

        return $tokens;
    }

    private function swallowNewline(string $text, bool $swallow): string
    {
        if (! $swallow) {
            return $text;
        }

        if (str_starts_with($text, "\r\n")) {
            return substr($text, 2);
        }

        return str_starts_with($text, "\n") ? substr($text, 1) : $text;
    }

    private function assertEchoIsAllowed(string $echo, int $offset): void
    {
        if ($this->parseEcho($echo) === null) {
            throw new UnsafeTemplateException($echo, $offset);
        }

        $this->assertNotReservedVariable($echo, $offset);
    }

    /**
     * @return array{field: string, fallback: string|null, params: string|null, translate: bool}|null
     */
    private function parseEcho(string $echo): ?array
    {
        $field = self::FIELD;
        $plain = '/^\{\{\s*('.$field.')\s*(?:\?\?\s*\'([^\'\\\\]*)\')?\s*\}\}$/';
        $translate = '/^\{\{\s*__\(\s*('.$field.')\s*(?:,\s*('.$field.')\s*)?\)\s*\}\}$/';

        if (preg_match($plain, $echo, $m) === 1) {
            return ['field' => $m[1], 'fallback' => $m[2] ?? null, 'params' => null, 'translate' => false];
        }

        if (preg_match($translate, $echo, $m) === 1) {
            return ['field' => $m[1], 'fallback' => null, 'params' => $m[2] ?? null, 'translate' => true];
        }

        return null;
    }

    private function assertDirectiveIsAllowed(string $name, ?string $args, string $fragment, int $offset): void
    {
        if ($args !== null) {
            $this->assertNotReservedVariable($args, $offset);
        }

        if (! in_array($name, self::KNOWN_DIRECTIVES, true)) {
            throw new UnsafeTemplateException($fragment, $offset);
        }

        if (in_array($name, ['if', 'elseif', 'unless'], true)) {
            if ($args === null || $this->parseCondition($args) === null) {
                throw new UnsafeTemplateException($fragment, $offset);
            }

            return;
        }

        if ($name === 'isset' || $name === 'empty') {
            if ($args === null || preg_match('/^\(\s*(\$[a-zA-Z_][a-zA-Z0-9_]*)\s*\)$/', $args) !== 1) {
                throw new UnsafeTemplateException($fragment, $offset);
            }

            return;
        }

        if ($name === 'foreach') {
            if ($args === null || preg_match('/^\(\s*\$[a-zA-Z_][a-zA-Z0-9_]*\s+as\s+\$[a-zA-Z_][a-zA-Z0-9_]*\s*\)$/', $args) !== 1) {
                throw new UnsafeTemplateException($fragment, $offset);
            }

            return;
        }

        // `@else` and the closers take nothing.
        if ($args !== null) {
            throw new UnsafeTemplateException($fragment, $offset);
        }
    }

    /**
     * The same rule as the guard: a variable no payload can be, PHP's own
     * superglobals and `$this`, Blade's internals and every variable a view
     * shares. The interpreter could not reach them anyway; refusing them
     * keeps a template valid or invalid in both engines.
     */
    private function assertNotReservedVariable(string $fragment, int $offset): void
    {
        $shared = array_map(
            fn (string $name): string => preg_quote($name, '/'),
            ['app', 'errors', ...array_keys(View::getShared())],
        );

        $reserved = 'GLOBALS|this|_[A-Z]+|__[A-Za-z0-9_]*|'.implode('|', $shared);

        if (preg_match('/\$(?:'.$reserved.')(?![A-Za-z0-9_])/', $fragment) === 1) {
            throw new UnsafeTemplateException($fragment, $offset);
        }
    }

    /**
     * @return array{negate: bool, field: string, operator: string|null, literal: string|null}|null
     */
    private function parseCondition(string $args): ?array
    {
        $pattern = '/^\(\s*(!?)\s*('.self::FIELD.')(?:\s*('.self::COMPARISON.')\s*('.self::LITERAL.'))?\s*\)$/';

        if (preg_match($pattern, $args, $m) !== 1) {
            return null;
        }

        return ['negate' => $m[1] === '!', 'field' => $m[2], 'operator' => $m[3] ?? null, 'literal' => $m[4] ?? null];
    }

    /**
     * @param  list<array<string, mixed>>  $tokens
     * @return array{0: list<Closure(ArrayObject<string, mixed>): string>, 1: array{name: string, fragment: string, offset: int, args: string|null}|null}
     */
    private function parseBody(array $tokens, int &$index, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new UnsafeTemplateException('nesting', 0);
        }

        $body = [];

        while ($index < count($tokens)) {
            $token = $tokens[$index++];
            /** @var string $type */
            $type = $token['type'];
            /** @var string $fragment */
            $fragment = $token['fragment'];
            /** @var int $offset */
            $offset = $token['offset'];

            if ($type === 'text') {
                /** @var string $text */
                $text = $token['text'];
                $body[] = static fn (ArrayObject $scope): string => $text;

                continue;
            }

            if ($type === 'echo') {
                $body[] = $this->echoNode($fragment, (string) $token['text']);

                continue;
            }

            /** @var string $name */
            $name = $token['name'];
            /** @var string|null $args */
            $args = $token['args'];
            $this->assertDirectiveIsAllowed($name, $args, $fragment, $offset);

            if (in_array($name, ['else', 'elseif', 'endforeach', ...self::CLOSERS], true)) {
                return [$body, ['name' => $name, 'fragment' => $fragment, 'offset' => $offset, 'args' => $args]];
            }

            $body[] = match ($name) {
                'foreach' => $this->foreachNode((string) $args, $tokens, $index, $depth, $fragment, $offset),
                default => $this->ifNode($name, (string) $args, $tokens, $index, $depth, $fragment, $offset),
            };
        }

        return [$body, null];
    }

    /**
     * @param  list<array<string, mixed>>  $tokens
     * @return Closure(ArrayObject<string, mixed>): string
     */
    private function ifNode(string $name, string $args, array $tokens, int &$index, int $depth, string $fragment, int $offset): Closure
    {
        $branches = [];
        $condition = $this->conditionFor($name, $args);
        $sawElse = false;

        while (true) {
            [$body, $stop] = $this->parseBody($tokens, $index, $depth + 1);

            if ($stop === null) {
                throw new UnsafeTemplateException($fragment, $offset);
            }

            $branches[] = [$condition, $body];

            if (in_array($stop['name'], self::CLOSERS, true)) {
                break;
            }

            if ($stop['name'] === 'endforeach' || $sawElse) {
                throw new UnsafeTemplateException($stop['fragment'], $stop['offset']);
            }

            if ($stop['name'] === 'else') {
                $sawElse = true;
                $condition = null;

                continue;
            }

            $condition = $this->conditionFor('elseif', (string) $stop['args']);
        }

        return function (ArrayObject $scope) use ($branches): string {
            foreach ($branches as [$condition, $body]) {
                if ($condition === null || $condition($scope)) {
                    return $this->run($body, $scope);
                }
            }

            return '';
        };
    }

    /**
     * @return Closure(ArrayObject<string, mixed>): bool
     */
    private function conditionFor(string $name, string $args): Closure
    {
        if ($name === 'isset' || $name === 'empty') {
            $variable = $this->capture('/\$([a-zA-Z_][a-zA-Z0-9_]*)/', $args)[1];

            return $name === 'isset'
                ? static fn (ArrayObject $scope): bool => isset($scope[$variable])
                : static fn (ArrayObject $scope): bool => empty($scope[$variable]);
        }

        $parsed = $this->parseCondition($args) ?? throw new UnsafeTemplateException($args, 0);
        $field = $parsed['field'];
        $negateAll = $name === 'unless';
        $operator = $parsed['operator'];
        $literal = $parsed['literal'] === null ? null : $this->literalValue($parsed['literal']);
        $bang = $parsed['negate'];

        return function (ArrayObject $scope) use ($field, $negateAll, $operator, $literal, $bang): bool {
            $value = $this->lookup($scope, $field, false);

            // `!` binds tighter than a comparison in PHP: `!$a === 'x'` is `(!$a) === 'x'`.
            if ($bang) {
                $value = ! $value;
            }

            $result = $operator === null ? (bool) $value : match ($operator) {
                '===' => $value === $literal,
                '!==' => $value !== $literal,
                '<' => $value < $literal,
                '<=' => $value <= $literal,
                '>' => $value > $literal,
                default => $value >= $literal,
            };

            return $negateAll ? ! $result : $result;
        };
    }

    private function literalValue(string $literal): string|int|float|bool|null
    {
        if (str_starts_with($literal, "'")) {
            return substr($literal, 1, -1);
        }

        return match ($literal) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $this->integerLiteral($literal),
        };
    }

    private function integerLiteral(string $literal): int|float
    {
        $negative = str_starts_with($literal, '-');
        $digits = ltrim($literal, '-');

        // PHP reads a leading zero as octal, and a digit above 7 there is a parse error.
        if (strlen($digits) > 1 && $digits[0] === '0') {
            if (preg_match('/^[0-7]+$/', $digits) !== 1) {
                throw new UnsafeTemplateException($literal, 0);
            }

            $value = octdec($digits);
        } else {
            $value = (float) $digits > PHP_INT_MAX ? (float) $digits : (int) $digits;
        }

        return $negative ? -$value : $value;
    }

    /**
     * @param  list<array<string, mixed>>  $tokens
     * @return Closure(ArrayObject<string, mixed>): string
     */
    private function foreachNode(string $args, array $tokens, int &$index, int $depth, string $fragment, int $offset): Closure
    {
        $m = $this->capture('/\$([a-zA-Z_][a-zA-Z0-9_]*)\s+as\s+\$([a-zA-Z_][a-zA-Z0-9_]*)/', $args);
        [$list, $item] = [$m[1], $m[2]];

        [$body, $stop] = $this->parseBody($tokens, $index, $depth + 1);

        if ($stop === null) {
            throw new UnsafeTemplateException($fragment, $offset);
        }

        if ($stop['name'] !== 'endforeach') {
            throw new UnsafeTemplateException($stop['fragment'], $stop['offset']);
        }

        return function (ArrayObject $scope) use ($list, $item, $body): string {
            $items = $this->lookup($scope, '$'.$list, false);

            if (! is_array($items) && ! $items instanceof Traversable) {
                throw new RuntimeException('foreach over a non-iterable payload field $'.$list);
            }

            $out = '';

            foreach ($items as $value) {
                $scope[$item] = $value;
                $out .= $this->run($body, $scope);
            }

            return $out;
        };
    }

    /**
     * @return Closure(ArrayObject<string, mixed>): string
     */
    private function echoNode(string $source, string $newline): Closure
    {
        $echo = $this->parseEcho($source) ?? throw new UnsafeTemplateException($source, 0);
        $field = $echo['field'];
        $fallback = $echo['fallback'];
        $params = $echo['params'];
        $translate = $echo['translate'];

        return function (ArrayObject $scope) use ($field, $fallback, $params, $translate, $newline): string {
            if ($translate) {
                $key = $this->lookup($scope, $field, false);
                $replace = $params === null ? [] : $this->lookup($scope, $params, false);
                $value = __($key, $replace);
            } elseif ($fallback !== null) {
                $value = $this->lookup($scope, $field, true) ?? $fallback;
            } else {
                $value = $this->lookup($scope, $field, false);
            }

            // Blade prints the echo and then PHP drops the first newline after the tag,
            // which is why Blade doubles it: net, the newline stays.
            return e($value).$newline;
        };
    }

    /**
     * @param  list<Closure(ArrayObject<string, mixed>): string>  $program
     * @param  ArrayObject<string, mixed>  $scope
     */
    private function run(array $program, ArrayObject $scope): string
    {
        $out = '';

        foreach ($program as $node) {
            $out .= $node($scope);
        }

        return $out;
    }

    /**
     * `$quiet` is PHP's `??`: a missing variable, key or a null on the way
     * is null. Otherwise it is what Blade does, a warning turned into an
     * exception.
     *
     * @param  ArrayObject<string, mixed>  $scope
     */
    private function lookup(ArrayObject $scope, string $field, bool $quiet): mixed
    {
        $name = $this->capture('/^\$([a-zA-Z_][a-zA-Z0-9_]*)/', $field);
        preg_match_all('/\[[\'"]([a-zA-Z0-9_-]+)[\'"]\]/', $field, $keys);

        if (! isset($scope[$name[1]]) && ! $scope->offsetExists($name[1])) {
            return $quiet ? null : throw new RuntimeException('Undefined variable $'.$name[1]);
        }

        $value = $scope[$name[1]];

        foreach ($keys[1] as $key) {
            if (is_array($value)) {
                if (array_key_exists($key, $value)) {
                    $value = $value[$key];
                } elseif ($quiet) {
                    return null;
                } else {
                    throw new RuntimeException("Undefined array key \"{$key}\"");
                }
            } elseif ($value instanceof ArrayAccess) {
                if ($quiet && ! $value->offsetExists($key)) {
                    return null;
                }

                $value = $value[$key];
            } elseif (is_string($value) && ctype_digit($key) && (int) $key < strlen($value)) {
                $value = $value[(int) $key];
            } elseif ($value === null || is_scalar($value)) {
                if ($quiet) {
                    return null;
                }

                throw new RuntimeException("Cannot read offset \"{$key}\" of a ".get_debug_type($value));
            } else {
                throw new RuntimeException('Cannot use an object of type '.get_debug_type($value).' as an array');
            }

            if ($value === null && $quiet) {
                return null;
            }
        }

        return $value;
    }

    /**
     * @return array<int, string>
     */
    private function capture(string $pattern, string $subject): array
    {
        if (preg_match($pattern, $subject, $matches) !== 1) {
            throw new UnsafeTemplateException($subject, 0);
        }

        return $matches;
    }
}
