<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Data\CompetitionPrizeInput;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Sponsors\SponsorDisplay;

/**
 * Replaces a competition's prizes with the submitted list, in that order
 * (competition sponsors and prizes design D-CSP-02, §4) — one save, like the
 * sponsor selections. Allowed in every state, finished and cancelled
 * included: nothing depends on a prize (D-CSP-03, D-CSP-07).
 *
 * A picture must be a library image of the competition's brand, or one a prize
 * of this competition already wears; a sponsor must be one the brand offers
 * through Platform's `SponsorDisplay`, or one a prize of this competition
 * already names (ruling R7) — so a list stays editable after Sponsoring is
 * switched off or a sponsor deactivated. Competition never reads a sponsor
 * itself (ADR-0004).
 *
 * Media usages are kept per competition (`competition-prizes`, the
 * competition's id), diffed as sets like `UpdateBrand::syncMarkUsages()`.
 * The competition row is locked so two saves take turns. A sponsor deleted
 * at the same moment is not locked here (Sponsoring's rows are out of
 * reach): the prize may then keep a dangling id, which renders as a prize
 * without a sponsor.
 */
final class SaveCompetitionPrizes implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use RecordsPlanning;

    public const string MEDIA_ENTITY = 'competition-prizes';

    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly MediaLibrary $media,
        private readonly SponsorDisplay $sponsors,
    ) {}

    public function handle(Competition $competition, CompetitionPrizesInput $input): void
    {
        $position = 0;

        foreach (array_keys($input->prizes) as $key) {
            if ($key !== $position++) {
                throw new InvalidArgumentException('The prizes must be a list in display order.');
            }
        }

        DB::transaction(function () use ($competition, $input): void {
            Competition::withoutBrandScope()->whereKey($competition->getKey())->lockForUpdate()->first();

            $current = CompetitionPrize::withoutBrandScope()
                ->forBrand($competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->get();

            /** @var list<string> $worn */
            $worn = array_values(array_unique(array_filter($current->pluck('image_media_id')->all(), is_string(...))));
            /** @var list<string> $named */
            $named = array_values(array_unique(array_filter($current->pluck('sponsor_id')->all(), is_string(...))));

            $this->guardPictures($competition->brand_id, $input, $worn);
            $this->guardSponsors($competition->brand_id, $input, $named);

            CompetitionPrize::withoutBrandScope()
                ->forBrand($competition->brand_id)
                ->where('competition_id', $competition->getKey())
                ->delete();

            foreach ($input->prizes as $position => $row) {
                $description = $row->description === null ? null : trim($row->description);

                $prize = new CompetitionPrize([
                    'competition_id' => $competition->getKey(),
                    'position' => $position,
                    'placement' => trim($row->placement),
                    'prize' => trim($row->prize),
                    'description' => $description === '' ? null : $description,
                    'image_media_id' => $row->imageMediaId,
                    'sponsor_id' => $row->sponsorId,
                ]);
                $prize->brand_id = $competition->brand_id;
                $prize->save();
            }

            $after = array_values(array_unique(array_filter(
                array_map(static fn (CompetitionPrizeInput $row): ?string => $row->imageMediaId, $input->prizes),
                is_string(...),
            )));

            $this->recordPlanning('competition.prizes-saved', (string) $competition->getKey(), $competition->brand_id, ['prizes' => count($input->prizes)]);

            foreach (array_diff($worn, $after) as $released) {
                $this->media->releaseUsage($released, 'competition', self::MEDIA_ENTITY, (string) $competition->getKey());
            }

            foreach (array_diff($after, $worn) as $wearing) {
                $this->media->recordUsage($wearing, 'competition', self::MEDIA_ENTITY, (string) $competition->getKey());
            }
        });
    }

    /**
     * @param  list<string>  $worn
     */
    private function guardPictures(string $brandId, CompetitionPrizesInput $input, array $worn): void
    {
        foreach ($input->prizes as $index => $row) {
            if ($row->imageMediaId === null || in_array($row->imageMediaId, $worn, true)) {
                continue;
            }

            if (! $this->media->belongsToBrand($row->imageMediaId, $brandId)) {
                throw ValidationException::withMessages([
                    "prizes.{$index}.imageMediaId" => __('This file belongs to a different brand.'),
                ]);
            }

            if (! $this->media->isLibraryImageOf($row->imageMediaId, $brandId)) {
                throw ValidationException::withMessages([
                    "prizes.{$index}.imageMediaId" => __('A prize picture must be an image from the media library.'),
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $named
     */
    private function guardSponsors(string $brandId, CompetitionPrizesInput $input, array $named): void
    {
        $offered = array_map(static fn (SponsorChoiceData $choice): string => $choice->id, $this->sponsors->choices($brandId));

        foreach ($input->prizes as $index => $row) {
            if ($row->sponsorId === null || in_array($row->sponsorId, $named, true) || in_array($row->sponsorId, $offered, true)) {
                continue;
            }

            throw ValidationException::withMessages([
                "prizes.{$index}.sponsorId" => __('Pick a sponsor of this brand.'),
            ]);
        }
    }
}
