<?php

declare(strict_types=1);

namespace Konventix\Messaging\Templates;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Konventix\Messaging\Exceptions\UnsafeTemplateException;
use Throwable;

/**
 * An override is raw Blade, and Blade is PHP: `@php`, `{!! !!}`, `@include`,
 * and even a plain `{{ }}` echo all evaluate arbitrary PHP expressions —
 * `{{ exec('id') }}` is exactly as dangerous as `@php exec('id') @endphp`.
 * `messaging.manage-message-templates` is a brand-operator permission, not
 * a superuser one, and `TemplateAdminController::preview()` executes a
 * draft without ever saving it — a deny-list of "bad words" cannot close
 * this off, so this is an allow-list instead: an override may contain plain
 * text, a `{{ $field }}` / `{{ $field ?? 'literal' }}` echo of a payload
 * field, `{{ __($field) }}` / `{{ __($field, $field) }}` — a translation of
 * a payload field a producer module filled in with the English catalog
 * sentence rather than the rendered one (#338, `TemplateRenderer`'s
 * `Locales::within()`), the second field a payload array of that
 * sentence's `:placeholder` values — and `@if`/`@elseif`/`@unless`/
 * `@isset`/`@empty`/`@foreach` gated on
 * a payload field with at most one comparison against a scalar *literal*
 * (`===`, `!==`, `<`, `<=`, `>`, `>=` — #9 added the four ordering ones so
 * a template can say "overdue" without a ternary). Everything else is
 * refused, including every other directive by name (`@php`, `@include`,
 * `@inject`, `@component`, `@livewire`, `@json`, `@method`, `@csrf`, `@dd`,
 * …) — allow-listing is what keeps this closed against a directive nobody
 * thought to deny yet.
 *
 * `__()` is allow-listed as a call, not as a directive, because it cannot
 * do what this guard exists to stop: it takes a string and an optional
 * replacement array and returns a looked-up or `strtr()`-substituted
 * string — no code execution, no file or network access, unlike `@php`,
 * `@include` or an unescaped `{!! !!}`. Both of its arguments here are
 * still field-only (no literal, no expression), so an override cannot pass
 * it anything the payload does not already contain.
 *
 * An `@` that Blade itself would never read as a directive is left alone:
 * Blade's directive regex demands a non-word boundary before the `@`, so
 * `info@example.com` is plain text to Blade and refusing it (#9) was the
 * guard reading danger into a signature. A *known* directive glued to a
 * preceding word stays refused — `bezahlt@else` is the trap
 * `.ai/rules/app-modules-src.md` records, where the template silently
 * stops doing what it looks like it does.
 *
 * Applied to both `subject` and `body`, before the compile check
 * (`SaveTemplateOverride`) and before rendering a preview
 * (`TemplateAdminController::preview()`) — a draft that never gets saved
 * is still executed.
 */
final class TemplateOverrideGuard
{
    /** @var list<string> */
    private const array CONDITIONAL_DIRECTIVES = ['if', 'elseif', 'unless'];

    /** @var list<string> */
    private const array IDENTITY_DIRECTIVES = ['isset', 'empty'];

    private const string FOREACH_DIRECTIVE = 'foreach';

    /** @var list<string> */
    private const array BARE_DIRECTIVES = ['else', 'endif', 'endunless', 'endisset', 'endempty', 'endforeach'];

    /**
     * What Blade and Livewire generate around the allowed directives, with
     * nothing from the template in it.
     *
     * @var list<string>
     */
    private const array GENERATED_BLOCKS = [
        '<?php else: ?>',
        '<?php endif; ?>',
        '<?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>',
        '<?php if(\\Livewire\\Mechanisms\\ExtendBlade\\ExtendBlade::isRenderingLivewireComponent()): ?>',
        '<?php \\Livewire\\Features\\SupportCompiledWireKeys\\SupportCompiledWireKeys::openLoop(); ?>',
        '<?php \\Livewire\\Features\\SupportCompiledWireKeys\\SupportCompiledWireKeys::startLoopIteration(); ?>',
        '<?php \\Livewire\\Features\\SupportCompiledWireKeys\\SupportCompiledWireKeys::endLoop(); ?>',
        '<?php \\Livewire\\Features\\SupportCompiledWireKeys\\SupportCompiledWireKeys::closeLoop(); ?>',
    ];

    /** Shared by the framework in every view, or by its session middleware. */
    private const array SHARED_VIEW_VARIABLES = ['app', 'errors'];

