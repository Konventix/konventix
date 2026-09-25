<?php

declare(strict_types=1);

namespace Konventix\Content\Http\Controllers\Admin;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Models\ContentEntry;
use Konventix\Messaging\Actions\SendAnnouncementTestMail;
use LogicException;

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
            // Case-insensitive: `Ada@Example.test` is the same mailbox.
            'addresses.*' => ['required', 'string', 'email:rfc', 'max:255', 'distinct:ignore_case'],
        ]);

        $this->spendAddressBudget($request, count($validated['addresses']));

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

    /**
     * Thirty addresses an hour per account (`content-test-mail-addresses`,
     * ContentServiceProvider), spent by the number of addresses: a request
     * that would cross the cap is refused whole and spends nothing.
     */
    private function spendAddressBudget(Request $request, int $addresses): void
    {
        $limit = RateLimiter::limiter('content-test-mail-addresses')?->__invoke($request);

        if (! $limit instanceof Limit) {
            throw new LogicException('The content-test-mail-addresses limiter must answer one Limit.');
        }

        if (RateLimiter::attempts($limit->key) + $addresses > $limit->maxAttempts) {
            throw ValidationException::withMessages([
                'addresses' => __('Test mail is limited to :max addresses an hour; try again later.', ['max' => $limit->maxAttempts]),
            ]);
        }

        RateLimiter::increment($limit->key, $limit->decaySeconds, $addresses);
    }
}
