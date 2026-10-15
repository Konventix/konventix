<?php

declare(strict_types=1);

namespace Konventix\Faq\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Data\FaqImageData;
use Konventix\Platform\Actions\StoreMediaUpload;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Media\MediaLibrary;

/**
 * The token API's image half of a question upsert. `decode()` validates every
 * file before anything is written; `store()` puts each into the brand's media
 * library once per (entry reference, name), so a re-run answers the earlier id.
 */
final class FaqImageUploads
{
    private const int MAX_BYTES = 10 * 1024 * 1024;

    private const array MIME_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** The id a dry run reports for an image it did not store. */
    public const string DRY_RUN_ID = '00000000000000000000000000';

    public function __construct(
        private readonly ExternalReferences $references,
        private readonly StoreMediaUpload $uploads,
        private readonly MediaLibrary $library,
    ) {}

    /**
     * @param  list<FaqImageData>  $images
     * @return list<array{name: string, bytes: string, mime: string, alt: ?string}>
     *
     * @throws ValidationException
     */
    public function decode(array $images): array
    {
        $errors = [];
        $decoded = [];
        $seen = [];

        foreach ($images as $i => $image) {
            if (isset($seen[$image->name])) {
                $errors["images.{$i}.name"] = __('Image names must be unique within one question.');

                continue;
            }

            $seen[$image->name] = true;
            $bytes = base64_decode($image->contentBase64, true);

            if ($bytes === false || $bytes === '') {
                $errors["images.{$i}.contentBase64"] = __('The image is not valid base64.');

                continue;
            }

            if (strlen($bytes) > self::MAX_BYTES) {
                $errors["images.{$i}.contentBase64"] = __('The image is larger than 10 MiB.');

                continue;
            }

            $info = @getimagesizefromstring($bytes);

            if (! is_array($info) || ! in_array($info['mime'], self::MIME_TYPES, true)) {
                $errors["images.{$i}.contentBase64"] = __('The file must be a JPEG, PNG, GIF or WebP image.');

                continue;
            }

            $decoded[] = ['name' => $image->name, 'bytes' => $bytes, 'mime' => $info['mime'], 'alt' => $image->alt];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $decoded;
    }

    /**
     * @param  list<array{name: string, bytes: string, mime: string, alt: ?string}>  $decoded
     * @return array<string, string> media id by image name
     *
     * @throws ValidationException
     */
    public function store(string $brandId, string $entryReference, array $decoded, bool $dryRun): array
    {
        $ids = [];

        foreach ($decoded as $i => $image) {
            $reference = "{$entryReference}#{$image['name']}";
            $found = $this->references->find('faq', 'faq.image', $reference, $brandId);

            if ($found !== null) {
                if (! $this->library->isLibraryImageOf($found, $brandId)) {
                    throw ValidationException::withMessages(["images.{$i}.name" => __('This image was stored earlier and has since been deleted. Use a new image name.')]);
                }

                $ids[$image['name']] = $found;

                continue;
            }

            if ($dryRun) {
                $ids[$image['name']] = self::DRY_RUN_ID;

                continue;
            }

            $path = (string) tempnam(sys_get_temp_dir(), 'faq');

            try {
                file_put_contents($path, $image['bytes']);
                $item = $this->uploads->handle($brandId, new UploadedFile($path, $image['name'], $image['mime'], null, true), $image['alt'], null);
            } finally {
                @unlink($path);
            }

            $this->references->record('faq', 'faq.image', $reference, $brandId, (string) $item->getKey());
            $ids[$image['name']] = (string) $item->getKey();
        }

        return $ids;
    }
}
