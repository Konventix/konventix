<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Models\MediaItem;
use Throwable;

/**
 * Restricts every proof image a report or a score entry references and moves
 * it under the protected key prefix (#322, design §8.7). Proofs written
 * before 0.21.0 are plain library media: `/media/{id}` serves them and, on a
 * public bucket, so does the bucket under a key built from the same ULID.
 * `StoreProofImage` stores new ones protected from the start.
 *
 * The migrator role runs it on every deploy (`konventix:migrate`,
 * docs/operations.md); it is idempotent and quick on a second run, because
 * `ProtectedMedia::protect()` leaves a protected, keyed item alone. A media
 * id that no longer resolves is skipped, and an item that fails to move is
 * reported and counted but never stops the run or fails the deploy: the next
 * run tries it again. Brand-agnostic by design — the CLI has no brand, so
 * both reads escape `BrandScope`.
 *
 * Proof routes serve an item inline with its stored mime type
 * (`ProtectedMedia::respond()`), and only an image is ever a proof. An item
 * a competition references whose stored type is not an image is not
 * protected: it is skipped, reported and logged, so nothing the proof routes
 * could serve inline is anything but an image. Someone looks at it by hand.
 *
 * Nothing is logged but the media id: no file name, no key.
 */
final class ProtectProofsCommand extends Command
{
    /**
     * The types a proof can have: what `StoreProofImage` accepts, and the
     * only ones the proof routes may answer inline.
     *
     * @var list<string>
     */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    protected $signature = 'competition:protect-proofs';

    protected $description = 'Restrict every proof image a competition references and move it under the protected key prefix';

    public function handle(ProtectedMedia $media): int
    {
        $ids = MatchResultReport::withoutBrandScope()
            ->whereNotNull('proof_media_id')
            ->distinct()
            ->pluck('proof_media_id')
            ->merge(ScoreEntry::withoutBrandScope()
                ->whereNotNull('proof_media_id')
                ->distinct()
                ->pluck('proof_media_id'))
            ->unique()
            ->values();

        $types = MediaItem::withoutBrandScope()->whereKey($ids->all())->pluck('mime_type', 'id');

        $protected = 0;
        $failed = 0;
        $refused = 0;

        foreach ($ids as $mediaId) {
            $mediaId = (string) $mediaId;
            $type = $types[$mediaId] ?? null;

            // A reference to nothing is skipped quietly (`protect()` says false).
            if ($type !== null && ! in_array($type, self::IMAGE_TYPES, true)) {
                $refused++;

                Log::warning('A competition proof is not an image and was not protected.', ['media_id' => $mediaId]);

                continue;
            }

            try {
                if ($media->protect($mediaId)) {
                    $protected++;
                }
            } catch (Throwable $exception) {
                $failed++;

                Log::warning('A competition proof could not be protected.', [
                    'media_id' => $mediaId,
                    'reason' => $exception::class,
                ]);
            }
        }

        $this->components->info("Protected {$protected} proof image(s).");

        if ($refused > 0) {
            $this->components->warn("{$refused} referenced proof(s) are not an image (jpeg, png, gif, webp) and were left alone; see the log for their media ids.");
        }

        if ($failed > 0) {
            $this->components->warn("{$failed} proof image(s) could not be moved; run the command again.");
        }

        return self::SUCCESS;
    }
}
