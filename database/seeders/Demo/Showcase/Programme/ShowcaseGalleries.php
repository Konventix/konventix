<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Closure;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Gallery\Actions\CreateGallery;
use Konventix\Gallery\Actions\PublishGallery;
use Konventix\Gallery\Actions\ReorderGalleryImages;
use Konventix\Gallery\Actions\UpdateGallery;
use Konventix\Gallery\Actions\UpdateGalleryImage;
use Konventix\Gallery\Actions\UploadGalleryImage;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Jobs\ProcessGalleryImage;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Enums\CommentMode;

/**
 * The brand's photo galleries (Gallery, ADR-0077), one per kind STORY.md
 * names:
 *
 * - Rückblick: published, public, comments open, with captions and alt
 *   texts on six drawn photos, a cover image and comment threads on three of
 *   them, so the ended-event section on the event page and the gallery
 *   blocks render.
 * - Archiv: published for members only, comments premoderated (one waits in
 *   the moderation queue).
 * - Live: a draft for the event's participants, not yet published.
 *
 * The photos are drawn ({@see ShowcasePhotos}) and pushed through the real
 * upload Action; each is processed in this process
 * (`ProcessGalleryImage::dispatchSync`) because publishing refuses a gallery
 * without a ready image, and the queued copy the upload dispatches finds the
 * image ready and does nothing. Everything runs in `Aftermath`, after the
 * orchestrator closed the event: the galleries are made once the doors are
 * shut, which is also when the real photos would be.
 */
final class ShowcaseGalleries
{
    public function __construct(
        private readonly ShowcasePhotos $photos,
        private readonly ShowcaseComments $comments,
    ) {}

