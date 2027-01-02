<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use Statamic\Assets\Asset;
use Statamic\Facades\Asset as AssetFacade;

/**
 * Keeps the details of an image that an import replaces without knowing what WordPress has for it (#1357).
 *
 * An overwrite drops an image's details, so that the import writes its own. Some fields are
 * converted without the export's attachments, and an image in one is then found by its
 * address alone: nothing says what its alternative text is, and every entry that shows the
 * image would lose it. Such an image gets back the details it had.
 *
 * When the same import reaches the image again, this time with its attachment, the details that
 * were given back are taken away first, so that none of them outlives a value WordPress dropped.
 */
final class UnreadImageDetails
{
    /**
     * The details that come from an image's attachment.
     */
    private const array FIELDS = [
        'alt',
        'caption',
        'creator',
        'exempt_from_alt',
        'title',
        'wordpress_attachment_page_url',
    ];

    /**
     * What each detail given back took the place of, by asset id, with null for one that was absent.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $replaced = [];

    /**
     * Read the details of an image before it is replaced.
     *
     * @param  mixed  $asset  The image, or anything else when there is none
     * @return array<string, mixed> The details it has
     */
    public static function of(mixed $asset): array
    {
        $details = [];

        if (! $asset instanceof Asset) {
            return $details;
        }

        foreach (self::FIELDS as $field) {
            $value = $asset->get($field);

            if ($value !== null) {
                $details[$field] = $value;
            }
        }

        return $details;
    }

    /**
     * Give a replaced image the details it had.
     *
     * @param  string  $id  The asset id
     * @param  array<string, mixed>  $details  The details, as read before it was replaced
     */
    public function keep(string $id, array $details): void
    {
        $asset = AssetFacade::find($id);

        if (! $asset instanceof Asset) {
            return;
        }

        $changed = false;

        foreach ($details as $field => $value) {
            $now = $asset->get($field);

            if ($now === $value) {
                continue;
            }

            $this->replaced[$id][$field] = $now;
            $asset->set($field, $value);
            $changed = true;
        }

        if ($changed) {
            $asset->save();
        }
    }

    /**
     * Take back the details an image was given, before this import writes the ones it read.
     *
     * @param  string  $id  The asset id
     */
    public function drop(string $id): void
    {
        $replaced = $this->replaced[$id] ?? [];
        unset($this->replaced[$id]);
        $asset = $replaced === [] ? null : AssetFacade::find($id);

        if (! $asset instanceof Asset) {
            return;
        }

        foreach ($replaced as $field => $value) {
            if ($value === null) {
                $asset->remove($field);
            } else {
                $asset->set($field, $value);
            }
        }

        $asset->save();
    }
}
