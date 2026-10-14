<?php

declare(strict_types=1);

namespace Konventix\Messaging\Branding;

use Illuminate\Support\Facades\Log;
use Konventix\Messaging\Data\BrandMailIdentityData;
use Konventix\Platform\Branding\BrandIdentityResolver;
use Konventix\Platform\Footer\FooterLinks;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Theming\BrandDefaultTheme;
use Konventix\Platform\Theming\ContrastRatio;
use RuntimeException;

/**
 * The brand identity the branded mail layout renders (ADR-0048 point 4):
 * logo and accent colour from Platform's own identity/theme services, the
 * operator's legal line, and the brand's imprint/privacy footer links.
 *
 * The accent is the brand's default theme's (ADR-0074, D-THM-10), never a
 * member's chosen theme.
 *
 * Resolved fresh per send from the envelope's own `brandId` — never a
 * singleton holding a brand. A worker sends mail for many brands across its
 * lifetime (Octane); this class is bound `scoped` so its dependencies'
 * per-request memoisation (`BrandIdentityResolver`'s own) dies with the
 * request/job rather than pinning the first brand it resolved.
 *
 * `Brand` is the one Platform model Messaging may import directly (the
 * cross-module allow-list, ArchitectureTest). The logo, seller line and
 * footer links come from Platform's non-model read services instead of
 * `MediaItem`, `Operator` or `FooterLink` — none of those cross the
 * boundary here.
 */
final class BrandMailIdentityResolver
{
    public function __construct(
        private readonly BrandIdentityResolver $identity,
        private readonly OperatorSettings $operatorSettings,
        private readonly FooterLinks $footerLinks,
        private readonly BrandDefaultTheme $defaultTheme,
    ) {}

    public function for(string $brandId): BrandMailIdentityData
    {
        $brand = Brand::query()->findOrFail($brandId);

        $identity = $this->identity->forBrand($brand);
        $tokens = $this->defaultTheme->lightTokens($brandId);
        $legal = $this->footerLinks->legalLinksFor($brandId);

        return new BrandMailIdentityData(
            brandId: $brandId,
            brandName: $identity->name,
            logoUrl: self::logoForHeader($identity->logoUrl, $identity->logoDarkUrl, $tokens['accent']),
            logoAlt: $identity->logoAlt ?? $identity->name,
            accentColor: $tokens['accent'],
            accentTextColor: $tokens['on-accent'],
            sellerLine: $this->sellerLine($brandId, $identity->name),
            imprintUrl: $legal['imprintUrl'],
            privacyUrl: $legal['privacyUrl'],
        );
    }

    /**
     * The logo variant that reads on the header box, which the layout fills
     * with the accent colour. A brand keeps two logos because the light-mode
     * mark disappears against a dark surface (the brand-assets migration):
     * on a dark accent the dark-mode logo is the one that shows, on a light
     * accent the normal one. Whichever variant is missing falls back to the
     * other; an accent that does not parse counts as light, which is what
     * every mail rendered before this choice existed.
     */
    public static function logoForHeader(?string $logoUrl, ?string $logoDarkUrl, string $accent): ?string
    {
        $darkHeader = ContrastRatio::isColor($accent)
            && ContrastRatio::ratio($accent, '#ffffff') > ContrastRatio::ratio($accent, '#000000');

        return $darkHeader ? ($logoDarkUrl ?? $logoUrl) : ($logoUrl ?? $logoDarkUrl);
    }

    /**
     * `legalName · addressLine, postalCode city · <VAT ID label> vatId`,
     * each part omitted when absent. A brand with no operator (seed data, a
     * test fixture) degrades to the brand name rather than failing a send
     * over a missing legal identity — `OperatorSettings::sellerForBrand()`
     * throws exactly for that case.
     *
     * `__('VAT ID')` (#338) must run inside the rendered message's own
     * locale — `MailChannel::send()` wraps this whole resolution in
     * `Locales::within($rendered->locale, …)`, since `for()` runs after
     * `TemplateRenderer` has already returned and its own locale window has
     * closed.
     */
    private function sellerLine(string $brandId, string $brandName): string
    {
        try {
            $seller = $this->operatorSettings->sellerForBrand($brandId);
        } catch (RuntimeException $exception) {
            Log::info('Mail identity: brand has no operator, using the brand name as the seller line.', [
                'brand_id' => $brandId,
                'reason' => $exception->getMessage(),
            ]);

            return $brandName;
        }

        $cityLine = trim(implode(' ', array_filter([$seller->postalCode, $seller->city])));
        $addressSegment = implode(', ', array_filter([$seller->addressLine, $cityLine === '' ? null : $cityLine]));

        $parts = [$seller->legalName];

        if ($addressSegment !== '') {
            $parts[] = $addressSegment;
        }

        if ($seller->vatId !== null) {
            $parts[] = __('VAT ID').' '.$seller->vatId;
        }

        return implode(' · ', $parts);
    }
}
