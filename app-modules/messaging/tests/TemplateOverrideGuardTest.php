<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Messaging\Exceptions\UnsafeTemplateException;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Templates\TemplateOverrideGuard;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelection;
use Spatie\Permission\PermissionRegistrar;

/**
 * `TemplateOverrideGuard` (Task 8 fix round 1, CRITICAL 1): an override is
 * raw Blade, and Blade is PHP — `{{ exec('id') }}` is exactly as dangerous
 * as `@php exec('id') @endphp`. `messaging.manage-message-templates` is a
 * brand-operator permission, not a superuser one, and the preview endpoint
 * executes a draft that was never saved. An allow-list, not a deny-list —
 * every case below is refused for a shape the list itself does not permit,
 * never because it happens to match a "bad word".
 */
function overrideGuardOperator(string $host = 'admin.override-guard.test'): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'messaging.manage-message-templates'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Override Guard Admin '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'messaging.manage-message-templates']);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

dataset('overrideGuardUnsafeFragments', [
    'a raw PHP block' => ['@php echo 1; @endphp'],
    'unescaped output' => ['{!! $x !!}'],
    'a function call in an echo' => ["{{ exec('id') }}"],
    'a compound expression in an echo' => ["{{ \$x . shell_exec('id') }}"],
    'a function call in a condition' => ["@if (exec('id'))\nA\n@endif"],
    'the include directive' => ["@include('x')"],
    'the inject directive' => ["@inject('a', 'b')"],
    'a raw PHP tag' => ['<?php echo 1; ?>'],
    'a directive glued to a word' => ['@if($x)A@endif'],
    'a directive whose ( sits on the next line' => ["@if\n(\$x)\nA\n@endif"],
    // #9: widening the conditional grammar to numeric comparisons must not
    // widen it to arbitrary expressions on either side of the operator.
    'a ternary in an echo' => ["{{ \$daysLeft < 0 ? 'Overdue' : 'Left' }}"],
    'a comparison against another variable' => ["@if (\$a < \$b)\nA\n@endif"],
    'a comparison against a function call' => ["@if (\$a < exec('id'))\nA\n@endif"],
    'a directive glued to the end of a word' => ['Paid@else'],
    // #338 allow-listed `__($field)` / `__($field, $field)` (a translation
    // of a payload field, never of a literal or another call) — these prove
    // the shape stayed that narrow.
    'a translation call with a literal key' => ["{{ __('exec') }}"],
    'a translation call with a literal params argument' => ["{{ __(\$detail, 'literal') }}"],
    'a translation call with a nested function' => ["{{ __(exec('id')) }}"],
    'a translation call with three arguments' => ['{{ __($title, $titleParams, $locale) }}'],
    // #691: Blade compiles these before the echo and directive passes.
    'a component tag' => ['<x-probe-marker />'],
    'a component tag with a bound attribute' => ['<x-probe-marker :value="1" />'],
    'an opening component tag' => ['<x-probe-marker>text</x-probe-marker>'],
    'a closing component tag alone' => ['text</x-probe-marker>'],
    'a colon-style component tag' => ['<x:probe-marker />'],
    'whitespace after the bracket' => ['< x-probe-marker />'],
    'a newline after the bracket' => ["<\nx-probe-marker />"],
    'whitespace before the slash of a closing tag' => ['</ x-probe-marker>'],
    'upper case' => ['<X-PROBE-MARKER />'],
    'a slot tag' => ['<x-slot name="probe">text</x-slot>'],
    'a livewire tag' => ['<livewire:probe-marker />'],
    'a spaced livewire tag' => ['<  livewire-probe-marker />'],
    'a flux tag' => ['<flux:probe-marker />'],
    'a wire key attribute' => ['<p wire:key="probe-marker">text</p>'],
    'a spaced wire key attribute' => ['<p wire:key = "probe-marker">text</p>'],
    'a component tag in the subject-sized text' => ['Hello <x-probe-marker/>'],
    // The field grammar must not reach PHP's own variables.
    'a superglobal echo' => ["{{ \$_ENV['PROBE_MARKER'] }}"],
    'a server superglobal echo' => ["{{ \$_SERVER['PROBE_MARKER'] }}"],
    'the globals array' => ["{{ \$GLOBALS['PROBE_MARKER'] }}"],
    'a superglobal in a condition' => ["@if (\$_ENV['PROBE_MARKER'])\nA\n@endif"],
    'a blade internal' => ['{{ $__env }}'],
]);

