<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Data\PolicyData;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Creates a policy — the stable slug and name that versions publish under.
 *
 * `brandId` is passed in and force-filled rather than taken from ambient
 * context: the operator console creates policies for a brand it is not
 * currently resolved into (ADR-0029), same as Content's `CreateEntry`.
 *
 * A null `brandId` creates the *operator's* copy of a text, which every one
 * of its brands inherits until it publishes its own (GitLab #76). Passing
 * the key explicitly — null included — is what tells `Policy`'s creating
 * hook this row is deliberately operator-wide rather than missing its brand
 * (see Models\Concerns\MayBeOperatorWide).
 *
 * No first version is created here. A policy with no published version is a
 * legitimate intermediate state (the operator is still drafting), and
 * creating an empty draft as a side effect would put a blank legal document
 * one publish-click away.
 */
final class CreatePolicy implements AuthorizingAction, DryRunSafe
{
    public static function capability(): BackedEnum
    {
        return Permission::ManagePolicies;
    }

    public function __invoke(?string $brandId, PolicyData $data): Policy
    {
        return DB::transaction(function () use ($brandId, $data): Policy {
            $policy = new Policy([
                'slug' => $data->slug,
                'name' => $data->name,
            ]);

            $policy->forceFill(['brand_id' => $brandId])->save();

            return $policy;
        });
    }
}
