<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Carbon\CarbonImmutable;
use Konventix\Messaging\Actions\RecordBounce;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

/**
 * The one bounce pipeline (#562 §7.2 step 3, amendment 3): parse → classify
 * → attribute → re-classify for the delivery's own address → `RecordBounce`.
 * The IMAP collector and `messaging:ingest-bounce` both feed it raw sources;
 * neither knows how a bounce is judged.
 *
 * `RecordBounce` is dispatched as the system actor `messaging:bounces`
 * through the dispatcher (R3: a service never resolves an Action itself).
 * Whatever recording or suppressing throws surfaces as `BounceEffectFailed`
 * (with the bounce's own date), so the caller leaves the mail where it is
 * and the next run re-reads it (D15/D16 keep that harmless).
 */
final class BounceProcessor
{
    public function __construct(
        private readonly MimeMessageParser $parser,
        private readonly BounceClassifier $classifier,
        private readonly BounceAttribution $attribution,
    ) {}

    public function process(string $raw, string $mailbox, ?CarbonImmutable $internalDate = null): ProcessedBounce
    {
        try {
            $mail = $this->parser->parse($raw);
        } catch (MalformedMail) {
            return new ProcessedBounce(BounceOutcome::Malformed);
        }

        $classification = $this->classifier->classify($mail);

        if (! $classification->isBounce()) {
            return self::notABounce($classification);
        }

        $record = $this->attribution->find($classification->referenceCandidates);

        if ($record === null) {
            return new ProcessedBounce(BounceOutcome::Unattributed);
        }

        // The recipient block of the address this delivery went to (§7.3).
        $classification = $this->classifier->classify($mail, $record->recipient_email);

        if (! $classification->isBounce()) {
            return self::notABounce($classification);
        }

        try {
            /** @var RecordedBounce $recorded */
            $recorded = app(ActionDispatcher::class)
                ->as(Actor::system('messaging:bounces'))
                ->dispatch(
                    RecordBounce::class,
                    $record,
                    $classification,
                    self::bounceKey($classification->bounceMessageId, $raw),
                    $mailbox,
                    $classification->receivedAt ?? $internalDate ?? CarbonImmutable::now(),
                );
        } catch (Throwable $failure) {
            throw new BounceEffectFailed($failure, $classification->receivedAt);
        }

        return new ProcessedBounce($recorded->inserted ? BounceOutcome::Recorded : BounceOutcome::Duplicate, $classification->kind);
    }

    /** D15: sha256 of the bounce's own Message-ID, lower-cased and trimmed, else of the raw source. */
    public static function bounceKey(?string $bounceMessageId, string $raw): string
    {
        $id = mb_strtolower(trim((string) $bounceMessageId));

        return hash('sha256', $id !== '' ? $id : $raw);
    }

    private static function notABounce(Classification $classification): ProcessedBounce
    {
        return $classification->kind === BounceKind::Ignored
            ? new ProcessedBounce(BounceOutcome::Ignored, BounceKind::Ignored)
            : new ProcessedBounce(BounceOutcome::Unrecognised);
    }
}
