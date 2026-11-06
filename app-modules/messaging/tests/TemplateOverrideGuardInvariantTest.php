<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Konventix\Messaging\Exceptions\UnsafeTemplateException;
use Konventix\Messaging\Templates\TemplateOverrideGuard;

/**
 * The guard's own promise, tested from the other side: whatever it accepts,
 * Blade compiles to nothing but the PHP the guard means to allow. The cases
 * in `TemplateOverrideGuardTest` name the shapes someone thought of; this
 * throws combinations of the pieces at it, because the holes found so far
 * (#691) were all places where the guard and Blade read a string differently.
 *
 * Seeded, so a failure repeats. Helpers are prefixed `guardInvariant*`.
 */
function guardInvariantPieces(): array
{
    return [
        'text', ' ', "\n", "\t", "\r\n", "\0", 'ä', "\u{00A0}", "\u{FEFF}", '<', '>', '/', '-', ':', '=', '"', "'", '`', '\\',
        'x', 'x-', 'x:', '<x', '<x-', '</x-', '< x-', '<X-', '<x:', 'x-probe', '<x-probe />', '<x-slot>',
        'livewire', '<livewire:', '<livewire-', 'flux:', '<flux:', 'wire:key', 'wire', ':key', '="a"', ':a="1"',
        '@', '@@', '@if', '@if(', '@if($a)', "@if(\$a === 'b')", '@elseif($a)', '@else', '@endif', '@unless($a)', '@endunless',
        '@isset($a)', '@endisset', '@empty($a)', '@endempty', '@foreach($a as $b)', '@endforeach',
        '@php', '@endphp', '@verbatim', '@endverbatim', '@include', '@json', '@x::y', '@1', '@_', '@if ($a)', "@if\n(\$a)",
        '(', ')', '(1)', "strtoupper('probe')", 'php', 'echo', '{', '}', '{{', '}}', '{{{', '}}}', '{!!', '!!}', '{{--', '--}}', '@{{',
        '{{ $a }}', "{{ \$a ?? 'b' }}", '{{ __($a) }}', '{{ __($a, $b) }}', "{{ \$a['b'] }}", '{{ $a["b"] }}', '{{ $a->b }}', '{{ a() }}',
        '{{ $app }}', "{{ \$app['config'] }}", '{{ $errors }}', '{{ $_ENV }}', '{{ $GLOBALS }}', '{{ $__env }}', '{{ $this }}', '@if($app)', '@isset($app)', '@foreach($app as $b)',
        '$a', '$app', '$this', '<?', '?>', '<?php', '<?=', '<%', '%>', '<script', '<style',
    ];
}