    /**
     * The comparisons a condition may make. Identity first so `!==` is
     * never read as `!` plus something, and the two-character ordering
     * operators before their one-character prefixes.
     */
    private const string COMPARISON = '(?:===|!==|<=|>=|<|>)';

    private const string FIELD = '\$[a-zA-Z_][a-zA-Z0-9_]*(?:\[[\'"][a-zA-Z0-9_-]+[\'"]\])*';

    /** A bare `$identifier`, no index access — `@isset`/`@empty`'s narrower grammar. */
    private const string IDENTIFIER = '\$[a-zA-Z_][a-zA-Z0-9_]*';

    public function assertSafe(string $blade): void
    {
        // With the interpreter engine (#745) nothing is compiled, so there is no
        // Blade behaviour to predict: the interpreter's own parse is the check.
        if (TemplateInterpreter::enabled()) {
            app(TemplateInterpreter::class)->parse($blade);

            return;
        }

        // Refused outright, no allow-listed shape exists for any of these:
        // a raw PHP tag escapes Blade entirely, and unescaped output prints
        // whatever the expression returns without htmlspecialchars.
        foreach (['<?', '?>', '{!!'] as $forbidden) {
            $position = mb_strpos($blade, $forbidden);

            if ($position !== false) {
                throw new UnsafeTemplateException($forbidden, $position);
            }
        }

        $this->assertNoCompiledMarkup($blade);
        $this->assertEchoesSafe($blade);
        $this->assertDirectivesSafe($blade);
        $this->assertCompilesToAllowedPhp($blade);
    }

    /**
     * The checks above predict from the text what Blade will do, and every
     * hole found so far (#691) was a place where that prediction and Blade
     * disagreed: Livewire rewrites `@endif` before the directive pass, so a
     * directive glued to it, which reads as text above, compiles after all.
     * So the last word goes to the compiler: whatever it produces for this
     * template has to be PHP this guard means to allow, block by block.
     *
     * A template that does not compile is left to the callers, which already
     * report it, and no PHP comes out of it to judge or to run. A vendor
     * upgrade that generates a new block fails here, closed, and the
     * invariant test names the block.
     */
    private function assertCompilesToAllowedPhp(string $blade): void
    {
        try {
            $compiled = Blade::compileString($blade);
        } catch (Throwable) {
            return;
        }

        preg_match_all('/<\?php.*?\?>/s', $compiled, $blocks);

        foreach ($blocks[0] as $block) {
            if (! $this->isAllowedCompiledBlock($block)) {
                throw new UnsafeTemplateException($block, 0);
            }
        }

        $outside = preg_replace('/<\?php.*?\?>/s', '', $compiled) ?? $compiled;

        if (str_contains($outside, '<?')) {
            throw new UnsafeTemplateException('<?', 0);
        }
    }

    private function isAllowedCompiledBlock(string $block): bool
    {
        if (in_array($block, self::GENERATED_BLOCKS, true)) {
            return true;
        }

        $field = self::FIELD;
        $identifier = self::IDENTIFIER;
        $literal = '\'[^\'\\\\]*\'';
        $condition = '!?\s*'.$field.'(?:\s*'.self::COMPARISON.'\s*(?:'.$literal.'|-?\d+|true|false|null))?\s*';

        $shapes = [
            '<\?php echo e\(\s*'.$field.'\s*(?:\?\?\s*'.$literal.'\s*)?\); \?>',
            '<\?php echo e\(__\(\s*'.$field.'\s*(?:,\s*'.$field.'\s*)?\)\); \?>',
            '<\?php (?:else)?if\(\s*'.$condition.'\): \?>',
            '<\?php if \(! \(\s*'.$condition.'\)\): \?>',
            '<\?php if\((?:isset|empty)\(\s*'.$identifier.'\s*\)\): \?>',
        ];

        foreach ($shapes as $shape) {
            if (preg_match('/^'.$shape.'$/', $block) === 1) {
                return true;
            }
        }

        $loop = '<\?php \$__currentLoopData = '.$identifier.'; \$__env->addLoop\(\$__currentLoopData\); foreach\(\$__currentLoopData as '.$identifier.'\): \$__env->incrementLoopIndices\(\); \$loop = \$__env->getLastLoop\(\); \?>';

        return preg_match('/^'.$loop.'$/', $block) === 1;
    }

