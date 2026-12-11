<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi;

use SimpleXMLElement;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Traits\WxrMaterializerXmlWriterTrait;
use XMLWriter;

/**
 * Renders attachment records from the migration API as the WXR `<item>` elements the asset
 * pipeline reads (#692).
 *
 * `AssetImporter::importImage()` finds an attachment among WXR items by its `wp:post_id` and
 * reads its URL, title, alt text and caption from the item. A record read outside a
 * materialized export, such as an image an options page names, is written through the same
 * item writer the materializer uses, so it reaches the importer in the shape an export gives it.
 */
final class ApiAttachmentElements
{
    use WxrMaterializerXmlWriterTrait;

    /**
     * The WXR namespace declarations the document carries, the materializer's own.
     *
     * @var array<string, string>
     */
    private const array NAMESPACES = WxrMaterializer::NAMESPACES;

    /**
     * Characters XML 1.0 cannot represent, which the item writer leaves out.
     */
    private const string ILLEGAL_CHARACTERS = WxrMaterializer::ILLEGAL_CHARACTERS;

    /**
     * The records as WXR items.
     *
     * @param  array<int|string, mixed>  $records  Attachment records, as `posts/attachment` serves them
     * @return list<SimpleXMLElement> One item per record that is an array
     */
    public function elements(
        array $records
    ): array {
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('rss');
        $writer->writeAttribute('version', '2.0');

        foreach (self::NAMESPACES as $attribute => $uri) {
            $writer->writeAttribute($attribute, $uri);
        }

        $writer->startElement('channel');

        foreach ($records as $record) {
            // A record that is not an array carries nothing to write
            if (\is_array($record)) {
                $this->writeItem($writer, $record);
            }
        }

        // Ending the document closes the channel and the rss elements
        $writer->endDocument();

        // The writer escapes every value and drops what XML cannot hold, so the document always
        // parses; were it ever not to, the constructor throws rather than answering no items
        $document = new SimpleXMLElement($writer->outputMemory());
        $elements = [];

        foreach ($document->channel->item as $item) {
            $elements[] = $item;
        }

        return $elements;
    }
}
