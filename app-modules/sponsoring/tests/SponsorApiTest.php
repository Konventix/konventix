<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;
use Laravel\Pennant\Feature;

/**
 * Sponsors through the token API (#664): the console's list and form over the
 * same Query and Actions, so the answers are the console's (ADR-0073,
 * ADR-0015). Helper names are prefixed `sponsoringApi`.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/** @return array<string, mixed> */
function sponsoringApiBody(string $logo, array $overrides = []): array
{
    return ['name' => 'Hexatech', 'url' => 'https://hexatech.example', 'logoMediaId' => $logo, 'logoDarkMediaId' => null, 'description' => 'Switches', 'active' => true, ...$overrides];
}

it('lists the brand\'s sponsors by name, with logo ids and urls and nothing of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sponsoringApiWorld();
    $b = sponsoringApiSponsor($brand, 'Beta');
    $a = sponsoringApiSponsor($brand, 'Alpha');

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('sponsoring', $other);
    sponsoringApiSponsor($other, 'Foreign');
    app(BrandContext::class)->set($brand);

    $this->getJson(apiUrl('brands/sxlan/sponsors'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.id', $a->id)
        ->assertJsonPath('data.0.logoMediaId', $a->logo_media_id)
        ->assertJsonPath('data.1.id', $b->id)
        ->assertJsonMissingPath('data.0.brand_id')
        ->assertJsonMissingPath('data.0.logo_media_id');
});

it('creates a sponsor, records its logo as used and audits the token that did it', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sponsoringApiWorld();
    $logo = sponsoringLogo($brand);

    $id = $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($logo), apiHeaders($secret))
        ->assertCreated()
        ->assertJsonPath('data.name', 'Hexatech')
        ->assertJsonPath('data.logoMediaId', $logo)
        ->assertJsonPath('data.active', true)
        ->json('data.id');

    expect(Sponsor::withoutBrandScope()->whereKey($id)->value('brand_id'))->toBe($brand->getKey())
        ->and(DB::table('media_usages')->where('media_item_id', $logo)->where('entity_id', $id)->exists())->toBeTrue();

    $entry = DB::table('audit_log_entries')->where('action', 'sponsoring.sponsor-created')->sole();
    expect($entry->subject_id)->toBe($id)
        ->and($entry->actor_type)->toBe('api_token')
        ->and($entry->actor_user_id)->toBeNull();
});

it('creates a retried POST once when it carries the same Idempotency-Key', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sponsoringApiWorld();
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'create-hexatech-1'];
    $body = sponsoringApiBody(sponsoringLogo($brand));

    $first = $this->postJson(apiUrl('brands/sxlan/sponsors'), $body, $headers)->assertCreated()->json('data.id');
    $this->postJson(apiUrl('brands/sxlan/sponsors'), $body, $headers)->assertCreated()->assertJsonPath('data.id', $first);

    expect(Sponsor::withoutBrandScope()->count())->toBe(1)
        ->and(sponsoringApiAudited())->toBe(['sponsoring.sponsor-created']);
});

it('validates a sponsor', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sponsoringApiWorld();

    $this->postJson(apiUrl('brands/sxlan/sponsors'), ['name' => 'X'], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['url', 'logoMediaId']);
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody(sponsoringLogo($brand), ['url' => 'javascript:alert(1)']), apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors('url');

    expect(Sponsor::withoutBrandScope()->count())->toBe(0);
});

it('refuses another brand\'s file, a portrait or square logo and a file that is no library picture, as validation errors, and writes nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sponsoringApiWorld();
    $headers = apiHeaders($secret);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $foreign = sponsoringLogo($other);
    $portrait = sponsoringLogo($brand, 200, 400);
    $square = sponsoringLogo($brand, 300, 300);
    $wide = sponsoringLogo($brand);

    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($foreign), $headers)
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['logoMediaId' => 'different brand']);
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($portrait), $headers)
        ->assertStatus(422)->assertJsonValidationErrors(['logoMediaId' => 'wider than it is tall']);
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($square), $headers)->assertStatus(422)->assertJsonValidationErrors('logoMediaId');
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($wide, ['logoDarkMediaId' => $foreign]), $headers)
        ->assertStatus(422)->assertJsonValidationErrors('logoDarkMediaId');
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody((string) Str::ulid()), $headers)->assertStatus(422)->assertJsonValidationErrors('logoMediaId');

    // The same on an update: nothing changes.
    $sponsor = sponsoringApiSponsor($brand);
    $this->putJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), sponsoringApiBody($foreign), $headers)->assertStatus(422)->assertJsonValidationErrors('logoMediaId');

    expect(Sponsor::withoutBrandScope()->count())->toBe(1)
        ->and($sponsor->fresh()->logo_media_id)->toBe($sponsor->logo_media_id);
});

