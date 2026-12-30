<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Facades\Log;
use SimpleXMLElement;

/**
 * Reports a page section that was imported without the image it needs.
 *
 * The section's text is kept, so nothing written is lost. Its template shows it
 * only with an image, so it stays hidden until an editor adds one (#1304).
 */
class SectionWithoutImageReporter
{
    /**
     * Report one section, in the run's summary and in the log.
     *
     * @param  string  $block  The WordPress block name, such as `acf/text-stacked`
     * @param  string  $site  The site the page is imported into
     * @param  string  $heading  The section's heading, empty when it has none
     * @param  string  $imageId  The attachment id WordPress names, empty when it names none
     * @param  array<int|string, mixed>  $attachments  The export's attachments
     */
    public static function report(
        string $block,
        string $site,
        string $heading,
        string $imageId,
        array $attachments
    ): void {
        $warning = [
            'site' => $site,
            'post_id' => ProcessingContext::getWordPressPostId(),
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'block' => $block,
            'heading' => $heading,
            'image_id' => $imageId,
            'image_url' => self::imageUrl($imageId, $attachments),
            'reason' => $imageId === ''
                ? 'WordPress names no image for this section. Its text was imported, and the section stays hidden until an editor adds an image.'
                : 'The image of this section could not be imported. Its text was imported, and the section stays hidden until an editor adds an image.',
        ];

        ImportWarningManager::addWarning('content', 'section_kept_without_image', $warning);

        Log::warning('SectionWithoutImageReporter::report: Imported a section without its image', $warning);
    }

    /**
     * The address the export gives an attachment.
     *
     * @param  string  $imageId  The attachment id
     * @param  array<int|string, mixed>  $attachments  The export's attachments
     * @return ?string The address, or null when the export does not carry the attachment
     */
    private static function imageUrl(string $imageId, array $attachments): ?string
    {
        foreach ($attachments as $attachment) {
            if (
                $attachment instanceof SimpleXMLElement
                && XpathHelper::getStringValue($attachment, 'wp:post_id') === $imageId
            ) {
                return XpathHelper::getStringValue($attachment, 'wp:attachment_url');
            }
        }

        return null;
    }
}
