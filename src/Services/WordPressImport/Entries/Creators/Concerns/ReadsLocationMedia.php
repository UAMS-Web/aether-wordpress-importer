<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns;

use SimpleXMLElement;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Reads a location's images, portals and interpreter languages from its post meta.
 *
 * Part of {@see LocationEntryCreator}, split out so that each file's mutation run
 * fits the CI limit (#903). The methods run on the creator and use its properties.
 */
trait ReadsLocationMedia
{
    /**
     * Import a location's images into the `images` container.
     *
     * `_thumbnail_id` becomes `featured_image` and `location_wayfinding_photo` becomes
     * `wayfinding_image`, each one attachment id; `location_photo_gallery`, a serialized
     * list of attachment ids, becomes `gallery_image` in its stored order. An attachment
     * that does not import is reported by id.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @param  string  $site  The Statamic site handle
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output
     * @param  string  $link  The location's WordPress URL, for log context
     * @return array{data: array<string, string|list<string>>, unreadable: list<string>} The image fields, and a description of each image left out
     */
    private function images(
        array $meta,
        string $site,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        string $link
    ): array {
        $data = [];
        $unreadable = [];
        $import = function (string $id, string $description) use ($xmlParser, $site, $assetImporter, $output, $link, &$unreadable): ?string {
            $path = FileProcessor::importFileFromAttachmentWithDisabledUploadHandling(
                $id,
                $xmlParser->getAttachments(),
                $site,
                $assetImporter,
                $output,
                'images',
                $description,
                'LocationEntryCreator::images',
                $link
            );

            // With uploads off the path is the attachment URL, which is never blank; the blank
            // check guards an asset importer that answers an empty path
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if ($path === null || $path === '') {
                $unreadable[] = "{$description}: attachment {$id} was not imported";

                return null;
            }

            return $path;
        };

        // The two single images
        foreach (['_thumbnail_id' => ['featured_image', 'featured image'], 'location_wayfinding_photo' => ['wayfinding_image', 'wayfinding photo']] as $key => [$handle, $description]) {
            $id = trim($meta[$key] ?? '');

            if ($id === '' || $id === '0') {
                continue;
            }

            $path = $import($id, $description);

            if ($path !== null) {
                $data[$handle] = $path;
            }
        }

        // The gallery, in its stored order
        $stored = trim($meta['location_photo_gallery'] ?? '');

        if ($stored === '') {
            return ['data' => $data, 'unreadable' => $unreadable];
        }

        $ids = @unserialize($stored, ['allowed_classes' => false]);

        if (! \is_array($ids)) {
            $unreadable[] = "location_photo_gallery: '{$stored}' is not a list of attachment ids";

            return ['data' => $data, 'unreadable' => $unreadable];
        }

        $gallery = [];

        foreach ($ids as $id) {
            $id = \is_int($id) || \is_string($id) ? trim((string) $id) : '';

            if (! ctype_digit($id)) {
                $unreadable[] = 'location_photo_gallery: '.var_export($id, true).' is not an attachment id';

                continue;
            }

            $path = $import($id, 'gallery image');

            // Paths are URLs or asset paths, which no loose comparison equates when they differ
            // @pest-mutate-ignore: TrueToFalse
            if ($path !== null && ! \in_array($path, $gallery, true)) {
                $gallery[] = $path;
            }
        }

        if ($gallery !== []) {
            $data['gallery_image'] = $gallery;
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Describe each export `portal` term by its `portal_url` and `portal_content`, so a
     * portal the host lacks can be added from its report (wordpress-importer#45).
     *
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @return array<string, string> The descriptions, keyed `portal:{slug}`
     */
    private function portalDetails(
        XmlParser $xmlParser
    ): array {
        $key = spl_object_id($xmlParser);

        // A new parser is a new export, so the details read from the last one are dropped
        if (isset($this->portalDetails[$key])) {
            return $this->portalDetails[$key];
        }

        $details = [];

        foreach ($xmlParser->getTerms() as $term) {
            if (! $term instanceof SimpleXMLElement || XpathHelper::getStringValue($term, 'wp:term_taxonomy') !== 'portal') {
                continue;
            }

            // Read the two term fields a curator needs to add the portal
            $values = [];

            $termMeta = $term->xpath('wp:termmeta');

            foreach (\is_array($termMeta) ? $termMeta : [] as $meta) {
                $name = XpathHelper::getStringValue($meta, 'wp:meta_key');

                if ($name === 'portal_url' || $name === 'portal_content') {
                    // The replacement fails only on invalid UTF-8, which a parsed export cannot hold
                    // @pest-mutate-ignore: RemoveStringCast
                    $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags(XpathHelper::getStringValue($meta, 'wp:meta_value'))));

                    if ($value !== '') {
                        $values[$name] = mb_strlen($value) > 120 ? mb_substr($value, 0, 117).'...' : $value;
                    }
                }
            }

            $described = [];

            foreach (['portal_url', 'portal_content'] as $name) {
                if (isset($values[$name])) {
                    $described[] = "{$name} '{$values[$name]}'";
                }
            }

            if ($described !== []) {
                $details['portal:'.XpathHelper::getStringValue($term, 'wp:term_slug')] = implode(', ', $described);
            }
        }

        $this->portalDetails = [$key => $details];

        return $details;
    }

    /**
     * Collect a location's interpreter languages: its `language` terms, then any term id
     * in `location_interpreter_languages` that they do not already name.
     *
     * @param  list<array{taxonomy: string, slug: string, name: string}>  $categories  The location's `<category>` elements
     * @param  string  $value  The stored `location_interpreter_languages` value
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @return array{terms: list<array{slug: string, name: string}>, unreadable: list<string>} The terms in order, and a description of each value left out
     */
    private function languages(
        array $categories,
        string $value,
        XmlParser $xmlParser
    ): array {
        $terms = [];
        $unreadable = [];

        foreach ($categories as $category) {
            if ($category['taxonomy'] === 'language') {
                $terms[$category['slug']] = ['slug' => $category['slug'], 'name' => $category['name']];
            }
        }

        if (trim($value) === '') {
            return ['terms' => array_values($terms), 'unreadable' => []];
        }

        // The ACF field keeps a serialized list of term ids, or one bare id
        $ids = ctype_digit(trim($value)) ? [trim($value)] : @unserialize($value, ['allowed_classes' => false]);

        if (! \is_array($ids)) {
            return ['terms' => array_values($terms), 'unreadable' => ["location_interpreter_languages: '{$value}' is not a list of term ids"]];
        }

        $defined = $this->exportTerms($xmlParser, 'language');

        foreach ($ids as $id) {
            // A numeric string key is stored as an integer, so the cast only states the type
            // @pest-mutate-ignore: RemoveStringCast
            $term = (\is_int($id) || \is_string($id)) ? ($defined[(string) $id] ?? null) : null;

            if ($term === null) {
                $unreadable[] = 'location_interpreter_languages: term '.var_export($id, true).' is not in the export';

                continue;
            }

            $terms[$term['slug']] ??= $term;
        }

        return ['terms' => array_values($terms), 'unreadable' => $unreadable];
    }
}
