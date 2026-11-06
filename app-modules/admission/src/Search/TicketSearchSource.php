<?php

declare(strict_types=1);

namespace Konventix\Admission\Search;

use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Queries\AttendeeSearchQuery;
use Konventix\Admission\Support\TicketReference;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Tickets in the console search (#677, D-SRC-06): the attendee list's match
 * (holder and buyer name, username and e-mail, the ticket and registration id,
 * the ticket type, the reference as typed) across the person's events, behind
 * the list's capability `admission.check-in-attendees`. The list itself stays
 * per event; this reads `AttendeeSearchQuery`. A hit shows what the list shows
 * of a ticket: the holder (else the buyer), the reference, the type, the
 * event, the e-mail and the state, and opens the ticket page. Every row names
 * a person, so every row is `personal` and a search that returns one is
 * audited (D-SRC-07). With an event picked only its tickets are found.
 */
final class TicketSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'admission';
    }

    public function type(): string
    {
        return 'ticket';
    }

    public function query(): string
    {
        return AttendeeSearchQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $rows = app(ActionDispatcher::class)->as($actor)
            ->query(AttendeeSearchQuery::class, $request->brandIds, $request->term, $request->eventId)
            ->orderByRaw('coalesce(holder.display_name, buyer.display_name) asc nulls last')
            ->orderBy('admissions.id')
            ->limit($request->limit)
            ->get();

        $typed = strtoupper(TicketReference::searchFragment($request->term));
        $label = __('Tickets');
        $results = [];

        /** @var Admission $admission */
        foreach ($rows as $admission) {
            $reference = TicketReference::of($admission->id);
            $holder = $this->text($admission->getAttribute('holder_name'));
            $buyer = $this->text($admission->getAttribute('buyer_name'));

            $results[] = new SearchResult(
                id: $admission->id,
                type: $this->type(),
                typeLabel: $label,
                title: $holder ?? $buyer ?? $reference,
                url: route('admin.tickets.show', $admission->id, absolute: false),
                subtitle: implode(' · ', array_filter([
                    $reference,
                    $this->text($admission->getAttribute('type_name')) ?? $admission->role,
                    $this->text($admission->getAttribute('event_name')),
                ])),
                badge: $this->stateLabel($admission->state),
                badgeState: match ($admission->state) {
                    AdmissionState::Issued, AdmissionState::Assigned => SearchResult::STATE_OK,
                    AdmissionState::Expired => SearchResult::STATE_WARNING,
                    AdmissionState::Revoked => SearchResult::STATE_DANGER,
                },
                // The list's e-mail column: the holder's, else the buyer's.
                snippet: $this->text($admission->getAttribute('holder_email')) ?? $this->text($admission->getAttribute('buyer_email')),
                personal: true,
                exact: $admission->id === strtolower($request->term)
                    || (strlen($typed) === 8 && $typed === strtoupper(substr($admission->id, -8))),
            );
        }

        return $results;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function stateLabel(AdmissionState $state): string
    {
        return match ($state) {
            AdmissionState::Issued => __('Issued'),
            AdmissionState::Assigned => __('Assigned'),
            AdmissionState::Revoked => __('Revoked'),
            AdmissionState::Expired => __('Expired'),
        };
    }
}
