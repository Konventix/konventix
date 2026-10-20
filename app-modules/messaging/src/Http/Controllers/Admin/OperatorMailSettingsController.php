<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\SaveOperatorBounceMailbox;
use Konventix\Messaging\Bounces\BounceMailboxProbe;
use Konventix\Messaging\Bounces\OperatorBounceMailboxSettings;
use Konventix\Messaging\Data\BounceMailboxFormData;
use Konventix\Messaging\Data\BounceMailboxTestData;
use Konventix\Messaging\Data\OperatorBounceMailboxData;
use Konventix\Messaging\Queries\OperatorMailSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mail settings › Bounce-Postfach des Betreibers (#562 §8.3, D24: reached
 * from a card on the mail settings index, no navigation entry — the
 * capability is a brand admin's too). Reads through the Query, writes
 * through `SaveOperatorBounceMailbox`; every write and the test check that
 * Action before validating (403, audited by the dispatcher). A person who
 * holds the capability but is no operator user gets 404 for the page.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class OperatorMailSettingsController
{
    public function edit(ActionDispatcher $dispatcher, OperatorBounceMailboxSettings $settings): Response
    {
        $dispatcher->query(OperatorMailSettingsQuery::class);

        if (! $dispatcher->can(SaveOperatorBounceMailbox::class)) {
            throw new NotFoundHttpException;
        }

        return Inertia::render('admin/mail-settings/Operator', [
            'mailbox' => OperatorBounceMailboxData::ofSettings($settings)->toArray(),
            'fromAddress' => (string) config('mail.from.address'),
            'allowUnencrypted' => app()->environment('local'),
        ]);
    }

    public function update(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->assertAllowed(SaveOperatorBounceMailbox::class);
        $data = BounceMailboxFormData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveOperatorBounceMailbox::class, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Bounce mailbox saved.')]);

        return to_route('admin.mail-settings.operator.edit');
    }

    public function destroyPassword(ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->assertAllowed(SaveOperatorBounceMailbox::class);

        $dispatcher->dispatch(SaveOperatorBounceMailbox::class, null, true);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password removed.')]);

        return to_route('admin.mail-settings.operator.edit');
    }

    /**
     * "Verbindung testen": the values in the form over the values in
     * effect, read-only; every failure reads the same (§10.4).
     */
    public function test(Request $request, ActionDispatcher $dispatcher, OperatorBounceMailboxSettings $settings, BounceMailboxProbe $probe): JsonResponse
    {
        $dispatcher->assertAllowed(SaveOperatorBounceMailbox::class);
        $data = BounceMailboxFormData::validateAndCreate($request->all());

        $mailbox = $settings->candidate($data);

        return response()->json($mailbox === null ? BounceMailboxTestData::failed() : $probe->test($mailbox));
    }
}
