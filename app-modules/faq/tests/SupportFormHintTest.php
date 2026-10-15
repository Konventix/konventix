<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;

/*
 * The hint on the support form (D-FAQ-02): FAQ contributes it through the
 * slot `support.form.before`, which Support offers without knowing FAQ.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
});

/** @return array<string, mixed>|null */
function faqHint($test, ?User $viewer = null): ?array
{
    auth()->forgetGuards();
    app()->forgetScopedInstances();

    $request = $viewer === null ? $test : $test->actingAs($viewer);
    $slots = $request->getJson('/support/form-slots')->assertOk()->json('slots');

    return collect($slots)->firstWhere('component', 'faq/SupportFormHint');
}

it('contributes nothing while the module is off for the brand', function (): void {
    $category = faqCategory(['published_at' => now()]);
    faqEntry($category, ['published_at' => now()]);

    expect(faqHint($this))->toBeNull();
});

it('is visible for a guest only with a published public entry in a published category', function (): void {
    $this->activateModule('faq', $this->brand);

    expect(faqHint($this)['props']['visible'])->toBeFalse();

    $draftCategory = faqCategory(['slug' => 'entwurf']);
    faqEntry($draftCategory, ['published_at' => now()]);
    expect(faqHint($this)['props']['visible'])->toBeFalse();

    $category = faqCategory(['slug' => 'live', 'published_at' => now()]);
    faqEntry($category, ['slug' => 'draft-entry']);
    expect(faqHint($this)['props']['visible'])->toBeFalse();

    faqEntry($category, ['slug' => 'members-entry', 'visibility' => 'members', 'published_at' => now()]);
    expect(faqHint($this)['props']['visible'])->toBeFalse()
        ->and(faqHint($this, User::factory()->create())['props']['visible'])->toBeTrue();

    faqEntry($category, ['slug' => 'public-entry', 'published_at' => now()]);
    expect(faqHint($this)['props']['visible'])->toBeTrue()
        ->and(faqHint($this)['props']['href'])->toBe('/help');
});

it('never carries the text of a hidden entry', function (): void {
    $this->activateModule('faq', $this->brand);
    $category = faqCategory(['published_at' => now()]);
    faqEntry($category, ['question' => 'ZEBRAGEHEIM', 'visibility' => 'members', 'published_at' => now()]);

    $this->getJson('/support/form-slots')->assertOk()->assertDontSee('ZEBRAGEHEIM');
});
