<?php

declare(strict_types=1);

namespace Konventix\Messaging\Mail;

use Illuminate\Support\Facades\View;
use Konventix\Messaging\Data\BrandMailIdentityData;
use Konventix\Messaging\Templates\RenderedMessage;

/**
 * Wraps a rendered template inside the layout every mail wears (ADR-0048
 * point 4): the brand's logo and accent colour, the operator's legal line,
 * the imprint/privacy footer links, and — only for a template with a
 * topic — a link to manage preferences.
 *
 * Produces both parts a `Content` needs. The text alternative is built here
 * rather than as a second Blade view: it is mechanically derived from the
 * same pieces the HTML renders (subject, plain body, footer lines), so a
 * template author never writes it separately.
 */
final class MailLayout
{
    /**
     * What a link in the body copy wears when its template gave it nothing
     * (#629). Without it the colour is the client's own: blue in one, the
     * recoloured near-white of an automatic dark mode in the next. This one
     * clears 4.5:1 on the layout's white body cell (6.7:1).
     */
    private const string BODY_LINK_STYLE = 'color:#1d4ed8; text-decoration:underline;';

    /**
     * @return array{html: string, text: string}
     */
    public static function wrap(
        RenderedMessage $rendered,
        BrandMailIdentityData $identity,
        ?string $preferencesUrl,
        ?string $heroImageUrl = null,
        ?string $heroImageAlt = null,
    ): array {
        $plainBody = self::plainBody($rendered->body);

        $html = View::make('messaging::layouts.branded', [
            'subject' => $rendered->subject,
            'body' => self::styleBodyLinks($rendered->body),
            'identity' => $identity,
            'preferencesUrl' => $preferencesUrl,
            // The hero row (#292): a picture the sender named, or nothing.
            // The text part never mentions it — it is decoration.
            'heroImageUrl' => $heroImageUrl,
            'heroImageAlt' => $heroImageAlt,
            'locale' => $rendered->locale,
            // First 90 chars of the text part: the hidden preheader the
            // inbox list shows beside the subject.
            'preheader' => mb_substr($plainBody, 0, 90),
        ])->render();

        return [
            'html' => $html,
            'text' => self::text($rendered->subject, $plainBody, $identity, $preferencesUrl),
        ];
    }

    /**
     * Every `<a>` without a `style` of its own gets `BODY_LINK_STYLE`. A
     * template author who styled a link keeps their colour — the layout
     * fills a gap, it does not overrule. Only the HTML part is touched; the
     * text part is derived from the unstyled body.
     */
    private static function styleBodyLinks(string $html): string
    {
        return preg_replace_callback(
            '/<a(?=[\s>])([^>]*)>/i',
            static fn (array $match): string => preg_match('/\sstyle\s*=/i', $match[1]) === 1
                ? $match[0]
                : '<a'.$match[1].' style="'.self::BODY_LINK_STYLE.'">',
            $html,
        ) ?? $html;
    }

    private static function text(string $subject, string $plainBody, BrandMailIdentityData $identity, ?string $preferencesUrl): string
    {
        $lines = [$subject, '', $plainBody, '', $identity->sellerLine];

        if ($identity->imprintUrl !== null) {
            $lines[] = $identity->imprintUrl;
        }

        if ($identity->privacyUrl !== null) {
            $lines[] = $identity->privacyUrl;
        }

        if ($preferencesUrl !== null) {
            $lines[] = $preferencesUrl;
        }

        return implode("\n", $lines);
    }

    /**
     * `<br>`, the close of a `<p>`, and the close of an `<li>` become
     * newlines before every other tag is stripped, so paragraph breaks and
     * list items survive into the text part instead of running every line
     * together.
     */
    private static function plainBody(string $html): string
    {
        $normalized = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
        $normalized = preg_replace('/<\/p>/i', "\n\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/li>/i', "\n", $normalized) ?? $normalized;

        return trim(html_entity_decode(strip_tags($normalized), ENT_QUOTES | ENT_HTML5));
    }
}
