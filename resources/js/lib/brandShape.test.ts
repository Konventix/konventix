import { describe, expect, it } from 'vitest';
import {
    BRAND_SHAPE_OPTIONS,
    findRawShapeUtilities,
    maskUnscanned,
} from '../../../contrib/eslint/konventix-plugin.js';

/**
 * Plan slice 5b: every brand-facing page follows the theme's radius,
 * border and shadow (operator decision 2026-10-01). Each block pins one
 * module area as it is migrated and names the file that regresses; Task
 * 5b.8 turns the same check into the ESLint guard for every brand-facing
 * Vue file. The brand options let circles (avatars, dots, counters) and
 * one-sided borders (dividers, accent rules) through ("Resolved" 25).
 */
type Sources = Record<string, string>;

function expectOnGroupTokens(sources: Sources, count: number): void {
    expect(Object.keys(sources)).toHaveLength(count);

    for (const [file, source] of Object.entries(sources)) {
        expect(
            findRawShapeUtilities(source, BRAND_SHAPE_OPTIONS),
            file,
        ).toEqual([]);
    }
}

/**
 * Class strings that paint a filled accent control — `text-on-accent` on
 * the element itself, a controls radius — but miss the flat edge or
 * shadow, so a theme's border and hard shadow would not reach them
 * ("Resolved" 22).
 */
function unthemedFilledControls(source: string): string[] {
    return [...maskUnscanned(source).matchAll(/\bclass="([^"]*)"|'([^'\n]*)'/g)]
        .map((match) => match[1] ?? match[2])
        .filter(
            (classes) =>
                /(?<![\w:/-])text-on-accent(?![\w-])/.test(classes) &&
                /(?<![\w:-])rounded-controls(?:-lg)?(?![\w-])/.test(classes),
        )
        .filter(
            (classes) =>
                !/(?<![\w:-])edge-controls-flat(?![\w-])/.test(classes) ||
                !/(?<![\w:-])shadow-controls-flat(?![\w-])/.test(classes),
        );
}

function expectFilledControlsThemed(sources: Sources): void {
    for (const [file, source] of Object.entries(sources)) {
        expect(unthemedFilledControls(source), file).toEqual([]);
    }
}

describe('the brand shell and the account area (Task 5b.3)', () => {
    const sources = import.meta.glob<string>(
        [
            '/app-modules/compliance/resources/js/pages/policies/Required.vue',
            '/app-modules/compliance/resources/js/pages/privacy/RequestData.vue',
            '/app-modules/compliance/resources/js/pages/settings/Privacy.vue',
            '/app-modules/content/resources/js/components/AnnouncementBanner.vue',
            '/app-modules/identity/resources/js/pages/settings/LinkedAccounts.vue',
            '/app-modules/messaging/resources/js/components/NotificationBell.vue',
            '/app-modules/messaging/resources/js/pages/notifications/Index.vue',
            '/app-modules/messaging/resources/js/pages/settings/Notifications.vue',
            '/app-modules/platform/resources/js/components/dialogs/cookie-settings.vue',
            '/resources/js/components/AppearanceTabs.vue',
            '/resources/js/components/AppTopbar.vue',
            '/resources/js/components/BrandMenuDesktop.vue',
            '/resources/js/components/BrandMenuMobile.vue',
            '/resources/js/components/DeleteUser.vue',
            '/resources/js/components/EnvironmentRibbon.vue',
            '/resources/js/components/PasskeyList.vue',
            '/resources/js/components/PasswordInput.vue',
            '/resources/js/components/RecoveryCodesDialog.vue',
            '/resources/js/components/SessionList.vue',
            '/resources/js/components/SkipToContent.vue',
            '/resources/js/components/ThemeChoiceSelector.vue',
            '/resources/js/components/TwoFactorAuthentication.vue',
            '/resources/js/components/UserInfo.vue',
            '/resources/js/components/UserMenuContent.vue',
            '/resources/js/pages/settings/Profile.vue',
        ],
        { query: '?raw', import: 'default', eager: true },
    );

    it('draws every corner, border and shadow from a group token', () => {
        expectOnGroupTokens(sources, 25);
    });

    it('lets a theme reach every filled accent control', () => {
        expectFilledControlsThemed(sources);
    });
});

