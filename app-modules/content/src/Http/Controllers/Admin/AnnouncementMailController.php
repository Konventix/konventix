<?php

declare(strict_types=1);

namespace Konventix\Content\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Models\ContentEntry;
use Konventix\Messaging\Actions\SendAnnouncementTestMail;

/**
 * An announcement's test mail before publishing (#354, spec §3 decision 7).
 *
 * Gated `ManageEntries`, not `PublishEntries`: a test send publishes
 * nothing, and the author is the one who needs to read the mail before an
 * editor releases it. It sends the **saved** entry — title, text and the
 * full-text switch as they are in the database — which is why the editor
 * disables the button while the form has unsaved changes.
 *
 * Content calls Messaging's Action, the allow-listed surface; it never
 * touches a Messaging model.
 */
class AnnouncementMailController
{
    public function test(Request $request, string $entry, SendAnnouncementTestMail $send): RedirectResponse
    {
        Gate::authorize(Permission::ManageEntries->value);

        /** @var ContentEntry $model */
        $model = ContentEntry::withoutBrandScope()->findOrFail($entry);

        if ($model->type !== ContentType::Announcement) {
            throw ValidationException::withMessages([
                'addresses' => __('Only an announcement can be sent as a test mail.'),
            ]);
        }

        /** @var array{addresses: array<array-key, string>} $validated a keyed payload validates too, hence `array_values()` below */
        $validated = $request->validate([
            'addresses' => ['required', 'array', 'min:1', 'max:10'],
            'addresses.*' => ['required', 'string', 'email:rfc', 'max:255', 'distinct'],
        ]);

        $queued = $send->handle(
            $model->brand_id,
            (string) $model->getKey(),
            $model->slug,
            $model->title,
            $model->mailBody(),
            array_values($validated['addresses']),
        );

        // Messaging counts only what it accepted: an address on the
        // suppression list or one that can never receive mail is logged and
        // left out, so zero means every address was refused.
        Inertia::flash('toast', $queued === 0
            ? ['type' => 'warning', 'message' => __('No test mail could be sent; the addresses are refused — see the message log.')]
            : ['type' => 'success', 'message' => trans_choice('{1} Test mail queued for :count address.|[2,*] Test mail queued for :count addresses.', $queued)]);

        return back();
    }
}