// The guard's own grammar, verbatim — independent of any real template's
// sample fields, since these only exercise `assertSafe()` directly.
dataset('overrideGuardSafeFragments', [
    'a simple echo' => ['<p>{{ $name }}</p>'],
    'an echo with a literal fallback' => ["{{ \$note ?? 'none' }}"],
    'if/else' => ["@if (\$paid)\nA\n@else\nB\n@endif"],
    'foreach with array access' => ["@foreach (\$lines as \$line)\n{{ \$line['label'] }}\n@endforeach"],
    'unless' => ["@unless (\$x)\nHidden unless truthy\n@endunless"],
    // #9: a literal address in a signature. Blade never compiles `@example`
    // here — its own directive regex needs a non-word boundary before the
    // `@` — so refusing it was the guard reading text Blade reads as text.
    'a literal email address' => ['<p>Fragen? info@example.com</p>'],
    'an email address in a signature block' => ["Mit freundlichen Gruessen\nDas Team\nsupport@konventix.de\n{{ \$name }}"],
    'a mailto link' => ['<a href="mailto:info@example.com">Mail</a>'],
    // #691: ordinary markup that merely begins with an x stays allowed —
    // Blade needs `x-` or `x:` right after the bracket.
    'an xml tag' => ['<xml>data</xml>'],
    'an xmp tag' => ['<xmp>text</xmp>'],
    'a bare x tag' => ['<x>text</x>'],
    'a less-than sign before an x' => ['if a < x then'],
    'wire as a word' => ['Pay by wire: IBAN above'],
    // #9: the shape `compliance.deadline-warning` needs in order to say the
    // same thing without a ternary — a numeric comparison in an `@if`.
    'a less-than comparison' => ["@if (\$daysLeft < 0)\nOverdue\n@else\nOn time\n@endif"],
    'a greater-or-equal comparison' => ["@if (\$openModules >= 1)\nWaiting\n@endif"],
    // #338: a payload field translated at render time, in the envelope's own
    // locale (`TemplateRenderer`'s `Locales::within()`) — `competition.
    // roster-filled`'s `detail` and `support.request-notice`'s `title`.
    'a translated field echo' => ['{{ __($detail) }}'],
    'a translated field echo with a params field' => ['{{ __($title, $titleParams) }}'],
]);

// The same shapes, against fields two real templates actually sample —
// end-to-end save/preview also runs the render/compile check after the
// guard, and an undefined variable there is not something these tests
// should have to reason about.
dataset('overrideGuardSafeIntegrationFragments', [
    'a simple echo' => ['commerce.invoice-issued', '<p>{{ $recipientName }}</p>'],
    'an echo with a literal fallback' => ['commerce.invoice-issued', "{{ \$sellerName ?? 'none' }}"],
    'if/else' => ['commerce.invoice-issued', "@if (\$recipientName)\nPaid\n@else\nUnpaid\n@endif"],
    'unless' => ['commerce.invoice-issued', "@unless (\$recipientName)\nHidden\n@endunless"],
    'foreach with array access' => ['commerce.order-confirmation', "@foreach (\$lines as \$line)\n{{ \$line['label'] }}\n@endforeach"],
    'an email address in the text' => ['commerce.invoice-issued', '<p>Fragen? info@example.com</p>'],
]);

it('accepts the shipped compliance.deadline-warning bodies, the last default the guard refused (#9)', function (): void {
    $template = app(TemplateRegistry::class)->get('compliance.deadline-warning');
    $guard = app(TemplateOverrideGuard::class);

    expect($template)->not->toBeNull();

    // Both locales, because the editor seeds the override textarea with
    // whichever one the operator is editing.
    foreach (array_keys($template->bodies) as $locale) {
        expect(fn () => $guard->assertSafe($template->bodyFor($locale)))
            ->not->toThrow(UnsafeTemplateException::class);
    }

    // The whole point: the branch is an `@if` over a payload field, not a
    // ternary with `abs()` in it.
    expect($template->bodyFor('de'))->toContain('@if ($daysLeft < 0)')
        ->and($template->bodyFor('de'))->toContain('{{ $daysOverdue }}')
        ->and($template->bodyFor('de'))->not->toContain('abs(');
});

