<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Proofs\ProofReaders;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\ProtectedMedia;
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
 * `ProtectedMedia::protect()` leaves a protected, keyed item at its keys
 * (and only looks for a stale public copy of the old ones, which a failed or
 * interrupted delete leaves behind and this run removes). A media id that no
 * longer resolves is skipped, and an item that fails to move is reported and
 * counted but never stops the run or fails the deploy: the next run tries it
 * again. Even a failing read of the ids is reported, never thrown: this
 * command must not be what stops a deploy. Brand-agnostic by design — the
 * CLI has no brand, so every read escapes `BrandScope`.
 *
 * Two kinds of referenced item are not moved. One that another module has
 * claimed (a `MediaUsage` row of a module other than competition: a gallery
 * image somebody attached as a proof by id) is not this command's to
 * restrict: skipped, reported, logged; so is an item with public access,
 * a public gallery's image, which a pre-0.21.0 proof (library media) never
 * is. One whose stored type is not an image
 * is restricted (`/media/{id}` answers 404) but not re-keyed, reported and
 * logged; the proof routes answer 404 for it as well (`ProofReaders`), so
 * nothing but an image is ever served inline. Someone looks at it by hand.
 *
 * Nothing is logged but the media id: no file name, no key.
 */
final class ProtectProofsCommand extends Command
{
    protected $signature = 'competition:protect-proofs';

    protected $description = 'Restrict every proof image a competition references and move it under the protected key prefix';

    public function handle(ProtectedMedia $media): int
    {
        try {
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

            $types = $media->mimeTypesOf(array_values($ids->map(static fn (mixed $id): string => (string) $id)->all()));
            $claimed = array_flip($media->claimedByOtherThan(array_keys($types), 'competition'));
            $accesses = $media->accessesOf(array_keys($types));
        } catch (Throwable $exception) {
            Log::warning('The competition proofs to protect could not be read.', ['reason' => $exception::class]);

            $this->components->warn('The referenced proofs could not be read; nothing was changed. The next run tries again.');

            return self::SUCCESS;
        }

        $protected = 0;
        $failed = 0;
        $notImages = 0;
        $claimedElsewhere = 0;

        foreach ($ids as $mediaId) {
            $mediaId = (string) $mediaId;
            $type = $types[$mediaId] ?? null;

            // A reference to nothing is skipped quietly.
            if ($type === null) {
                continue;
            }

            if (isset($claimed[$mediaId])) {
                $claimedElsewhere++;

                Log::warning('A competition proof is claimed by another module and was not protected.', ['media_id' => $mediaId]);

                continue;
            }

            // A public gallery image is never a pre-0.21.0 proof (those are
            // library media): restricting it would break the gallery (#430).
            if (($accesses[$mediaId] ?? null) === MediaAccess::Public) {
                $claimedElsewhere++;

                Log::warning('A competition proof is a public gallery image and was not protected.', ['media_id' => $mediaId]);

                continue;
            }

            try {
                if (! in_array($type, ProofReaders::IMAGE_TYPES, true)) {
                    $notImages++;
                    $media->restrict([$mediaId]);

                    Log::warning('A competition proof is not an image and was restricted, not moved.', ['media_id' => $mediaId]);

                    continue;
                }

                if ($media->protect($mediaId, skipChecked: true)) {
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

        if ($claimedElsewhere > 0) {
            $this->components->warn("{$claimedElsewhere} referenced proof(s) are claimed by another module and were left alone; see the log for their media ids.");
        }

        if ($notImages > 0) {
            $this->components->warn("{$notImages} referenced proof(s) are not an image (jpeg, png, gif, webp): restricted, not moved; see the log for their media ids.");
        }

        if ($failed > 0) {
            $this->components->warn("{$failed} proof image(s) could not be moved or cleaned up; every run (and so every deploy) tries them again.");
        }

        return self::SUCCESS;
    }
}
