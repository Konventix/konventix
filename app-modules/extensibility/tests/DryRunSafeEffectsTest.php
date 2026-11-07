<?php

declare(strict_types=1);

use Konventix\Platform\Authorization\DryRunSafe;

/**
 * #735: a `DryRunSafe` Action promises that a rolled-back run leaves nothing
 * behind. `DryRunContext` closes mail, notifications, queued jobs, disks,
 * outbound HTTP and the payment providers for the whole request, so those
 * need no check here. What it cannot close is anything that leaves the
 * process without the framework; this test reads every `DryRunSafe` Action's
 * source for those known doors. It is a scan, not a proof: an effect hidden
 * behind a helper class is not seen, which is why the marker also needs a
 * human who read the Action.
 */

/** @return array<string, string> pattern => what it reaches */
function uncoveredOutsideEffects(): array
{
    return [
        '/\bProcess::|\bproc_open\(|\bshell_exec\(|\bpassthru\(|\bexec\(|\bsystem\(|`[^`\n]+`\s*;/' => 'a local process',
        '/\bfsockopen\(|\bstream_socket_client\(|\bsocket_create\(|\bcurl_init\(|\bcurl_exec\(/' => 'a raw network socket',
        '/new\s+\\\\?(?:GuzzleHttp\\\\)?Client\(|new\s+\\\\?Stripe\\\\|new\s+\\\\?Mollie\\\\/' => 'a client built outside the container',
        '/\bfile_put_contents\(|\bfopen\([^)]*[\'"][wax]|\bunlink\(|\bmkdir\(|\brename\(|\bcopy\(|\btouch\(/' => 'the local file system directly',
        '/\bRedis::|\bArtisan::(?:call|queue)\(|\bmail\(/' => 'Redis, a command or mail() directly',
    ];
}

/** @return array<class-string, string> Action => the reason its reach is acceptable */
function dryRunEffectAllowances(): array
{
    return [];
}

/** @return list<class-string> */
function dryRunSafeActionClasses(): array
{
    $classes = [];

    foreach (glob(base_path('app-modules/*/src/Actions/{,*/,*/*/}*.php'), GLOB_BRACE) ?: [] as $file) {
        $source = (string) file_get_contents($file);

        if (! str_contains($source, 'DryRunSafe') || preg_match('/namespace\s+([\w\\\\]+);/', $source, $ns) !== 1 || preg_match('/(?:final\s+|abstract\s+)?class\s+(\w+)/', $source, $name) !== 1) {
            continue;
        }

        $class = $ns[1].'\\'.$name[1];

        if (class_exists($class) && is_subclass_of($class, DryRunSafe::class)) {
            $classes[] = $class;
        }
    }

    return $classes;
}

/** @return list<string> */
function dryRunEffectViolations(string $source): array
{
    // Comments and docblocks mention these words; only code counts.
    $code = (string) preg_replace('#/\*.*?\*/|(?<!:)//[^\n]*#s', '', $source);
    $found = [];

    foreach (uncoveredOutsideEffects() as $pattern => $reaches) {
        if (preg_match($pattern, $code) === 1) {
            $found[] = $reaches;
        }
    }

    return $found;
}

it('finds no DryRunSafe Action that reaches an outside effect no central stop covers', function (): void {
    $classes = dryRunSafeActionClasses();
    $violations = [];

    foreach ($classes as $class) {
        $found = dryRunEffectViolations((string) file_get_contents((string) (new ReflectionClass($class))->getFileName()));

        if ($found !== [] && ! array_key_exists($class, dryRunEffectAllowances())) {
            $violations[] = $class.' reaches '.implode(', ', $found);
        }
    }

    // The scan must keep seeing the Actions: a refactor must not turn it into a no-op.
    expect(count($classes))->toBeGreaterThan(40)
        ->and($violations)->toBe([]);
});

it('recognises the doors it scans for', function (): void {
    expect(dryRunEffectViolations('<?php Process::run("x");'))->toBe(['a local process'])
        ->and(dryRunEffectViolations('<?php $c = new \GuzzleHttp\Client();'))->toBe(['a client built outside the container'])
        ->and(dryRunEffectViolations('<?php file_put_contents("a", "b");'))->toBe(['the local file system directly'])
        ->and(dryRunEffectViolations('<?php // Process::run is only mentioned here'."\n".'return 1;'))->toBe([]);
});
