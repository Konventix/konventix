<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Konventix\Admission\Actions\AcknowledgeLabelJob;
use Konventix\Admission\Actions\FailLabelJob;
use Konventix\Admission\Actions\FetchLabelJobs;
use Konventix\Admission\Actions\RecordLabelStationStatus;
use Konventix\Admission\Documents\A6BadgeSource;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\PrinterState;
use Konventix\Admission\Http\Middleware\EnsureLabelStation;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Labels\BadgeLabelRenderer;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Admission\Labels\LabelStationPayload;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Queries\LabelStationJobsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The label station API (#655, D-BDG-02): a Raspberry Pi pulls its print jobs
 * and acknowledges them. Stateless and station-authenticated like the
 * entrance API (ADR-0033), but a different device class: the response
 * carries personal data, and only what the holder enabled. Everything runs as
 * the system actor `admission:label-station` through `LabelStationJobsQuery`
 * and the Actions, scoped by the station row.
 *
 * The contract is the one the Pi client was written against: ping, jobs
 * (long-poll accepted, answered at once), label.png (404 for another
 * station's job, 410 for an expired one), ack (idempotent) and fail; since
 * 0.38.1 also `api_version` on the station object and the status report.
 */
final class LabelStationController
{
    public function ping(Request $request, LabelStationPayload $payload): JsonResponse
    {
        return response()->json(['station' => $payload->of($this->station($request))]);
    }

    public function jobs(Request $request, ActionDispatcher $dispatcher, BadgeFieldsResolver $resolver, LabelStationPayload $payload): JsonResponse
    {
        $request->validate(['wait' => ['nullable', 'integer', 'min:0', 'max:25']]);

        $station = $this->station($request);
        $jobs = $this->asStation($dispatcher)->dispatch(FetchLabelJobs::class, $station);

        $items = [];

        foreach ($jobs as $job) {
            // An A6 job carries the document, no label and no fields: the PDF
            // is the same for everybody and has no personal data (#759, D-BDG-14).
            $items[] = $job->medium === BadgeMedium::A6
                ? [
                    'id' => $job->id,
                    'kind' => $job->kind->value,
                    'medium' => 'a6',
                    'created_at' => $job->created_at?->toIso8601String(),
                    'document_url' => '/api/label-station/jobs/'.$job->id.'/document',
                    'fields' => (object) [],
                ]
                : [
                    'id' => $job->id,
                    'kind' => $job->kind->value,
                    'medium' => 'label',
                    'created_at' => $job->created_at?->toIso8601String(),
                    'label_url' => '/api/label-station/jobs/'.$job->id.'/label.png',
                    'fields' => (object) $resolver->forJob($job)->toArray(),
                ];
        }

        return response()->json(['station' => $payload->of($station), 'jobs' => $items]);
    }

    public function label(Request $request, string $job, ActionDispatcher $dispatcher, BadgeFieldsResolver $resolver, BadgeLabelRenderer $renderer): Response
    {
        $station = $this->station($request);
        $model = $this->job($dispatcher, $station, $job);

        abort_if($model->medium === BadgeMedium::A6, 404, 'This job has no label, fetch its document.');
        abort_if($model->isExpiredAt(now()), 410, 'This label job has expired.');

        $validated = $request->validate(['rotate' => ['nullable', 'integer', 'in:0,90']]);
        $rotate = isset($validated['rotate']) ? (int) $validated['rotate'] : $station->rotate;

        return response($renderer->png($resolver->forJob($model), $rotate), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * The A6 badge of an A6 job as a PDF, one copy, both sides (#759, D-BDG-28),
     * marked TESTSYSTEM off production. 404 for a job of another station or a
     * label job, 410 for an expired one.
     */
    public function document(Request $request, string $job, ActionDispatcher $dispatcher, A6BadgeSource $source): Response
    {
        $model = $this->job($dispatcher, $this->station($request), $job);

        abort_unless($model->medium === BadgeMedium::A6 && $model->admission_id !== null, 404);
        abort_if($model->isExpiredAt(now()), 410, 'This job has expired.');

        $bytes = $source->copyForJob($model);

        abort_if($bytes === null, 404, 'No A6 badge PDF is uploaded.');

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function ack(Request $request, string $job, ActionDispatcher $dispatcher): Response
    {
        $model = $this->job($dispatcher, $this->station($request), $job);

        $this->asStation($dispatcher)->dispatch(AcknowledgeLabelJob::class, $model);

        return response()->noContent();
    }

    public function fail(Request $request, string $job, ActionDispatcher $dispatcher): Response
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $model = $this->job($dispatcher, $this->station($request), $job);

        $this->asStation($dispatcher)->dispatch(FailLabelJob::class, $model, $validated['reason']);

        return response()->noContent();
    }

    /**
     * The client's own report on itself and its printer (label-station#3).
     * Free text is limited to `detail` (200 characters); the client sends
     * nothing about visitors and the server stores nothing else.
     */
    public function status(Request $request, ActionDispatcher $dispatcher): Response
    {
        $validated = $request->validate([
            'client_version' => ['required', 'string', 'max:40'],
            'printer_state' => ['required', 'string', Rule::enum(PrinterState::class)],
            'labels_remaining' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'detail' => ['nullable', 'string', 'max:200'],
            // What the client can print (#759, D-BDG-28); a client that says
            // nothing, every one up to 1.2.0, prints labels only.
            'prints' => ['nullable', 'array', 'max:2'],
            'prints.*' => ['string', Rule::enum(BadgeMedium::class)],
        ]);

        $this->asStation($dispatcher)->dispatch(
            RecordLabelStationStatus::class,
            $this->station($request),
            $validated['client_version'],
            PrinterState::from($validated['printer_state']),
            isset($validated['labels_remaining']) ? (int) $validated['labels_remaining'] : null,
            $validated['detail'] ?? null,
            isset($validated['prints']) ? array_values(array_unique($validated['prints'])) : null,
        );

        return response()->noContent();
    }

    private function station(Request $request): LabelStation
    {
        /** @var LabelStation $station */
        $station = $request->attributes->get(EnsureLabelStation::ATTRIBUTE);

        return $station;
    }

    private function asStation(ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $dispatcher->as(Actor::system(LabelStationActor::NAME));
    }

    private function job(ActionDispatcher $dispatcher, LabelStation $station, string $id): LabelJob
    {
        return $this->asStation($dispatcher)->query(LabelStationJobsQuery::class, $station)->whereKey($id)->firstOrFail();
    }
}
