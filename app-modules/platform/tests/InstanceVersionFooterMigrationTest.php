<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Footer\DefaultFooterVersion;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\Operator;

/**
 * D-PLT-18: the version line left `AppFooter.vue`, so the data migration puts
 * the `instance-version` block where the line was — the first operator-wide
 * column that has room — and an operator who has no such column gets one.
 */
function instanceVersionFooterMigration(): object
{
    return require base_path('app-modules/platform/database/migrations/2026_10_29_100000_add_instance_version_block_to_the_default_footer_column.php');
}

function instanceVersionFooterUp(): void
{
    instanceVersionFooterMigration()->up();
}

function instanceVersionFooterDown(): void
{
    instanceVersionFooterMigration()->down();
}

/** @return list<string> the block types of a column, in order */
function instanceVersionFooterTypes(FooterColumn $column): array
{
    return array_column($column->fresh()->blocks?->toArray() ?? [], 'type');
}

/** @param  array<string, mixed>  $attributes */
function instanceVersionFooterColumn(Operator $operator, array $attributes = []): FooterColumn
{
    $column = FooterColumn::factory()->make(['position' => 0, ...$attributes]);
    $column->operator_id = $operator->getKey();
    $column->brand_id = $attributes['brand_id'] ?? null;
    $column->save();

    return $column;
}

it('puts the block at the end of the first operator-wide column, and leaves the rest as it was', function (): void {
    $operator = Operator::factory()->create();
    $first = instanceVersionFooterColumn($operator, ['heading' => 'Contact', 'position' => 0]);
    $second = instanceVersionFooterColumn($operator, ['heading' => 'Follow us', 'position' => 1, 'blocks' => [['type' => 'social-links', 'data' => ['links' => []]]]]);
    $firstBlocks = $first->blocks->toArray();

    instanceVersionFooterUp();

    expect(instanceVersionFooterTypes($first))->toBe(['text', 'instance-version'])
        ->and($first->fresh()->blocks->toArray())->toBe([...$firstBlocks, ['type' => 'instance-version', 'data' => ['prefix' => null]]])
        ->and($first->fresh()->heading)->toBe('Contact')
        ->and(instanceVersionFooterTypes($second))->toBe(['social-links'])
        ->and(FooterColumn::query()->where('operator_id', $operator->getKey())->count())->toBe(2);
});

it('picks the lowest position, not the oldest row', function (): void {
    $operator = Operator::factory()->create();
    $late = instanceVersionFooterColumn($operator, ['heading' => 'Late', 'position' => 3]);
    $early = instanceVersionFooterColumn($operator, ['heading' => 'Early', 'position' => 0]);

    instanceVersionFooterUp();

    expect(instanceVersionFooterTypes($early))->toContain('instance-version')
        ->and(instanceVersionFooterTypes($late))->not->toContain('instance-version');
});

it('adds nothing on a second run', function (): void {
    $operator = Operator::factory()->create();
    $column = instanceVersionFooterColumn($operator, ['heading' => 'Contact']);
    $bare = Operator::factory()->create();

    instanceVersionFooterUp();
    instanceVersionFooterUp();

    expect(instanceVersionFooterTypes($column))->toBe(['text', 'instance-version'])
        ->and(FooterColumn::query()->where('operator_id', $bare->getKey())->count())->toBe(1);
});

it('leaves an operator alone whose footer already holds the block, wherever it sits', function (): void {
    $operator = Operator::factory()->create();
    $first = instanceVersionFooterColumn($operator, ['heading' => 'Contact', 'position' => 0]);
    $second = instanceVersionFooterColumn($operator, ['heading' => 'About', 'position' => 1, 'blocks' => [['type' => 'instance-version', 'data' => ['prefix' => 'Release']]]]);

    instanceVersionFooterUp();

    expect(instanceVersionFooterTypes($first))->toBe(['text'])
        ->and($second->fresh()->blocks->toArray())->toBe([['type' => 'instance-version', 'data' => ['prefix' => 'Release']]]);
});

it('gives an operator with no operator-wide column one of its own, without a heading', function (): void {
    $operator = Operator::factory()->create();

    instanceVersionFooterUp();

    $column = FooterColumn::query()->where('operator_id', $operator->getKey())->sole();

    expect($column->brand_id)->toBeNull()
        ->and($column->heading)->toBeNull()
        ->and($column->position)->toBe(0)
        ->and($column->blocks->toArray())->toBe([['type' => 'instance-version', 'data' => ['prefix' => null]]]);
});

it('does not mistake a brand\'s own column for the operator-wide footer', function (): void {
    $operator = Operator::factory()->create();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'fv-own']);
    $own = instanceVersionFooterColumn($operator, ['heading' => 'Ours', 'brand_id' => $brand->getKey()]);

    instanceVersionFooterUp();

    expect(instanceVersionFooterTypes($own))->toBe(['text'])
        ->and(FooterColumn::query()->where('operator_id', $operator->getKey())->whereNull('brand_id')->sole()->blocks->toArray())
        ->toBe([['type' => 'instance-version', 'data' => ['prefix' => null]]]);
});

it('treats every operator on its own', function (): void {
    $one = Operator::factory()->create();
    $two = Operator::factory()->create();
    $oneColumn = instanceVersionFooterColumn($one, ['heading' => 'One']);

    $outcomes = app(DefaultFooterVersion::class)->forEveryOperator();

    // The suite's own brand runs under an operator of its own with no footer.
    expect($outcomes['added'])->toBe(1)
        ->and($outcomes['present'] + $outcomes['full'])->toBe(0)
        ->and(array_sum($outcomes))->toBe(Operator::query()->count())
        ->and(instanceVersionFooterTypes($oneColumn))->toBe(['text', 'instance-version'])
        ->and(FooterColumn::query()->where('operator_id', $two->getKey())->count())->toBe(1);
});

