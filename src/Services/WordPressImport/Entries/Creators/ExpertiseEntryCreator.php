<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use SimpleXMLElement;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise\ExpertiseFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\CtaParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `clinical_expertise` entries for WordPress Find-a-Doc `expertise` posts (wordpress-importer#6).
 *
 * Each area of expertise becomes an entry on the `clinical_expertise` blueprint, with
 * values from `ExpertiseFieldMapper`, placed under its WordPress parent in the
 * collection's structure tree. Each CTA bar row is built by `CtaParser`, the builder
 * the CTA block uses, into a `cta` row, and each image is imported from its
 * attachment. Its `region` term is matched to an existing `regions` term through
 * `LocationTermMatcher`, which creates none. Its page content, relationships and
 * schema values are not written yet; they are later slices of #6.
 *
 * A value the mapper could not read or this version does not write, page content
 * included, is recorded as an `expertise_values_not_imported` content warning naming
 * the site, the WordPress post id and title, and the value, so the run's summary lists
 * it. A value imported as written but worth an editor's check is recorded as
 * `expertise_values_to_check`.
 */
class ExpertiseEntryCreator extends BaseEntryCreator
{
    use ReadsFindADocItems;

    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'expertise';

    /**
     * What an area of expertise is called in a console line and an untitled entry.
     */
    public const string ITEM_LABEL = 'Area of expertise';

    /**
     * The most CTA bars the `cta` field accepts.
     */
    public const int CTA_LIMIT = 2;

    /**
     * Create the creator.
     *
     * @param  ExpertiseFieldMapper  $fieldMapper  Maps the values
     * @param  CtaParser  $ctaParser  Builds each CTA bar
     * @param  LocationTermMatcher  $termMatcher  Matches the region; reads only the `region` taxonomy
     */
    public function __construct(
        private readonly ExpertiseFieldMapper $fieldMapper = new ExpertiseFieldMapper,
        private readonly CtaParser $ctaParser = new CtaParser,
        private readonly LocationTermMatcher $termMatcher = new LocationTermMatcher(null, ['region' => LocationTermMatcher::TAXONOMIES['region']])
    ) {}

    /**
     * Create entries for every area of expertise in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`clinical_expertise`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Imports the images and a CTA bar's linked files
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprints' SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Unused until page content is imported
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Unused; part of the shared signature
     * @return array<int|string, mixed> The page data recorded for each saved area, which builds the tree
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
            'ExpertiseEntryCreator::createEntries'
        );

        // Import each area of expertise
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $expertise) {
            $this->importExpertise($expertise, $site, $collectionHandle, $xmlParser, $assetImporter, $output);

            // Release the area before the next one in this long-running loop
            unset($expertise);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        return $this->pageData;
    }

    /**
     * Import one area of expertise.
     *
     * @param  SimpleXMLElement  $expertise  The area's `<item>` element
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser instance, for the attachments
     * @param  AssetImporter  $assetImporter  Imports the images and a CTA bar's linked files
     * @param  OutputInterface  $output  Console output
     */
    private function importExpertise(
        SimpleXMLElement $expertise,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output
    ): void {
        // Read the area's identity and its place in the tree
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($expertise, 'title'));
        $slug = XpathHelper::getStringValue($expertise, 'wp:post_name');
        $postId = XpathHelper::getStringValue($expertise, 'wp:post_id');
        $parentId = XpathHelper::getStringValue($expertise, 'wp:post_parent', '0');
        $status = XpathHelper::getStringValue($expertise, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($expertise, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($expertise);
        $link = XpathHelper::getStringValue($expertise, 'link');
        ProcessingContext::setWordPressPageLink($link);

        // Generate the entry slug and id
        [$entrySlug, $entryId] = $this->generateSlugAndId(
            $slug,
            $postId,
            $title
        );

        // Honor "Skip matching files"
        $existing = $this->findExistingEntry($collectionHandle, $site, $entryId, $entrySlug);

        if ($existing instanceof Entry && $this->entryOverwriteBehavior === 'Skip matching files') {
            LinkProcessor::registerUrlMapping($link, $postId);
            $this->addPageData($postId, $entryId, $parentId, $menuOrder, $title, $link, $existing);
            $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");

            return;
        }

        $output->writeln("Processing area of expertise '$entrySlug'...");

        // Map the values
        $fields = $this->fieldMapper->map(
            $this->postMeta($expertise),
            XpathHelper::getStringValue($expertise, 'excerpt:encoded')
        );

        // Match the region to an existing term; WordPress keeps it as the post's terms
        $terms = $this->termMatcher->map($this->categories($expertise));

        // Page content goes to the page builder, which this version does not write
        $unreadable = [...$fields['unreadable'], ...$terms['unreadable']];

        if (trim(strip_tags(XpathHelper::getStringValue($expertise, 'content:encoded'))) !== '') {
            $unreadable[] = 'content: no importer for the page content yet';
        }

        $data = [
            'blueprint' => 'clinical_expertise',
            'id' => $entryId,
            'title' => $title,
            ...$fields['data'],
            ...$terms['data'],
            'original_wordpress_url' => $link,
            // Loose keys the migration redirect generator reads (wordpress-importer-archive#446)
            ...XpathHelper::extractMigrationRedirectMetadata($expertise),
        ];

        // Import each image from its attachment, reporting one that does not import
        foreach ($fields['images'] as $field => $attachmentId) {
            $path = FileProcessor::importFileFromAttachmentWithDisabledUploadHandling(
                $attachmentId,
                $xmlParser->getAttachments(),
                $site,
                $assetImporter,
                $output,
                'images',
                $field,
                'ExpertiseEntryCreator::importExpertise',
                $link
            );

            // With uploads off the path is the attachment URL, which is never blank; the blank
            // check guards an asset importer that answers an empty path
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if ($path === null || $path === '') {
                $unreadable[] = "{$field}: attachment {$attachmentId} was not imported";

                continue;
            }

            $data[$field] = $path;
        }

        // Build each CTA bar the way the CTA block does, as a row of the `cta` replicator
        $notes = $fields['notes'];

        if ($fields['ctas'] !== []) {
            ProcessingContext::setStatamicEntryId($entryId);
            ProcessingContext::setCollectionHandle($collectionHandle);

            $data['cta'] = array_map(
                fn (array $values): array => [...($this->ctaParser->parseModule($values, $site, $assetImporter, $output) ?? []), 'type' => 'new_set'],
                $fields['ctas']
            );

            if (\count($data['cta']) > self::CTA_LIMIT) {
                $notes[] = 'cta: '.\count($data['cta']).' CTA bars, more than the field allows ('.self::CTA_LIMIT.')';
            }
        }

        // Report every value left out, and every value to check
        $this->report('expertise_values_not_imported', '; not imported', $unreadable, $site, $postId, $title, $output);
        $this->report('expertise_values_to_check', '', $notes, $site, $postId, $title, $output);

        // Record when WordPress last modified the area
        $this->addUpdatedAtField(
            $data,
            $expertise,
            'ExpertiseEntryCreator::importExpertise'
        );

        // Register the area's URL for internal link resolution
        LinkProcessor::registerUrlMapping($link, $postId);

        // Save, published only when the area is published in WordPress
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

        // saveEntry() returns null only for an empty entry id, and the id above is never empty
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($entry instanceof Entry) {
            $this->addPageData(
                $postId,
                $entryId,
                $parentId,
                $menuOrder,
                $title !== '' ? $title : 'Untitled '.self::ITEM_LABEL,
                $link,
                $entry
            );
        }
    }

    /**
     * Indicates whether this content type uses ShowPeople functionality.
     *
     * @return bool Always false; areas of expertise carry no ShowPeople shortcodes
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Get the post categories this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; areas of expertise carry no categories
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Get the post tags this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; areas of expertise carry no tags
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
        // The region is matched to existing terms only, and each miss is reported per
        // area, so there is nothing to validate across the import
    }
}
