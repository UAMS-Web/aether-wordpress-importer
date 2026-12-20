<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries;

use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\PageBuilder\ContentRow;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HeadingDemoter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;

/**
 * Converts a Find-a-Doc post's body into the one content row of its entry's page builder
 * (wordpress-importer#6, #1035).
 *
 * Block and classic markup both convert through `ContentProcessor`, with the headings
 * demoted below the row's own. A body that converts to nothing, and an ACF block, which
 * has no Bard form, are reported.
 */
class PageContentImporter
{
    /**
     * Create the importer.
     *
     * @param  HeadingDemoter  $headingDemoter  Demotes the body's headings below the row's
     */
    public function __construct(
        private readonly HeadingDemoter $headingDemoter = new HeadingDemoter
    ) {}

    /**
     * Convert a post body.
     *
     * The entry's id and collection are set as the run's processing context, whether or not
     * there is a body, so links resolve against the entry.
     *
     * @param  string  $content  The post body
     * @param  ContentProcessor  $contentProcessor  Converts the body to Bard
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Imports the body's images and files
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  Parser instance, for the attachments
     * @param  string  $title  The entry's title, which heads the row
     * @param  string  $postId  The WordPress post id
     * @param  string  $link  The post's WordPress address
     * @param  array<string, mixed>  $data  The entry's values so far
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $entrySlug  The entry's slug, which heads the row of an entry with no title
     * @param  string  $entryId  The entry's id
     * @return array{data: array{page_builder?: list<array<string, mixed>>}, unreadable: list<string>} The `page_builder` value, when there is one, and what was left out
     */
    public function import(
        string $content,
        ContentProcessor $contentProcessor,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        XmlParser $xmlParser,
        string $title,
        string $postId,
        string $link,
        array $data,
        string $collectionHandle,
        string $entrySlug,
        string $entryId
    ): array {
        ProcessingContext::setStatamicEntryId($entryId);
        ProcessingContext::setCollectionHandle($collectionHandle);

        // An ACF block has no Bard form, and may be all the body holds, so it is read first
        $unreadable = [];

        if (preg_match_all('/<!--\s*wp:(acf\/[a-z0-9-]+)/', $content, $blocks) > 0) {
            $unreadable[] = 'content: ACF blocks are not imported for this collection ('.implode(', ', array_unique($blocks[1])).')';
        }

        // A body with no text and no media is empty, however much markup it holds
        if (HtmlTagStripper::strip($content) === '' && preg_match('/<(img|iframe|video|audio|embed|object)\b/i', $content) !== 1) {
            return ['data' => [], 'unreadable' => $unreadable];
        }

        $bard = $contentProcessor->process(
            $content,
            $site,
            $assetImporter,
            $output,
            $xmlParser,
            $title,
            $postId,
            $link,
            $xmlParser->getAttachments(),
            [],
            [],
            $data,
            $collectionHandle,
            $entrySlug,
            $entryId
        )['content'];

        if (! \is_array($bard) || $bard === []) {
            return ['data' => [], 'unreadable' => ['content: the page content converted to nothing', ...$unreadable]];
        }

        // Demoting keeps every node, so content that is not empty stays not empty
        return ['data' => ['page_builder' => [ContentRow::build($this->headingDemoter->demote($bard), $title, $entrySlug)]], 'unreadable' => $unreadable];
    }
}
