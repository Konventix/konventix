<?php

declare(strict_types=1);

namespace Konventix\Platform\Console\Commands;

use Illuminate\Console\Command;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Models\Brand;

/**
 * One-off bridge (spec §4.2): data imported before the token API existed —
 * the tinker scripts' mapping files — becomes findable by reference, so a
 * later API run answers "existing" instead of creating a duplicate.
 */
final class RegisterExternalReferencesCommand extends Command
{
    protected $signature = 'platform:register-external-references
        {--source= : The external system, e.g. eventula}
        {--brand= : Brand slug the entities belong to}
        {--file= : TSV: entity_type, reference, entity_id per line}';

    protected $description = 'Register already-imported entities under their external references';

    public function handle(ExternalReferences $refs): int
    {
        $source = (string) $this->option('source');
        $brand = Brand::query()->where('slug', (string) $this->option('brand'))->firstOrFail();
        $registered = $present = $conflicts = $malformed = 0;

        foreach (file((string) $this->option('file'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $parts = explode("\t", $line);

            // Skip malformed lines (fewer than 3 fields)
            if (count($parts) < 3) {
                $malformed++;

                continue;
            }

            [$type, $reference, $id] = $parts;

            try {
                $refs->record($source, $type, $reference, $brand->id, $id)->created ? $registered++ : $present++;
            } catch (ExternalReferenceConflict $e) {
                $conflicts++;
                $this->warn($e->getMessage());
            }
        }

        $summary = "{$registered} registered, {$present} already present, {$conflicts} conflicts";
        if ($malformed > 0) {
            $summary .= ", {$malformed} malformed";
        }

        $this->info($summary);

        return $conflicts === 0 ? self::SUCCESS : self::FAILURE;
    }
}
