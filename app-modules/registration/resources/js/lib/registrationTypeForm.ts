/**
 * The form copies of generated registration payloads. `Mutable` only strips
 * the `readonly` the transformer puts on every generated property, which
 * `useForm` and `v-model` assign straight through (ADR-0009: no hand-written
 * payload type).
 */
type Mutable<T> = { -readonly [K in keyof T]: T[K] };

export type PriceDeclarationForm =
    Mutable<Konventix.Registration.Data.PriceDeclarationData>;
