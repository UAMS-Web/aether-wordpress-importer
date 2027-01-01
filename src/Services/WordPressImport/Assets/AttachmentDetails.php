<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets;

use SimpleXMLElement;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * The WordPress title and page address of each file in an export, found by the file's address.
 *
 * A link names a document by its address alone. An import replaces what an asset's record held,
 * so one that does not know these leaves the title the site read from the file (#1362).
 */
final class AttachmentDetails
{
    /**
     * The title and page address of each attachment, by the key of its file's address.
     *
     * @var array<string, array{title: string, page: string}>
     */
    private array $details = [];

    /**
     * Read the attachments.
     *
     * @param  array<int|string, mixed>  $attachments  The export's attachment elements
     */
    public function __construct(
        array $attachments
    ) {
        foreach ($attachments as $attachment) {
            if (! $attachment instanceof SimpleXMLElement) {
                continue;
            }

            $this->details[self::key(XpathHelper::getStringValue($attachment, 'wp:attachment_url'))] ??= [
                'title' => XpathHelper::attachmentTitle($attachment),
                'page' => \trim((string) $attachment->link),
            ];
        }

        // An attachment with no file has no address to be found by
        unset($this->details['']);
    }

    /**
     * Get the title WordPress has for a file.
     *
     * @param  string  $url  The address of the file, or of a smaller size of an image
     * @return ?string The title, or null when the export has none for it
     */
    public function title(
        string $url
    ): ?string {
        $title = $this->find($url)['title'] ?? '';

        return $title === '' ? null : $title;
    }

    /**
     * Get the address of the page WordPress has for a file.
     *
     * @param  string  $url  The address of the file, or of a smaller size of an image
     * @return ?string The address, or null when the export has none for it
     */
    public function pageUrl(
        string $url
    ): ?string {
        $page = $this->find($url)['page'] ?? '';

        return $page === '' ? null : $page;
    }

    /**
     * Find the attachment an address belongs to.
     *
     * @param  string  $url  The address
     * @return ?array{title: string, page: string} Its details, or null when the export does not hold it
     */
    private function find(
        string $url
    ): ?array {
        // A file whose own name ends like a size, such as `plan-800x600.jpg`, comes first
        return $this->details[self::key($url)]
            ?? $this->details[self::key(AssetUtils::normalizeWordPressImageUrl($url))]
            ?? null;
    }

    /**
     * Reduce an address to what identifies the file: links differ in scheme and in encoding.
     *
     * @param  string  $url  The address
     * @return string The key, which is empty for an address with no host and path
     */
    private static function key(
        string $url
    ): string {
        $parts = \parse_url(\trim($url));

        return isset($parts['host'], $parts['path'])
            ? \strtolower($parts['host']).\rawurldecode($parts['path'])
            : '';
    }
}
