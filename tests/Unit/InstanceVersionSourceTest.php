<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| One reader of the build, and the image that carries it (D-PLT-16, D-PLT-17)
|--------------------------------------------------------------------------
|
| `Konventix\Platform\Environment\InstanceVersion` is the only code that reads
| `app.version`, `app.commit` and `app.build_date`. The point of one reader is
| that a viewer who is not a console user can never be handed the exact value
| by a code path nobody remembered: a second `config('app.version')` in a
| controller is exactly how the footer came to print it. The Dockerfile and
| `.gitlab-ci.yml` halves cannot be run here, so these pin the text the
| console's display follows from; `build:image` proves the result in a built
| container.
|
*/

$root = dirname(__DIR__, 2);

/**
 * Every PHP and Blade file that is not a test, outside the config file that
 * defines the keys and the service that reads them.
 *
 * @return list<string> path relative to the repository root
 */
$sourceFiles = function () use ($root): array {
    $finder = (new Finder)->files()->in([
        $root.'/app',
        $root.'/bootstrap',
        $root.'/routes',
        $root.'/resources/views',
        ...(glob($root.'/app-modules/*/src') ?: []),
        ...(glob($root.'/app-modules/*/routes') ?: []),
        ...(glob($root.'/app-modules/*/resources/views') ?: []),
    ])->name(['*.php', '*.blade.php']);

    $files = [];

    foreach ($finder as $file) {
        $relative = substr($file->getPathname(), strlen($root) + 1);

        if ($relative === 'app-modules/platform/src/Environment/InstanceVersion.php') {
            continue;
        }

        $files[] = $relative;
    }

    return $files;
};

it('has no reader of the version, commit or build date but InstanceVersion', function () use ($root, $sourceFiles): void {
    $readers = [];

    foreach ($sourceFiles() as $relative) {
        $code = (string) file_get_contents($root.'/'.$relative);

        if (preg_match('/[\'"]app\.(version|commit|build_date)[\'"]|[\'"]APP_(VERSION|COMMIT|BUILD_DATE)[\'"]/', $code) === 1) {
            $readers[] = $relative;
        }
    }

    expect($readers)->toBe([], 'read the build through InstanceVersion, not from the config: '.implode(', ', $readers));
});

it('defines the commit and the build date beside the version', function () use ($root): void {
    $config = (string) file_get_contents($root.'/config/app.php');

    expect($config)->toContain("'version' => env('APP_VERSION', 'dev')")
        ->and($config)->toContain("'commit' => env('APP_COMMIT')")
        ->and($config)->toContain("'build_date' => env('APP_BUILD_DATE')");
});

it('bakes the commit and the build date into the image as environment and OCI labels', function () use ($root): void {
    $dockerfile = (string) file_get_contents($root.'/Dockerfile');

    expect($dockerfile)->toMatch('/^ARG APP_COMMIT=$/m')
        ->and($dockerfile)->toMatch('/^ARG APP_BUILD_DATE=$/m')
        ->and($dockerfile)->toMatch('/^ENV APP_COMMIT=\$\{APP_COMMIT\} \\\\\n\s+APP_BUILD_DATE=\$\{APP_BUILD_DATE\}$/m')
        ->and($dockerfile)->toContain('org.opencontainers.image.version="${APP_VERSION}"')
        ->and($dockerfile)->toContain('org.opencontainers.image.revision="${APP_COMMIT}"')
        ->and($dockerfile)->toContain('org.opencontainers.image.created="${APP_BUILD_DATE}"');
});

it('declares the build date after every layer that costs time', function () use ($root): void {
    // The date differs on every build, and every layer after a changed ENV is
    // rebuilt. At the end of the runtime stage that costs metadata only.
    $dockerfile = (string) file_get_contents($root.'/Dockerfile');
    $declared = (int) strpos($dockerfile, 'ARG APP_BUILD_DATE=');
    $after = substr($dockerfile, $declared);

    expect($declared)->toBeGreaterThan(0)
        ->and($after)->not->toMatch('/^(RUN|COPY|ADD)\b/m');
});

it('passes the commit and the build date to the image build', function () use ($root): void {
    $ci = (string) file_get_contents($root.'/.gitlab-ci.yml');
    $job = substr($ci, (int) strpos($ci, "\nbuild:image:"));
    $job = substr($job, 0, (int) strpos($job, "\n\n########## "));

    // What was there before stays: the chart overrides APP_VERSION at run time.
    expect($job)->toContain('--build-arg "APP_VERSION=$CI_COMMIT_SHA"')
        ->and($job)->toContain('--build-arg "SENTRY_RELEASE=$CI_COMMIT_SHA"')
        ->and($job)->toContain('--build-arg "APP_COMMIT=$CI_COMMIT_SHA"')
        ->and($job)->toContain('--build-arg "APP_BUILD_DATE=$build_date"')
        ->and($job)->toContain('build_date=$(date -u +%Y-%m-%dT%H:%M:%SZ)')
        // The smoke step shows the arguments reached the running container.
        ->and($job)->toContain('printenv APP_COMMIT')
        ->and($job)->toContain('printenv APP_BUILD_DATE')
        ->and($job)->toContain('org.opencontainers.image.revision');
});

it('documents the two build variables for a local run', function () use ($root): void {
    $example = (string) file_get_contents($root.'/.env.example');

    expect($example)->toContain('APP_COMMIT=')
        ->and($example)->toContain('APP_BUILD_DATE=');
});
