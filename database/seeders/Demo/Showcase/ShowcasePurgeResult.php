<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

/**
 * What `--reset` removed ({@see ShowcasePurge}), for the command's summary.
 */
final readonly class ShowcasePurgeResult
{
    /**
     * @param  array<string, int>  $rows  rows removed per table, by table name
     * @param  int  $accounts  showcase accounts (`@demo.konventix.invalid`) removed
     * @param  int  $files  media files and export archives removed from their disks
     * @param  int  $keptDocuments  invoice and credit-note PDFs left on their disk (ADR-0031)
     * @param  list<string>  $rolesLost  accounts outside the showcase that held a role on the brand: "email (Role, Role)"
     * @param  float  $seconds  wall time of the purge
     */
    public function __construct(
        public string $brandId,
        public string $brandName,
        public array $rows,
        public int $accounts,
        public int $files,
        public int $keptDocuments,
        public array $rolesLost,
        public float $seconds,
    ) {}

    public function totalRows(): int
    {
        return array_sum($this->rows);
    }
}
