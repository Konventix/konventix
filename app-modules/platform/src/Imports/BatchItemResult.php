<?php

declare(strict_types=1);

namespace Konventix\Platform\Imports;

final readonly class BatchItemResult
{
    /**
     * @param  array{status: int, code: string, detail: string}|null  $problem
     * @param  array<string, mixed>  $meta  per-item counts an endpoint reports beside the status
     */
    private function __construct(
        public int $index,
        public string $status,
        public ?string $id,
        public ?string $reference,
        public ?array $problem,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function created(int $index, string $id, ?string $reference, array $meta = []): self
    {
        return new self($index, 'created', $id, $reference, null, $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function existing(int $index, string $id, ?string $reference, array $meta = []): self
    {
        return new self($index, 'existing', $id, $reference, null, $meta);
    }

    public static function failed(int $index, ?string $reference, int $status, string $code, string $detail): self
    {
        return new self($index, 'failed', null, $reference, ['status' => $status, 'code' => $code, 'detail' => $detail]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'index' => $this->index,
            'status' => $this->status,
            'id' => $this->id,
            'reference' => $this->reference,
            'problem' => $this->problem,
            'meta' => $this->meta === [] ? null : $this->meta,
        ], fn ($value) => $value !== null);
    }
}