it('replaces a sponsor and audits it', function (): void {
    ['secret' => $secret, 'brand' => $brand] = sponsoringApiWorld();
    $sponsor = sponsoringApiSponsor($brand);
    $newLogo = sponsoringLogo($brand, 600, 200);

    $this->putJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), sponsoringApiBody($newLogo, ['name' => 'Renamed', 'active' => false, 'description' => null]), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.name', 'Renamed')
        ->assertJsonPath('data.active', false)
        ->assertJsonPath('data.logoMediaId', $newLogo)
        ->assertJsonPath('data.description', null);

    expect(DB::table('media_usages')->where('media_item_id', $sponsor->logo_media_id)->exists())->toBeFalse()
        ->and(DB::table('media_usages')->where('media_item_id', $newLogo)->exists())->toBeTrue()
        ->and(sponsoringApiAudited())->toContain('sponsoring.sponsor-updated');
});

it('deletes a sponsor nothing uses, and refuses one that an event has chosen with 409 in_use', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    $used = sponsoringApiSponsor($brand, 'Used');
    $free = sponsoringApiSponsor($brand, 'Free');
    $this->putJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), ['sponsorIds' => [$used->id]], $headers)->assertOk();

    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$used->id}"), [], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'in_use');
    expect(Sponsor::withoutBrandScope()->whereKey($used->id)->exists())->toBeTrue()
        ->and(sponsoringSelectionOf($event))->toBe([$used->id]);

    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$free->id}"), [], $headers)->assertNoContent();

    expect(Sponsor::withoutBrandScope()->whereKey($free->id)->exists())->toBeFalse()
        ->and(DB::table('media_usages')->where('media_item_id', $free->logo_media_id)->exists())->toBeFalse()
        ->and(sponsoringApiAudited())->toContain('sponsoring.sponsor-deleted');
});

it('refuses to delete a sponsor a competition has chosen', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    $competition = sponsoringCompetition($brand, $event);
    $sponsor = sponsoringApiSponsor($brand);
    $this->putJson(apiUrl("brands/sxlan/competitions/{$competition}/sponsors"), ['sponsorIds' => [$sponsor->id]], $headers)->assertOk();

    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), [], $headers)->assertStatus(409)->assertJsonPath('code', 'in_use');
});

it('saves an event\'s selection whole: the ids sent in that order, and a sponsor not named leaves it but stays', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    [$a, $b, $c] = [sponsoringApiSponsor($brand, 'A'), sponsoringApiSponsor($brand, 'B'), sponsoringApiSponsor($brand, 'C')];
    $url = apiUrl("brands/sxlan/events/{$event}/sponsors");

    $this->putJson($url, ['sponsorIds' => [$c->id, $a->id, $b->id]], $headers)
        ->assertOk()
        ->assertJsonPath('data.sponsorIds', [$c->id, $a->id, $b->id])
        ->assertJsonCount(3, 'data.sponsors');
    expect(sponsoringSelectionOf($event))->toBe([$c->id, $a->id, $b->id]);

    // Only B named: A and C leave the selection, not the brand.
    $this->putJson($url, ['sponsorIds' => [$b->id]], $headers)->assertOk()->assertJsonPath('data.sponsorIds', [$b->id]);
    expect(sponsoringSelectionOf($event))->toBe([$b->id])
        ->and(Sponsor::withoutBrandScope()->count())->toBe(3);

    $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.sponsorIds', [$b->id])->assertJsonCount(3, 'data.sponsors');

    $this->putJson($url, ['sponsorIds' => []], $headers)->assertOk()->assertJsonPath('data.sponsorIds', []);
    expect(sponsoringSelectionOf($event))->toBe([])
        ->and(array_count_values(sponsoringApiAudited())['sponsoring.event-sponsors-saved'])->toBe(3);
});

