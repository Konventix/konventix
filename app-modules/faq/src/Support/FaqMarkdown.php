<?php

declare(strict_types=1);

namespace Konventix\Faq\Support;

use Konventix\Platform\Media\MediaLibrary;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Renders a question's stored answer to safe HTML (D-FAQ-04). The environment
 * is PolicyMarkdown's: raw HTML is stripped and unsafe link targets dropped by
 * configuration, so the output may be bound with `v-html`. This module keeps
 * its own copy rather than importing Compliance (ADR-0004).
 *
 * Images are written as `media:<ulid>` and resolved at render time to the
 * library's current URL, so a re-uploaded or moved file never leaves a stale
 * link behind. A reference that is not a library image of the brand (foreign,
 * deleted, protected, malformed) renders as its alt text, never as an error.
 *
 * Bound `scoped()`: it holds the brand of the running call and a per-request
 * ownership memo, and the {@see MediaLibrary} is resolved per use because it
 * depends on the request-scoped disk resolver.
 */
final class FaqMarkdown
{
    /** The importer's `![alt](image:<name>)` target; group 1 is the name. */
    public const string IMAGE_PLACEHOLDER = '/\]\(image:([A-Za-z0-9._-]+)\)/';

    private const string MEDIA_URL = '/^media:([0-9A-HJKMNP-TV-Z]{26})$/i';

    private readonly MarkdownConverter $converter;

    private readonly MarkdownParser $parser;

    private string $brandId = '';

    /** @var array<string, bool> brand + media id => is a library image of that brand, for this request */
    private array $owned = [];

    public function __construct()
    {
        $environment = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 50]);
        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new TableExtension);
        $environment->addEventListener(DocumentParsedEvent::class, $this->rewriteImages(...));

        $this->converter = new MarkdownConverter($environment);

        $plain = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 50]);
        $plain->addExtension(new CommonMarkCoreExtension);
        $this->parser = new MarkdownParser($plain);
    }

    public function toHtml(string $markdown, string $brandId): string
    {
        $this->brandId = $brandId;

        return $this->converter->convert($markdown)->getContent();
    }

    /**
     * The unique ids (lower-case, as the library stores them) of every
     * `media:` image in `$markdown`.
     *
     * @return list<string>
     */
    public function mediaIds(string $markdown): array
    {
        $ids = [];

        foreach ($this->parser->parse($markdown)->iterator() as $node) {
            if ($node instanceof Image && preg_match(self::MEDIA_URL, $node->getUrl(), $match) === 1) {
                $ids[strtolower($match[1])] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * The importer's: `](image:<name>)` becomes `](media:<ulid>)` for every
     * name it uploaded; other placeholders stay as they are.
     *
     * @param  array<string, string>  $mediaIdByName
     */
    public static function replaceImagePlaceholders(string $markdown, array $mediaIdByName): string
    {
        return (string) preg_replace_callback(
            self::IMAGE_PLACEHOLDER,
            static fn (array $m): string => isset($mediaIdByName[$m[1]]) ? "](media:{$mediaIdByName[$m[1]]})" : $m[0],
            $markdown,
        );
    }

    private function rewriteImages(DocumentParsedEvent $event): void
    {
        $images = [];
        $plain = [];

        foreach ($event->getDocument()->iterator() as $node) {
            if (! $node instanceof Image) {
                continue;
            }

            if (! str_starts_with(strtolower($node->getUrl()), 'media:')) {
                // Only https images stay (imported help may hold them); data:, http: and relative sources become their alt text.
                if (! str_starts_with(strtolower($node->getUrl()), 'https://')) {
                    $plain[] = $node;
                }

                continue;
            }

            // A malformed id (no ULID) is kept with a null id: it renders as its alt text.
            $images[] = [$node, preg_match(self::MEDIA_URL, $node->getUrl(), $match) === 1 ? strtolower($match[1]) : null];
        }

        foreach ($plain as $image) {
            $image->replaceWith(new Text($this->altOf($image)));
        }

        if ($images === []) {
            return;
        }

        $library = app(MediaLibrary::class);
        $library->preload(array_values(array_filter(array_map(static fn (array $pair): ?string => $pair[1], $images))));

        foreach ($images as [$image, $mediaId]) {
            $reference = $mediaId !== null && $this->owns($library, $mediaId) ? $library->referenceFor($mediaId, null, false) : null;

            if ($reference === null) {
                $image->replaceWith(new Text($this->altOf($image)));

                continue;
            }

            $image->setUrl($reference['url']);
            $image->data->set('attributes', ['loading' => 'lazy']);
        }
    }

    private function owns(MediaLibrary $library, string $mediaId): bool
    {
        return $this->owned[$this->brandId.$mediaId] ??= $library->isLibraryImageOf($mediaId, $this->brandId);
    }

    private function altOf(Image $image): string
    {
        $text = '';

        foreach ($image->iterator() as $child) {
            if ($child instanceof Text || $child instanceof Code) {
                $text .= $child->getLiteral();
            } elseif ($child instanceof Newline) {
                $text .= ' ';
            }
        }

        return $text;
    }
}
