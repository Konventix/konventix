<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontsData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;

/**
 * Themes and fonts through the token API (#741): the console's theme editor,
 * catalogue and font list over the same Queries and Actions, so the validation
 * (token names, colours, contrast), the WOFF2 content check and the 404 for what
 * is out of reach are the console's. Helper names are prefixed `themeApi`.
 */
const THEME_API_PERMISSIONS = ['platform.manage-brand-theme', 'platform.manage-theme-catalogue'];

beforeEach(function (): void {
    Storage::fake('media');
});

/**
 * @param  list<string>  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, token: ApiToken}
 */
function themeApiWorld(array $permissions = THEME_API_PERMISSIONS): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return ['secret' => $secret, 'brand' => $brand, 'operator' => $operator, 'token' => $token];
}

/** @return list<string> */
function themeApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'platform.%theme%')->orWhere('action', 'like', 'platform.%font%')->orderBy('id')->pluck('action')->all();
}

const THEME_API_TOKENS = ['accent' => 'hsl(240 100% 25%)', 'on-accent' => 'hsl(0 0% 100%)'];

it('shows, replaces, exports and re-imports a brand\'s theme, audited with the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = themeApiWorld();
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('brands/sxlan/theme'), $headers)->assertOk()
        ->assertJsonPath('data.document.tokens', [])
        ->assertJsonStructure(['data' => ['document' => ['format', 'shape', 'fonts'], 'settings' => ['generation', 'choiceCount', 'catalogue']]]);

    $this->putJson(apiUrl('brands/sxlan/theme'), ['tokens' => THEME_API_TOKENS], $headers)->assertOk()
        ->assertJsonPath('data.document.tokens.accent', 'hsl(240 100% 25%)');
    expect($brand->refresh()->theme_tokens)->toBe(THEME_API_TOKENS);

    $export = $this->getJson(apiUrl('brands/sxlan/theme:export'), $headers)->assertOk()
        ->assertJsonPath('data.format', ThemeDocumentData::FORMAT)->json('data');

    $this->putJson(apiUrl('brands/sxlan/theme'), ['tokens' => []], $headers)->assertOk();
    $file = UploadedFile::fake()->createWithContent('theme.json', json_encode($export, JSON_THROW_ON_ERROR));
    $this->post(apiUrl('brands/sxlan/theme:import'), ['file' => $file], $headers)->assertOk()
        ->assertJsonPath('data.document.tokens.accent', 'hsl(240 100% 25%)');

    $entries = DB::table('audit_log_entries')->where('action', 'platform.brand-theme-saved')->get();
    expect($entries)->toHaveCount(3)
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and($entries->pluck('actor_id')->unique()->all())->toBe([(string) $token->getKey()]);
});

it('refuses what the console refuses on a brand theme and keeps the stored theme', function (): void {
    ['secret' => $secret, 'brand' => $brand] = themeApiWorld();
    $headers = apiHeaders($secret);
    $put = fn (array $body) => $this->putJson(apiUrl('brands/sxlan/theme'), $body, $headers);

    $put(['tokens' => ['not-a-real-token' => 'hsl(0 0% 0%)']])->assertStatus(422)->assertJsonValidationErrors('tokens');
    $put(['tokens' => ['accent' => 'not-a-color']])->assertStatus(422)->assertJsonValidationErrors('tokens.accent');
    $put(['tokens' => ['text' => '#ffffff', 'surface' => '#ffffff']])->assertStatus(422)->assertJsonValidationErrors('tokens');
    $put(['tokens' => ['accent' => 'red; } body { display:none']])->assertStatus(422);
    $put([])->assertStatus(422);

    // A file that is not a theme, not JSON, or too big.
    foreach ([
        UploadedFile::fake()->createWithContent('theme.json', 'not json'),
        UploadedFile::fake()->createWithContent('theme.json', '{"format":"other/v1","tokens":{}}'),
        UploadedFile::fake()->create('theme.json', 300),
    ] as $file) {
        $this->post(apiUrl('brands/sxlan/theme:import'), ['file' => $file], $headers)->assertStatus(422);
    }
    $this->post(apiUrl('brands/sxlan/theme:import'), [], $headers)->assertStatus(422)->assertJsonValidationErrors('file');

    expect($brand->refresh()->theme_tokens)->toBe([])->and(themeApiAudited())->toBe([]);
});

