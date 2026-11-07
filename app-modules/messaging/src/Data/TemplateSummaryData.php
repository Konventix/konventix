<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Illuminate\Support\Collection;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Templates\MessageTemplate;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the template editor's index (Task 8, ADR-0048 decision 4):
 * every key the registry knows about, and which of its locales the console
 * brand has overridden — not the rendered text itself, {@see TemplateEditData}
 * carries that.
 */
#[TypeScript]
final class TemplateSummaryData extends Data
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
        public readonly array $overriddenLocales,
    ) {}

    /**
     * @param  iterable<MessageTemplate>  $templates
     * @param  Collection<string, Collection<int, TemplateOverride>>  $overriddenByKey  the brand's override rows per template key
     * @return list<array<string, mixed>>
     */
    public static function ofTemplates(iterable $templates, Collection $overriddenByKey): array
    {
        $rows = [];

        foreach ($templates as $template) {
            $rows[] = self::ofTemplate(
                $template,
                array_values($overriddenByKey->get($template->key, collect())->map(fn (TemplateOverride $override): string => $override->locale)->all()),
            )->toArray();
        }

        return $rows;
    }

    /**
     * @param  list<string>  $overriddenLocales
     */
    public static function ofTemplate(MessageTemplate $template, array $overriddenLocales): self
    {
        $module = strstr($template->key, '.', true);

        return new self(
            key: $template->key,
            module: $module === false ? $template->key : $module,
            locales: array_keys($template->subjects),
            defaultLocale: $template->defaultLocale,
            overriddenLocales: $overriddenLocales,
        );
    }
}
