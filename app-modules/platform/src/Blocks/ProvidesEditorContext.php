<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

use Spatie\LaravelData\Data;

/**
 * The editor-context hook (D-PLT-15): optional beside {@see HasBlockEditor}
 * for a block type whose editor needs options of its own module — the
 * registration types of each event, the seat plans of each event, the
 * competitions of each event — beyond the shared context every editor gets
 * (`media`, `brandId`, `events`).
 *
 * The composer collects them through `BlockEditorContexts` on the static
 * page editor and on the footer column editor, only for the types it
 * offers there (active for the brand, and on the footer's list), and hands
 * each editor its own options as the `options` prop: the editor component
 * types it with its Data class's generated type
 * (`BlockEditorProps<Payload, Options>`), so a block's options are as typed
 * as its payload (ADR-0009). Nothing is fetched by the editor afterwards.
 *
 * Runs on the operator console with the composition's brand in context
 * (`BrandContext::withBrand()`), so a `BelongsToBrand` read narrows to that
 * brand as on a brand host; the target's `brandId` is null for an
 * operator-wide footer column, where BrandScope answers nothing. Read
 * through the module's own models or projections (ADR-0004), never another
 * module's. A provider that throws costs its own options, reported, never
 * the editor page.
 */
interface ProvidesEditorContext
{
    /**
     * The options this type's editor offers for a composition of `$target`,
     * or null when there is nothing to offer (the editor shows its own empty
     * state then).
     */
    public function editorContext(BlockEditorTarget $target): ?Data;
}