/**
 * #338 fix round 1: documents the accepted `__()` echo shape on its own,
 * rather than leaving it to be inferred from two rows in the datasets
 * above. Both arguments are field-only — `{{ __($title, $titleParams) }}`
 * is the two-argument shape `support.request-notice` actually ships
 * (`$titleParams` an `array<string, scalar>` of `:placeholder` values);
 * a third argument is refused the same as a literal or a nested call would
 * be, because the guard's grammar for this call has exactly two slots.
 */
it('accepts __() with one or two field arguments, and refuses a third', function (): void {
    $guard = app(TemplateOverrideGuard::class);

    expect(fn () => $guard->assertSafe('{{ __($title) }}'))
        ->not->toThrow(UnsafeTemplateException::class);
    expect(fn () => $guard->assertSafe('{{ __($title, $titleParams) }}'))
        ->not->toThrow(UnsafeTemplateException::class);
    expect(fn () => $guard->assertSafe('{{ __($title, $titleParams, $locale) }}'))
        ->toThrow(UnsafeTemplateException::class);
});

it('refuses an unsafe fragment', function (string $fragment): void {
    expect(fn () => app(TemplateOverrideGuard::class)->assertSafe($fragment))
        ->toThrow(UnsafeTemplateException::class);
})->with('overrideGuardUnsafeFragments');

it('accepts a safe fragment', function (string $fragment): void {
    expect(fn () => app(TemplateOverrideGuard::class)->assertSafe($fragment))
        ->not->toThrow(UnsafeTemplateException::class);
})->with('overrideGuardSafeFragments');

it('refuses an unsafe fragment on save, and writes nothing', function (string $fragment): void {
    [$operator, $admin] = overrideGuardOperator();
    $brand = Brand::factory()->for($operator)->create();

    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey()])
        ->put('http://admin.override-guard.test/admin/messages/templates/commerce.invoice-issued', [
            'locale' => 'de',
            'subject' => 'Subject',
            'body' => $fragment,
        ])
        ->assertSessionHasErrors('body');

    expect(TemplateOverride::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->where('template_key', 'commerce.invoice-issued')
        ->exists())->toBeFalse();
})->with('overrideGuardUnsafeFragments');

it('refuses an unsafe fragment on preview, with a 422 and never renders it', function (string $fragment): void {
    [$operator, $admin] = overrideGuardOperator();
    $brand = Brand::factory()->for($operator)->create();

    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey()])
        ->postJson('http://admin.override-guard.test/admin/messages/templates/commerce.invoice-issued/preview', [
            'subject' => 'Subject',
            'body' => $fragment,
            'locale' => 'de',
        ])
        ->assertStatus(422)
        ->assertJsonStructure(['message']);
})->with('overrideGuardUnsafeFragments');

it('accepts a safe override end to end on save', function (string $key, string $fragment): void {
    [$operator, $admin] = overrideGuardOperator();
    $brand = Brand::factory()->for($operator)->create();

    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey()])
        ->put("http://admin.override-guard.test/admin/messages/templates/{$key}", [
            'locale' => 'de',
            'subject' => 'Subject',
            'body' => $fragment,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
})->with('overrideGuardSafeIntegrationFragments');

it('accepts a safe override end to end on preview', function (string $key, string $fragment): void {
    [$operator, $admin] = overrideGuardOperator();
    $brand = Brand::factory()->for($operator)->create();

    $this->actingAs($admin)
        ->withSession([ConsoleSelection::SESSION_BRAND => $brand->getKey()])
        ->postJson("http://admin.override-guard.test/admin/messages/templates/{$key}/preview", [
            'subject' => 'Subject',
            'body' => $fragment,
            'locale' => 'de',
        ])
        ->assertOk()
        ->assertJsonStructure(['subject', 'html']);
})->with('overrideGuardSafeIntegrationFragments');

it('registers no Blade extension the guard cannot see (canary for #691)', function (): void {
    // Extensions run on every inline-HTML chunk after the guard's view of
    // the text. The app registers none today; adding one must come with a
    // review of this guard, so this fails until someone has done that.
    expect(app('blade.compiler')->getExtensions())->toBe([]);
});
