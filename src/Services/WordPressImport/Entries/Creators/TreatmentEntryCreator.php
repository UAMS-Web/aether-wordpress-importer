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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\TreatmentFieldMapper;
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
 * Creates `clinical_services` entries for WordPress Find-a-Doc `treatment` posts
 * (wordpress-importer#4).
 *
 * Each treatment becomes an entry on the `clinical_service` blueprint. Its plain and
 * schema values come from `TreatmentFieldMapper`, and its links to conditions,
 * expertise, locations, providers, clinical resources and other treatments from a
 * `ClinicalRelationshipMapper`, which links existing entries and creates none. A link to
 * another treatment resolves only once that treatment is imported, so a first run
 * reports it and a rerun links it. A post body becomes one content row of the
 * page builder (#1035). The video, podcast, clinical trials, MedlinePlus and CTA bar
 * fields come from a `PageSectionImporter` (#1427). The embed codes, which no published
 * treatment uses, are left alone, as is `treatment_procedure_content`, a custom field
 * separate from the post body, which the WordPress template does not print. The
 * searchable switch is imported into the blueprint's `searchable` field (#61).
 *
 * Every field the import owns is written on every run, `null` where it has no value, so
 * that an overwrite clears one WordPress emptied (#1176, #1198).
 *
 * A value a mapper could not read, or chose not to import, is written empty and recorded
 * as a `treatment_values_not_imported` content warning naming the site, the WordPress
 * post id and title, and the value, so the run's summary lists it. A value imported
 * as written but worth an editor's check is recorded as `treatment_values_to_check`.
 */
class TreatmentEntryCreator extends BaseEntryCreator
{
    use ReadsFindADocItems;

    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'treatment';

    /**
     * The blueprint every imported treatment uses.
     */
    public const string BLUEPRINT = 'clinical_service';

    /**
     * What a treatment is called in a console line and an untitled entry.
     */
    public const string ITEM_LABEL = 'Treatment';

    /**
     * The links to other Find-a-Doc posts: each meta key, as its entry field and target
     * collection. The two keys with the clone's name in front are clones with
     * `prefix_name` on.
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array RELATIONSHIPS = [
        'treatment_conditions' => ['field' => 'clinical_conditions', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_primaryprevention' => ['field' => 'schema_primary_prevention', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_secondaryprevention' => ['field' => 'schema_secondary_prevention', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_treatedmedicalcondition' => ['field' => 'schema_treated_medical_condition', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_signdetected_physicalexam' => ['field' => 'schema_sign_detected_physical_exam', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_signdetected_medicaltest' => ['field' => 'schema_sign_detected_medical_test', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_usedtodiagnose' => ['field' => 'schema_used_to_diagnose', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_duplicatetherapy_schema_medicaltherapy' => ['field' => 'schema_duplicate_therapy', 'collection' => 'clinical_services'],
        'treatment_procedure_schema_subtest_schema_medicaltest' => ['field' => 'schema_subtest', 'collection' => 'clinical_services'],
        'treatment_procedure_expertise' => ['field' => 'clinical_expertise', 'collection' => 'clinical_expertise'],
        'treatment_procedure_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        'treatment_procedure_physicians' => ['field' => 'clinical_providers', 'collection' => 'people'],
        'treatment_procedure_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
    ];

    /**
     * Maps the links to other Find-a-Doc posts.
     */
    private readonly ClinicalRelationshipMapper $relationshipMapper;

    /**
     * Create the creator.
     *
     * @param  TreatmentFieldMapper  $fieldMapper  Maps the plain and schema values
     * @param  ?ClinicalRelationshipMapper  $relationshipMapper  Maps the links; reads Statamic for the RELATIONSHIPS when null
     * @param  PageContentImporter  $pageContent  Converts the post body into the page builder's row
     * @param  PageSectionImporter  $pageSections  Imports the fields behind the page's other sections
     */
    public function __construct(
        private readonly TreatmentFieldMapper $fieldMapper = new TreatmentFieldMapper,
        ?ClinicalRelationshipMapper $relationshipMapper = null,
        private readonly PageContentImporter $pageContent = new PageContentImporter,
        private readonly PageSectionImporter $pageSections = new PageSectionImporter
    ) {
        $this->relationshipMapper = $relationshipMapper ?? new ClinicalRelationshipMapper(self::RELATIONSHIPS);
    }

    /**
     * Create entries for every treatment in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`clinical_services`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Imports the body's images and files
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprint's SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Converts the post body to Bard
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Unused; part of the shared signature
     * @return array<int|string, mixed> The page data recorded for each saved treatment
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
            'TreatmentEntryCreator::createEntries'
        );

        // Read the slugs the export sets, for the items that carry none (#894)
        $this->readExportSlugs($xmlStreamParser, self::POST_TYPE);

        // Import each treatment
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $treatment) {
            $this->importTreatment($treatment, $site, $collectionHandle, $xmlParser, $assetImporter, $contentProcessor, $output);

            // Release the treatment before the next one in this long-running loop
            unset($treatment);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        return $this->pageData;
    }

    /**
     * Import one treatment.
     *
     * @param  SimpleXMLElement  $treatment  The treatment's `<item>` element
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser instance, for the attachments and the source site
     * @param  AssetImporter  $assetImporter  Imports the body's images and files
     * @param  ContentProcessor  $contentProcessor  Converts the post body to Bard
     * @param  OutputInterface  $output  Console output
     */
    private function importTreatment(
        SimpleXMLElement $treatment,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        ContentProcessor $contentProcessor,
        OutputInterface $output
    ): void {
        // Read the treatment's identity
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($treatment, 'title'));
        $slug = XpathHelper::getStringValue($treatment, 'wp:post_name');
        $postId = XpathHelper::getStringValue($treatment, 'wp:post_id');

        // Note the post as one the run carries, so a link to it is not read as a link to nothing (#816)
        $this->recordRunPost($collectionHandle, $site, $postId);
        $status = XpathHelper::getStringValue($treatment, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($treatment, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($treatment);
        $link = XpathHelper::getStringValue($treatment, 'link');
        $meta = $this->postMeta($treatment);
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

        $output->writeln("Processing treatment '$entrySlug'...");

        // Map the plain and schema values, and the links
        $fields = $this->fieldMapper->map($meta);
        $relationships = $this->relationshipMapper->map($meta, $site);

        $data = [
            'blueprint' => self::BLUEPRINT,
            'id' => $entryId,
            'title' => $title,
            ...$fields['data'],
            ...$relationships['data'],
            'original_wordpress_url' => $link,
            // The author key the migration redirect generator reads (wordpress-importer-archive#446)
            ...XpathHelper::extractMigrationRedirectMetadata($treatment),
            // The WordPress post this entry came from, named with its site (#928)
            ...WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $treatment),
            // The posts it names, to tell its own links from the other side's (#1283)
            ...SharedRelationships::stamp($meta, self::RELATIONSHIPS),
        ];

        // Convert the post body into one content row of the page builder
        $content = $this->pageContent->import(
            XpathHelper::getStringValue($treatment, 'content:encoded'),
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
        $sections = $this->pageSections->import($meta, 'treatment_procedure', $collectionHandle, self::BLUEPRINT, $site, $assetImporter, $output);
        $data = [...$data, ...$sections['data']];

        // Write every owned field that has no value as null, so an overwrite clears one WordPress emptied (#1198)
        foreach ([...TreatmentFieldMapper::OWNED_FIELDS, ...array_column(self::RELATIONSHIPS, 'field'), 'page_builder', 'wordpress_author_login'] as $field) {
            $data[$field] ??= null;
        }

        // Report every value left out, and every value to check
        $this->report('treatment_values_not_imported', '; not imported', [...$fields['unreadable'], ...$relationships['unreadable'], ...$content['unreadable'], ...$sections['unreadable']], $site, $postId, $title, $output);

        // Leave each link to a post no entry carries to the final pass, which reports it (#816)
        $this->holdUnresolvedLinks('treatment_values_not_imported', $collectionHandle, $site, $postId, $title, $relationships['missing']);
        $this->report('treatment_values_to_check', '', [...$fields['notes'], ...$sections['notes']], $site, $postId, $title, $output);

        // Record when WordPress last modified the treatment
        $this->addUpdatedAtField(
            $data,
            $treatment,
            'TreatmentEntryCreator::importTreatment'
        );

        // Register the treatment's URL for internal link resolution
        LinkProcessor::registerUrlMapping($link, $postId);

        // Save, published only when the treatment is published in WordPress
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
     * @return bool Always false; treatments carry no ShowPeople shortcodes
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Get the post categories this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; treatments carry no categories
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Get the post tags this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; treatments carry no tags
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
        // Treatments write no taxonomy terms
    }
}
