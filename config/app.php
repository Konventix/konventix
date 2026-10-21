<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Konventix'),

    /*
    |--------------------------------------------------------------------------
    | Application Version
    |--------------------------------------------------------------------------
    |
    | Which build this instance runs, read through
    | `Konventix\Platform\Environment\InstanceVersion` and nowhere else
    | (D-PLT-16, D-PLT-17). `version` is the SemVer the Helm chart sets at
    | deploy time; `commit` and `build_date` are baked into the image by
    | `build:image` (`APP_COMMIT`, `APP_BUILD_DATE`, ISO 8601). Nothing inside
    | the container can work any of them out: there is no git checkout in a
    | built image.
    |
    | Brand-facing pages show only Major.Minor of the version; the exact
    | version, the commit and the build date appear in the operator console.
    | The cache keys carry the full version.
    |
    */

    'version' => env('APP_VERSION', 'dev'),

    'commit' => env('APP_COMMIT'),

    'build_date' => env('APP_BUILD_DATE'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    | The default is deliberately NOT "production" (ADR-0053): an instance
    | that never said what it is runs as a non-production one — strict
    | models, the environment ribbon on every page, mail held back to the
    | allowlist — and gets noticed, instead of quietly passing for
    | production. Only the literal "production" switches that off.
    |
    */

    'env' => env('APP_ENV', 'undeclared'),

    /*
    |--------------------------------------------------------------------------
    | Environment Ribbon
    |--------------------------------------------------------------------------
    |
    | The corner ribbon every non-production instance wears (GitLab #68).
    | `visible` follows the environment when unset — shown unless APP_ENV is
    | "production" — and may be forced either way. The label defaults to the
    | environment name; the color is any CSS color, the danger token by
    | default. Read through Konventix\Platform\Environment\DeploymentEnvironment.
    |
    */

    'environment_ribbon' => [
        'visible' => env('ENVIRONMENT_RIBBON'),
        'label' => env('ENVIRONMENT_RIBBON_LABEL'),
        'color' => env('ENVIRONMENT_RIBBON_COLOR', 'var(--danger)'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    /*
    | The locales a person, a brand or the operator may pick (ADR-0068 §8),
    | and the variants that overlay a base catalog: `de_formal` reads its own
    | file first and `de` for everything it does not say.
    */
    'locales' => ['en', 'de'],
    'locale_variants' => [
        // 'de_formal' => 'de',
    ],

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', '')),
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
