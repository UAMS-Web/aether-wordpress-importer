<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor;

use DOMElement;
use Statamic\Facades\Fieldset;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;

/**
 * Reads the width WordPress prints an image at (#1420), for a site whose image
 * set has a place for it.
 */
class DisplayWidthExtractor implements ImageProcessingStepInterface
{
    /**
     * The fieldset of the site's image set.
     */
    private const string IMAGE_SET = 'aether-page-builder::uamsweb_set_image';

    /**
     * Adds the width to the context.
     *
     * @param  array<int|string, mixed>  $context  Processing context with 'img' (the <img> DOMElement) and 'src'
     * @param  string  $site  Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing images
     * @param  OutputInterface  $output  Console output
     * @param  array<int|string, mixed>  $attachments  Array of SimpleXMLElement attachment objects
     * @param  ?string  $pageSlug  Page slug for context (optional)
     * @return array<int|string, mixed> The context, with 'width' where there is one to store
     */
    public function process(
        array $context,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        ?string $pageSlug = null
    ): array {
        $img = $context['img'] ?? null;

        // An earlier step found no image
        if (! $img instanceof DOMElement) {
            return $context;
        }

        $width = (int) \round((float) self::statedWidth($img));

        // Write only to a set that has the field. Looking for a set of an add-on the site
        // lacks throws, so ask first whether it is there
        if (
            $width > 0
            && Fieldset::exists(self::IMAGE_SET)
            && Fieldset::find(self::IMAGE_SET)?->hasField('width') === true
        ) {
            $context['width'] = $width;
        }

        return $context;
    }

    /**
     * The width in pixels WordPress states for an image: in its style, else in its
     * `width` attribute, else in the name of a smaller copy, such as
     * `photo-300x200.jpg`. Each one outranks the next, as in a browser.
     *
     * @param  DOMElement  $img  The <img> element
     * @return ?string The width, or null where none is stated in pixels
     */
    private static function statedWidth(
        DOMElement $img
    ): ?string {
        // A width in the style counts even when it is not in pixels, such as `100%`
        if (\preg_match('/(?:^|;)\s*width\s*:\s*([^;]*)/i', $img->getAttribute('style'), $style) === 1) {
            return self::pixels($style[1]);
        }

        if ($img->hasAttribute('width')) {
            return self::pixels($img->getAttribute('width'));
        }

        return \preg_match('/-(\d+)x\d+\.\w+$/', $img->getAttribute('src'), $copy) === 1
            ? $copy[1]
            : null;
    }

    /**
     * The number of pixels in a width such as `417px` or `300`.
     *
     * @param  string  $width  The width
     * @return ?string The pixels, or null for another unit
     */
    private static function pixels(
        string $width
    ): ?string {
        return \preg_match('/^\s*(\d+(?:\.\d+)?)\s*(?:px)?\s*(?:!important\s*)?$/i', $width, $number) === 1
            ? $number[1]
            : null;
    }
}
