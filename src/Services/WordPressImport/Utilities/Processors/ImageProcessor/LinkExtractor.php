<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor;

use DOMElement;
use Illuminate\Support\Str;
use Statamic\Facades\Fieldset;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileReference;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Keeps the link around an image, for the image set to hold (#1406).
 *
 * A link to the image's own file, which WordPress adds to show it larger, is not
 * kept. A link the site's image set has no field for is named in the run's summary,
 * and so is one that nothing names, which the site prints without its link.
 */
final class LinkExtractor implements ImageProcessingStepInterface
{
    /**
     * The fieldset of the image set, which a site can override.
     */
    public const string FIELDSET = 'aether-page-builder::uamsweb_set_image';

    /**
     * Adds the link around the image to the context, as the values of the set's fields.
     *
     * @param  array<int|string, mixed>  $context  The context with 'img', 'imgAlt', 'attachmentAlt' and 'imagePath'
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing a linked file
     * @param  OutputInterface  $output  Console output for logging
     * @param  array<int|string, mixed>  $attachments  Array of SimpleXMLElement attachment objects
     * @param  ?string  $pageSlug  The page slug for logging
     * @return array<int|string, mixed> The updated context, with 'link' when the image has one to keep
     */
    public function process(
        array $context,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        ?string $pageSlug = null
    ): array {
        $image = $context['img'] ?? null;
        $imagePath = $context['imagePath'] ?? null;

        if (! $image instanceof DOMElement || ! \is_string($imagePath)) {
            return $context;
        }

        $link = self::linkAround($image);

        if (! $link instanceof DOMElement) {
            return $context;
        }

        $address = \trim($link->getAttribute('href'));

        if ($address === '' || self::opensOwnFile($link, $address, $image->getAttribute('src'), $imagePath)) {
            return $context;
        }

        // Read before the address is converted, so a link the site cannot hold imports no file
        if (Fieldset::find(self::FIELDSET)?->fields()->all()->has('link_url') !== true) {
            self::report('picture_links_not_kept', $address, 'the image set of the site has no link field, so the picture is imported without its link');

            return $context;
        }

        $values = ['link_url' => self::fieldValue($address, $site, $assetImporter, $output)];

        if (\strtolower($link->getAttribute('target')) === '_blank') {
            $values['link_target'] = true;
        }

        // The alternative text names the link. Without one, take the name WordPress prints.
        if (($context['imgAlt'] ?? '') === '' && ($context['attachmentAlt'] ?? '') === '') {
            $name = self::nameOf($link, $image);

            if ($name === '') {
                self::report('picture_links_without_name', $address, 'neither the picture nor its link has a text that says where the link goes, so the page shows the picture without its link until one is added');
            } else {
                $values['link_description'] = $name;
            }
        }

        $context['link'] = $values;

        return $context;
    }

    /**
     * The image inside a copy of the link around it, for an image about to be taken out of that link.
     *
     * @param  DOMElement  $image  The `<img>`, or the `<figure>` that holds one
     * @return DOMElement The copy of the link, or the image itself when no link is around it
     */
    public static function withLink(
        DOMElement $image
    ): DOMElement {
        $link = self::linkAround($image)?->cloneNode(false);

        if (! $link instanceof DOMElement) {
            return $image;
        }

        $link->appendChild($image->cloneNode(true));

        return $link;
    }

    /**
     * The closest link around an element.
     *
     * @param  DOMElement  $element  The element
     * @return ?DOMElement The `<a>` with an address, or null when there is none
     */
    private static function linkAround(
        DOMElement $element
    ): ?DOMElement {
        $parent = $element->parentNode;

        while ($parent instanceof DOMElement && ($parent->tagName !== 'a' || ! $parent->hasAttribute('href'))) {
            $parent = $parent->parentNode;
        }

        return $parent instanceof DOMElement ? $parent : null;
    }

    /**
     * Whether a link opens the image's own file, or the page WordPress makes for that file.
     *
     * @param  DOMElement  $link  The link
     * @param  string  $address  Its address, which may already be that of the imported file
     * @param  string  $source  The address of the image
     * @param  string  $imagePath  The path of the imported image
     * @return bool True when the link only shows the image again
     */
    private static function opensOwnFile(
        DOMElement $link,
        string $address,
        string $source,
        string $imagePath
    ): bool {
        // WordPress marks a link to an image's own page with the image's ID
        if (\preg_match('/\bwp-att-\d/', $link->getAttribute('rel')) === 1) {
            return true;
        }

        $file = FileReference::split(FileReference::decode($address))[0];

        return \preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)$/i', $file) === 1
            && \in_array(self::fileName($file), [self::fileName(FileReference::split($source)[0]), self::fileName($imagePath)], true);
    }

    /**
     * The name of an image's file without what WordPress and the import add to it.
     *
     * @param  string  $path  A path or an address, without a query
     * @return string The name, without the month of its upload, the size and the extension
     */
    private static function fileName(
        string $path
    ): string {
        // The import writes some characters differently, such as a space or an accented letter
        return Str::of(\rawurldecode(\basename($path)))
            ->replaceMatches('/^\d{4}-\d{2}-|(?:-\d+x\d+|-scaled)?\.\w+$/', '')
            ->replaceMatches('/[^a-z0-9]+/i', '-')
            ->lower()
            ->toString();
    }

    /**
     * The value of the link field for an address.
     *
     * The links in text are converted before its images are read, and those of a page's
     * own blocks after, so the address can come in either form.
     *
     * @param  string  $address  The address, or the reference it was converted to
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing a linked file
     * @param  OutputInterface  $output  Console output for logging
     * @return string The value
     */
    private static function fieldValue(
        string $address,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output
    ): string {
        if (! \str_starts_with($address, EntryReference::TEXT) && ! \str_starts_with($address, FileReference::TEXT)) {
            return LinkProcessor::processLinkField(
                $address,
                $site,
                $assetImporter,
                $output,
                ProcessingContext::getStatamicEntryId(),
                ProcessingContext::getCollectionHandle()
            );
        }

        [$target, $ending] = FileReference::split($address);
        $value = \str_starts_with($address, FileReference::TEXT)
            ? FileReference::inLinkField($address)
            : EntryReference::inLinkField(\substr($target, \strlen(EntryReference::TEXT)), $ending);

        if ($value !== null) {
            return $value;
        }

        self::report('picture_links_not_kept', $address, 'a Link field of the site cannot hold an entry or file with a query or fragment, so the picture links to the entry or file without it');

        return \substr(FileReference::decode($target), \strlen('statamic://'));
    }

    /**
     * The name WordPress gives a link whose image has no alternative text.
     *
     * @param  DOMElement  $link  The link
     * @param  DOMElement  $image  The image
     * @return string The name, or an empty string when there is none
     */
    private static function nameOf(
        DOMElement $link,
        DOMElement $image
    ): string {
        foreach ([$link->getAttribute('aria-label'), $image->getAttribute('title'), $link->getAttribute('title')] as $name) {
            if (\trim($name) !== '') {
                return \trim($name);
            }
        }

        return '';
    }

    /**
     * Names a link in the run's summary.
     *
     * @param  string  $type  The kind of warning
     * @param  string  $address  The address of the link
     * @param  string  $consequence  What becomes of the link
     */
    private static function report(
        string $type,
        string $address,
        string $consequence
    ): void {
        ImportWarningManager::addWarning('content', $type, [
            'page_link' => ProcessingContext::getWordPressPageLink() ?? '',
            'url' => $address,
            'consequence' => $consequence,
        ]);
    }
}
