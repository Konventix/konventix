<?php

declare(strict_types=1);

namespace Konventix\Messaging\Templates;

use Illuminate\Support\Facades\Blade;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Platform\Locales\Locales;

/**
 * Turns a queued message into subject/body strings: registry default,
 * overridden per brand, in the recipient's locale where available.
 *
 * Rendering is `Blade::render()` against a string, not a compiled
 * `.blade.php` view — the smallest thing that satisfies "key + typed payload
 * -> localized, brand-rendered mail" without requiring a view file per brand
 * override (a brand's override is a database row, not a deploy).
 *
 * Both `Blade::render()` calls run inside `Locales::within()` for the
 * resolved locale: a template body is free to call `__()` itself (a
 * catalog-key `detail`/`title` field a producer module fills in without
 * translating it — ADR-0068 §5–6, #338), and that call must speak the
 * envelope's locale, never whatever locale the worker last had — a queue
 * worker's ambient locale is leftover state from an unrelated job, not the
 * recipient's.
 */
final class TemplateRenderer
{
    public function __construct(private readonly TemplateRegistry $registry) {}

    public function render(SendMessageData $message): RenderedMessage
    {
        $template = $this->registry->get($message->templateKey);
        $locale = $template->resolveLocale($message->recipientLocale);

        // Keyed by the envelope's own brand, not ambient context — a
        // brand-less worker must still apply the right brand's override
        // (ADR-0010's named escape hatch, same reasoning as MailChannel).
        $override = TemplateOverride::withoutBrandScope()
            ->where('brand_id', $message->brandId)
            ->where('template_key', $message->templateKey)
            ->where('locale', $locale)
            ->first();

        $data = $message->payload->toArray();
        $subjectTemplate = $override === null || $override->subject === null
            ? $template->subjectFor($locale)
            : $override->subject;
        $bodyTemplate = $override === null || $override->body === null
            ? $template->bodyFor($locale)
            : $override->body;

        return app(Locales::class)->within($locale, fn (): RenderedMessage => new RenderedMessage(
            subject: Blade::render($subjectTemplate, $data),
            body: $this->withAcknowledgeLink(Blade::render($bodyTemplate, $data), $data, $message->channel),
            locale: $locale,
        ));
    }

    /**
     * A notice mail carries its signed acknowledgement link (#649 AP3,
     * D-NTF-04) whatever template the module wrote: when the payload holds an
     * `acknowledgeUrl` and the body does not print it already, a closing
     * paragraph with the link is added. Mail only — the in-app row has its
     * own button — and in the envelope's locale, since it runs inside
     * `Locales::within()`.
     *
     * @param  array<string, mixed>  $data
     */
    private function withAcknowledgeLink(string $body, array $data, string $channel): string
    {
        $url = $data['acknowledgeUrl'] ?? null;

        if ($channel !== Channel::Mail->value || ! is_string($url) || $url === '' || str_contains($body, e($url))) {
            return $body;
        }

        $label = __('Acknowledge: I am taking care of it');

        return $body.sprintf("\n<p><a href=\"%s\">%s</a></p>", e($url), e(is_string($label) ? $label : 'Acknowledge'));
    }

    /**
     * Renders arbitrary subject/body strings against a payload with no
     * registry lookup and no override applied — the template editor's own
     * job (Task 8, ADR-0048 decision 4): previewing a draft override, and
     * compile-checking one before it saves, both render text that is not
     * (yet, or ever) the stored default or override.
     *
     * @param  array<string, mixed>  $payload
     */
    public function renderString(string $subject, string $body, string $locale, array $payload): RenderedMessage
    {
        return app(Locales::class)->within($locale, fn (): RenderedMessage => new RenderedMessage(
            subject: Blade::render($subject, $payload),
            body: Blade::render($body, $payload),
            locale: $locale,
        ));
    }
}
