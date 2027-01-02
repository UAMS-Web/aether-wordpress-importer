<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use SimpleXMLElement;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\PageSectionImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Conditions\ConditionFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\PageContentImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `clinical_conditions` entries for WordPress Find-a-Doc `condition` posts (wordpress-importer#3).
 *
 * Each condition becomes an entry on the `clinical_condition` blueprint. Its values come
 * from `ConditionFieldMapper`, and its post body becomes one content row of the page
 * builder (wordpress-importer#1035). Its links to treatments, expertise, locations, providers
 * and clinical resources, and its four schema links to treatments (primary and secondary
 * prevention, possible treatment, typical test), are resolved by `ClinicalRelationshipMapper` to the entries
 * those posts were imported as; a linked post no entry carries yet is reported, not
 * written, so a condition imported before its targets reports each link it could not
 * resolve.
 *
 * A value the mapper could not read, or chose not to import, is left out and recorded
 * as a `condition_values_not_imported` content warning naming the site, the WordPress
 * post id and title, and the value, so the run's summary lists it. A value imported as
 * written but worth an editor's check is recorded as `condition_values_to_check`.
 */
class ConditionEntryCreator extends BaseEntryCreator
{
    use ReadsFindADocItems;

    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'condition';

    /**
     * The blueprint every imported condition uses.
     */
    public const string BLUEPRINT = 'clinical_condition';

    /**
     * What a condition is called in a console line and an untitled entry.
     */
    public const string ITEM_LABEL = 'Condition';

    /**
     * Each link to another Find-a-Doc post: its meta key, as its entry field and the
     * collection its posts are imported into.
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array RELATIONSHIPS = [
        'condition_treatments' => ['field' => 'clinical_services', 'collection' => 'clinical_services'],
        'condition_expertise' => ['field' => 'clinical_expertise', 'collection' => 'clinical_expertise'],
        'condition_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        'condition_physicians' => ['field' => 'clinical_providers', 'collection' => 'people'],
        'condition_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
        'condition_schema_primaryprevention' => ['field' => 'schema_primary_prevention', 'collection' => 'clinical_services'],
        'condition_schema_secondaryprevention' => ['field' => 'schema_secondary_prevention', 'collection' => 'clinical_services'],
        'condition_schema_possibletreatment' => ['field' => 'schema_possible_treatment', 'collection' => 'clinical_services'],
        'condition_schema_typicaltest' => ['field' => 'schema_typical_test', 'collection' => 'clinical_services'],
    ];

    /**
     * Create the creator.
     *
     * @param  ConditionFieldMapper  $fieldMapper  Maps the values
     * @param  ClinicalRelationshipMapper  $relationshipMapper  Resolves the links to other Find-a-Doc posts
     * @param  PageContentImporter  $pageContent  Converts the post body into the page builder's row
     * @param  PageSectionImporter  $pageSections  Imports the fields behind the page's other sections
     */
    public function __construct(
        private readonly ConditionFieldMapper $fieldMapper = new ConditionFieldMapper,
        private readonly ClinicalRelationshipMapper $relationshipMapper = new ClinicalRelationshipMapper(self::RELATIONSHIPS),
        private readonly PageContentImporter $pageContent = new PageContentImporter,
        private readonly PageSectionImporter $pageSections = new PageSectionImporter
    ) {}

    /**
     * Create entries for every condition in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`clinical_conditions`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Imports the body's images and files
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprint's SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Converts the post body to Bard
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Unused; part of the shared signature
     * @return array<int|string, mixed> The page data recorded for each saved condition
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
            'ConditionEntryCreator::createEntries'
        );

        // Read the slugs the export sets, for the items that carry none (#894)
        $this->readExportSlugs($xmlStreamParser, self::POST_TYPE);

        // Import each condition
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $condition) {
            $this->importCondition($condition, $site, $collectionHandle, $xmlParser, $assetImporter, $contentProcessor, $output);

            // Release the condition before the next one in this long-running loop
            unset($condition);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        return $this->pageData;
    }

    /**
     * Import one condition.
     *
     * @param  SimpleXMLElement  $condition  The condition's `<item>` element
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser instance, for the attachments and the source site
     * @param  AssetImporter  $assetImporter  Imports the body's images and files
     * @param  ContentProcessor  $contentProcessor  Converts the post body to Bard
     * @param  OutputInterface  $output  Console output
     */
    private function importCondition(
        SimpleXMLElement $condition,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        ContentProcessor $contentProcessor,
        OutputInterface $output
    ): void {
        // Read the condition's identity
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($condition, 'title'));
        $slug = XpathHelper::getStringValue($condition, 'wp:post_name');
        $postId = XpathHelper::getStringValue($condition, 'wp:post_id');

        // Note the post as one the run carries, so a link to it is not read as a link to nothing (#816)
        $this->recordRunPost($collectionHandle, $site, $postId);
        $status = XpathHelper::getStringValue($condition, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($condition, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($condition);
        $link = XpathHelper::getStringValue($condition, 'link');
        $meta = $this->postMeta($condition);
        ProcessingContext::setWordPressPageLink($link);

        // Generate the entry slug and id
        [$entrySlug, $entryId] = $this->generateSlugAndId(
            $this->slugForItem($collectionHandle, $site, $slug, $postId, $title),
            $postId,
            $title
        );

        // Honor "Skip matching files"
        $existing = $this->findExistingEntry($collectionHandle, $site, $entryId, $entrySlug);

        if ($existing instanceof Entry && $this->entryOverwriteBehavior === 'Skip matching files') {
            LinkProcessor::registerUrlMapping($link, $postId);
            $this->addPageData($postId, $entryId, '0', $menuOrder, $title, $link, $existing);
            $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");

            return;
        }

        $output->writeln("Processing condition '$entrySlug'...");

        // Map the values
        $fields = $this->fieldMapper->map($meta, XpathHelper::getStringValue($condition, 'excerpt:encoded'));

        // Resolve the links to the entries their posts were imported as
        $links = $this->relationshipMapper->map($meta, $site);

        $data = [
            'blueprint' => self::BLUEPRINT,
            'id' => $entryId,
            'title' => $title,
            ...$fields['data'],
            ...$links['data'],
            'original_wordpress_url' => $link,
            // The author key the migration redirect generator reads (wordpress-importer-archive#446),
            // written empty when the condition has no author so an overwrite clears a stale one (#1186)
            'wordpress_author_login' => null,
            ...XpathHelper::extractMigrationRedirectMetadata($condition),
            // The WordPress post this entry came from, named with its site (#928)
            ...WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $condition),
            // The posts it names, to tell its own links from the other side's (#1283)
            ...SharedRelationships::stamp($meta, self::RELATIONSHIPS),
        ];

        // Convert the post body into one content row of the page builder
        $content = $this->pageContent->import(
            XpathHelper::getStringValue($condition, 'content:encoded'),
            $contentProcessor,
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
        $data = [...$data, ...$content['data']];

        // Import the fields behind the page's other sections, where the site has them (#1427)
        $sections = $this->pageSections->import($meta, 'condition', $collectionHandle, self::BLUEPRINT, $site, $assetImporter, $output);
        $data = [...$data, ...$sections['data']];

        // Write every field the import owns that has no value as null, so an overwrite clears
        // one WordPress emptied rather than keeping it (#1176, #1186)
        foreach ([...ConditionFieldMapper::FIELDS, ...array_column(self::RELATIONSHIPS, 'field'), 'page_builder'] as $field) {
            if (! \array_key_exists($field, $data)) {
                $data[$field] = null;
            }
        }

        // Report every value left out, and every value to check
        $this->report('condition_values_not_imported', '; not imported', [...$fields['unreadable'], ...$links['unreadable'], ...$content['unreadable'], ...$sections['unreadable']], $site, $postId, $title, $output);

        // Leave each link to a post no entry carries to the final pass, which reports it (#816)
        $this->holdUnresolvedLinks('condition_values_not_imported', $collectionHandle, $site, $postId, $title, $links['missing']);
        $this->report('condition_values_to_check', '', [...$fields['notes'], ...$sections['notes']], $site, $postId, $title, $output);

        // Record when WordPress last modified the condition
        $this->addUpdatedAtField(
            $data,
            $condition,
            'ConditionEntryCreator::importCondition'
        );

        // Register the condition's URL for internal link resolution
        LinkProcessor::registerUrlMapping($link, $postId);

        // Save, published only when the condition is published in WordPress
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
                '0',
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
     * @return bool Always false; conditions carry no ShowPeople shortcodes
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Get the post categories this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; conditions carry no categories
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Get the post tags this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; conditions carry no tags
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
        // Conditions write no taxonomy terms
    }
}