/** The compiled form of each thing the guard allows, and nothing else. */
function guardInvariantIsAllowedBlock(string $block): bool
{
    $field = '\$(?!(?:app|errors|this|GLOBALS|_[A-Z]+|__[A-Za-z0-9_]*)(?![A-Za-z0-9_]))[a-zA-Z_][a-zA-Z0-9_]*(?:\[[\'"][a-zA-Z0-9_-]+[\'"]\])*';
    $identifier = '\$(?!(?:app|errors|this|GLOBALS|_[A-Z]+|__[A-Za-z0-9_]*)(?![A-Za-z0-9_]))[a-zA-Z_][a-zA-Z0-9_]*';
    $literal = '\'[^\'\\\\]*\'';
    $condition = '!?\s*'.$field.'(?:\s*(?:===|!==|<=|>=|<|>)\s*(?:'.$literal.'|-?\d+|true|false|null))?\s*';

    $shapes = [
        '<\?php echo e\(\s*'.$field.'\s*(?:\?\?\s*'.$literal.'\s*)?\);\s*\?>',
        '<\?php echo e\(__\(\s*'.$field.'\s*(?:,\s*'.$field.'\s*)?\)\);\s*\?>',
        '<\?php if\(\s*'.$condition.'\):\s*\?>',
        '<\?php elseif\(\s*'.$condition.'\):\s*\?>',
        '<\?php if \(! \(\s*'.$condition.'\)\):\s*\?>',
        '<\?php if\(isset\(\s*'.$identifier.'\s*\)\):\s*\?>',
        '<\?php if\(empty\(\s*'.$identifier.'\s*\)\):\s*\?>',
        '<\?php else:\s*\?>',
        // Livewire's markers around control flow and loops: its own text, nothing from the template.
        '<\?php \\\\Livewire\\\\Features\\\\SupportCompiledWireKeys\\\\SupportCompiledWireKeys::(?:openLoop|startLoopIteration|endLoop|closeLoop)\(\);\s*\?>',
        '<\?php if\(\\\\Livewire\\\\Mechanisms\\\\ExtendBlade\\\\ExtendBlade::isRenderingLivewireComponent\(\)\):\s*\?>',
        '<\?php endif;\s*\?>',
        '<\?php \$__currentLoopData = '.$identifier.'; \$__env->addLoop\(\$__currentLoopData\); foreach\(\$__currentLoopData as '.$identifier.'\): \$__env->incrementLoopIndices\(\); \$loop = \$__env->getLastLoop\(\); \?>',
        '<\?php endforeach; \$__env->popLoop\(\); \$loop = \$__env->getLastLoop\(\); \?>',
    ];

    foreach ($shapes as $shape) {
        if (preg_match('/^'.$shape.'$/s', $block) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * @return string|null what is wrong with the template, or null when the guard
 *                     refuses it or it compiles to allowed shapes only
 */
function guardInvariantViolation(TemplateOverrideGuard $guard, string $template): ?string
{
    try {
        $guard->assertSafe($template);
    } catch (UnsafeTemplateException) {
        return null;
    }

    try {
        $compiled = Blade::compileString($template);
    } catch (Throwable) {
        // It fails closed: the save's compile check and a render both stop here.
        return null;
    }

    preg_match_all('/<\?php.*?\?>/s', $compiled, $blocks);

    foreach ($blocks[0] as $block) {
        if (! guardInvariantIsAllowedBlock($block)) {
            return $block;
        }
    }

    $rest = preg_replace('/<\?php.*?\?>/s', '', $compiled) ?? $compiled;

    return str_contains($rest, '<?') ? $rest : null;
}

it('compiles every template it accepts to nothing but the shapes it allows', function (): void {
    $guard = app(TemplateOverrideGuard::class);
    $pieces = guardInvariantPieces();
    $violations = [];
    $checked = 0;

    $check = function (string $template) use ($guard, &$violations, &$checked): void {
        $checked++;
        $violation = guardInvariantViolation($guard, $template);

        // One example per distinct compiled block, so a failure reads as a list of causes.
        if ($violation !== null) {
            $violations[$violation] ??= json_encode($template, JSON_INVALID_UTF8_SUBSTITUTE);
        }
    };

    foreach ($pieces as $piece) {
        $check($piece);

        foreach ($pieces as $second) {
            $check($piece.$second);
        }
    }

    mt_srand(691);
    $count = count($pieces) - 1;

    for ($i = 0; $i < 20000; $i++) {
        $check($pieces[mt_rand(0, $count)].$pieces[mt_rand(0, $count)].$pieces[mt_rand(0, $count)].$pieces[mt_rand(0, $count)]);
    }

    expect($checked)->toBeGreaterThan(20000)
        ->and($violations)->toBe([]);
});

it('knows the shapes it allows, so the test above can fail', function (): void {
    expect(guardInvariantIsAllowedBlock('<?php echo e($name); ?>'))->toBeTrue()
        ->and(guardInvariantIsAllowedBlock("<?php echo e(strtoupper('probe')); ?>"))->toBeFalse()
        ->and(guardInvariantIsAllowedBlock("<?php echo e(\$app['config']); ?>"))->toBeFalse()
        ->and(guardInvariantIsAllowedBlock('<?php probe(); ?>'))->toBeFalse();
});

it('refuses a directive that only reads as text until Livewire rewrites what is before it', function (string $template): void {
    expect(fn () => app(TemplateOverrideGuard::class)->assertSafe($template))
        ->toThrow(UnsafeTemplateException::class);
})->with([
    'after endif' => "@if(\$a)x@endif@include('probe-marker')",
    'after endunless' => "@unless(\$a)x@endunless@include('probe-marker')",
    'after endisset' => '@isset($a)x@endisset@json($a)',
    'after endempty' => '@empty($a)x@endempty@json($a)',
    'after endforeach' => '@foreach($a as $b)x@endforeach@json($a)',
    'after else' => '@if($a)x@else@json($a)@endif',
]);

it('still reads an address as text, and a directive after a real word stays refused', function (): void {
    $guard = app(TemplateOverrideGuard::class);

    $guard->assertSafe('Write to info@example.com');

    expect(fn () => $guard->assertSafe('bezahlt@else'))->toThrow(UnsafeTemplateException::class);
});

it('refuses the variables every view shares, in every place a field goes', function (string $template): void {
    expect(fn () => app(TemplateOverrideGuard::class)->assertSafe($template))
        ->toThrow(UnsafeTemplateException::class);
})->with([
    'echo' => '{{ $app }}',
    'index' => "{{ \$app['probe'] }}",
    'nested index' => "{{ \$app['probe']['marker'] }}",
    'fallback' => "{{ \$app ?? 'probe' }}",
    'translation' => '{{ __($app) }}',
    'translation values' => '{{ __($name, $app) }}',
    'condition' => '@if($app)x@endif',
    'comparison' => "@if(\$app['probe'] === 'marker')x@endif",
    'unless' => '@unless($app)x@endunless',
    'isset' => '@isset($app)x@endisset',
    'empty' => '@empty($app)x@endempty',
    'loop' => '@foreach($app as $item)x@endforeach',
    'errors' => '{{ $errors }}',
]);

it('refuses a variable shared later, read from the factory', function (): void {
    view()->share('probeShared', 'marker');

    expect(fn () => app(TemplateOverrideGuard::class)->assertSafe('{{ $probeShared }}'))
        ->toThrow(UnsafeTemplateException::class);
});

it('still allows a field whose name only starts like a shared one', function (): void {
    app(TemplateOverrideGuard::class)->assertSafe('{{ $appointment }} {{ $application_id }} {{ $errorsCount }}');

    expect(true)->toBeTrue();
});
