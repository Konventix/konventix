<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Templates\MessageTemplate;
use Spatie\LaravelData\Data;

/**
 * One template of the catalogue for the token API (#665): its key, the
 * locales it ships in and whether (and in which locales) the brand rewrote it.
 * Never the text: a shipped template is code, an override is raw Blade, and
 * neither is for an AI client ({@see TemplateSummaryData}, which it narrows
 * to yes/no and the locale list).
 */
final class TemplateCatalogueEntryData extends Data
{
    /**
     * @param  list<string>  $locales
     * @param  list<string>  $overriddenLocales
     */
    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly array $locales,
        public readonly string $defaultLocale,
        public readonly bool $overridden,
        public readonly array $overriddenLocales,
    ) {}

    /**
     * @param  list<string>  $overriddenLocales
     */
    public static function ofTemplate(MessageTemplate $template, array $overriddenLocales): self
    {
        $summary = TemplateSummaryData::ofTemplate($template, $overriddenLocales);

        return new self($summary->key, $summary->module, $summary->locales, $summary->defaultLocale, $overriddenLocales !== [], $overriddenLocales);
    }
}
