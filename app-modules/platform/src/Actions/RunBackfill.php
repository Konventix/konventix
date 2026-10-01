<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\Artisan;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Exceptions\CommandFailedException;
use Konventix\Platform\Models\Brand;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The read-model backfills an import needs (runbook 1.4a, 2.4a, 3.5),
 * callable by name from an allowlist — never an arbitrary artisan command.
 */
final class RunBackfill implements AuthorizingAction
{
    public const array ALLOWED = [
        'identity:replay-profiles',
        'identity:announce-social-identities',
        'event:replay-details',
        'registration:announce-ownership',
        'registration:announce-standing',
        'admission:announce-ownership',
    ];

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    /**
     * @return array{name: string, output: string}
     */
    public function handle(Brand $brand, string $name, bool $withState = false): array
    {
        if (! in_array($name, self::ALLOWED, true)) {
            throw new NotFoundHttpException;
        }

        $options = $name === 'event:replay-details' && $withState ? ['--with-state' => true] : [];
        $exit = Artisan::call($name, $options);
        $output = trim(Artisan::output());

        if ($exit !== 0) {
            throw CommandFailedException::backfill($name, $exit, $output);
        }

        return ['name' => $name, 'output' => $output];
    }
}
