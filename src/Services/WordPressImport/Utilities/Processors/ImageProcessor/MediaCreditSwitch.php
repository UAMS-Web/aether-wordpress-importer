<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Processors\ImageProcessor;

use Statamic\Facades\Fieldset;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;

/**
 * Finds out whether a set or block of the site has the switch that prints a picture's
 * credit (#1428).
 *
 * The switch is on for a new picture, and a form fills a value that is missing when an
 * editor saves. An imported picture therefore has to say that its credit is off, as
 * WordPress prints none.
 */
class MediaCreditSwitch implements ImageProcessingStepInterface
{
    /**
     * The handle of the switch.
     */
    public const string FIELD = 'display_media_credit';

    /**
     * The fieldset of the site's gallery block.
     */
    public const string GALLERY_BLOCK = 'aether-page-builder::uamsweb_block_gallery';

    /**
     * The fieldset of the site's image set.
     */
    private const string IMAGE_SET = 'aether-page-builder::uamsweb_set_image';

    /**
     * Turns the credit off in the context, where the site's image set has the switch.
     *
     * @param  array<int|string, mixed>  $context  Processing context
     * @param  string  $site  Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing images
     * @param  OutputInterface  $output  Console output
     * @param  array<int|string, mixed>  $attachments  Array of SimpleXMLElement attachment objects
     * @param  ?string  $pageSlug  Page slug for context (optional)
     * @return array<int|string, mixed> The context, with the switch off where the set has it
     */
    public function process(
        array $context,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $attachments = [],
        ?string $pageSlug = null
    ): array {
        if (self::isIn(self::IMAGE_SET)) {
            $context[self::FIELD] = false;
        }

        return $context;
    }

    /**
     * Whether a fieldset of the site has the switch.
     *
     * @param  string  $fieldset  The fieldset's handle
     */
    public static function isIn(
        string $fieldset
    ): bool {
        // Looking for a fieldset of an add-on the site lacks throws, so ask first whether it is there
        return Fieldset::exists($fieldset)
            && Fieldset::findOrFail($fieldset)->hasField(self::FIELD) === true;
    }
}
