<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\ContentEntry;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\ActingClient;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;

/**
 * Content's MCP tools (#663, ADR-0096): each stands for one `/v1` route and
 * runs its controller as the person. Helper names are prefixed `contentMcp`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/**
 * A person holding `$permissions` (every Content capability by default) and
 * the brand `sxlan`.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: User, 1: Brand}
 */
function contentMcpWorld(?array $permissions = null): array
{
    [$operator, $user] = mcpPersonFor($permissions ?? array_map(static fn (Permission $case): string => $case->value, Permission::cases()));
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return [$user, $brand];
}

/** @return array{0: bool, 1: array<string, mixed>} */
function contentMcpCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) ['brand' => 'sxlan', ...$arguments]])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true)];
}

/** @return list<string> */
function contentMcpListed(): array
{
    return collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->pluck('name')->filter(fn (string $name): bool => str_contains($name, 'content_entr'))->sort()->values()->all();
}

it('offers a tool for every entry endpoint and none for what has no endpoint', function (): void {
    $tools = collect(app(McpToolRegistry::class)->all())->where('module', 'content')->keyBy('route');

    expect($tools->keys()->sort()->values()->all())->toBe(collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route): string => (string) $route->getName())
        ->filter(fn (string $name): bool => str_starts_with($name, 'api.v1.content.'))
        ->sort()->values()->all())
        ->and($tools)->toHaveCount(7)
        ->and($tools->contains(fn ($spec): bool => str_contains($spec->name, 'mail') || str_contains($spec->name, 'delete') || str_contains($spec->name, 'comment')))->toBeFalse();
});

it('marks update, publish and archive as destructive, and says plainly what notify true does', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'content')->keyBy('name');

    expect($specs->filter->destructive->keys()->sort()->values()->all())->toBe(['archive_content_entry', 'publish_content_entry', 'update_content_entry'])
        ->and($specs['publish_content_entry']->description)
        ->toContain('Sends no mail unless `notify` is true')
        ->toContain('`notify: true` on an announcement mails its whole notification audience')
        ->and($specs->filter->personalData)->toHaveCount(0)
        // Short: the whole list goes to every client.
        ->and(strlen((string) $specs->map(fn ($spec): string => $spec->title.$spec->description)->join('')))->toBeLessThan(1200);
});

it('lists the tools only to a person whose role allows them', function (): void {
    contentMcpWorld(['content.view-entries']);
    expect(contentMcpListed())->toBe(['get_content_entry', 'list_content_entries']);
});

it('lists the authoring tools to an author who may not publish', function (): void {
    contentMcpWorld(['content.view-entries', 'content.manage-entries']);
    expect(contentMcpListed())->toBe(['create_content_entry', 'get_content_entry', 'list_content_entries', 'update_content_entry']);
});

it('lists all seven tools to a person with every Content capability', function (): void {
    contentMcpWorld();
    expect(contentMcpListed())->toHaveCount(7)->toContain('publish_content_entry', 'unpublish_content_entry', 'archive_content_entry');
});

it('lists no Content tool to a person without a Content role', function (): void {
    contentMcpWorld(['platform.view-brands']);
    expect(contentMcpListed())->toBe([]);
});

it('creates a draft as the person: they are the author, and the audit names them with the client', function (): void {
    [$user, $brand] = contentMcpWorld();
    app(ActingClient::class)->set('mcp', 'client-1');

    [$isError, $entry] = contentMcpCall('create_content_entry', ['type' => 'news', 'title' => 'Hello', 'slug' => 'hello', 'audience' => 'everyone', 'commentsEnabled' => false]);

    expect($isError)->toBeFalse()->and($entry['data']['state'])->toBe('draft');
    $model = ContentEntry::withoutBrandScope()->sole();
    expect($model->author_user_id)->toBe((string) $user->getKey())->and($model->brand_id)->toBe($brand->getKey());

    $created = AuditLogEntry::query()->where('action', 'content.entry-created')->sole();
    expect($created->actor_user_id)->toBe((string) $user->getKey())->and($created->context)->toMatchArray(['via' => 'mcp', 'via_id' => 'client-1']);
    expect(AuditLogEntry::query()->where('action', 'extensibility.mcp.tool-called')->count())->toBe(1);
});

it('publishes without mail by default and mails only for notify true, through the real wave', function (): void {
    [, $brand] = contentMcpWorld();
    announcementWaveMember($brand->getKey(), 'one@example.test', 'en');
    $silent = ContentEntry::factory()->announcement(Urgency::Urgent)->mailFullText()->create(['slug' => 'silent']);
    $loud = ContentEntry::factory()->announcement(Urgency::Urgent)->mailFullText()->create(['slug' => 'loud']);

    [$isError, $result] = contentMcpCall('publish_content_entry', ['entry' => $silent->id]);
    expect($isError)->toBeFalse()->and($result['data']['state'])->toBe('published')->and($result['data']['notifyOnPublish'])->toBeFalse();
    $this->artisan('messaging:flush-held')->assertSuccessful();
    expect(MessageRecord::withoutBrandScope()->count())->toBe(0)->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0);

    [$isError] = contentMcpCall('publish_content_entry', ['entry' => $loud->id, 'notify' => true]);
    $this->artisan('messaging:flush-held')->assertSuccessful();
    expect($isError)->toBeFalse()->and(MessageRecord::withoutBrandScope()->pluck('correlation_key')->unique()->all())->toBe(["entry:{$loud->id}"])
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1);

    $audit = AuditLogEntry::query()->where('action', 'content.entry-published')->orderBy('occurred_at')->orderBy('id')->get();
    expect($audit->pluck('context')->map(fn (array $c): bool => $c['notify'])->all())->toBe([false, true]);
});

it('writes nothing for a person without the capability, and says so without detail', function (): void {
    contentMcpWorld(['content.view-entries']);
    $entry = ContentEntry::factory()->announcement()->create();
    $before = [DB::table('content_entries')->get()->all(), DB::table('audit_log_entries')->where('action', 'like', 'content.%')->count()];

    foreach ([
        ['create_content_entry', ['type' => 'news', 'title' => 'x', 'slug' => 'x', 'audience' => 'everyone', 'commentsEnabled' => false]],
        ['publish_content_entry', ['entry' => $entry->id, 'notify' => true]],
        ['archive_content_entry', ['entry' => $entry->id]],
    ] as [$tool, $arguments]) {
        [$isError, $data] = contentMcpCall($tool, $arguments);
        expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden');
    }

    expect([DB::table('content_entries')->get()->all(), DB::table('audit_log_entries')->where('action', 'like', 'content.%')->count()])->toEqual($before);
});

it('runs dry on request and leaves everything as it was', function (): void {
    contentMcpWorld();
    $entry = ContentEntry::factory()->announcement()->create();
    $before = [DB::table('content_entries')->get()->all(), DB::table('audit_log_entries')->where('action', 'like', 'content.%')->count()];

    [, $dry] = contentMcpCall('publish_content_entry', ['entry' => $entry->id, 'notify' => true, 'dryRun' => true]);
    [, $created] = contentMcpCall('create_content_entry', ['type' => 'news', 'title' => 'x', 'slug' => 'x', 'audience' => 'everyone', 'commentsEnabled' => false, 'dryRun' => true]);

    expect($dry['data']['state'])->toBe('published')->and($created['data']['state'])->toBe('draft')
        ->and([DB::table('content_entries')->get()->all(), DB::table('audit_log_entries')->where('action', 'like', 'content.%')->count()])->toEqual($before)
        ->and(MessageRecord::withoutBrandScope()->count())->toBe(0);
});