describe('events, content, blocks, sponsoring, staffing, agenda and community (Task 5b.4)', () => {
    const sources = import.meta.glob<string>(
        [
            '/app-modules/agenda/resources/js/components/ProgrammeGrid.vue',
            '/app-modules/agenda/resources/js/components/ProgrammeList.vue',
            '/app-modules/community/resources/js/components/shoutbox/ReportDialog.vue',
            '/app-modules/community/resources/js/components/shoutbox/ShoutboxCompose.vue',
            '/app-modules/community/resources/js/pages/community/live/Room.vue',
            '/app-modules/community/resources/js/pages/community/Profile.vue',
            '/app-modules/content/resources/js/components/blocks/LatestNewsBlock.vue',
            '/app-modules/content/resources/js/pages/content/Index.vue',
            '/app-modules/content/resources/js/pages/content/Show.vue',
            '/app-modules/event/resources/js/components/blocks/EventHeroBlock.vue',
            '/app-modules/event/resources/js/components/CalendarLink.vue',
            '/app-modules/event/resources/js/components/countdown/CountdownTimer.vue',
            '/app-modules/event/resources/js/components/VenueCarousel.vue',
            '/app-modules/event/resources/js/pages/event/Index.vue',
            '/app-modules/event/resources/js/pages/event/Landing.vue',
            '/app-modules/platform/resources/js/components/blocks/CardsBlock.vue',
            '/app-modules/platform/resources/js/components/blocks/HeroBlock.vue',
            '/app-modules/sponsoring/resources/js/components/blocks/SponsorHeroBlock.vue',
            '/app-modules/sponsoring/resources/js/components/EventSponsorsSection.vue',
            '/app-modules/sponsoring/resources/js/components/SponsorLogo.vue',
            '/app-modules/staffing/resources/js/components/CrewSection.vue',
        ],
        { query: '?raw', import: 'default', eager: true },
    );

    it('draws every corner, border and shadow from a group token', () => {
        expectOnGroupTokens(sources, 21);
    });

    it('lets a theme reach every filled accent control', () => {
        expectFilledControlsThemed(sources);
    });
});

describe('registration and admission (Task 5b.5)', () => {
    const sources = import.meta.glob<string>(
        [
            '/app-modules/admission/resources/js/components/InviteForm.vue',
            '/app-modules/admission/resources/js/components/TicketEventBand.vue',
            '/app-modules/admission/resources/js/components/TicketHolderBand.vue',
            '/app-modules/admission/resources/js/components/TicketManagerRow.vue',
            '/app-modules/admission/resources/js/components/TicketManagerSlot.vue',
            '/app-modules/admission/resources/js/pages/admission/claim/Show.vue',
            '/app-modules/admission/resources/js/pages/admission/tickets/Index.vue',
            '/app-modules/admission/resources/js/pages/admission/tickets/Show.vue',
            '/app-modules/registration/resources/js/components/EntryConditionCheckbox.vue',
            '/app-modules/registration/resources/js/components/EventAttendees.vue',
            '/app-modules/registration/resources/js/components/EventOffers.vue',
            '/app-modules/registration/resources/js/components/ShopOffers.vue',
            '/app-modules/registration/resources/js/pages/event/Attendees.vue',
            '/app-modules/registration/resources/js/pages/registration/my/Index.vue',
            '/app-modules/registration/resources/js/pages/registration/my/Show.vue',
            '/app-modules/registration/resources/js/pages/registration/Register.vue',
        ],
        { query: '?raw', import: 'default', eager: true },
    );

    it('draws every corner, border and shadow from a group token', () => {
        expectOnGroupTokens(sources, 16);
    });

    it('lets a theme reach every filled accent control', () => {
        expectFilledControlsThemed(sources);
    });
});

