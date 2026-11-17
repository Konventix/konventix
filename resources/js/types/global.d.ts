import type { Auth } from '@/types/auth';
import type { BrandMenuEntry, BrandNavItem } from '@/types/navigation';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            brand: Konventix.Platform.Data.BrandIdentityData;
            /** The brand's selectable themes and the member's choice (ADR-0074); null on the admin host. */
            themeSelection: Konventix.Platform.Data.ThemeSelectionData | null;
            nav: BrandNavItem[];
            /** The brand's own entries, rendered after `nav` (Task 20). */
            brandMenu: BrandMenuEntry[];
            accountNav: BrandNavItem[];
            /** Console origin for this brand when the viewer may enter it (#791); else null. */
            consoleUrl: string | null;
            /** The event the viewer is admitted to right now; null for a guest. */
            activeEvent: Konventix.Platform.Data.ActiveEventData | null;
            cart: { count: number; holdMinutes: number };
            footer: {
                links: Konventix.Platform.Data.FooterLinkData[];
                columns: {
                    heading: string | null;
                    blocks: {
                        key: string;
                        component: string;
                        props: Record<string, unknown>;
                    }[];
                }[];
                /** The brand's support address (#97); null when neither brand nor operator has one. */
                supportEmail: string | null;
            };
            /** Plausible, per brand (#90): this page's masked path and goals; null where analytics is off. */
            analytics: Konventix.Platform.Data.AnalyticsPageData | null;
            /** The corner ribbon off production; null on production. */
            environment: Konventix.Platform.Data.EnvironmentRibbonData | null;
            auth: Auth;
            /** ADR-0068: the resolved locale and the chain catalogs load along. */
            locale: string;
            localeChain: string[];
            locales: { code: string; name: string }[];
            /** The brand's own locale — `lang` for brand content (ADR-0055). */
            contentLocale: string;
            /**
             * Whether the signed-in account has confirmed its email address;
             * `null` for a guest. Kept off `Auth` on purpose — see
             * `HandleInertiaRequests::share()`.
             */
            emailVerified: boolean | null;
            /**
             * Whether the address of the signed-in account is marked as no
             * longer receiving mail (#529); `null` for a guest.
             */
            emailUndeliverable: boolean | null;
            /**
             * Outstanding consent-based required texts, set at login and
             * cleared by dismissing or agreeing (#380); `null` otherwise.
             */
            consentNotice: { titles: string[]; url: string } | null;
            /**
             * The deployment's VAPID public key (#433); `null` where push is
             * not set up, which hides every push UI.
             */
            webPush: { publicKey: string | null };
            /**
             * How this operator writes a date and a time (#242) — the
             * vocabulary of `Konventix.Platform.Enums.DateFormat` and
             * `TimeFormat`, applied by `resources/js/lib/datetime.ts`.
             */
            dateTimeFormat: {
                date: Konventix.Platform.Enums.DateFormat;
                time: Konventix.Platform.Enums.TimeFormat;
            };
            sidebarOpen: boolean;
            cookies: {
                functional: boolean | null;
                privacyUrl: string | null;
                declared: {
                    necessary: Konventix.Platform.Data.CookieDeclarationData[];
                    functional: Konventix.Platform.Data.CookieDeclarationData[];
                };
            };
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
