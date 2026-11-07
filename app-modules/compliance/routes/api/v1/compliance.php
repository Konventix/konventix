<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Compliance\Http\Controllers\Api\AuditLogApiController;
use Konventix\Compliance\Http\Controllers\Api\ConsentImportController;
use Konventix\Compliance\Http\Controllers\Api\PolicyBindingApiController;
use Konventix\Compliance\Http\Controllers\Api\PolicyController;
use Konventix\Compliance\Http\Controllers\Api\PolicyVersionController;
use Konventix\Compliance\Http\Controllers\Api\RetentionRuleApiController;
use Konventix\Compliance\Http\Controllers\Api\SubjectRequestApiController;

// Operator-level: no `{brand}` in the path. `{policy}` is a ULID or `slug:<slug>`
// (`?brand=<slug>` picks a brand's policy; without it the operator's own).
Route::get('policies', [PolicyController::class, 'index'])->name('api.v1.policies.index');
Route::get('policies/{policy}', [PolicyController::class, 'show'])->name('api.v1.policies.show');
Route::post('policies', [PolicyController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.policies.store');
Route::post('policies/{policy}/versions', [PolicyVersionController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.policies.versions.store');
Route::get('policies/{policy}/versions/{version}', [PolicyVersionController::class, 'show'])->where('version', '[^/:]+')->name('api.v1.policies.versions.show');
Route::put('policies/{policy}/versions/{version}', [PolicyVersionController::class, 'update'])->where('version', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.policies.versions.update');
Route::post('policies/{policy}/versions/{version}:publish', [PolicyVersionController::class, 'publish'])->where('version', '[^/:]+')->defaults('dryRunSafe', true)->name('api.v1.policies.versions.publish');
Route::put('policies/{policy}/bindings', PolicyBindingApiController::class)->defaults('dryRunSafe', true)->name('api.v1.policies.bindings');

// Retention rules (ADR-0029, #698, #740). A rule is a brand's (`brand` slug in
// the body) or the operator's own (null, operator-level tokens only).
Route::get('retention-rules', [RetentionRuleApiController::class, 'index'])->name('api.v1.retention-rules.index');
Route::get('retention-rules/categories', [RetentionRuleApiController::class, 'categories'])->name('api.v1.retention-rules.categories');
Route::get('retention-clocks', [RetentionRuleApiController::class, 'clocks'])->name('api.v1.retention-clocks.index');
Route::post('retention-rules', [RetentionRuleApiController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.retention-rules.store');
Route::put('retention-rules/{rule}', [RetentionRuleApiController::class, 'update'])->defaults('dryRunSafe', true)->name('api.v1.retention-rules.update');

// Operator-only reads (`compliance.view-subject-requests`, `compliance.view-audit-log`
// cannot be held by a brand-scoped token). Both name people: personal data reads.
// Refusing mails the requester, so it is no dry run and has no MCP tool. Not
// here, on purpose: re-dispatching (re-runs an export or an erasure), accepting a
// consent withdrawal and downloading the archive (a person's whole record).
Route::get('subject-requests', [SubjectRequestApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.subject-requests.index');
Route::get('subject-requests/{subjectRequest}', [SubjectRequestApiController::class, 'show'])->defaults('personalData', true)->name('api.v1.subject-requests.show');
Route::post('subject-requests/{subjectRequest}:refuse', [SubjectRequestApiController::class, 'refuse'])->defaults('personalData', true)->name('api.v1.subject-requests.refuse');
Route::get('audit-log', [AuditLogApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.audit-log.index');

// Brand-scoped consent import. `consents:grant-imported` follows a literal
// segment, so no `where()` is needed; it is dry-run-safe (consent rows only,
// events after commit) — a body `dryRun` is also read by the global middleware.
Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('consents/summary', [ConsentImportController::class, 'summary'])->name('api.v1.consents.summary');
    Route::middleware('api-import')->group(function (): void {
        Route::post('imports/consents', [ConsentImportController::class, 'store'])->defaults('dryRunSafe', true)->name('api.v1.imports.consents');
        Route::post('consents:grant-imported', [ConsentImportController::class, 'grantImported'])->defaults('dryRunSafe', true)->name('api.v1.consents.grant-imported');
    });
});
