<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Konventix\Compliance\Actions\ApproveConsentWithdrawal;
use Konventix\Compliance\Actions\CreateRetentionRule;
use Konventix\Compliance\Actions\DownloadSubjectExport;
use Konventix\Compliance\Actions\RedispatchSubjectRequest;
use Konventix\Compliance\Actions\RefuseSubjectRequest;
use Konventix\Compliance\Actions\UpdateRetentionRule;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\RetentionRule;
use Konventix\Compliance\Queries\AuditLogQuery;
use Konventix\Compliance\Queries\PoliciesAdminQuery;
use Konventix\Compliance\Queries\RetentionRulesQuery;
use Konventix\Compliance\Queries\SubjectRequestsQuery;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

/**
 * Step-5 R62/R63: the subject-request, export-download and retention
 * operations authorize; Compliance's console entries name the Query of
 * their page.
 */
function complianceNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'compliance' && $item->url === $url);
}

it('refuses each console operation without its capability', function (string $action, Closure $arguments): void {
    complianceAssertDenied($action, ...$arguments());
})->with([
    'redispatch' => [RedispatchSubjectRequest::class, fn (): array => [DataSubjectRequest::factory()->create()]],
    'refuse' => [RefuseSubjectRequest::class, fn (): array => [DataSubjectRequest::factory()->create(), 'reason']],
    'accept withdrawal' => [ApproveConsentWithdrawal::class, fn (): array => [DataSubjectRequest::factory()->create()]],
    'download export' => [DownloadSubjectExport::class, fn (): array => [DataSubjectRequest::factory()->create()]],
    'create retention rule' => [CreateRetentionRule::class, fn (): array => [['brand_id' => null, 'data_category' => 'x.y', 'retention_months' => 12, 'clock_start' => 'record_age', 'description' => null, 'active' => true]]],
    'update retention rule' => [UpdateRetentionRule::class, fn (): array => [RetentionRule::query()->firstOrFail(), ['brand_id' => null, 'data_category' => 'x.y', 'retention_months' => 12, 'clock_start' => 'record_age', 'description' => null, 'active' => true]]],
]);

it('names the page Query of each Compliance console entry and no permission', function (string $url, string $query): void {
    $entry = complianceNavigationEntry($url);

    expect($entry->query)->toBe($query)
        ->and($entry->permission)->toBeNull();
})->with([
    'policies' => ['/admin/policies', PoliciesAdminQuery::class],
    'data requests' => ['/admin/subject-requests', SubjectRequestsQuery::class],
    'audit trail' => ['/admin/audit', AuditLogQuery::class],
    'retention' => ['/admin/retention', RetentionRulesQuery::class],
]);

it('audits an export download under the person who downloaded it', function (): void {
    Storage::fake('exports');
    $this->withBrand();
    [, $admin] = complianceOperator(['platform.access-admin', 'compliance.view-subject-requests', 'compliance.download-subject-export']);
    $request = DataSubjectRequest::factory()->create([
        'archive_path' => 'archive.json',
        'archive_disk' => 'exports',
        'archive_expires_at' => now()->addDays(5),
        'state' => DataSubjectRequestState::Fulfilled,
    ]);
    Storage::disk('exports')->put('archive.json', '{"modules":{}}');

    $this->actingAs($admin)
        ->get("http://admin.compliance.test/admin/subject-requests/{$request->getKey()}/download")
        ->assertOk();

    $entry = DB::table('audit_log_entries')->where('action', 'compliance.subject-export.downloaded')->sole();

    expect($entry->actor_id)->toBe((string) $admin->getKey());
});
