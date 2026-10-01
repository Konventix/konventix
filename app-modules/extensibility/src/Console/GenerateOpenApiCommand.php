<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Console;

use Illuminate\Console\Command;
use Konventix\Extensibility\OpenApi\OpenApiGenerator;

/**
 * Writes `docs/api/openapi.json`; `--check` (CI) fails when the committed
 * file no longer matches what the routes and Data classes describe.
 */
final class GenerateOpenApiCommand extends Command
{
    protected $signature = 'api:openapi {--check : Fail when the committed file differs instead of writing it}';

    protected $description = 'Generate the OpenAPI 3.1 description of the /v1 API';

    public function handle(OpenApiGenerator $generator): int
    {
        $json = $generator->toJson();
        $path = OpenApiGenerator::path();

        if ($this->option('check')) {
            if (! is_file($path) || file_get_contents($path) !== $json) {
                $this->error('docs/api/openapi.json is out of date. Run `php artisan api:openapi` and commit the result.');

                return self::FAILURE;
            }

            $this->info('docs/api/openapi.json is up to date.');

            return self::SUCCESS;
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $json);
        $this->info('Wrote docs/api/openapi.json.');

        return self::SUCCESS;
    }
}
