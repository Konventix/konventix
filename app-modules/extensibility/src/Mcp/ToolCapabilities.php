<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Mcp\McpToolSpec;
use ReflectionMethod;

/**
 * Which permissions a tool's endpoint asks for (ADR-0096 amendment, #667),
 * read off the endpoint instead of listed a second time: the controller
 * method names the `AuthorizingAction`s and `Query`s it hands to the
 * `ActionDispatcher`, and each declares its `capability()`.
 *
 * The controller method (and the `$this->helper()` methods it calls, traits
 * included) is scanned for `Name::class` references; a name that resolves to
 * an Action or a Query contributes its capability. Where the endpoint
 * dispatches an Action, only the Actions count: a write is gated by what it
 * changes, and a read it makes on the way (to find the row) is not a reason to
 * list or hide it. Otherwise the Queries count. A tool is worth listing for a
 * person holding ANY of them: the answer errs towards showing, because the
 * call checks every one of them anyway.
 *
 * Nothing found means "no capability known", which lists the tool for everyone
 * with a role. `McpToolCoverageTest` makes that an explicit choice (`capabilities:
 * []` on the spec), so a controller refactor that hides its dispatches from this
 * scan fails the build rather than silently widening the list.
 *
 * The result is derived from code, identical for every request, and kept for
 * the life of the process (as `EndpointTool` keeps its descriptions).
 */
final class ToolCapabilities
{
    /** @var array<string, list<string>> route name => permission names */
    private static array $derived = [];

    /** @var array<string, array{namespace: string, uses: array<string, string>}> */
    private static array $files = [];

    /**
     * @return list<string> empty: no permission is asked for
     */
    public static function of(McpToolSpec $spec): array
    {
        return $spec->capabilities ?? self::$derived[$spec->route] ??= self::derive($spec->route);
    }

    /**
     * What the scan finds, whatever the spec says — for the test that every tool
     * either yields something here or says `[]`.
     *
     * @return list<string>
     */
    public static function derived(string $routeName): array
    {
        return self::$derived[$routeName] ??= self::derive($routeName);
    }

    /**
     * @return list<string>
     */
    private static function derive(string $routeName): array
    {
        $route = Routes::getRoutes()->getByName($routeName);

        if (! $route instanceof Route) {
            return [];
        }

        $actionName = $route->getActionName();
        [$class, $method] = str_contains($actionName, '@') ? explode('@', $actionName, 2) : [$actionName, '__invoke'];

        if (! class_exists($class)) {
            return [];
        }

        $actions = [];
        $queries = [];
        $seen = [];

        self::scan($class, $method, $seen, $actions, $queries);

        $found = $actions !== [] ? $actions : $queries;

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string, true>  $seen
     * @param  list<string>  $actions
     * @param  list<string>  $queries
     */
    private static function scan(string $class, string $method, array &$seen, array &$actions, array &$queries): void
    {
        if (isset($seen[$class.'::'.$method]) || ! method_exists($class, $method)) {
            return;
        }

        $seen[$class.'::'.$method] = true;

        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();

        if ($file === false) {
            return;
        }

        $lines = file($file) ?: [];
        $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
        $context = self::file($file);

        preg_match_all('/(?<![\w\\\\])(\\\\?[A-Z][\w\\\\]*)::class\b/', $body, $references);

        foreach ($references[1] as $name) {
            $fqcn = self::resolve($name, $context);

            if (! class_exists($fqcn)) {
                continue;
            }

            if (is_subclass_of($fqcn, AuthorizingAction::class)) {
                $actions[] = (string) $fqcn::capability()->value;
            } elseif (is_subclass_of($fqcn, Query::class)) {
                $queries[] = (string) $fqcn::capability()->value;
            }
        }

        preg_match_all('/(?:\$this|self|static)(?:->|::)(\w+)\(/', $body, $calls);

        foreach (array_unique($calls[1]) as $helper) {
            self::scan($class, $helper, $seen, $actions, $queries);
        }
    }

    /**
     * @return array{namespace: string, uses: array<string, string>}
     */
    private static function file(string $file): array
    {
        if (isset(self::$files[$file])) {
            return self::$files[$file];
        }

        $source = (string) file_get_contents($file);
        preg_match('/^namespace\s+([\w\\\\]+);/m', $source, $namespace);
        preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?;/m', $source, $uses, PREG_SET_ORDER);

        $map = [];

        foreach ($uses as $use) {
            $map[$use[2] ?? class_basename($use[1])] = $use[1];
        }

        return self::$files[$file] = ['namespace' => $namespace[1] ?? '', 'uses' => $map];
    }

    /**
     * @param  array{namespace: string, uses: array<string, string>}  $context
     */
    private static function resolve(string $name, array $context): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $first = explode('\\', $name, 2);

        if (isset($context['uses'][$first[0]])) {
            return $context['uses'][$first[0]].(isset($first[1]) ? '\\'.$first[1] : '');
        }

        return ($context['namespace'] === '' ? '' : $context['namespace'].'\\').$name;
    }
}