it('refuses a selection that is missing, repeats a sponsor or names another brand\'s sponsor, and keeps the old one', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    $mine = sponsoringApiSponsor($brand);
    $url = apiUrl("brands/sxlan/events/{$event}/sponsors");
    $this->putJson($url, ['sponsorIds' => [$mine->id]], $headers)->assertOk();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('sponsoring', $other);
    $foreign = sponsoringApiSponsor($other, 'Foreign');
    app(BrandContext::class)->set($brand);

    // A body that forgot the key must not read as "clear the selection".
    $this->putJson($url, [], $headers)->assertStatus(422)->assertJsonValidationErrors('sponsorIds');
    $this->putJson($url, ['sponsorIds' => [$mine->id, $mine->id]], $headers)->assertStatus(422);
    $this->putJson($url, ['sponsorIds' => [$mine->id, $foreign->id]], $headers)->assertStatus(422)->assertJsonValidationErrors('sponsorIds');

    expect(sponsoringSelectionOf($event))->toBe([$mine->id]);
});

it('saves a competition\'s selection whole through Sponsoring\'s own read model', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    $competition = sponsoringCompetition($brand, $event);
    [$a, $b] = [sponsoringApiSponsor($brand, 'A'), sponsoringApiSponsor($brand, 'B')];
    $url = apiUrl("brands/sxlan/competitions/{$competition}/sponsors");

    $this->putJson($url, ['sponsorIds' => [$b->id, $a->id]], $headers)->assertOk()->assertJsonPath('data.sponsorIds', [$b->id, $a->id]);
    $this->putJson($url, ['sponsorIds' => [$a->id]], $headers)->assertOk();
    $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.sponsorIds', [$a->id]);

    expect(array_count_values(sponsoringApiAudited())['sponsoring.competition-sponsors-saved'])->toBe(2);
    // An event's own selection is a different list.
    expect(sponsoringSelectionOf($event))->toBe([]);
});

it('refuses every write without the capability, and writes nothing', function (): void {
    // Selecting is not maintaining, and maintaining is not selecting.
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld(['sponsoring.select-event-sponsors']);
    $headers = apiHeaders($secret);
    $sponsor = sponsoringApiSponsor($brand);
    $logo = sponsoringLogo($brand);
    $before = sponsoringApiSnapshot();

    $this->getJson(apiUrl('brands/sxlan/sponsors'), $headers)->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($logo), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), sponsoringApiBody($sponsor->logo_media_id, ['name' => 'Hacked']), $headers)->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), [], $headers)->assertForbidden();
    // The selection side is open to this token.
    $this->getJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), $headers)->assertOk()->assertJsonCount(1, 'data.sponsors');

    expect(sponsoringApiSnapshot())->toBe($before)
        ->and($sponsor->fresh()->name)->toBe('Hexatech');
});

it('refuses the selection reads and writes to a token that may only maintain sponsors', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld(['sponsoring.manage-sponsors']);
    $competition = sponsoringCompetition($brand, $event);
    $headers = apiHeaders($secret);
    $sponsor = sponsoringApiSponsor($brand);

    $this->getJson(apiUrl('brands/sxlan/sponsors'), $headers)->assertOk();
    $this->getJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), ['sponsorIds' => [$sponsor->id]], $headers)->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/competitions/{$competition}/sponsors"), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/competitions/{$competition}/sponsors"), ['sponsorIds' => [$sponsor->id]], $headers)->assertForbidden();

    expect(EventSponsor::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('competition_sponsors')->count())->toBe(0);
});