it('sets a brand\'s theme settings and forgets the visitors\' choices', function (): void {
    ['secret' => $secret, 'brand' => $brand] = themeApiWorld();
    $headers = apiHeaders($secret);
    $retro = Theme::factory()->create(['name' => 'Retro', 'scope' => Theme::SCOPE_CATALOGUE, 'css_hash' => 'abc']);

    $this->putJson(apiUrl('brands/sxlan/theme/settings'), ['defaultThemeId' => $retro->getKey(), 'offeredThemeIds' => [$retro->getKey()]], $headers)->assertOk()
        ->assertJsonPath('data.settings.defaultThemeId', $retro->getKey())->assertJsonPath('data.settings.offeredThemeIds', [$retro->getKey()]);
    $this->putJson(apiUrl('brands/sxlan/theme/settings'), ['defaultThemeId' => $retro->getKey(), 'offeredThemeIds' => []], $headers)->assertStatus(422)->assertJsonValidationErrors('defaultThemeId');
    $this->putJson(apiUrl('brands/sxlan/theme/settings'), ['defaultThemeId' => null, 'offeredThemeIds' => [str_repeat('0', 26)]], $headers)->assertStatus(422)->assertJsonValidationErrors('offeredThemeIds');

    $generation = (int) $brand->refresh()->theme_generation;
    $this->postJson(apiUrl('brands/sxlan/theme:reset-choices'), [], $headers)->assertOk()->assertJsonPath('data.removed', 0);

    expect((int) $brand->refresh()->theme_generation)->toBe($generation + 1)
        ->and(themeApiAudited())->toContain('platform.brand-theme-settings-saved');
});

it('answers 404 for another operator\'s brand and writes nothing', function (): void {
    ['secret' => $secret] = themeApiWorld();
    Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('brands/foreign/theme'), $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/theme'), ['tokens' => THEME_API_TOKENS], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/theme/settings'), ['defaultThemeId' => null, 'offeredThemeIds' => []], $headers)->assertNotFound();
    $this->postJson(apiUrl('brands/foreign/theme:reset-choices'), [], $headers)->assertNotFound();
    $this->post(apiUrl('brands/foreign/theme:import'), ['file' => UploadedFile::fake()->createWithContent('t.json', '{}')], $headers)->assertNotFound();
    expect(themeApiAudited())->toBe([]);
});

it('refuses a brand theme to a token without the capability', function (): void {
    ['secret' => $weak] = themeApiWorld(['platform.view-media']);
    $weakHeaders = apiHeaders($weak);
    $this->getJson(apiUrl('brands/sxlan/theme'), $weakHeaders)->assertForbidden();
    $this->getJson(apiUrl('brands/sxlan/theme:export'), $weakHeaders)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/theme'), ['tokens' => []], $weakHeaders)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/theme/settings'), ['defaultThemeId' => null, 'offeredThemeIds' => []], $weakHeaders)->assertForbidden();
    $this->postJson(apiUrl('brands/sxlan/theme:reset-choices'), [], $weakHeaders)->assertForbidden();
});

