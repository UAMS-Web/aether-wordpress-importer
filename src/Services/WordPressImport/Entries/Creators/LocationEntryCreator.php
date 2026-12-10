<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use SimpleXMLElement;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationRegularHoursMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `clinical_locations` entries for WordPress `location` posts (wordpress-importer#7).
 *
 * Each location becomes an entry on the `location` blueprint. Its plain values come
 * from `LocationFieldMapper`, its rich text is converted to Bard, and its weekly
 * hours become `regular_hours` rules through `LocationRegularHoursMapper`. Each
 * location is placed under its WordPress parent location (`location_parent_id`,
 * when `location_parent` is on) in the collection's structure tree: the parent is
 * a structural one, so it is handed to `TreeBuilder` through the page data rather
 * than stored as a field.
 *
 * A value either mapper could not read is left out and recorded as a
 * `location_values_not_imported` content warning naming the site, the WordPress
 * post id and title, and the value, so the run's summary lists it.
 */
class LocationEntryCreator extends BaseEntryCreator
{
    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'location';

    /**
     * The blueprint every imported location uses.
     */
    public const string BLUEPRINT = 'location';

    /**
     * Create the creator.
     *
     * @param  LocationFieldMapper  $fieldMapper  Maps the plain values
     * @param  LocationRegularHoursMapper  $hoursMapper  Maps the weekly hours
     */
    public function __construct(
        private readonly LocationFieldMapper $fieldMapper = new LocationFieldMapper,
        private readonly LocationRegularHoursMapper $hoursMapper = new LocationRegularHoursMapper
    ) {}

    /**
     * Create entries for every location in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`clinical_locations`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprint's SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Converts rich text to Bard
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Unused; part of the shared signature
     * @return array<int|string, mixed> The page data `TreeBuilder` places the entries from
     */
    public function createEntries(
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        MetadataMapper $metadataMapper,
        ContentProcessor $contentProcessor,
        ?array $minervaKbSettings = null
    ): array {
        // Open a streaming parser spanning every part of the export
        $xmlStreamParser = ContentStreamFactory::open(
            $xmlParser,
            'LocationEntryCreator::createEntries'
        );

        // Import each location
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $location) {
            $this->importLocation(
                $location,
                $site,
                $collectionHandle,
                $xmlParser,
                $assetImporter,
                $output,
                $contentProcessor
            );

            // Release the location before the next one in this long-running loop
            unset($location);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        return $this->pageData;
    }

    /**
     * Import one location.
     *
     * @param  SimpleXMLElement  $location  The location's `<item>` element
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output
     * @param  ContentProcessor  $contentProcessor  Converts rich text to Bard
     */
    private function importLocation(
        SimpleXMLElement $location,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ContentProcessor $contentProcessor
    ): void {
        // Read the location's identity
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($location, 'title'));
        $slug = XpathHelper::getStringValue($location, 'wp:post_name');
        $postId = XpathHelper::getStringValue($location, 'wp:post_id');
        $status = XpathHelper::getStringValue($location, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($location, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($location);
        $link = XpathHelper::getStringValue($location, 'link');
        $meta = $this->postMeta($location);

        // Record the location's URL for accurate log context
        ProcessingContext::setWordPressPageLink($link);

        // Generate the entry slug and id
        [$entrySlug, $entryId] = $this->generateSlugAndId(
            $slug,
            $postId,
            $title
        );

        // The parent location, when WordPress places this one under another
        $parentId = ($meta['location_parent'] ?? '') === '1' ? trim($meta['location_parent_id'] ?? '') : '';
        $parentId = ctype_digit($parentId) ? $parentId : '0';

        // Honor "Skip matching files", keeping the skipped entry in the tree
        $existing = $this->findExistingEntry($collectionHandle, $site, $entryId, $entrySlug);

        if ($existing instanceof Entry && $this->entryOverwriteBehavior === 'Skip matching files') {
            LinkProcessor::registerUrlMapping($link, $postId);
            $this->addPageData($postId, $entryId, $parentId, $menuOrder, $title, $link, $existing);
            $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");

            return;
        }

        $output->writeln("Processing location '$entrySlug'...");

        // Map the plain values and the weekly hours
        $fields = $this->fieldMapper->map($meta);
        $hours = $this->hoursMapper->map($meta);

        $data = [
            'blueprint' => self::BLUEPRINT,
            'id' => $entryId,
            'title' => $title,
            ...$fields['data'],
            'original_wordpress_url' => $link,
            // Loose keys the migration redirect generator reads (wordpress-importer-archive#446)
            ...XpathHelper::extractMigrationRedirectMetadata($location),
        ];

        if ($hours['rules'] !== []) {
            $data['regular_hours'] = $hours['rules'];
        }

        // Convert each rich-text value to Bard
        foreach ($fields['richText'] as $handle => $html) {
            $parsed = $contentProcessor->process(
                $html,
                $site,
                $assetImporter,
                $output,
                $xmlParser,
                $title !== '' ? $title : 'Untitled Location',
                $postId,
                $link,
                [],
                $xmlParser->getTerms(),
                [],
                $data,
                $collectionHandle,
                $entrySlug,
                $entryId
            );
            $content = $parsed['content'] ?? [];

            if (\is_array($content) && ! $this->isEmptyContent($content)) {
                $data[$handle] = $content;
            }
        }

        // Report every value left out
        $this->reportUnreadable(
            [...$fields['unreadable'], ...$hours['unreadable']],
            $site,
            $postId,
            $title,
            $output
        );

        // Record when WordPress last modified the location
        $this->addUpdatedAtField(
            $data,
            $location,
            'LocationEntryCreator::importLocation'
        );

        // Register the location's URL for internal link resolution
        LinkProcessor::registerUrlMapping($link, $postId);

        // Save, published only when the location is published in WordPress
        $entry = $this->saveEntry(
            $collectionHandle,
            $site,
            $entrySlug,
            $data,
            $output,
            null,
            $status === 'publish',
            $postDate
        );

        if ($entry instanceof Entry) {
            $this->addPageData(
                $postId,
                $entryId,
                $parentId,
                $menuOrder,
                $title !== '' ? $title : 'Untitled Location',
                $link,
                $entry
            );
        }
    }

    /**
     * Read a location's postmeta, keeping the first value of each key.
     *
     * @param  SimpleXMLElement  $location  The location's `<item>` element
     * @return array<string, string> The values, by meta key
     */
    private function postMeta(
        SimpleXMLElement $location
    ): array {
        $meta = [];

        foreach (XpathHelper::xpathElements($location, 'wp:postmeta') as $row) {
            $key = XpathHelper::getStringValue($row, 'wp:meta_key');

            if ($key !== '' && ! \array_key_exists($key, $meta)) {
                $meta[$key] = XpathHelper::getStringValue($row, 'wp:meta_value');
            }
        }

        return $meta;
    }

    /**
     * Record each value left out of a location, for the run's summary.
     *
     * @param  list<string>  $unreadable  A description of each value left out
     * @param  string  $site  The Statamic site handle
     * @param  string  $postId  The WordPress post id
     * @param  string  $title  The location's title
     * @param  OutputInterface  $output  Console output
     */
    private function reportUnreadable(
        array $unreadable,
        string $site,
        string $postId,
        string $title,
        OutputInterface $output
    ): void {
        foreach ($unreadable as $detail) {
            ImportWarningManager::addWarning(
                'content',
                'location_values_not_imported',
                [
                    'site' => $site,
                    'post_id' => $postId,
                    'title' => $title,
                    'detail' => $detail,
                ]
            );
            $output->writeln("<comment>Location {$postId} '{$title}': {$detail}; not imported.</comment>");
        }
    }

    /**
     * Indicates whether this content type uses ShowPeople functionality.
     *
     * @return bool Always false; locations carry no ShowPeople shortcodes
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Get the post categories this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; locations carry no categories
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Get the post tags this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; locations carry no tags
     */
    public function getPostTags(): array
    {
        return [];
    }

    /**
     * Validate the taxonomies this creator writes.
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $site  The Statamic site handle
     * @param  OutputInterface  $output  Console output
     */
    public function validateTaxonomies(
        string $collectionHandle,
        string $site,
        OutputInterface $output
    ): void {
        // Locations write no taxonomy terms yet
    }
}
