/**
 * What the block composer hands every editor beside the block's payload:
 * the composition's brand, the brand's pickable images, the console's events
 * and, under `options`, what each block type contributed for its own editor
 * (`Blocks\ProvidesEditorContext`, D-PLT-15). Generated from
 * `BlockEditorContextData` (ADR-0009).
 */
export type BlockEditorContext =
    Konventix.Platform.Data.Blocks.BlockEditorContextData;

/**
 * The props of a block editor component. `T` is the block's payload, `O` the
 * options its type contributes through the editor-context hook — the
 * generated type of the Data class its `editorContext()` returns. The
 * composer passes `options` only when the type contributed some for this
 * composition, so an editor treats it as possibly absent.
 */
export type BlockEditorProps<T, O = undefined> = {
    modelValue: T;
    /** Validation messages keyed relative to this block's `data` (e.g. `heading`). */
    errors: Record<string, string>;
    context: BlockEditorContext;
    /** This block type's own editor options, when it contributes any. */
    options?: O;
};
