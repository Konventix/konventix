<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Sponsoring\Enums\Permission as SponsoringPermission;

/**
 * The journey #736 opened (D-V1-03 amended): a client uploads a logo through
 * the token API, gets its id, and sets it on a sponsor. Before, a logo had to
 * be uploaded in the console first.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/** @return list<string> */
function sponsorLogoUploadPermissions(): array
{
    return [...array_map(static fn (SponsoringPermission $case): string => $case->value, SponsoringPermission::cases()), 'platform.manage-media', 'platform.view-media'];
}

/** @return array<string, mixed> */
function sponsorLogoUploadBody(string $logo): array
{
    return ['name' => 'Hexatech', 'url' => 'https://hexatech.example', 'logoMediaId' => $logo, 'logoDarkMediaId' => null, 'description' => 'Switches', 'active' => true];
}

it('uploads a logo, takes its id and sets it on a sponsor, then swaps it for a second upload', function (): void {
    ['secret' => $secret] = sponsoringApiWorld(sponsorLogoUploadPermissions());
    $headers = apiHeaders($secret);

    $logo = $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('hexatech.png', 400, 200), 'altText' => 'Hexatech'], $headers)
        ->assertCreated()->assertJsonPath('data.landscape', true)->json('data.id');

    $sponsor = $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsorLogoUploadBody($logo), $headers)
        ->assertCreated()->assertJsonPath('data.logoMediaId', $logo)->json('data.id');

    expect(DB::table('media_usages')->where('media_item_id', $logo)->where('entity_id', $sponsor)->exists())->toBeTrue();

    $second = $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('hexatech-2.png', 600, 200)], $headers)->assertCreated()->json('data.id');
    $this->putJson(apiUrl("brands/sxlan/sponsors/{$sponsor}"), sponsorLogoUploadBody($second), $headers)->assertOk()->assertJsonPath('data.logoMediaId', $second);
});

it('still refuses an uploaded portrait as a logo, with the sponsor\'s own rule', function (): void {
    ['secret' => $secret] = sponsoringApiWorld(sponsorLogoUploadPermissions());
    $headers = apiHeaders($secret);

    $portrait = $this->post(apiUrl('brands/sxlan/media'), ['file' => UploadedFile::fake()->image('tall.png', 200, 400)], $headers)->assertCreated()->json('data.id');

    $this->postJson(apiUrl('brands/sxlan/sponsors'), sponsorLogoUploadBody($portrait), $headers)
        ->assertStatus(422)->assertJsonValidationErrors(['logoMediaId' => 'wider than it is tall']);
});