describe('commerce and support (Task 5b.6)', () => {
    const sources = import.meta.glob<string>(
        [
            '/app-modules/commerce/resources/js/components/BankTransferInstructions.vue',
            '/app-modules/commerce/resources/js/components/CartRemovedLines.vue',
            '/app-modules/commerce/resources/js/components/RegistrationSettlement.vue',
            '/app-modules/commerce/resources/js/components/ShopLandingCard.vue',
            '/app-modules/commerce/resources/js/pages/cart/Show.vue',
            '/app-modules/commerce/resources/js/pages/commerce/my/Index.vue',
            '/app-modules/commerce/resources/js/pages/commerce/my/Show.vue',
            '/app-modules/commerce/resources/js/pages/pay/Confirm.vue',
            '/app-modules/commerce/resources/js/pages/pay/Order.vue',
            '/app-modules/commerce/resources/js/pages/pay/Show.vue',
            '/app-modules/commerce/resources/js/pages/shop/Index.vue',
            '/app-modules/commerce/resources/js/pages/shop/Show.vue',
            '/app-modules/commerce/resources/js/pages/waiting-room/Show.vue',
            '/app-modules/support/resources/js/components/requests/SupportContextCard.vue',
            '/app-modules/support/resources/js/components/requests/SupportReporterThread.vue',
            '/app-modules/support/resources/js/components/SupportLauncher.vue',
            '/app-modules/support/resources/js/components/SupportRequestDialog.vue',
            '/app-modules/support/resources/js/pages/support/requests/Index.vue',
            '/app-modules/support/resources/js/pages/support/requests/Show.vue',
        ],
        { query: '?raw', import: 'default', eager: true },
    );

    it('draws every corner, border and shadow from a group token', () => {
        expectOnGroupTokens(sources, 19);
    });

    it('lets a theme reach every filled accent control', () => {
        expectFilledControlsThemed(sources);
    });
});

describe('competition and the seat plan (Task 5b.7)', () => {
    const sources = import.meta.glob<string>(
        [
            '/app-modules/competition/resources/js/components/bracket/BracketCanvas.vue',
            '/app-modules/competition/resources/js/components/bracket/BracketView.vue',
            '/app-modules/competition/resources/js/components/hub/NextGamesCard.vue',
            '/app-modules/competition/resources/js/components/public/EntryPanel.vue',
            '/app-modules/competition/resources/js/components/public/FieldList.vue',
            '/app-modules/competition/resources/js/components/public/MatchHistory.vue',
            '/app-modules/competition/resources/js/components/public/MatchResultPanel.vue',
            '/app-modules/competition/resources/js/components/public/ScoreEntryForm.vue',
            '/app-modules/competition/resources/js/pages/competition/Competition.vue',
            '/app-modules/competition/resources/js/pages/competition/EventTournaments.vue',
            '/app-modules/competition/resources/js/pages/competition/Match.vue',
            '/app-modules/competition/resources/js/pages/competition/my/Tournaments.vue',
            '/app-modules/competition/resources/js/pages/competition/Team.vue',
            '/app-modules/resources/resources/js/components/plan/CategoryLegend.vue',
            '/app-modules/resources/resources/js/components/plan/PlanListView.vue',
            '/app-modules/resources/resources/js/components/plan/SceneZoomControls.vue',
            '/app-modules/resources/resources/js/components/plan/SeatPlanScene.vue',
            '/app-modules/resources/resources/js/components/SeatSummarySlot.vue',
            '/app-modules/resources/resources/js/components/TicketSeatSlot.vue',
            '/app-modules/resources/resources/js/pages/seating/Pick.vue',
        ],
        { query: '?raw', import: 'default', eager: true },
    );

    it('draws every corner, border and shadow from a group token', () => {
        expectOnGroupTokens(sources, 20);
    });

    it('lets a theme reach every filled accent control', () => {
        expectFilledControlsThemed(sources);
    });
});
