<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\ResendMessage;
use Konventix\Messaging\Data\MailBounceRowData;
use Konventix\Messaging\Data\MessageLogDetailData;
use Konventix\Messaging\Data\MessageLogRowData;
use Konventix\Messaging\Data\MessageResendRowData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Queries\MailBouncesQuery;
use Konventix\Messaging\Queries\MessageContentQuery;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\MessageQuery;
use Konventix\Messaging\Queries\MessageToResendQuery;
use Konventix\Messaging\Queries\SuppressionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use LogicException;

/**
 * Operator console: the delivery log and Resend (ADR-0048 decision 6) —
 * "did they get the mail", and a second chance when they did not. Route
 * middleware already requires the admin host, auth and
 * `platform.access-admin`; per-operation capabilities are checked by the
 * Queries it reads through and the Action it dispatches (ADR-0015).
 *
 * Every read is narrowed to the brands of the console scope by the Query, so
 * a message of another brand is a 404 whatever its id, and the template
 * filter offers only keys that logged inside that scope.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class MessageLogAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope, UserDirectory $users): Response
    {
        // The Query first: the capability check, and the rows it returns are
        // already narrowed to the console scope.
        $log = $dispatcher->query(MessageLogQuery::class);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['queued_at', 'sent_at', 'failed_at', 'status'], default: 'queued_at');

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        $brandId = $this->resolveSelectionFilter($request, 'brand', $selection->brandId());
        $filters = $this->resolveFilters($request, [
            'status' => $this->statusValues(),
            'channel' => $this->channelValues(),
            'template' => null,
            // One wave's rows (#354): `entry:<id>`, a free value like
            // `template`, reached from the announcement's Mail card.
            'correlation' => null,
        ]);

        $brandNames = $scope->brandNames();

        $messages = $log
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->when($filters['status'] !== null, fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['channel'] !== null, fn ($query) => $query->where('channel', $filters['channel']))
            ->when($filters['template'] !== null, fn ($query) => $query->where('template_key', $filters['template']))
            ->when($filters['correlation'] !== null, fn ($query) => $query->where('correlation_key', $filters['correlation']))
            ->when($request->filled('search'), function ($query) use ($request, $users, $scope): void {
                $search = $request->string('search')->trim()->toString();
                $term = '%'.$search.'%';
                // People are found within the reader's reach only (#486).
                $personIds = array_column($users->search($search, $scope->allBrandsAllowed() ? null : $scope->brandIds(), 50), 'id');

                $query->where(fn ($inner) => $inner
                    ->where('recipient_email', 'ilike', $term)
                    ->when($personIds !== [], fn ($people) => $people->orWhereIn('recipient_id', $personIds)));
            })
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        // #788: the recipients' handles, within the reader's reach.
        $handles = $users->namesFor(
            array_values(array_unique(array_filter($messages->getCollection()->pluck('recipient_id')->all()))),
            $scope->allBrandsAllowed() ? null : $scope->brandIds(),
        );

        return Inertia::render('admin/messages/Index', [
            'messages' => $messages->through(fn (MessageRecord $record): array => MessageLogRowData::ofModel(
                $record,
                $brandNames[$record->brand_id] ?? '—',
                $handles[$record->recipient_id ?? '']['username'] ?? null,
            )->toArray()),
            'brands' => $this->brandOptions(),
            'statuses' => $this->statusValues(),
            'channels' => $this->channelValues(),
            'templates' => $this->templateValues($dispatcher),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brandId, ...$filters]),
        ]);
    }

    public function show(string $message, Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users): Response
    {
        /** @var MessageRecord $record */
        $record = $dispatcher->query(MessageQuery::class, $message)->firstOrFail();
        $brandName = $scope->brandNames()[$record->brand_id] ?? '—';

        // Seeing that a message was sent and reading what it said are
        // separate capabilities (SPEC.md "Capabilities") — this only
        // decides what MessageLogDetailData reveals, never whether the
        // page itself renders.
        $canViewContent = $dispatcher->canQuery(MessageContentQuery::class);

        $resends = MessageResendRowData::listOfModels($dispatcher->query(MessageQuery::class)
            ->where('resent_from_id', $record->getKey())
            ->orderByDesc('queued_at')
            ->get());

        // The recipient as a person, within the reader's reach (#486); the
        // link only for a reader who may open the users page. The capability
        // is Identity's until Identity converts (0.31.0).
        $recipient = $record->recipient_id === null
            ? null
            : ($users->namesFor([$record->recipient_id], $scope->allBrandsAllowed() ? null : $scope->brandIds())[$record->recipient_id] ?? null);
        $viewer = $request->user();
        $recipientUrl = $recipient !== null && $viewer !== null && Actor::fromPrincipal($viewer)->can('identity.view-users')
            ? route('admin.users.edit', ['user' => $record->recipient_id], false)
            : null;

        // #562 §8.5: the panel reads under this page's own capability; the
        // diagnostic is server text, not the mail body.
        $bounces = MailBounceRowData::listOfModels($dispatcher->query(MailBouncesQuery::class)
            ->where('messaging_mail_bounces.message_id', $record->getKey())
            ->orderByDesc('messaging_mail_bounces.received_at')
            ->limit(5)
            ->get());

        return Inertia::render('admin/messages/Show', [
            'message' => MessageLogDetailData::ofModel(
                record: $record,
                brandName: $brandName,
                canViewContent: $canViewContent,
                resends: $resends,
                recipientName: $recipient['name'] ?? null,
                recipientUsername: ($recipient['username'] ?? '') !== '' ? $recipient['username'] : null,
                recipientUrl: $recipientUrl,
                bounces: $bounces,
                canOpenSuppressionList: $dispatcher->canQuery(SuppressionsQuery::class),
            )->toArray(),
        ]);
    }

    /**
     * Resend requires its own capability, separate from viewing the log
     * (ADR-0013) — being able to see what was sent does not imply being
     * allowed to send it again. The record is found through the Query that
     * carries that capability, then the Action checks the record's brand.
     */
    public function resend(string $message, ActionDispatcher $dispatcher): RedirectResponse
    {
        /** @var MessageRecord $record */
        $record = $dispatcher->query(MessageToResendQuery::class, $message)->firstOrFail();

        try {
            /** @var MessageRecord $new */
            $new = $dispatcher->dispatch(ResendMessage::class, $record, (string) Auth::id());
        } catch (LogicException $exception) {
            throw ValidationException::withMessages(['resend' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Message queued again.')]);

        return to_route('admin.messages.show', $new->getKey());
    }

    /**
     * @return list<string>
     */
    private function statusValues(): array
    {
        return array_map(fn (MessageStatus $case): string => $case->value, MessageStatus::cases());
    }

    /**
     * @return list<string>
     */
    private function channelValues(): array
    {
        return array_map(fn (Channel $case): string => $case->value, Channel::cases());
    }

    /**
     * The template filter's options: every key that has actually logged a
     * message inside the console scope, not the full template registry — an
     * operator filtering the log wants to narrow what is there, not browse
     * the catalogue.
     *
     * @return list<string>
     */
    private function templateValues(ActionDispatcher $dispatcher): array
    {
        return array_values($dispatcher->query(MessageLogQuery::class)
            ->select('template_key')
            ->distinct()
            ->orderBy('template_key')
            ->pluck('template_key')
            ->all());
    }
}