it('creates, lists, exports, duplicates, updates, imports and deletes catalogue themes, audited with the token', function (): void {
    ['secret' => $secret, 'token' => $token] = themeApiWorld();
    $headers = apiHeaders($secret);

    $id = $this->postJson(apiUrl('theme-catalogue'), ['name' => 'Retro 90s', 'tokens' => THEME_API_TOKENS], $headers)->assertCreated()
        ->assertJsonPath('data.name', 'Retro 90s')->assertJsonPath('data.offeredBy', 0)->json('data.id');
    expect(Theme::query()->whereKey($id)->value('created_by_user_id'))->toBeNull();

    expect($this->getJson(apiUrl('theme-catalogue'), $headers)->assertOk()->json('data.*.id'))->toContain($id);
    $export = $this->getJson(apiUrl("theme-catalogue/{$id}:export"), $headers)->assertOk()->assertJsonPath('data.format', ThemeDocumentData::FORMAT)->json('data');

    $copy = $this->postJson(apiUrl("theme-catalogue/{$id}:duplicate"), [], $headers)->assertCreated()->assertJsonPath('data.name', 'Copy of Retro 90s')->json('data.id');
    $this->putJson(apiUrl("theme-catalogue/{$copy}"), ['name' => 'Retro 91s', 'tokens' => THEME_API_TOKENS], $headers)->assertOk()->assertJsonPath('data.name', 'Retro 91s');

    $imported = $this->post(apiUrl('theme-catalogue:import'), ['file' => UploadedFile::fake()->createWithContent('t.json', json_encode([...$export, 'name' => 'From file'], JSON_THROW_ON_ERROR))], $headers)
        ->assertCreated()->json('data.id');
    expect(Theme::query()->whereKey($imported)->value('name'))->toBe('From file');

    $this->deleteJson(apiUrl("theme-catalogue/{$copy}"), [], $headers)->assertNoContent();
    $this->getJson(apiUrl("theme-catalogue/{$copy}:export"), $headers)->assertNotFound();

    $actions = DB::table('audit_log_entries')->whereIn('action', ['platform.theme-created', 'platform.theme-updated', 'platform.theme-duplicated', 'platform.theme-deleted'])->get();
    expect($actions->pluck('action')->sort()->values()->all())->toBe(['platform.theme-created', 'platform.theme-created', 'platform.theme-deleted', 'platform.theme-duplicated', 'platform.theme-updated'])
        ->and($actions->pluck('actor_id')->unique()->all())->toBe([(string) $token->getKey()]);
});