it('skips a column that is already as long as the editor allows, so the next save still validates', function (): void {
    $operator = Operator::factory()->create();
    $text = ['type' => 'text', 'data' => ['heading' => null, 'body' => 'x']];
    $full = instanceVersionFooterColumn($operator, ['heading' => 'Full', 'position' => 0, 'blocks' => array_fill(0, DefaultFooterVersion::MAX_BLOCKS, $text)]);
    $roomy = instanceVersionFooterColumn($operator, ['heading' => 'Roomy', 'position' => 1]);

    instanceVersionFooterUp();

    expect(FooterColumn::query()->whereKey($full->getKey())->sole()->blocks)->toHaveCount(DefaultFooterVersion::MAX_BLOCKS)
        ->and(instanceVersionFooterTypes($roomy))->toBe(['text', 'instance-version']);
});

it('opens a column after the last one when every column is full and the footer has room for another', function (): void {
    $operator = Operator::factory()->create();
    $text = ['type' => 'text', 'data' => ['heading' => null, 'body' => 'x']];
    instanceVersionFooterColumn($operator, ['position' => 0, 'blocks' => array_fill(0, DefaultFooterVersion::MAX_BLOCKS, $text)]);
    instanceVersionFooterColumn($operator, ['position' => 4, 'blocks' => array_fill(0, DefaultFooterVersion::MAX_BLOCKS, $text)]);

    expect(app(DefaultFooterVersion::class)->forOperator((string) $operator->getKey()))->toBe(DefaultFooterVersion::CREATED);

    $created = FooterColumn::query()->where('operator_id', $operator->getKey())->orderBy('position')->get()->last();

    expect($created->position)->toBe(5)
        ->and($created->heading)->toBeNull()
        ->and($created->blocks->toArray())->toBe([['type' => 'instance-version', 'data' => ['prefix' => null]]]);
});

it('writes nothing, and says so, when the footer cannot take another block or column', function (): void {
    Log::spy();
    $operator = Operator::factory()->create();
    $text = ['type' => 'text', 'data' => ['heading' => null, 'body' => 'x']];

    foreach (range(0, DefaultFooterVersion::MAX_COLUMNS - 1) as $position) {
        instanceVersionFooterColumn($operator, ['position' => $position, 'blocks' => array_fill(0, DefaultFooterVersion::MAX_BLOCKS, $text)]);
    }

    expect(app(DefaultFooterVersion::class)->forOperator((string) $operator->getKey()))->toBe(DefaultFooterVersion::FULL)
        ->and(FooterColumn::query()->where('operator_id', $operator->getKey())->count())->toBe(DefaultFooterVersion::MAX_COLUMNS);

    Log::shouldHaveReceived('warning')->once();
});

it('shows the block in the footer of a brand whose footer was already cached', function (): void {
    config(['app.version' => '0.34.2']);
    $brand = $this->withBrand();
    $operator = Operator::factory()->create();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();
    instanceVersionFooterColumn($operator, ['heading' => 'Contact']);

    $this->get('/')->assertOk();

    instanceVersionFooterUp();

    $this->get('/')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $blocks = collect($page->toArray()['props']['footer']['columns'])->pluck('blocks')->flatten(1);

            expect($blocks->pluck('key')->all())->toBe(['text', 'instance-version'])
                ->and($blocks->last()['props'])->toBe(['prefix' => 'Version', 'version' => '0.34']);
        });
});

it('reaches every brand of the operator, through the operator-wide column', function (): void {
    config(['app.version' => '0.34.2']);
    $operator = Operator::factory()->create();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'fv-a']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'fv-b']);
    instanceVersionFooterColumn($operator, ['heading' => 'Contact']);

    instanceVersionFooterUp();

    foreach ([$brand, $other] as $each) {
        $this->withBrand($each);
        $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(collect($page->toArray()['props']['footer']['columns'])->pluck('blocks')->flatten(1)->pluck('key')->all())->toContain('instance-version'));
    }
});

/*
|--------------------------------------------------------------------------
| Rolling back
|--------------------------------------------------------------------------
*/

it('takes the block out again on a rollback, deletes the column it created and keeps the rest', function (): void {
    $withBlocks = Operator::factory()->create();
    $kept = instanceVersionFooterColumn($withBlocks, ['heading' => 'Contact']);
    $bare = Operator::factory()->create();

    instanceVersionFooterUp();
    expect(FooterColumn::query()->where('operator_id', $bare->getKey())->count())->toBe(1);

    instanceVersionFooterDown();

    expect(instanceVersionFooterTypes($kept))->toBe(['text'])
        ->and($kept->fresh()->heading)->toBe('Contact')
        ->and(FooterColumn::query()->where('operator_id', $bare->getKey())->count())->toBe(0);
});

it('keeps a column on a rollback when it has a heading, and takes the block out of a brand\'s own column too', function (): void {
    $operator = Operator::factory()->create();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'fv-rollback']);
    $headed = instanceVersionFooterColumn($operator, ['heading' => 'About', 'blocks' => [['type' => 'instance-version', 'data' => ['prefix' => null]]]]);
    $own = instanceVersionFooterColumn($operator, ['heading' => 'Ours', 'brand_id' => $brand->getKey(), 'blocks' => [
        ['type' => 'instance-version', 'data' => ['prefix' => 'Release']],
        ['type' => 'text', 'data' => ['heading' => null, 'body' => 'hi']],
    ]]);

    instanceVersionFooterDown();

    expect(FooterColumn::query()->whereKey($headed->getKey())->sole()->blocks->toArray())->toBe([])
        ->and(instanceVersionFooterTypes($own))->toBe(['text']);
});
