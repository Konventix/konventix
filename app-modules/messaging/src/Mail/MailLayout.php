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
        $plainBody = self::plainBody($rendered->body, withLinkTargets: true);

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
            // First 90 chars of the body as text: the hidden preheader the
            // inbox list shows beside the subject. Without link targets, so
            // the list never shows a URL (or a reset token) mid-sentence.
            'preheader' => mb_substr(self::plainBody($rendered->body, withLinkTargets: false), 0, 90),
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
     *
     * With `$withLinkTargets` every link keeps where it goes (#812): stripping
     * the tags alone left "Passwort zurücksetzen" without its address, and a
     * person whose mail program shows the text part had no way to reset.
     */
    private static function plainBody(string $html, bool $withLinkTargets): string
    {
        $normalized = $withLinkTargets ? self::spellOutLinks($html) : $html;
        $normalized = preg_replace('/<br\s*\/?>/i', "\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/p>/i', "\n\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/li>/i', "\n", $normalized) ?? $normalized;

        return trim(html_entity_decode(strip_tags($normalized), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * Writes each link's target after its text, in angle brackets (RFC 3986,
     * appendix C), so a mail program can still make it clickable and a full
     * stop after it is not read as part of the address: `Reset password
     * <https://…>`. The brackets go in as entities, so `strip_tags()` leaves
     * them and `html_entity_decode()` turns them into the characters.
     *
     * A link whose text already is its target (or its address, for
     * `mailto:`) stays as it is; a link going nowhere a reader could follow
     * (no `href`, a fragment, `javascript:`) keeps its text only. A link with
     * no text (an image) becomes the bracketed target alone.
     */
    private static function spellOutLinks(string $html): string
    {
        return preg_replace_callback(
            '/<a\b([^>]*)>(.*?)<\/a\s*>/is',
            static function (array $match): string {
                if (preg_match('/\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', ' '.$match[1], $href) !== 1) {
                    return $match[2];
                }

                $target = trim(html_entity_decode($href[1].($href[2] ?? '').($href[3] ?? ''), ENT_QUOTES | ENT_HTML5));

                if ($target === '' || str_starts_with($target, '#') || preg_match('/^\s*javascript:/i', $target) === 1) {
                    return $match[2];
                }

                $shown = str_starts_with(strtolower($target), 'mailto:') ? substr($target, 7) : $target;
                $text = trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5));

                if ($text === $shown) {
                    return $match[2];
                }

                $bracketed = '&lt;'.htmlspecialchars($shown, ENT_QUOTES | ENT_HTML5).'&gt;';

                return $text === '' ? $bracketed : $match[2].' '.$bracketed;
            },
            $html,
        ) ?? $html;
    }
}
