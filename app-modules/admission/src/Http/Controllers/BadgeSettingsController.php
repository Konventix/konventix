<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Konventix\Admission\Actions\DownloadA6Badge;
use Konventix\Admission\Actions\SaveBadgeSettings;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Labels\BadgeFieldSelection;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Labels\BadgeLabelRenderer;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Queries\OwnAdmissionQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The holder's label settings and their preview (#655, D-BDG-03). Both are the
 * holder's alone: the buyer who only manages the ticket gets the 404 a
 * stranger gets. The preview is drawn by the same renderer the station's
 * label comes from, so it IS the print; switches in the query string preview
 * a choice before it is saved.
 */
final class BadgeSettingsController
{
    public function preview(Request $request, string $admission, ActionDispatcher $dispatcher, BadgeFieldsResolver $resolver, BadgeLabelRenderer $renderer): Response
    {
        $own = $this->ownHeld($request, $admission, $dispatcher);

        $selection = $request->hasAny(BadgeFieldSelection::KEYS)
            ? $this->selectionFrom($request->query(), $resolver->isCrew($own))
            : null;

        return response($renderer->png($resolver->resolve($own, $selection), 0), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function update(Request $request, string $admission, ActionDispatcher $dispatcher, BadgeFieldsResolver $resolver): RedirectResponse
    {
        $own = $this->ownHeld($request, $admission, $dispatcher);

        $request->validate(array_fill_keys(BadgeFieldSelection::KEYS, ['required', 'boolean']) + ['qr' => ['sometimes', 'boolean']]);

        $dispatcher->dispatch(SaveBadgeSettings::class, $own, $this->selectionFrom($request->all(), $resolver->isCrew($own)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge label saved.')]);

        return back();
    }

    private function ownHeld(Request $request, string $admission, ActionDispatcher $dispatcher): Admission
    {
        $own = $dispatcher->query(OwnAdmissionQuery::class)->whereKey($admission)->firstOrFail();

        abort_unless($own->holder_user_id !== null && $own->holder_user_id === (string) $request->user()?->getAuthIdentifier(), 404);
        // A ticket the rules give no label has no label settings or preview (#759).
        abort_unless(app(BadgePolicy::class)->labelFor($own), 404);

        return $own;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function selectionFrom(array $input, bool $crew): BadgeFieldSelection
    {
        $fields = [];

        foreach ([...BadgeFieldSelection::KEYS, 'qr'] as $key) {
            // The QR is a field of its own only where the organiser made it
            // one (#759): the form sends it then, and an old form never does.
            if ($key === 'qr' && ! array_key_exists('qr', $input)) {
                continue;
            }

            $fields[$key] = filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        $selection = BadgeFieldSelection::fromArray($fields);

        return $crew ? $selection->withTicketTypeForced() : $selection;
    }

    /**
     * The A6 badge for the holder or the buyer (#759, D-BDG-15): a 404 where
     * the ticket's rules do not give the route `download`.
     */
    public function download(Request $request, string $admission, ActionDispatcher $dispatcher): Response
    {
        $own = $dispatcher->query(OwnAdmissionQuery::class)->whereKey($admission)->firstOrFail();

        try {
            $bytes = $dispatcher->dispatch(DownloadA6Badge::class, $own, (string) $request->user()?->getAuthIdentifier());
        } catch (InvalidA6Pdf) {
            abort(404);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="badge.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
