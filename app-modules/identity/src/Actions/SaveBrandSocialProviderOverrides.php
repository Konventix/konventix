<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Identity\Actions\Concerns\ActsAsConsoleOperator;
use Konventix\Identity\Actions\Concerns\AuditsSocialSwitches;
use Konventix\Identity\Data\SaveBrandSocialProviderOverridesData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\SocialProviderSetting;
use Konventix\Identity\Social\SocialProviderSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Saves one brand's sign-in switches over the operator's (#533, ADR-0082).
 * Switches only — credentials are the operator's. A provider whose three
 * overrides are all null has no brand row (it inherits everything).
 *
 * ADR-0015 from the start: the same operator-only capability as the
 * operator page and an operator console scope that reaches the brand. Order
 * at the dispatcher: the Data object is validated first, then the brand
 * guard (404 for a brand outside the console scope), then the capability,
 * then `authorize()`. `brand_id` here is the row's key, not a tenancy scope:
 * the model is deliberately not `BelongsToBrand` (R2).
 *
 * One audit entry per provider saved, after the commit, never a value.
 */
final class SaveBrandSocialProviderOverrides implements AuthorizesRows, AuthorizingAction
{
    use ActsAsConsoleOperator;
    use AuditsSocialSwitches;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSocialProviders;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;

        if (! $brand instanceof Brand) {
            return false;
        }

        if ($actor->type === ActorType::System) {
            return true;
        }

        return $this->mayActAsOperator($actor) && app(ConsoleScope::class)->allows((string) $brand->getKey());
    }

    public function handle(Brand $brand, SaveBrandSocialProviderOverridesData $data): void
    {
        $brandId = (string) $brand->getKey();

        /** @var array<string, array<string, string>> $changes */
        $changes = DB::transaction(function () use ($brandId, $data): array {
            $changes = [];

            foreach ($data->rows() as $row) {
                $existing = SocialProviderSetting::query()
                    ->where('brand_id', $brandId)
                    ->where('provider', $row['provider'])
                    ->lockForUpdate()
                    ->first();

                $before = [
                    'signup' => $existing?->signup,
                    'login' => $existing?->login,
                    'link' => $existing?->link,
                ];
                $after = ['signup' => $row['signup'], 'login' => $row['login'], 'link' => $row['link']];

                if ($after['signup'] === null && $after['login'] === null && $after['link'] === null) {
                    $existing?->delete();
                } else {
                    SocialProviderSetting::query()->updateOrCreate(
                        ['brand_id' => $brandId, 'provider' => $row['provider']],
                        $after,
                    );
                }

                $changes[$row['provider']] = $this->switchChanges($before, $after);
            }

            return $changes;
        });

        foreach ($changes as $provider => $switchChanges) {
            $this->auditRecorder->record(
                action: SaveSocialProviderSettings::AUDIT_ACTION,
                subjectId: $brandId,
                brandId: $brandId,
                context: ['provider' => $provider, 'scope' => 'brand', ...$switchChanges],
            );
        }

        app(SocialProviderSettings::class)->forget();
    }
}