    /**
     * Blade rewrites more than echoes and directives, and it does so
     * *before* the echo and directive passes this guard reasons about
     * (`BladeCompiler::compileString()`): `ComponentTagCompiler` turns
     * `<x-…>` / `<x:…>` tags and `<x-slot>` into PHP whose bound attributes
     * (`:attr="…"`) are evaluated expressions, and the Livewire precompiler
     * this app boots does the same for `<livewire:…>` (a Flux package would
     * add `<flux:…>`; refused too, so installing one cannot reopen this).
     * Blade's regexes allow whitespace after `<` and before `/`, and the
     * guard matches case-insensitively on top, so no spelling is left
     * that Blade still reads. Plain HTML that merely starts with an `x`
     * (`<xml>`, `<xmp>`, `<x>`) is not touched: Blade needs the `-` or `:`
     * right after the `x`.
     *
     * Livewire's wire-key precompiler also splices a `wire:key="…"`
     * attribute value into generated PHP, in a plain element and with no
     * component tag around it, so that attribute is refused as well.
     *
     * `@verbatim`/`@php` stores and registered extensions are covered by the
     * allow-list (no such directive is allowed) and by the canary test that
     * fails if the app ever registers a Blade extension.
     */
    private function assertNoCompiledMarkup(string $blade): void
    {
        $patterns = [
            '/<\s*\/?\s*(?:x|livewire|flux)[-:]/i',
            '/wire\s*:\s*key/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $blade, $match, PREG_OFFSET_CAPTURE) === 1) {
                throw new UnsafeTemplateException($match[0][0], $match[0][1]);
            }
        }
    }

    /**
     * A variable a payload cannot be: PHP's superglobals (`$_ENV`,
     * `$_SERVER`, `$GLOBALS`, …), `$this`, and Blade's own `$__env`-style
     * internals. The field grammar is otherwise "any identifier plus quoted
     * indexes", and `{{ $_ENV['…'] }}` fits it — a read of the process
     * environment without a single function call.
     *
     * Every variable a view shares is one too. The framework shares the
     * application itself as `$app`, and the container and the config are
     * both array-accessible, so quoted indexes alone walk from it to any
     * config value. A payload field cannot be called that, because a shared
     * name is what a render would hand over. The names are read from the
     * factory as well as listed, so a later `View::share()` cannot reopen
     * this.
     */
    private function assertNotReservedVariable(string $fragment, int $offset): void
    {
        $shared = array_map(
            fn (string $name): string => preg_quote($name, '/'),
            [...self::SHARED_VIEW_VARIABLES, ...array_keys(View::getShared())],
        );

        $reserved = 'GLOBALS|this|_[A-Z]+|__[A-Za-z0-9_]*|'.implode('|', $shared);

        if (preg_match('/\$(?:'.$reserved.')(?![A-Za-z0-9_])/', $fragment) === 1) {
            throw new UnsafeTemplateException($fragment, $offset);
        }
    }

    /**
     * The second `__()` argument is accepted as a field, not typed further:
     * the guard only knows shapes, laravel-data's payload only knows
     * `array<string, mixed>` on the wire, and neither can see, ahead of a
     * render, whether a given field actually holds
     * `array<string, scalar>` — the replacement shape `__()`/`strtr()`
     * expects (`support.request-notice`'s `$titleParams`). No runtime catch
     * is added here for a field of another shape (controller ruling): a
     * payload built wrong fails exactly like any other bad override —
     * `TemplateRenderer::render()` (or `Blade::render()` inside it) throws,
     * `SaveTemplateOverride`'s compile check against the template's `sample`
     * catches that before an override is ever stored, and a send that still
     * reaches it (a producer module's own payload, not an override) throws
     * out of `SendQueuedMessage::handle()` before its `try`/`catch` around
     * the channel send — so no per-attempt `MessageFailed` fires — but the
     * queue's own failure handling still calls the job's `failed()` hook,
     * which marks the log row `status: Failed` with `last_error` set. A bad
     * shape fails visibly in the delivery log; it never silently mangles
     * the mail.
     */
    private function assertEchoesSafe(string $blade): void
    {
        $field = self::FIELD;
        $allowed = '/^\{\{\s*(?:'
            .$field.'\s*(?:\?\?\s*\'[^\'\\\\]*\')?' // {{ $field }} / {{ $field ?? 'literal' }}
            .'|__\(\s*'.$field.'\s*(?:,\s*'.$field.'\s*)?\)' // {{ __($field) }} / {{ __($field, $field) }} — accepted shapes: array<string, scalar> for the second field
            .')\s*\}\}$/';

        if (preg_match_all('/\{\{.*?\}\}/s', $blade, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$echo, $offset]) {
                if (! preg_match($allowed, $echo)) {
                    throw new UnsafeTemplateException($echo, $offset);
                }

                $this->assertNotReservedVariable($echo, $offset);
            }
        }

        // Every well-formed `{{ ... }}` pair above was stripped; anything
        // left containing `{{` is either unmatched (no closing `}}`
        // anywhere) or nested in a way the pattern above did not consume —
        // both are refused rather than guessed at.
        $remainder = preg_replace('/\{\{.*?\}\}/s', '', $blade) ?? $blade;

        $strayPosition = mb_strpos($remainder, '{{');

        if ($strayPosition !== false) {
            throw new UnsafeTemplateException('{{', $strayPosition);
        }
    }

    /**
     * Every directive name the allow-list recognises, in one list: the
     * glued-directive check has to tell "a directive in the wrong place"
     * apart from "an `@` inside a word".
     *
     * @return list<string>
     */
    private static function knownDirectives(): array
    {
        return [
            ...self::CONDITIONAL_DIRECTIVES,
            ...self::IDENTITY_DIRECTIVES,
            self::FOREACH_DIRECTIVE,
            ...self::BARE_DIRECTIVES,
        ];
    }

    private function assertDirectivesSafe(string $blade): void
    {
        if (preg_match_all('/@([a-zA-Z]+)([ \t]*\((?:[^()]|\([^()]*\))*\))?/', $blade, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return;
        }

        foreach ($matches[0] as $index => [$fragment, $offset]) {
            $name = $matches[1][$index][0];
            $args = trim($matches[2][$index][0] ?? '');

            $this->assertNotReservedVariable($args, $offset);

            // The glued-directive trap (.ai/rules/app-modules-src.md):
            // Blade's own directive regex needs a non-word boundary on
            // both sides, or the directive is left as literal text and
            // everything from the previous directive onward silently fails
            // to compile as intended.
            $before = $offset > 0 ? $blade[$offset - 1] : null;
            $after = $blade[$offset + strlen($fragment)] ?? null;
            $glued = $before !== null && preg_match('/[a-zA-Z0-9_]/', $before) === 1;

            if ($glued) {
                // Blade will not compile this one at all. Where the word
                // after the `@` is a directive this guard knows, that is
                // the silent-failure trap and the operator is told; where
                // it is not — `info@example.com`, an `@handle` inside a
                // word — it is text, and text is what the allow-list is
                // for (#9).
                if (! in_array($name, self::knownDirectives(), true)) {
                    continue;
                }

                throw new UnsafeTemplateException($fragment, $offset);
            }

            if ($after !== null && preg_match('/[a-zA-Z0-9_]/', $after) === 1) {
                throw new UnsafeTemplateException($fragment, $offset);
            }

            if (in_array($name, self::CONDITIONAL_DIRECTIVES, true)) {
                $condition = '/^\(\s*!?\s*'.self::FIELD.'(?:\s*'.self::COMPARISON.'\s*(?:\'[^\'\\\\]*\'|-?\d+|true|false|null))?\s*\)$/';

                if (! preg_match($condition, $args)) {
                    throw new UnsafeTemplateException($fragment, $offset);
                }

                continue;
            }

            if (in_array($name, self::IDENTITY_DIRECTIVES, true)) {
                if (! preg_match('/^\(\s*'.self::IDENTIFIER.'\s*\)$/', $args)) {
                    throw new UnsafeTemplateException($fragment, $offset);
                }

                continue;
            }

            if ($name === self::FOREACH_DIRECTIVE) {
                $loop = '/^\(\s*\$[a-zA-Z_][a-zA-Z0-9_]*\s+as\s+\$[a-zA-Z_][a-zA-Z0-9_]*\s*\)$/';

                if (! preg_match($loop, $args)) {
                    throw new UnsafeTemplateException($fragment, $offset);
                }

                continue;
            }

            if (in_array($name, self::BARE_DIRECTIVES, true)) {
                if ($args !== '') {
                    throw new UnsafeTemplateException($fragment, $offset);
                }

                continue;
            }

            // Anything else — @php, @include, @inject, @component,
            // @livewire, @json, @method, @csrf, @dd, an unknown word — is
            // refused by not being on the list, not by being recognised as
            // dangerous.
            throw new UnsafeTemplateException($fragment, $offset);
        }
    }
}
