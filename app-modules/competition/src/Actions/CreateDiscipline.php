<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsDisciplineGame;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Data\DisciplineData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Creates a discipline from the console (design §9, ADR-0024/ADR-0062).
 *
 * The brand comes from the request, not from context: the admin host
 * resolves none (ADR-0029), so `brand_id` is force-filled before the save
 * and `BelongsToBrand`'s creating hook finds it already set.
 */
final class CreateDiscipline implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsDisciplineGame;
    use ReadsArguments;
    use RecordsPlanning;

    public static function capability(): BackedEnum
    {
        return Permission::ManageDisciplines;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): the brand inside the
     * console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $this->argument($arguments, 0, 'brandId');

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    public function handle(string $brandId, DisciplineData $data): Discipline
    {
        return DB::transaction(function () use ($brandId, $data): Discipline {
            $this->guardSlug($brandId, $data->slug);
            $mapPool = $this->normalisedMapPool($brandId, $data);
            $this->guardGame($brandId, $data, $mapPool);

            $discipline = new Discipline;
            $discipline->forceFill([
                'brand_id' => $brandId,
                'kind' => $data->kind,
                'name' => $data->name,
                'slug' => $data->slug,
                'game_id' => $data->gameId,
                'game_mode' => $data->gameMode,
                'map_pool' => $mapPool,
                'team_size' => $data->teamSize,
                'avg_match_minutes' => $data->avgMatchMinutes,
                'allow_draws' => $data->allowDraws,
                'requires_linked_provider' => $data->requiresLinkedProvider,
                'game_server_results' => $data->gameServerResults,
            ])->save();

            $this->recordPlanning('competition.discipline-created', (string) $discipline->getKey(), $brandId, ['name' => $discipline->name, 'slug' => $discipline->slug]);

            return $discipline;
        });
    }

    private function guardSlug(string $brandId, string $slug): void
    {
        $taken = Discipline::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('slug', $slug)
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'slug' => __('This brand already has a discipline with that slug.'),
            ]);
        }
    }
}
