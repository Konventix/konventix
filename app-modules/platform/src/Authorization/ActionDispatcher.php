<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Platform\Events\ActionAuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The only route into an AuthorizingAction (ADR-0015, amended 2026-09-30):
 * resolve the actor, guard the brand, check the capability, run the row
 * check, audit a denial, then call the Action inside the actor's context.
 * Transactions stay inside the Action.
 */
final class ActionDispatcher
{
    private ?Actor $actor = null;

    public function as(Actor $actor): self
    {
        $clone = clone $this;
        $clone->actor = $actor;

        return $clone;
    }

    public function dispatch(string $action, mixed ...$arguments): mixed
    {
        $this->assertAllowed($action, ...$arguments);

        $actor = $this->resolveActor();
        $instance = app($action);

        /** @var callable $entry */
        $entry = method_exists($instance, 'handle') ? [$instance, 'handle'] : $instance;

        return app(ActorContext::class)->runAs($actor, fn () => $entry(...$arguments));
    }

    /**
     * The check `dispatch()` starts with, on its own: a controller that must
     * answer 403 before it validates input calls this first. A denial is
     * audited and logged exactly as a dispatch's is, then thrown.
     *
     * @throws AuthorizationDenied
     */
    public function assertAllowed(string $action, mixed ...$arguments): void
    {
        $this->assertAuthorizing($action);
        $actor = $this->resolveActor();
        $instance = app($action);

        $this->guardBrand($arguments);

        if (! $this->allowed($actor, $action, $instance, $arguments)) {
            $subject = $this->firstModel($arguments);

            event(new ActionAuthorizationDenied(
                actionClass: $action,
                capability: (string) $action::capability()->value,
                actorType: $actor->type->value,
                actorId: $actor->id,
                subjectId: $subject?->getKey() === null ? null : (string) $subject->getKey(),
                brandId: $subject === null ? null : $this->brandIdOf($subject),
            ));
            $this->logDenial('action', $action, $action::capability(), $actor);

            throw new AuthorizationDenied('This action is not allowed.');
        }
    }

    public function can(string $action, mixed ...$arguments): bool
    {
        $this->assertAuthorizing($action);

        try {
            $actor = $this->resolveActor();
            $this->guardBrand($arguments);
        } catch (MissingActor|ModelNotFoundException) {
            return false;
        }

        return $this->allowed($actor, $action, app($action), $arguments);
    }

    /**
     * Whether the resolved actor holds the Query's capability — what a nav
     * entry, a tab or a dashboard card asks to decide if it is offered. It
     * does not run `for()`: the row narrowing is not a yes/no. Like `can()`
     * it never audits or logs, so a page that asks for a dozen entries does
     * not write a dozen denials. Without an actor the answer is no.
     *
     * @param  class-string<Query<*>>  $query
     */
    public function canQuery(string $query): bool
    {
        if (! in_array(Query::class, class_implements($query) ?: [], true)) {
            throw new InvalidArgumentException("{$query} is not a Query.");
        }

        try {
            $actor = $this->resolveActor();
        } catch (MissingActor) {
            return false;
        }

        return $actor->can($query::capability());
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<Query<TModel>>  $query
     * @return Builder<TModel>
     */
    public function query(string $query, mixed ...$arguments): Builder
    {
        if (! in_array(Query::class, class_implements($query) ?: [], true)) {
            throw new InvalidArgumentException("{$query} is not a Query.");
        }

        $actor = $this->resolveActor();

        if (! $actor->can($query::capability())) {
            $this->logDenial('query', $query, $query::capability(), $actor);

            throw new AuthorizationDenied('This read is not allowed.');
        }

        return app($query)->for($actor, ...$arguments);
    }

    private function assertAuthorizing(string $action): void
    {
        if (! is_subclass_of($action, AuthorizingAction::class)) {
            throw new InvalidArgumentException("{$action} is not an AuthorizingAction.");
        }
    }

    /**
     * The operations record of a refusal (ADR-0015 "Denials"): a WARNING with
     * the class, the capability and who asked, so a missing grant shows up in
     * the post-rollout watch grouped by capability. Ids only — never a name
     * or an address (`.ai/rules/observability.md`). The compliance audit row
     * for a denied Action is written separately by `RecordAuthorizationDenied`;
     * a denied Query gets this record and no audit row.
     *
     * @param  'action'|'query'  $kind
     */
    private function logDenial(string $kind, string $class, BackedEnum $capability, Actor $actor): void
    {
        Log::warning('authorization.denied', [
            'kind' => $kind,
            'class' => $class,
            'capability' => (string) $capability->value,
            'actor_type' => $actor->type->value,
            'actor_id' => $actor->id,
        ]);
    }

    private function resolveActor(): Actor
    {
        if ($this->actor !== null) {
            return $this->actor;
        }

        $principal = Auth::user();

        if ($principal === null) {
            throw new MissingActor('No actor: authenticate, or dispatch as(Actor::system(...)).');
        }

        return Actor::fromPrincipal($principal);
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function allowed(Actor $actor, string $action, object $instance, array $arguments): bool
    {
        if (! $actor->can($action::capability())) {
            return false;
        }

        // #743: a token never reaches an Action that moves money unless the
        // Action applies the token's money limit itself. Closed by default.
        if ($actor->type === ActorType::ApiToken && $instance instanceof MovesMoney && ! $instance instanceof ChecksMoneyLimit) {
            return false;
        }

        return ! $instance instanceof AuthorizesRows || $instance->authorize($actor, ...$arguments);
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function guardBrand(array $arguments): void
    {
        $scope = app(ConsoleScope::class);

        if (! $scope->isResolved()) {
            return;
        }

        foreach ($this->models($arguments) as $model) {
            $brandId = $this->brandIdOf($model);

            if ($brandId === null) {
                continue;
            }

            // Step-5 R50: spatie's team column holds the operator id for the
            // operator team's rows (roles, role assignments). Such a row is
            // operator-level — only an operator user reaches it, as the role
            // console's `reachable()` decided before it dispatched.
            $reachable = $brandId === $scope->operatorId()
                ? $scope->allBrandsAllowed()
                : $scope->allows($brandId);

            if (! $reachable) {
                throw (new ModelNotFoundException)->setModel($model::class, [$model->getKey()]);
            }
        }
    }

    /** A Brand is its own brand; every other model carries `brand_id` or none (raw read: strict models throw on a missing attribute). */
    private function brandIdOf(Model $model): ?string
    {
        $brandId = $model instanceof Brand ? $model->getKey() : $model->getAttributes()['brand_id'] ?? null;

        return $brandId === null ? null : (string) $brandId;
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     */
    private function firstModel(array $arguments): ?Model
    {
        foreach ($this->models($arguments) as $model) {
            if ($this->brandIdOf($model) !== null) {
                return $model;
            }
        }

        return $this->models($arguments)[0] ?? null;
    }

    /**
     * @param  array<int|string, mixed>  $arguments
     * @return list<Model>
     */
    private function models(array $arguments): array
    {
        return array_values(array_filter($arguments, fn (mixed $argument): bool => $argument instanceof Model));
    }
}
