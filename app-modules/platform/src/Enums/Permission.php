<?php

declare(strict_types=1);

namespace Konventix\Platform\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Platform's capability catalog (ADR-0013). Cases are code; role rows granting
 * them are data. Never hand-write permission rows — edit this enum and run
 * `permissions:sync`.
 */
#[TypeScript]
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case AccessAdmin = 'platform.access-admin';
    case ViewBrands = 'platform.view-brands';
    case ManageBrands = 'platform.manage-brands';
    case ManageBrandDomains = 'platform.manage-brand-domains';
    case ManageBrandTheme = 'platform.manage-brand-theme';
    case ManageModuleActivation = 'platform.manage-module-activation';
    case ViewStaticPages = 'platform.view-static-pages';
    case ManageStaticPages = 'platform.manage-static-pages';
    case ManageRoles = 'platform.manage-roles';
    case ViewCrossBrand = 'platform.view-cross-brand';
    case ViewMedia = 'platform.view-media';
    case ManageMedia = 'platform.manage-media';
    case ManageStorageSettings = 'platform.manage-storage-settings';
    case ManageOperator = 'platform.manage-operator';
    case ManageFooterLinks = 'platform.manage-footer-links';
    case ManageBrandMenu = 'platform.manage-brand-menu';

    /**
     * The operator's theme catalogue and font list (ADR-0074). Operator-only:
     * a catalogue theme or a font is offered to every brand of the operator,
     * so no brand role may change one.
     */
    case ManageThemeCatalogue = 'platform.manage-theme-catalogue';

    /**
     * Bulk import of external data through the API (ADR-0073). Operator-only:
     * an import writes across entities and may backdate records.
     */
    case ImportData = 'platform.import-data';

    /**
     * Pulse and Horizon: how the system is behaving, and the queues. Read-only
     * metrics plus Horizon's retry/delete controls.
     */
    case ViewDiagnostics = 'platform.view-diagnostics';

    /**
     * Telescope, held apart from the rest deliberately. It records request
     * bodies, so holding this is the power to read other people's personal
     * data — registrations, subject requests, invoice recipients — not just to
     * see that the system is slow.
     */
    case ViewRequestLog = 'platform.view-request-log';

    /**
     * ADR-0076, D-INT-08: the one moderation queue for every module's
     * comments and reports.
     */
    case ModerateInteractions = 'platform.moderate-interactions';

    /**
     * Cases only the operator may hold (#163, D-CON-05): never in a brand
     * default role, refused on any brand-scoped role.
     */
    public static function operatorOnly(): array
    {
        return [
            self::ManageOperator, self::ViewCrossBrand, self::ViewRequestLog, self::ViewDiagnostics,
            self::ManageBrands, self::ManageBrandDomains, self::ManageModuleActivation,
            self::ManageStorageSettings, self::ManageRoles, self::ImportData,
            self::ManageThemeCatalogue,
        ];
    }
}
