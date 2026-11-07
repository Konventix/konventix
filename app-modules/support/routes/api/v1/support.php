<?php

declare(strict_types=1);

/*
 * Support's token API (ADR-0073, #683): the console inbox and detail page
 * (`routes/admin/support.php`) over the same Queries and Actions. Loaded under
 * `/v1` with the `api-v1` group; `{brand}` is the brand the reports were filed
 * on, inside the token's scope. Support is not gateable (ADR-0063), so there
 * is no module gate. A request of another brand is a 404; reports filed on the
 * operator console itself are not part of the API.
 *
 * Reading a report returns what the public wrote, so list and show are
 * `personalData` (audited per call), and the reporter's words sit in labelled
 * fields a client can recognise as untrusted. Every write opts into `dryRun`:
 * the Actions announce through `AfterCommit`, which a dry run never reaches, so
 * no reporter is mailed.
 */

use Illuminate\Support\Facades\Route;
use Konventix\Support\Http\Controllers\Api\SupportRequestApiController;

Route::prefix('brands/{brand}')->group(function (): void {
    Route::get('support-requests', [SupportRequestApiController::class, 'index'])->defaults('personalData', true)->name('api.v1.support-requests.index');
    Route::get('support-requests/{supportRequest}', [SupportRequestApiController::class, 'show'])->defaults('personalData', true)->where('supportRequest', '[^/:]+')->name('api.v1.support-requests.show');
    Route::post('support-requests/{supportRequest}:transition', [SupportRequestApiController::class, 'transition'])->defaults('dryRunSafe', true)->where('supportRequest', '[^/:]+')->name('api.v1.support-requests.transition');
    Route::get('support-requests/{supportRequest}/assignee-options', [SupportRequestApiController::class, 'assigneeOptions'])->defaults('personalData', true)->name('api.v1.support-requests.assignee-options');
    Route::put('support-requests/{supportRequest}/assignee', [SupportRequestApiController::class, 'assign'])->defaults('dryRunSafe', true)->name('api.v1.support-requests.assignee');
    Route::put('support-requests/{supportRequest}/known-issue', [SupportRequestApiController::class, 'knownIssue'])->defaults('dryRunSafe', true)->name('api.v1.support-requests.known-issue');
    Route::put('support-requests/{supportRequest}/external-reference', [SupportRequestApiController::class, 'externalReference'])->defaults('dryRunSafe', true)->name('api.v1.support-requests.external-reference');
    Route::post('support-requests/{supportRequest}/notes', [SupportRequestApiController::class, 'note'])->defaults('dryRunSafe', true)->name('api.v1.support-requests.notes.store');
    Route::post('support-requests/{supportRequest}/replies', [SupportRequestApiController::class, 'reply'])->defaults('dryRunSafe', true)->name('api.v1.support-requests.replies.store');
});
