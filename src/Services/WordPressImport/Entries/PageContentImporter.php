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
 * Converts a Find-a-Doc post's body into the rows of its entry's page builder
 * (wordpress-importer#6, #1035, #1332).
 *
 * Block and classic markup both convert through `ContentProcessor` into one content row,
 * with the headings demoted below the row's own. An ACF block becomes a row of its own, as
 * on a page, with the content before and after it in content rows. A body that converts to
 * nothing, and an ACF block that gave no row, are reported.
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
     * @return array{data: array{page_builder?: list<array<int|string, mixed>>}, unreadable: list<string>} The `page_builder` value, when there is one, and what was left out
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

        $isEmpty = self::isEmpty($content);

        // An ACF block has no Bard form, and may be all the body holds, so it is read first
        preg_match_all('/<!--\s*wp:(acf\/[a-z0-9-]+)/', $content, $matches);
        $blocks = $matches[1];

        if ($blocks !== []) {
            $built = $contentProcessor->processPageBuilder(
                $content,
                $site,
                $assetImporter,
                $output,
                $xmlParser,
                $title,
                $postId,
                $link,
                $data,
                $collectionHandle,
                $entrySlug,
                $entryId
            );

            // Blank paragraphs around a block would leave a row that shows nothing
            $rows = array_values(array_filter(
                $built['page_builder'],
                fn (mixed $row): bool => \is_array($row) && ! $this->isBlankText($row)
            ));

            $unreadable = $rows === [] && ! $isEmpty ? ['content: the page content converted to nothing'] : [];
            $missing = $this->withoutPlaced($blocks, $built['placed']);

            if ($missing !== []) {
                $unreadable[] = 'content: ACF blocks not imported ('.implode(', ', $missing).')';
            }

            return ['data' => $rows === [] ? [] : ['page_builder' => $rows], 'unreadable' => $unreadable];
        }

        if ($isEmpty) {
            return ['data' => [], 'unreadable' => []];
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
            return ['data' => [], 'unreadable' => ['content: the page content converted to nothing']];
        }

        // Demoting keeps every node, so content that is not empty stays not empty
        return ['data' => ['page_builder' => [ContentRow::build($this->headingDemoter->demote($bard), $title, $entrySlug)]], 'unreadable' => []];
    }

    /**
     * Convert a post body to plain rich text, for an entry whose text has a field of its
     * own (#1366).
     *
     * Rich text holds no page builder block, so each one is named with the page's address.
     * Text an editor wrote inside a block stays.
     *
     * @param  string  $content  The post body
     * @param  ContentProcessor  $contentProcessor  Converts the body to Bard
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Imports the body's images and files
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  Parser instance, for the attachments
     * @param  string  $title  The entry's title
     * @param  string  $postId  The WordPress post id
     * @param  string  $link  The post's WordPress address
     * @param  array<string, mixed>  $data  The entry's values so far
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $entrySlug  The entry's slug
     * @param  string  $entryId  The entry's id
     * @return array{content: ?array<array-key, mixed>, unreadable: list<string>} The text, null when there is none, and what was left out
     */
    public function importText(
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

        $blocks = self::pageBuilderBlocks($content);
        $unreadable = $blocks === ''
            ? []
            : ["content: page builder blocks not imported ({$blocks}), on {$link}"];

        if (self::isEmpty($content)) {
            return ['content' => null, 'unreadable' => $unreadable];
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
            return ['content' => null, 'unreadable' => [...$unreadable, 'content: the page content converted to nothing']];
        }

        return ['content' => $bard, 'unreadable' => $unreadable];
    }

    /**
     * Determine whether a body has no text and no media, however much other markup it holds.
     *
     * @param  string  $content  The post body
     * @return bool Whether it is empty
     */
    private static function isEmpty(string $content): bool
    {
        return HtmlTagStripper::strip($content) === '' && preg_match('/<(img|iframe|video|audio|embed|object)\b/i', $content) !== 1;
    }

    /**
     * Name the blocks in a body that only a page builder holds: each ACF block, the RSS
     * block, and a LiveWhale widget.
     *
     * @param  string  $content  The post body
     * @return string The names, each once, or an empty string for none
     */
    private static function pageBuilderBlocks(string $content): string
    {
        preg_match_all('/<!--\s*wp:(acf\/[a-z0-9-]+|(?:core\/)?rss\b)/', $content, $matches);
        $blocks = $matches[1];

        if (preg_match('/\bclass=["\'][^"\']*\blwcw\b/', $content) === 1) {
            $blocks[] = 'LiveWhale widget';
        }

        return implode(', ', array_unique($blocks));
    }

    /**
     * Determine whether a row is loose text made only of empty paragraphs.
     *
     * @param  array<int|string, mixed>  $row  The page builder row
     * @return bool Whether the row would show nothing
     */
    private function isBlankText(array $row): bool
    {
        $body = $row['body'] ?? null;

        // A row with a visible heading shows something, whatever its text holds
        if (($row['type'] ?? null) !== 'uamsweb_block_content' || ($row['hide_block_heading'] ?? null) !== true || ! \is_array($body)) {
            return false;
        }

        return array_all(
            $body,
            fn (mixed $node): bool => \is_array($node) && ($node['type'] ?? null) === 'paragraph' && ($node['content'] ?? []) === []
        );
    }

    /**
     * Find the blocks that gave no row: one with no destination set, one its set refused,
     * and one inside another block's content.
     *
     * @param  list<string>  $blocks  The name of each ACF block in the body
     * @param  list<string>  $placed  The name of each block that gave a row, once per row
     * @return list<string> The names with fewer rows than blocks, each once
     */
    private function withoutPlaced(array $blocks, array $placed): array
    {
        $rows = array_count_values($placed);

        return array_keys(array_filter(
            array_count_values($blocks),
            fn (int $count, string $name): bool => ! isset($rows[$name]) || $count > $rows[$name],
            ARRAY_FILTER_USE_BOTH
        ));
    }
}
