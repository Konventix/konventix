<?php

declare(strict_types=1);

use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Messaging's MCP tools (#665, ADR-0096): five reads, each standing for one
 * `/v1` route and run as the person. Helper names are prefixed `messagingMcp`.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

/** @return array{0: bool, 1: array<string, mixed>} */
function messagingMcpCall(string $tool, array $arguments): array
{
    $result = mcpCall('tools/call', ['name' => $tool, 'arguments' => (object) $arguments])->assertOk()->json('result');

    return [$result['isError'], json_decode($result['content'][0]['text'], true) ?? []];
}

/** A role at one brand (with console entry) for a user. */
function messagingMcpBrandRole(User $user, Brand $brand, array $permissions): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());

    foreach (['platform.access-admin', ...$permissions] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Brand '.uniqid(), 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo(['platform.access-admin', ...$permissions]);
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);
}

/** @return list<string> */
function messagingMcpListed(): array
{
    return array_column(mcpCall('tools/list')->assertOk()->json('result.tools'), 'name');
}

it('offers a tool for each of the five reads, none that writes, and flags the three that name people', function (): void {
    $specs = collect(app(McpToolRegistry::class)->all())->where('module', 'messaging')->keyBy('name');

    expect($specs->keys()->sort()->values()->all())->toBe(['get_mail_quota', 'get_message', 'list_message_templates', 'list_messages', 'list_suppressions'])
        ->and($specs->filter->personalData->keys()->sort()->values()->all())->toBe(['get_message', 'list_messages', 'list_suppressions'])
        ->and($specs->filter->destructive->isEmpty())->toBeTrue()
        ->and($specs->map->route->every(fn (string $route): bool => str_starts_with($route, 'api.v1.messaging.')))->toBeTrue();
});

it('lists the log through the tool as the person and records the read, not what was read', function (): void {
    [$operator, $user] = mcpPersonFor(['messaging.view-message-log']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $message = messagingApiMessage($brand);

    [$isError, $data] = messagingMcpCall('list_messages', ['brand' => 'sxlan']);
    expect($isError)->toBeFalse()->and($data['data'][0]['id'])->toBe($message->getKey());
    messagingApiAssertNoSecrets(json_encode($data));

    [$isError, $one] = messagingMcpCall('get_message', ['brand' => 'sxlan', 'message' => $message->getKey()]);
    expect($isError)->toBeFalse()->and($one['data']['recipientEmail'])->toBe('erika@example.test');
    messagingApiAssertNoSecrets(json_encode($one));

    $entries = AuditLogEntry::query()->where('action', 'extensibility.mcp.personal-data-read')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('actor_user_id')->unique()->all())->toBe([(string) $user->getKey()])
        ->and($entries->pluck('context')->map(fn ($context): string => json_encode($context))->implode(' '))->not->toContain('erika@example.test');
});

it('records a Sperrliste read as a personal-data read, and a template or quota read not', function (): void {
    mcpPersonFor(['messaging.manage-suppression-list', 'messaging.manage-message-templates', 'messaging.manage-sender-identity']);
    Brand::factory()->create(['operator_id' => instanceOperator()->getKey(), 'slug' => 'sxlan']);

    expect(messagingMcpCall('list_suppressions', ['brand' => 'sxlan'])[0])->toBeFalse();
    expect(AuditLogEntry::query()->where('action', 'extensibility.mcp.personal-data-read')->count())->toBe(1);

    expect(messagingMcpCall('list_message_templates', ['brand' => 'sxlan'])[0])->toBeFalse()
        ->and(messagingMcpCall('get_mail_quota', ['brand' => 'sxlan'])[0])->toBeFalse();
    expect(AuditLogEntry::query()->where('action', 'extensibility.mcp.personal-data-read')->count())->toBe(1);
});

it('refuses a person without the capability and returns no address', function (): void {
    [$operator] = mcpPersonFor(['messaging.manage-message-templates']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    messagingApiMessage($brand);

    [$isError, $data] = messagingMcpCall('list_messages', ['brand' => 'sxlan']);

    // The caller records every attempt at a flagged read, refused or not.
    expect($isError)->toBeTrue()->and($data['code'])->toBe('forbidden')->and(json_encode($data))->not->toContain('erika@example.test');
});

it('shows the tools only to a person whose role allows them', function (): void {
    mcpPersonFor(['messaging.view-message-log']);
    expect(messagingMcpListed())->toContain('list_messages', 'get_message')
        ->not->toContain('list_suppressions', 'list_message_templates', 'get_mail_quota');
});

it('lists the template and quota tools for the capabilities they need, and nothing of Messaging for another role', function (): void {
    mcpPersonFor(['messaging.manage-message-templates', 'messaging.manage-sender-identity', 'messaging.manage-suppression-list']);
    expect(messagingMcpListed())->toContain('list_message_templates', 'get_mail_quota', 'list_suppressions')->not->toContain('list_messages');
});

it('lists none of them to a person without a Messaging role', function (): void {
    mcpPersonFor(['faq.manage-entries']);

    expect(messagingMcpListed())->not->toContain('list_messages', 'get_message', 'list_suppressions', 'list_message_templates', 'get_mail_quota');
});

it('lets a brand-scoped person read their own brand\'s log and not another\'s', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'mine']);
    $theirs = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'theirs']);
    messagingMcpBrandRole($user, $mine, ['messaging.view-message-log', 'messaging.manage-suppression-list']);
    $own = messagingApiMessage($mine);
    $foreign = messagingApiMessage($theirs, ['recipient_email' => 'hidden@example.test']);

    expect(messagingMcpListed())->toContain('list_messages');

    [$isError, $data] = messagingMcpCall('list_messages', ['brand' => 'mine']);
    expect($isError)->toBeFalse()->and(array_column($data['data'], 'id'))->toBe([$own->getKey()]);

    [$isError, $data] = messagingMcpCall('list_messages', ['brand' => 'theirs']);
    expect($isError)->toBeTrue()->and(json_encode($data))->not->toContain('hidden@example.test');

    [$isError] = messagingMcpCall('get_message', ['brand' => 'mine', 'message' => $foreign->getKey()]);
    expect($isError)->toBeTrue();

    [$isError, $data] = messagingMcpCall('list_suppressions', ['brand' => 'theirs']);
    expect($isError)->toBeTrue();
});
