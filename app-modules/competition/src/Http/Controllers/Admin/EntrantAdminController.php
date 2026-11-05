<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\AddEntrant;
use Konventix\Competition\Actions\AddTeamMember;
use Konventix\Competition\Actions\DeclineIncompleteEntrant;
use Konventix\Competition\Actions\DisqualifyEntrant;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\MoveTeamMember;
use Konventix\Competition\Actions\RegenerateInviteCode;
use Konventix\Competition\Actions\RemoveTeamMember;
use Konventix\Competition\Actions\RenameTeam;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Console\EntrantsPageReader;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Support\ParticipantNames;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the field of one competition (design §5.2, §5.4, §5.5).
 *
 * This is where §5.4's prompt lives: every incomplete roster with the two
 * choices — fill up or decline — and beside it the organizer powers §5.2
 * lists (rename, remove, move, add, regenerate) plus §5.5's withdraw and
 * disqualify, all `ManageEntrants`.
 *
 * ADR-0015 step 4 (R26, R27): the competition, the entrants and the teams
 * are read through the view Queries, the page through
 * `EntrantsPageReader`; every write is dispatched and carries its
 * capability and the console row rule. Console copy is English.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
class EntrantAdminController
{
    use ScopesToOperator;

    public function index(Request $request, string $competition, ActionDispatcher $dispatcher, EntrantsPageReader $reader): Response
    {
        $model = $this->competitionRow($dispatcher, $competition);
        $canManage = $this->mayManageEntrants($request);

        return Inertia::render('admin/competitions/Entrants', [
            ...$reader->props($model),
            'canManage' => $canManage,
            // The roster editor's person search (§5.2), asked for by a
            // partial reload with `search` and never sent otherwise. Behind
            // the capability of the add it feeds.
            'people' => Inertia::optional(fn (): array => $canManage
                ? $reader->people($model, trim($request->string('search')->toString()))
                : []),
        ]);
    }

    /**
     * "Add an entry" (#680): the person found by the roster editor's search,
     * entered solo or as the captain of a new team. A taken team name is a
     * field error on `name`; every other refusal reads as the desk's
     * sentence on `entrant`, and nothing is written.
     */
    public function store(Request $request, string $competition, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->competitionRow($dispatcher, $competition);

        $validated = $request->validate([
            'userId' => ['required', 'ulid'],
            'name' => ['nullable', 'string', 'max:80'],
        ]);

        $this->run(
            fn () => $dispatcher->dispatch(AddEntrant::class, $model, $validated['userId'], $validated['name'] ?? null),
            deskWording: true,
        );

        return $this->done(__('Entry added; the person has been told.'));
    }

    public function fill(Request $request, string $entrant, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->entrantRow($dispatcher, $entrant);

        $validated = $request->validate([
            'userIds' => ['required', 'array', 'min:1'],
            'userIds.*' => ['required', 'ulid'],
        ]);

        $this->run(fn () => $dispatcher->dispatch(FillIncompleteEntrant::class, $model, array_values($validated['userIds'])));

        return $this->done(__('Roster filled.'));
    }

    public function decline(string $entrant, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->entrantRow($dispatcher, $entrant);

        $this->run(fn () => $dispatcher->dispatch(DeclineIncompleteEntrant::class, $model));

        return $this->done(__('Entry declined; the slot is free.'));
    }

    public function withdraw(string $entrant, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->entrantRow($dispatcher, $entrant);

        $this->run(fn () => $dispatcher->dispatch(WithdrawEntrant::class, $model, WithdrawalReason::OrganizerWithdrew));

        return $this->done(__('Entry withdrawn.'));
    }

    public function disqualify(string $entrant, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->entrantRow($dispatcher, $entrant);

        $this->run(fn () => $dispatcher->dispatch(DisqualifyEntrant::class, $model));

        return $this->done(__('Entry disqualified; its pending matches are forfeited.'));
    }

    public function renameTeam(Request $request, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->teamRow($dispatcher, $team);
        $validated = $request->validate(['name' => ['required', 'string', 'max:80']]);

        $dispatcher->dispatch(RenameTeam::class, $model, $validated['name']);

        return $this->done(__('Team renamed.'));
    }

    public function regenerateCode(string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(RegenerateInviteCode::class, $this->teamRow($dispatcher, $team));

        return $this->done(__('New invite code issued.'));
    }

    public function addMember(Request $request, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->teamRow($dispatcher, $team);
        $validated = $request->validate(['userId' => ['required', 'ulid']]);

        $this->run(fn () => $dispatcher->dispatch(AddTeamMember::class, $model, $validated['userId']));

        return $this->done(__('Player added.'));
    }

    public function removeMember(Request $request, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->teamRow($dispatcher, $team);
        $validated = $request->validate(['userId' => ['required', 'ulid']]);

        $this->run(fn () => $dispatcher->dispatch(RemoveTeamMember::class, $model, $validated['userId']));

        return $this->done(__('Player removed.'));
    }

    public function moveMember(Request $request, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $from = $this->teamRow($dispatcher, $team);
        $validated = $request->validate([
            'userId' => ['required', 'ulid'],
            'toTeamId' => ['required', 'ulid'],
        ]);
        $to = $this->teamRow($dispatcher, $validated['toTeamId']);

        $this->run(fn () => $dispatcher->dispatch(MoveTeamMember::class, $from, $to, $validated['userId']));

        return $this->done(__('Player moved.'));
    }

    /** R3: the page's writes take entrants and teams, so the flag is the capability they declare. */
    private function mayManageEntrants(Request $request): bool
    {
        return Actor::fromPrincipal($request->user() ?? abort(401))->can(FillIncompleteEntrant::capability());
    }

    /**
     * A refused roster move is a field error, not a 500: the organizer
     * picked a person without a ticket in their name or who already plays
     * for another team of the competition, or a team that is already
     * full. The linked-account rule (design §5.6) names the people, not
     * their ULIDs.
     *
     * @param  callable(): mixed  $work
     * @param  bool  $deskWording  answer with the plain sentence of `deskMessage()` (#680)
     */
    private function run(callable $work, bool $deskWording = false): void
    {
        try {
            $work();
        } catch (CompetitionEntryException $e) {
            $provider = $e->missingLinkedProvider();
            $playingElsewhere = $e->playerAlreadyPlayingElsewhere();

            if ($playingElsewhere !== null) {
                // D-CMP-48: the desk is told who, so it can move or remove
                // them first; a participant is never told which team.
                throw ValidationException::withMessages(['entrant' => __(':name already plays for another team in this competition. Move or remove them there first.', [
                    'name' => app(ParticipantNames::class)->for([$playingElsewhere])[$playingElsewhere] ?? '—',
                ])]);
            }

            throw ValidationException::withMessages(['entrant' => $provider === null
                ? ($deskWording ? $e->deskMessage() : $e->getMessage())
                : __(':names must link a :provider account first: a competition this team is entered in requires one.', [
                    'names' => implode(', ', app(ParticipantNames::class)->for($e->usersMissingTheLink())),
                    'provider' => $provider->label(),
                ]),
            ]);
        }
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