it('reads and writes nothing for a brand with Sponsoring switched off', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $competition = sponsoringCompetition($brand, $event);
    $sponsor = sponsoringApiSponsor($brand);
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('sponsoring'));
    $headers = apiHeaders($secret);
    $logo = $sponsor->logo_media_id;

    $this->getJson(apiUrl('brands/sxlan/sponsors'), $headers)->assertForbidden();
    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsoringApiBody($logo), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), sponsoringApiBody($logo, ['name' => 'X']), $headers)->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$sponsor->id}"), [], $headers)->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), ['sponsorIds' => [$sponsor->id]], $headers)->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/competitions/{$competition}/sponsors"), $headers)->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/competitions/{$competition}/sponsors"), ['sponsorIds' => [$sponsor->id]], $headers)->assertForbidden();

    expect(Sponsor::withoutBrandScope()->count())->toBe(1)
        ->and($sponsor->fresh()->name)->toBe('Hexatech')
        ->and(EventSponsor::withoutBrandScope()->count())->toBe(0);
});

it('answers 404 for a sponsor, event or competition of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    $mine = sponsoringApiSponsor($brand);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $this->activateModule('sponsoring', $other);
    $foreign = sponsoringApiSponsor($other, 'Foreign');
    $foreignEvent = sponsoringEvent($other);
    $foreignCompetition = sponsoringCompetition($other, $foreignEvent);
    app(BrandContext::class)->set($brand);
    $before = sponsoringApiSnapshot();

    $this->putJson(apiUrl("brands/sxlan/sponsors/{$foreign->id}"), sponsoringApiBody($mine->logo_media_id), $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$foreign->id}"), [], $headers)->assertNotFound();
    $this->getJson(apiUrl("brands/sxlan/events/{$foreignEvent}/sponsors"), $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/events/{$foreignEvent}/sponsors"), ['sponsorIds' => []], $headers)->assertNotFound();
    $this->getJson(apiUrl("brands/sxlan/competitions/{$foreignCompetition}/sponsors"), $headers)->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/competitions/{$foreignCompetition}/sponsors"), ['sponsorIds' => []], $headers)->assertNotFound();
    // An event Sponsoring never heard of.
    $this->getJson(apiUrl('brands/sxlan/events/'.Str::ulid().'/sponsors'), $headers)->assertNotFound();

    expect(sponsoringApiSnapshot())->toBe($before);
    // Their own path works for the token (same operator).
    $this->getJson(apiUrl("brands/other/events/{$foreignEvent}/sponsors"), $headers)->assertOk();
});

it('changes and records nothing on a dry run of each write', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event] = sponsoringApiWorld();
    $headers = apiHeaders($secret);
    $competition = sponsoringCompetition($brand, $event);
    $keep = sponsoringApiSponsor($brand, 'Keep');
    $drop = sponsoringApiSponsor($brand, 'Drop');
    $newLogo = sponsoringLogo($brand, 800, 300);
    $this->putJson(apiUrl("brands/sxlan/events/{$event}/sponsors"), ['sponsorIds' => [$keep->id]], $headers)->assertOk();
    $before = sponsoringApiSnapshot();

    $this->postJson(apiUrl('brands/sxlan/sponsors').'?dryRun=true', sponsoringApiBody($newLogo, ['name' => 'Dry']), $headers)
        ->assertCreated()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.name', 'Dry');
    $this->putJson(apiUrl("brands/sxlan/sponsors/{$keep->id}").'?dryRun=true', sponsoringApiBody($newLogo, ['name' => 'Dry']), $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.name', 'Dry');
    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$drop->id}").'?dryRun=true', [], $headers)->assertNoContent()->assertHeader('Konventix-Dry-Run', 'true');
    $this->putJson(apiUrl("brands/sxlan/events/{$event}/sponsors").'?dryRun=true', ['sponsorIds' => [$drop->id]], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.sponsorIds', [$drop->id]);
    $this->putJson(apiUrl("brands/sxlan/competitions/{$competition}/sponsors").'?dryRun=true', ['sponsorIds' => [$keep->id]], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true');

    expect(sponsoringApiSnapshot())->toBe($before)
        ->and(sponsoringSelectionOf($event))->toBe([$keep->id]);

    // A refusal inside a dry run is still the clean answer.
    $this->deleteJson(apiUrl("brands/sxlan/sponsors/{$keep->id}").'?dryRun=true', [], $headers)->assertStatus(409)->assertJsonPath('code', 'in_use');
});
