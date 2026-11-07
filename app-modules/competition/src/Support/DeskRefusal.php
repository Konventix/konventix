<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Illuminate\Validation\ValidationException;
use Konventix\Competition\Exceptions\CompetitionEntryException;

/**
 * A refused roster move as the sentence the desk reads, on the field
 * `entrant`: the console's roster page and the token API's "add an entry"
 * (#687) answer with the same words, so an organizer and a script are told
 * the same thing. The organizer is told who plays elsewhere and who must link
 * an account (D-CMP-48, design §5.6); a participant never is.
 */
final class DeskRefusal
{
    /**
     * @param  bool  $deskWording  answer with the plain sentence of `deskMessage()` (#680)
     */
    public static function of(CompetitionEntryException $e, bool $deskWording = false): ValidationException
    {
        $provider = $e->missingLinkedProvider();
        $playingElsewhere = $e->playerAlreadyPlayingElsewhere();

        if ($playingElsewhere !== null) {
            // D-CMP-48: the desk is told who, so it can move or remove
            // them first; a participant is never told which team.
            return ValidationException::withMessages(['entrant' => __(':name already plays for another team in this competition. Move or remove them there first.', [
                'name' => app(ParticipantNames::class)->for([$playingElsewhere])[$playingElsewhere] ?? '—',
            ])]);
        }

        return ValidationException::withMessages(['entrant' => $provider === null
            ? ($deskWording ? $e->deskMessage() : $e->getMessage())
            : __(':names must link a :provider account first: a competition this team is entered in requires one.', [
                'names' => implode(', ', app(ParticipantNames::class)->for($e->usersMissingTheLink())),
                'provider' => $provider->label(),
            ]),
        ]);
    }
}
