<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Konventix\Platform\Database\Factories\OperatorFactory;

/**
 * The legal entity running this instance (ADR-0001). Exactly one row today —
 * initially one non-profit association — but a row rather than config, so a future
 * multi-operator mode needs no schema archaeology.
 *
 * Identity, contact, and the operator's *legal* invoicing identity: postal
 * address, tax identifiers, and the §19 UStG small-business election, which
 * is operator-level by law (ADR-0030). Where money *flows* still belongs to
 * Commerce's settlement account model (ADR-0007), not here — this row only
 * says who an invoice is issued by, never where funds land.
 *
 * Since #242 it also carries how this instance writes a date and a time —
 * one legal sender, one convention, read by the console, the mails and the
 * PDF documents alike (`Operators\OperatorDateTimeFormat`).
 *
 * @property string $id
 * @property string $name
 * @property string $legal_name
 * @property string|null $contact_email
 * @property string|null $admin_host
 * @property string|null $api_host
 * @property string|null $mcp_host
 * @property string|null $address_line
 * @property string|null $postal_code
 * @property string|null $city
 * @property string $country_code
 * @property string|null $vat_id
 * @property string|null $tax_number
 * @property bool $small_business_scheme
 * @property bool $signups_open
 * @property bool $api_enabled
 * @property bool $mcp_enabled
 * @property string $date_format
 * @property string $time_format
 * @property string $locale
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Operator extends Model
{
    /** @use HasFactory<OperatorFactory> */
    use HasFactory, HasUlids;

    protected $fillable = [
        'name',
        'legal_name',
        'contact_email',
        'address_line',
        'postal_code',
        'city',
        'country_code',
        'vat_id',
        'tax_number',
        'small_business_scheme',
        'signups_open',
        'api_enabled',
        'mcp_enabled',
        'date_format',
        'time_format',
        'locale',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'small_business_scheme' => 'boolean',
            'signups_open' => 'boolean',
            'api_enabled' => 'boolean',
            'mcp_enabled' => 'boolean',
        ];
    }

    /**
     * Which of these (lower-cased) hosts an operator already answers on as its
     * console, API or MCP host. A host is exactly one of brand, console, API or
     * MCP host (ADR-0073, ADR-0096), so a brand may not be given one of them.
     *
     * @param  array<array-key, string>  $hosts
     * @return Collection<int, string>
     */
    public static function reservedHosts(array $hosts): Collection
    {
        return self::query()
            ->where(fn ($query) => $query->whereIn('admin_host', $hosts)->orWhereIn('api_host', $hosts)->orWhereIn('mcp_host', $hosts))
            ->get()
            ->flatMap(fn (self $operator): array => array_values(array_intersect([$operator->admin_host, $operator->api_host, $operator->mcp_host], array_values($hosts))))
            ->unique()
            ->values();
    }

    /**
     * @return HasMany<Brand, $this>
     */
    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }

    protected static function newFactory(): OperatorFactory
    {
        return OperatorFactory::new();
    }
}
