<?php

declare(strict_types=1);

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Resources\Actions\CreatePlan;
use Konventix\Resources\Actions\ImportPlanDocument;

/**
 * The actions each /v1 route dispatches, read from the controller method's
 * source: every `Name::class` that resolves (through the file's `use` lines)
 * to a class under an `Actions` namespace.
 *
 * @return array<string, list<class-string>> "METHOD uri" => actions
 */
function v1RouteActions(): array
{
    $found = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var LaravelRoute $route */
        if (! str_starts_with($route->uri(), 'v1/') || ! is_string($route->getActionName()) || $route->getActionName() === 'Closure') {
            continue;
        }

        [$class, $method] = str_contains($route->getActionName(), '@') ? explode('@', $route->getActionName()) : [$route->getActionName(), '__invoke'];

        if (! class_exists($class)) {
            continue;
        }

        $reflection = new ReflectionMethod($class, $method);
        $lines = file((string) $reflection->getFileName()) ?: [];
        $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        $file = implode('', $lines);

        preg_match_all('/\b([A-Z]\w+)::class/', $body, $names);
        $actions = [];

        foreach (array_unique($names[1]) as $name) {
            $fqcn = preg_match('/^use\s+([\w\\\\]+\\\\'.$name.');/m', $file, $use) === 1 ? $use[1] : $reflection->getDeclaringClass()->getNamespaceName().'\\'.$name;

            if (class_exists($fqcn) && str_contains($fqcn, '\\Actions\\')) {
                $actions[] = $fqcn;
            }
        }

        $found[implode('|', $route->methods()).' '.$route->uri()] = ['route' => $route, 'actions' => $actions];
    }

    return $found;
}

/**
 * The rule, as a pure function over the rows `v1RouteActions()` reads.
 *
 * @param  array<string, array{methods: list<string>, safe: bool, actions: list<class-string>}>  $routes
 * @return list<string>
 */
function dryRunCouplingViolations(array $routes): array
{
    $violations = [];

    foreach ($routes as $key => $route) {
        $unsafe = array_values(array_filter($route['actions'], fn (string $action): bool => ! is_subclass_of($action, DryRunSafe::class)));
        $writes = array_diff($route['methods'], ['GET', 'HEAD']) !== [];

        if ($route['safe'] && $route['actions'] === []) {
            $violations[] = "{$key} is dryRunSafe but dispatches no Action the test can see";
        }

        if ($route['safe'] && $unsafe !== []) {
            $violations[] = "{$key} is dryRunSafe but dispatches ".implode(', ', $unsafe).' (not DryRunSafe)';
        }

        if ($writes && ! $route['safe'] && $route['actions'] !== [] && $unsafe === []) {
            $violations[] = "{$key} dispatches only DryRunSafe Actions but does not declare ->defaults('dryRunSafe', true)";
        }
    }

    return $violations;
}

it('couples every dryRunSafe /v1 route to DryRunSafe Actions, and the other way round', function (): void {
    $routes = array_map(fn (array $row): array => [
        'methods' => $row['route']->methods(),
        'safe' => (bool) ($row['route']->defaults['dryRunSafe'] ?? false),
        'actions' => $row['actions'],
    ], v1RouteActions());

    // The scan must keep seeing the routes: a refactor must not turn the rule into a no-op.
    expect(count(array_filter($routes, fn (array $r): bool => $r['safe'])))->toBeGreaterThan(20)
        ->and(dryRunCouplingViolations($routes))->toBe([]);
});

it('flags a dryRunSafe route over an unsafe Action, a blind one, and an undeclared safe write', function (): void {
    $unsafe = ImportPlanDocument::class;
    $safe = CreatePlan::class;

    expect(dryRunCouplingViolations([
        'POST a' => ['methods' => ['POST'], 'safe' => true, 'actions' => [$safe, $unsafe]],
        'POST b' => ['methods' => ['POST'], 'safe' => true, 'actions' => []],
        'POST c' => ['methods' => ['POST'], 'safe' => false, 'actions' => [$safe]],
        'GET d' => ['methods' => ['GET', 'HEAD'], 'safe' => false, 'actions' => [$safe]],
        'POST e' => ['methods' => ['POST'], 'safe' => false, 'actions' => [$unsafe]],
    ]))->toHaveCount(3);
});
