import { getActiveLanguage } from 'laravel-vue-i18n';
import type { App, InjectionKey } from 'vue';
import { hasInjectionContext, inject } from 'vue';
import type { DateTimeSettings } from '@/lib/datetime';

/**
 * What a formatter needs to know about the visitor it is rendering for: the
 * language the page is translated into and the date and time settings.
 *
 * In the browser there is one visitor, and `getActiveLanguage()` and
 * `configureDateTime()` hold what is needed. The SSR process serves every
 * visitor at once, and a render has awaits in it (async components, the page
 * chunk), so anything it kept in module state could be overwritten by another
 * request half way through: a German visitor's HTML written in English, or in
 * another visitor's time zone (#653, ADR-0049 amendment). Under SSR the
 * context therefore travels with the Vue app (`provideRenderContext`, called
 * from `withApp`) and is found through `inject`, which Vue resolves from the
 * component that is rendering, however many other renders are in flight.
 */
export type RenderContext = {
    language: string;
    dateTime: DateTimeSettings;
};

export const renderContextKey: InjectionKey<RenderContext> = Symbol(
    'konventix.renderContext',
);

export function provideRenderContext(app: App, context: RenderContext): void {
    app.provide(renderContextKey, context);
}

/**
 * The context of the render the caller is part of, or null when there is
 * none: always in the browser, and under SSR outside a component's setup or
 * render (after an `await` in an async `setup`, in a plain callback).
 */
export function renderContext(): RenderContext | null {
    return hasInjectionContext() ? inject(renderContextKey, null) : null;
}

/**
 * The language to format numbers, money and dates in. A drop-in for the
 * plugin's `getActiveLanguage()`, which reads one instance the whole process
 * shares.
 */
export function activeLanguage(): string {
    return renderContext()?.language ?? getActiveLanguage();
}