it('refuses a catalogue theme the console refuses, keeps a theme a brand offers, and never reaches a brand\'s own theme', function (): void {
    ['secret' => $secret, 'brand' => $brand] = themeApiWorld();
    $headers = apiHeaders($secret);
    $offered = Theme::factory()->create(['name' => 'Offered', 'scope' => Theme::SCOPE_CATALOGUE, 'css_hash' => 'abc']);
    $brand->forceFill(['offered_theme_ids' => [$offered->getKey()]])->save();
    $this->putJson(apiUrl('brands/sxlan/theme'), ['tokens' => THEME_API_TOKENS], $headers)->assertOk();
    $brandTheme = Theme::query()->brandThemeOf((string) $brand->getKey())->sole();

    $this->postJson(apiUrl('theme-catalogue'), ['name' => 'Bad', 'tokens' => ['accent' => 'nope']], $headers)->assertStatus(422)->assertJsonValidationErrors('tokens.accent');
    $this->postJson(apiUrl('theme-catalogue'), ['tokens' => []], $headers)->assertStatus(422)->assertJsonValidationErrors('name');
    $this->deleteJson(apiUrl("theme-catalogue/{$offered->getKey()}"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('theme');
    $this->post(apiUrl('theme-catalogue:import'), ['file' => UploadedFile::fake()->createWithContent('t.json', 'nope')], $headers)->assertStatus(422)->assertJsonValidationErrors('file');

    foreach ([['get', ':export'], ['put', ''], ['delete', ''], ['post', ':duplicate']] as [$method, $suffix]) {
        $this->json($method, apiUrl("theme-catalogue/{$brandTheme->getKey()}{$suffix}"), ['name' => 'X', 'tokens' => []], $headers)->assertNotFound();
    }

    expect(Theme::query()->catalogue()->count())->toBe(1)->and(Theme::query()->whereKey($brandTheme->getKey())->exists())->toBeTrue();
});

it('refuses the catalogue and the fonts to a token without the operator-only capability', function (): void {
    ['secret' => $secret] = themeApiWorld(['platform.manage-brand-theme']);
    $headers = apiHeaders($secret);
    $theme = Theme::factory()->create(['scope' => Theme::SCOPE_CATALOGUE, 'css_hash' => 'abc']);
    $font = ThemeFont::factory()->create();

    $this->getJson(apiUrl('theme-catalogue'), $headers)->assertForbidden();
    $this->postJson(apiUrl('theme-catalogue'), ['name' => 'X', 'tokens' => []], $headers)->assertForbidden();
    $this->post(apiUrl('theme-catalogue:import'), ['file' => UploadedFile::fake()->createWithContent('t.json', '{}')], $headers)->assertForbidden();
    $this->putJson(apiUrl("theme-catalogue/{$theme->getKey()}"), ['name' => 'X', 'tokens' => []], $headers)->assertForbidden();
    $this->postJson(apiUrl("theme-catalogue/{$theme->getKey()}:duplicate"), [], $headers)->assertForbidden();
    $this->deleteJson(apiUrl("theme-catalogue/{$theme->getKey()}"), [], $headers)->assertForbidden();
    $this->getJson(apiUrl("theme-catalogue/{$theme->getKey()}:export"), $headers)->assertForbidden();
    $this->getJson(apiUrl('theme-fonts'), $headers)->assertForbidden();
    $this->post(apiUrl('theme-fonts'), ['file' => UploadedFile::fake()->createWithContent('a.woff2', 'wOF2x'), 'displayName' => 'A', 'family' => 'A', 'weights' => ['400'], 'styles' => ['normal']], $headers)->assertForbidden();
    $this->putJson(apiUrl("theme-fonts/{$font->getKey()}"), ['displayName' => 'A', 'family' => 'A', 'weights' => [400], 'styles' => ['normal']], $headers)->assertForbidden();
    $this->deleteJson(apiUrl("theme-fonts/{$font->getKey()}"), [], $headers)->assertForbidden();

    expect(ThemeFont::query()->count())->toBe(1)->and(themeApiAudited())->toBe([]);
});

it('uploads, lists, updates and deletes a font, checks its content, and audits with the token', function (): void {
    ['secret' => $secret, 'token' => $token] = themeApiWorld();
    $headers = apiHeaders($secret);
    $form = ['displayName' => 'VT323 Regular', 'family' => 'VT323', 'weights' => ['400'], 'styles' => ['normal']];

    $id = $this->post(apiUrl('theme-fonts'), [...$form, 'file' => UploadedFile::fake()->createWithContent('vt323.woff2', "wOF2\x00\x01font")], $headers)
        ->assertCreated()->assertJsonPath('data.family', 'VT323')->assertJsonPath('data.inUse', false)->json('data.id');
    $font = ThemeFont::query()->findOrFail($id);
    Storage::disk('media')->assertExists($font->path);
    expect($font->uploaded_by_user_id)->toBeNull()->and($font->path)->toEndWith('.woff2');

    $this->getJson(apiUrl('theme-fonts'), $headers)->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.path')->assertJsonMissingPath('data.0.disk');
    $this->putJson(apiUrl("theme-fonts/{$id}"), ['displayName' => 'VT323 Mono', 'family' => 'VT323', 'weights' => [400, 700], 'styles' => ['normal', 'italic']], $headers)
        ->assertOk()->assertJsonPath('data.displayName', 'VT323 Mono')->assertJsonPath('data.weights', [400, 700]);

    Theme::factory()->withDocument(ThemeDocumentData::ofParts([], [], null, new ThemeFontsData(body: 'VT323')))->create();
    $this->deleteJson(apiUrl("theme-fonts/{$id}"), [], $headers)->assertStatus(422)->assertJsonValidationErrors('font');
    Theme::query()->delete();
    $this->deleteJson(apiUrl("theme-fonts/{$id}"), [], $headers)->assertNoContent();

    expect(ThemeFont::query()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->whereIn('action', ['platform.theme-font-uploaded', 'platform.theme-font-updated', 'platform.theme-font-deleted'])->where('actor_id', (string) $token->getKey())->count())->toBe(3);
});

it('refuses a font that is not WOFF2 by its content, a family that could break out of a stylesheet, and a file too big, and stores nothing', function (): void {
    ['secret' => $secret] = themeApiWorld();
    $headers = apiHeaders($secret);
    $form = ['displayName' => 'Bad', 'family' => 'Bad', 'weights' => ['400'], 'styles' => ['normal']];

    // Named .woff2, but a script inside; and a real signature behind a harmless name is still just a font.
    $this->post(apiUrl('theme-fonts'), [...$form, 'file' => UploadedFile::fake()->createWithContent('evil.woff2', '<?php echo 1;')], $headers)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post(apiUrl('theme-fonts'), [...$form, 'file' => UploadedFile::fake()->createWithContent('evil.php', '<script>1</script>')], $headers)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post(apiUrl('theme-fonts'), [...$form, 'family' => 'Bad"Font;}', 'file' => UploadedFile::fake()->createWithContent('a.woff2', 'wOF2bad')], $headers)->assertStatus(422)->assertJsonValidationErrors('family');
    $this->post(apiUrl('theme-fonts'), [...$form, 'file' => UploadedFile::fake()->create('big.woff2', 3000)], $headers)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post(apiUrl('theme-fonts'), $form, $headers)->assertStatus(422)->assertJsonValidationErrors('file');
    $this->post(apiUrl('theme-fonts'), [...$form, 'weights' => ['450'], 'file' => UploadedFile::fake()->createWithContent('a.woff2', 'wOF2bad')], $headers)->assertStatus(422)->assertJsonValidationErrors('weights.0');

    expect(ThemeFont::query()->count())->toBe(0)->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('limits the font and theme uploads with the upload limiter', function (): void {
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route): bool => in_array($route->getName(), ['api.v1.theme-fonts.store', 'api.v1.theme-catalogue.import', 'api.v1.brands.theme.import'], true));

    expect($routes)->toHaveCount(3)
        ->and($routes->every(fn ($route): bool => in_array('throttle:api-upload', $route->gatherMiddleware(), true)))->toBeTrue();
});

it('runs a dry run of the theme writes without changing anything, and refuses one on a font upload', function (): void {
    ['secret' => $secret, 'brand' => $brand] = themeApiWorld();
    $headers = apiHeaders($secret);
    $theme = Theme::factory()->create(['name' => 'Kept', 'scope' => Theme::SCOPE_CATALOGUE, 'css_hash' => 'abc']);
    $font = ThemeFont::factory()->create(['family' => 'VT323', 'display_name' => 'VT323']);
    $dry = '?dryRun=true';

    $this->putJson(apiUrl("brands/sxlan/theme{$dry}"), ['tokens' => THEME_API_TOKENS], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.document.tokens.accent', 'hsl(240 100% 25%)');
    $this->putJson(apiUrl("brands/sxlan/theme{$dry}"), ['tokens' => ['accent' => 'nope']], $headers)->assertStatus(422);
    $this->putJson(apiUrl("brands/sxlan/theme/settings{$dry}"), ['defaultThemeId' => $theme->getKey(), 'offeredThemeIds' => [$theme->getKey()]], $headers)->assertOk();
    $this->postJson(apiUrl("brands/sxlan/theme:reset-choices{$dry}"), [], $headers)->assertOk();
    $this->postJson(apiUrl("theme-catalogue{$dry}"), ['name' => 'New', 'tokens' => THEME_API_TOKENS], $headers)->assertCreated();
    $this->putJson(apiUrl("theme-catalogue/{$theme->getKey()}{$dry}"), ['name' => 'Renamed', 'tokens' => THEME_API_TOKENS], $headers)->assertOk()->assertJsonPath('data.name', 'Renamed');
    $this->postJson(apiUrl("theme-catalogue/{$theme->getKey()}:duplicate{$dry}"), [], $headers)->assertCreated();
    $this->deleteJson(apiUrl("theme-catalogue/{$theme->getKey()}{$dry}"), [], $headers)->assertNoContent();
    $this->post(apiUrl("theme-catalogue:import{$dry}"), ['file' => UploadedFile::fake()->createWithContent('t.json', '{"format":"konventix.brand-theme/v3","tokens":{}}')], $headers)->assertCreated();
    $this->putJson(apiUrl("theme-fonts/{$font->getKey()}{$dry}"), ['displayName' => 'Renamed', 'family' => 'VT323', 'weights' => [400], 'styles' => ['normal']], $headers)->assertOk()->assertJsonPath('data.displayName', 'Renamed');
    $this->deleteJson(apiUrl("theme-fonts/{$font->getKey()}{$dry}"), [], $headers)->assertNoContent();

    // A font upload writes a file, so it has no dry run.
    $this->post(apiUrl("theme-fonts{$dry}"), ['displayName' => 'A', 'family' => 'A', 'weights' => ['400'], 'styles' => ['normal'], 'file' => UploadedFile::fake()->createWithContent('a.woff2', 'wOF2x')], $headers)
        ->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');

    expect($brand->refresh()->theme_tokens)->toBe([])
        ->and($brand->offered_theme_ids ?? [])->toBe([])
        ->and(Theme::query()->catalogue()->pluck('name')->all())->toBe(['Kept'])
        ->and(ThemeFont::query()->sole()->display_name)->toBe('VT323')
        ->and(themeApiAudited())->toBe([]);
});
