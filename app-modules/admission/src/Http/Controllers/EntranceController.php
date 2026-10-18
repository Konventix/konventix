<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Konventix\Admission\Actions\RevokeEntranceDevice;
use Konventix\Admission\Actions\SynchronizeCancellationBatch;
use Konventix\Admission\Actions\SynchronizeScanBatch;
use Konventix\Admission\Data\EntranceDeviceContextData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Http\Controllers\Concerns\ActsAsEntranceDevice;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EntranceSigningKey;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\EventCrew;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The entrance API a scanner talks to (ADR-0033).
 *
 * No response here carries attendee data. The delta carries opaque admission
 * IDs, the key set carries public keys, the calendar carries dates, and the
 * delta also carries the event's crew display names (same event and brand,
 * see the ADR-0033 amendment) so the door can offer a name tag. Nothing says
 * anything about an attendee, which is what lets a scanner sit unattended on
 * a folding table at a venue.
 *
 * The device supplies the brand; the request host does not. Everything scopes
 * explicitly to `$device->brand_id` through `withoutBrandScope()`, ADR-0010's
 * named escape hatch.
 */
final class EntranceController
{
    use ActsAsEntranceDevice;

    /**
     * Public keys a device must accept signatures from: currently signing,
     * plus retired-but-unexpired ones whose tokens are still in circulation.
     * Cached at the edge — key rotation is measured in weeks, not seconds.
     */
    public function signingKeys(Request $request): JsonResponse
    {
        $device = $this->device($request);

        $keys = EntranceSigningKey::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->publishable()
            ->get()
            ->map(fn (EntranceSigningKey $key): array => [
                'kid' => $key->kid,
                'alg' => 'Ed25519',
                'public_key' => $key->public_key,
                'expires_at' => $key->expires_at->toIso8601String(),
            ])
            ->all();

        return response()
            ->json(['keys' => $keys])
            ->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * The device revokes its own token (the door app's "Reset device"). The
     * middleware has already refused a revoked or unknown token with 401, so
     * the device in hand is the caller's own and nothing else is reachable.
     */
    public function revokeSelf(Request $request, ActionDispatcher $dispatcher): Response
    {
        // R8 + R6: the same Action the console revokes with, dispatched as the device.
        $this->asDevice($dispatcher)->dispatch(RevokeEntranceDevice::class, $this->device($request));

        return response()->noContent();
    }

    /**
     * The revoked / already-checked-in delta since a cursor.
     *
     * `next` is what the device stores and sends back; when it equals the
     * `since` it sent, nothing changed. The cursor is a sequence rather than a
     * timestamp precisely so a scanner with a wrong clock cannot skip rows.
     *
     * `poll_seconds` and `stale_after_seconds` travel with the payload so the
     * cadence is server-controlled: a big event can tighten the window without
     * re-deploying every device.
     *
     * A `token_superseded` entry's `payload.hash` is what makes §5's
     * enforcement work offline at all: a device remembers the newest hash
     * per admission id and refuses a scan whose token hashes to something
     * else. A device that has never seen an admission for this event has
     * no hash on file and therefore accepts — failing open offline is
     * deliberate. A freshly provisioned scanner, or one an operator just
     * reset, must not turn away an entire queue because its local cache is
     * empty; the delta feed only ever tells it about tokens rotated after
     * the device started asking. Online verification has no such gap — it
     * always reads `admissions.token_nonce_hash` straight from the
     * database (`VerifyAdmissionToken::isSuperseded()`) and is exact, so
     * this asymmetry is bounded to the door, never the server's own
     * decision.
     *
     * An `entry_conditions` entry's payload is the fourth kind (ADR-0066
     * §6.4): `['conditions' => [{key, label, document_hint}]]`, written once
     * when the admission was issued, so a device knows before the queue
     * arrives what this holder will be asked to show. It is still PII-free —
     * a condition's label beside an opaque admission ULID says what was
     * bought and never who bought it (spec §11) — and it is a separate kind
     * rather than a field on the revocation stream precisely so neither can
     * overwrite the other.
     *
     * `event`, `checkpoint` and `device` tell a freshly paired tablet where it is (§5.2).
     *
     * `door_checks` carries the event-wide checks asked of everyone (D-ENT-05),
     * and `crew` the current name-tag roster — the only place a device holds
     * personal data (ADR-0033 amendment). Both are filtered to the device's
     * own event and brand.
     */
    public function delta(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $checkpoint = $this->checkpointFor($device);

        $validated = $request->validate([
            'since' => ['nullable', 'integer', 'min:0'],
        ]);

        $since = (int) ($validated['since'] ?? 0);

        $entries = EntranceDeltaEntry::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('event_id', $checkpoint->event_id)
            ->where('sequence', '>', $since)
            ->orderBy('sequence')
            ->limit(5000)
            ->get();

        $profile = EntranceEventProfile::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('event_id', $checkpoint->event_id)
            ->first();

        $summary = EventSummary::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->where('event_id', $checkpoint->event_id)
            ->first();

        return response()->json([
            ...EntranceDeviceContextData::ofDevice($device, $checkpoint, $summary)->toArray(),
            'since' => $since,
            'next' => $entries->max('sequence') ?? $since,
            'entries' => $entries->map(fn (EntranceDeltaEntry $entry): array => [
                'admission_id' => $entry->admission_id,
                'kind' => $entry->kind,
                'payload' => $entry->payload,
            ])->all(),
            // Everything below is what the device needs to decide offline.
            'reentry_policy' => $profile === null
                ? ReentryPolicy::Unlimited->value
                : $profile->reentry_policy->value,
            'days' => $profile === null ? [] : ($profile->days ?? []),
            'poll_seconds' => $profile === null
                ? EntranceEventProfile::DEFAULT_POLL_SECONDS
                : $profile->pollSeconds(),
            'stale_after_seconds' => $profile === null
                ? EntranceEventProfile::DEFAULT_STALE_AFTER_SECONDS
                : $profile->staleAfterSeconds(),
            // Slice 3: what the door asks of everybody (D-ENT-05) and who may put a
            // name tag on (D-ENT-10). The crew list is the one place a device holds
            // personal data — see the ADR-0033 amendment of 2026-09-30.
            'door_checks' => array_map(
                static fn (EventDoorCheckData $check): array => $check->toArray(),
                EventDoorCheckData::ofProfile($profile),
            ),
            'crew' => EventCrew::for($device->brand_id, $checkpoint->event_id),
        ]);
    }

    /**
     * A buffered batch of scans. Idempotent per `client_scan_id`, because a
     * device that reconnects mid-upload and resends is behaving correctly.
     */
    public function scans(Request $request, SynchronizeScanBatch $synchronize): JsonResponse
    {
        $device = $this->device($request);
        $checkpoint = $this->checkpointFor($device);

        $validated = $request->validate([
            'scans' => ['required', 'array', 'max:500'],
            'scans.*.token' => ['required', 'string', 'max:2048'],
            'scans.*.client_scan_id' => ['required', 'string', 'max:64'],
            'scans.*.scanned_at' => ['nullable', 'date'],
            'scans.*.direction' => ['nullable', Rule::in(['in', 'out'])],
            // ADR-0066 §6.4: what the door decided about this holder's
            // entry conditions, keyed by the condition's own key. Bounded
            // outcomes — the door confirms or refuses, and nothing else is
            // accepted; a sentence about a person would end up in a metric
            // label or an export (spec §11).
            'scans.*.conditions_checked' => ['nullable', 'array', 'max:20'],
            'scans.*.conditions_checked.*.key' => ['required', 'string', 'max:64'],
            'scans.*.conditions_checked.*.outcome' => ['required', Rule::in(['confirmed', 'refused'])],
            // Event-wide checks (D-ENT-05) are answered under their own key with
            // `source: event`; an ADR-0066 answer sends no source.
            'scans.*.conditions_checked.*.source' => ['nullable', Rule::in(['type', 'event'])],
            // The name tag (D-ENT-02): a crew user id from the delta's crew list, or
            // free text. The server keeps the id only for crew of this event.
            'scans.*.operator_user_id' => ['nullable', 'ulid'],
            'scans.*.operator_label' => ['nullable', 'string', 'max:'.OperatorAttribution::LABEL_MAX],
        ]);

        /** @var list<array{token: string, client_scan_id: string, scanned_at?: string|null, direction?: string|null, operator_user_id?: string|null, operator_label?: string|null, conditions_checked?: list<array{key: string, outcome: string, source?: 'type'|'event'}>|null}> $scans */
        $scans = $validated['scans'];

        return response()->json($synchronize->handle($device, $checkpoint, $scans));
    }

    /**
     * A buffered batch of undo requests (D-ENT-06). Idempotent per
     * `client_cancel_id`; answers every item, in order, `cancelled` or
     * `refused` with a reason, so the device can surface a refusal.
     */
    public function cancellations(Request $request, SynchronizeCancellationBatch $synchronize): JsonResponse
    {
        $device = $this->device($request);

        $validated = $request->validate([
            'cancellations' => ['required', 'array', 'max:500'],
            'cancellations.*.client_cancel_id' => ['required', 'string', 'max:64'],
            'cancellations.*.client_scan_id' => ['required', 'string', 'max:64'],
            'cancellations.*.requested_at' => ['required', 'date'],
            // The name tag of whoever tapped Undo: a crew member or free text (D-ENT-02).
            'cancellations.*.operator_user_id' => ['nullable', 'ulid'],
            'cancellations.*.operator_label' => ['nullable', 'string', 'max:'.OperatorAttribution::LABEL_MAX],
        ]);

        /** @var list<array{client_cancel_id: string, client_scan_id: string, requested_at: string, operator_user_id?: ?string, operator_label?: ?string}> $items */
        $items = $validated['cancellations'];

        return response()->json($synchronize->handle($device, $items));
    }

    private function checkpointFor(EntranceDevice $device): Checkpoint
    {
        /** @var Checkpoint $checkpoint */
        $checkpoint = Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($device->checkpoint_id)
            ->firstOrFail();

        return $checkpoint;
    }
}