    public function aftermath(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Concluded => $this->retrospective($context, $showcase),
            ShowcaseStage::Archived => $this->membersOnly($context, $showcase),
            ShowcaseStage::Live => $this->draft($context, $showcase),
            default => null,
        };
    }

    private function retrospective(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $gallery = $this->create($context, $showcase, 'impressionen-rueckblick', 'Impressionen: Demo-LAN Rückblick', 'Aufbau, Turnierfinale und Siegerehrung in sechs Bildern.', GalleryVisibility::Public, CommentMode::Open);

        if ($gallery === null) {
            return;
        }

        $images = $this->upload($context, $gallery, [
            ['Aufbau am Freitagmorgen', 'Aufbau am Freitagmorgen: Die Tischreihen stehen.', 'Leere Halle mit aufgereihten Tischen und Kabeltrommeln'],
            ['Volle Reihen am Abend', 'Volle Reihen am Abend: Fast jeder Platz ist belegt.', 'Zwei Tischreihen mit leuchtenden Monitoren und Spielenden davor'],
            ['Das CS2-Finale', 'Das CS2-Finale auf der großen Bühne.', 'Zwei Teams spielen das Finale vor Publikum auf der Bühne'],
            ['Pizza-Pause', 'Pizza-Pause an der Kaffeebar.', 'Menschen stehen mit Pizzastücken an der Kaffeebar'],
            ['Siegerehrung', null, 'Das Siegerteam hält Pokale in die Höhe'],
            ['Abbau', 'Abbau: Viele Hände, schnelles Ende.', 'Helfende tragen Tische und Kabeltrommeln aus der Halle'],
        ], [37, 99, 235]);

        // The cover is the final: the picture people want to see first.
        $cover = $images[2];
        $context->as('gallery')->dispatch(UpdateGallery::class, $gallery->refresh(), new GalleryInput(
            name: $gallery->name,
            slug: $gallery->slug,
            description: $gallery->description,
            eventId: $gallery->event_id,
            visibility: $gallery->visibility,
            commentMode: $gallery->comment_mode,
            coverImageId: (string) $cover->getKey(),
        ));
        $context->as('gallery')->dispatch(PublishGallery::class, $gallery->refresh());

        $this->threads($context, $showcase, $images);
    }

    private function membersOnly(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $gallery = $this->create($context, $showcase, 'erinnerungen-archiv', 'Erinnerungen: Demo-LAN Archiv', 'Drei Bilder von damals, nur für Mitglieder sichtbar.', GalleryVisibility::Members, CommentMode::Premoderated);

        if ($gallery === null) {
            return;
        }

        $images = $this->upload($context, $gallery, [
            ['Die Halle von damals', 'Die Halle von damals, noch mit weniger Plätzen.', 'Halle mit zwei Tischreihen und leuchtenden Monitoren'],
            ['Turnier auf der Bühne', 'Turnier auf der Bühne.', 'Zwei Teams spielen auf der Bühne'],
            ['Gruppenfoto', 'Gruppenfoto zum Abschluss.', 'Gruppenfoto der Teilnehmenden vor der Bühne'],
        ], [217, 70, 239]);

        $context->as('gallery')->dispatch(PublishGallery::class, $gallery->refresh());

        // Premoderated: the comment waits in the moderation queue until a
        // moderator lets it through.
        $subject = $this->comments->subject('gallery', 'image', (string) $images[0]->getKey(), (string) $gallery->brand_id);
        $this->at($context, $showcase, 3, fn () => $this->comments->post($context, $subject, $this->member($context, 9), 'Wahnsinn, wie klein die Halle damals noch war!'));
    }

    private function draft(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $prefix = 'live-'.$showcase->startsAt()->setTimezone(ShowcaseStage::TIMEZONE)->format('Ymd');
        $gallery = $this->create($context, $showcase, "{$prefix}-eindruecke", 'Eindrücke von der Demo-LAN Live', 'Noch ein Entwurf: Die ersten Bilder vom Wochenende, nur für Teilnehmende.', GalleryVisibility::Event, CommentMode::Open);

        if ($gallery === null) {
            return;
        }

        $this->upload($context, $gallery, [
            ['Aufbau', 'Aufbau am Freitag.', 'Tischreihen werden aufgebaut'],
            ['Erste Spiele', 'Die ersten Spiele laufen.', 'Spielende vor leuchtenden Monitoren'],
        ], [16, 185, 129]);
    }

    /**
     * Creates the gallery as a draft, or returns null when its slug exists
     * already (a repeated call adds nothing).
     */
    private function create(ShowcaseContext $context, ShowcaseEvent $showcase, string $slug, string $name, string $description, GalleryVisibility $visibility, CommentMode $mode): ?Gallery
    {
        if (Gallery::query()->where('slug', $slug)->exists()) {
            return null;
        }

        /** @var Gallery */
        return $context->as('gallery')->dispatch(CreateGallery::class, (string) $context->brand()->getKey(), new GalleryInput(
            name: $name,
            slug: $slug,
            description: $description,
            eventId: (string) $showcase->event->getKey(),
            visibility: $visibility,
            commentMode: $mode,
        ));
    }

    /**
     * Uploads one drawn photo per definition, processes it, sets its caption
     * and alt text and fixes the order. Returns the images in that order.
     *
     * @param  list<array{0: string, 1: string|null, 2: string}>  $definitions  title on the photo, caption, alt text
     * @param  array{int, int, int}  $accent
     * @return list<GalleryImage>
     */
    private function upload(ShowcaseContext $context, Gallery $gallery, array $definitions, array $accent): array
    {
        $images = [];

        foreach ($definitions as $index => [$title, $caption, $alt]) {
            $file = $this->photos->make('demo-'.($index + 1).'.jpg', $title, $accent, $index);

            /** @var GalleryImage $image */
            $image = $context->as('gallery')->dispatch(UploadGalleryImage::class, $gallery, $file, null);
            @unlink($file->getPathname());

            ProcessGalleryImage::dispatchSync((string) $image->getKey());
            $context->as('gallery')->dispatch(UpdateGalleryImage::class, $image->refresh(), $caption, $alt);

            $images[] = $image;
        }

        $context->as('gallery')->dispatch(ReorderGalleryImages::class, $gallery, array_map(
            fn (GalleryImage $image): string => (string) $image->getKey(),
            $images,
        ));

        return $images;
    }

    /**
     * Comments under three of the six photos: a thank-you with a reply from
     * the organizers, a question, and a short remark.
     *
     * @param  list<GalleryImage>  $images
     */
    private function threads(ShowcaseContext $context, ShowcaseEvent $showcase, array $images): void
    {
        $brandId = (string) $context->brand()->getKey();
        $editor = $this->member($context, 1);

        $final = $this->comments->subject('gallery', 'image', (string) $images[2]->getKey(), $brandId);
        $first = $this->at($context, $showcase, 1, fn () => $this->comments->post($context, $final, $this->member($context, 21), 'Was für ein Finale! Die letzte Runde war nichts für schwache Nerven.'));
        $this->at($context, $showcase, 2, fn () => $this->comments->post($context, $final, $context->persona(Persona::David), 'Wir sind knapp unterlegen, aber es hat riesig Spaß gemacht.', $first));
        $this->at($context, $showcase, 3, fn () => $this->comments->post($context, $final, $editor, 'Danke euch beiden! Das Finale gibt es auch als Mitschnitt, wir melden uns.', $first));

        $pizza = $this->comments->subject('gallery', 'image', (string) $images[3]->getKey(), $brandId);
        $question = $this->at($context, $showcase, 4, fn () => $this->comments->post($context, $pizza, $this->member($context, 44), 'Welche Pizza war das? Die sah richtig gut aus.'));
        $this->at($context, $showcase, 5, fn () => $this->comments->post($context, $pizza, $editor, 'Salami und Margherita von der Bäckerei um die Ecke.', $question));

        $teardown = $this->comments->subject('gallery', 'image', (string) $images[5]->getKey(), $brandId);
        $this->at($context, $showcase, 6, fn () => $this->comments->post($context, $teardown, $context->persona(Persona::Clara), 'Beim Abbau war ich dabei. Nächstes Mal bringe ich Handschuhe mit.'));
    }

    private function member(ShowcaseContext $context, int $number): User
    {
        return $context->members()->values()->get($number - 1) ?? $context->members()->firstOrFail();
    }

    /**
     * Runs `$callback` `$hours` after the Aftermath moment of a past event;
     * on the real clock for any other.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function at(ShowcaseContext $context, ShowcaseEvent $showcase, int $hours, Closure $callback): mixed
    {
        return $context->clock()->at($showcase->momentFor(ShowcasePhase::Aftermath)?->addHours($hours), $callback);
    }
}
