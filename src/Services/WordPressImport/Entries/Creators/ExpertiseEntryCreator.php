<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use SimpleXMLElement;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Fields\Blueprint;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\PageContentImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise\ExpertiseFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise\FormerPageRows;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks\CtaParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTermMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FeaturedImageCreditResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressParent;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `clinical_expertise` entries for WordPress Find-a-Doc `expertise` posts (wordpress-importer#6).
 *
 * Each area of expertise becomes an entry on the `clinical_expertise` blueprint, with
 * values from `ExpertiseFieldMapper`, placed under its WordPress parent in the
 * collection's structure tree. Each CTA bar row is built by `CtaParser`, the builder
 * the CTA block uses, into a `cta` row, and each image is imported from its
 * attachment. Its `region` term is matched to an existing `regions` term through
 * `LocationTermMatcher`, which creates none. Its page content becomes its
 * `content`, with the headings at their WordPress level, and `page_builder` is left to
 * editors (#1366). Its links to providers, locations,
 * related areas, clinical resources, conditions and treatments are resolved by
 * `ClinicalRelationshipMapper` to the entries those posts were imported as; a linked
 * post no entry carries yet is reported, not written. Its medical specialties and
 * medicine systems are composed as member lists, and its clinical titles are resolved
 * to `clinical_specializations` entries by NUCC code, as a provider's are. Its medical
 * codes and same-as URLs are a later slice of #6.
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
     * Each link to another Find-a-Doc post: its meta key, as its entry field and the
     * collection its posts are imported into.
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array RELATIONSHIPS = [
        'physician_expertise' => ['field' => 'clinical_providers', 'collection' => 'people'],
        'location_expertise' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        'expertise_associated' => ['field' => 'clinical_expertise_related', 'collection' => 'clinical_expertise'],
        'expertise_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
        'expertise_conditions_cpt' => ['field' => 'clinical_conditions', 'collection' => 'clinical_conditions'],
        'expertise_treatments_cpt' => ['field' => 'clinical_services', 'collection' => 'clinical_services'],
    ];

    /**
     * Create the creator.
     *
     * @param  ExpertiseFieldMapper  $fieldMapper  Maps the values
     * @param  CtaParser  $ctaParser  Builds each CTA bar
     * @param  LocationTermMatcher  $termMatcher  Matches the region; reads only the `region` taxonomy
     * @param  PageContentImporter  $pageContent  Converts the page content into the page builder's row
     * @param  ClinicalRelationshipMapper  $relationshipMapper  Resolves the links to other Find-a-Doc posts
     * @param  ProviderTermMapper  $specializationMapper  Resolves the clinical titles to `clinical_specializations` entries
     */
    public function __construct(
        private readonly ExpertiseFieldMapper $fieldMapper = new ExpertiseFieldMapper,
        private readonly CtaParser $ctaParser = new CtaParser,
        private readonly LocationTermMatcher $termMatcher = new LocationTermMatcher(null, ['region' => LocationTermMatcher::TAXONOMIES['region']]),
        private readonly PageContentImporter $pageContent = new PageContentImporter,
        private readonly ClinicalRelationshipMapper $relationshipMapper = new ClinicalRelationshipMapper(self::RELATIONSHIPS),
        private readonly ProviderTermMapper $specializationMapper = new ProviderTermMapper
    ) {}

    /**
     * Whether the entries store the WordPress parent the tree places them by (#1023).
     */
    protected function tracksWordPressParent(): bool
    {
        return true;
    }

    /**
     * Create entries for every area of expertise in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`clinical_expertise`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Imports the images and a CTA bar's linked files
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprints' SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Converts the page content to Bard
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

        // Read the slugs the export sets, for the items that carry none (#894)
        $this->readExportSlugs($xmlStreamParser, self::POST_TYPE);

        // Import each area of expertise
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $expertise) {
            $this->importExpertise($expertise, $site, $collectionHandle, $xmlParser, $assetImporter, $contentProcessor, $output);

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
     * @param  ContentProcessor  $contentProcessor  Converts the page content to Bard
     * @param  OutputInterface  $output  Console output
     */
    private function importExpertise(
        SimpleXMLElement $expertise,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        ContentProcessor $contentProcessor,
        OutputInterface $output
    ): void {
        // Read the area's identity and its place in the tree
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($expertise, 'title'));
        $slug = XpathHelper::getStringValue($expertise, 'wp:post_name');
        $postId = XpathHelper::getStringValue($expertise, 'wp:post_id');

        // Note the post as one the run carries, so a link to it is not read as a link to nothing (#816)
        $this->recordRunPost($collectionHandle, $site, $postId);
        $parentId = XpathHelper::getStringValue($expertise, 'wp:post_parent', '0');
        $status = XpathHelper::getStringValue($expertise, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($expertise, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($expertise);
        $link = XpathHelper::getStringValue($expertise, 'link');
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
            $this->addPageData($postId, $entryId, $parentId, $menuOrder, $title, $link, $existing);
            $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");

            return;
        }

        $output->writeln("Processing area of expertise '$entrySlug'...");

        // Map the values
        $meta = $this->postMeta($expertise);
        $fields = $this->fieldMapper->map(
            $meta,
            XpathHelper::getStringValue($expertise, 'excerpt:encoded')
        );

        // Match the region to an existing term; WordPress keeps it as the post's terms
        $terms = $this->termMatcher->map($this->categories($expertise));

        // Resolve the links to the entries their posts were imported as
        $links = $this->relationshipMapper->map($meta, $site);

        $unreadable = [...$fields['unreadable'], ...$terms['unreadable'], ...$links['unreadable']];

        // Resolve the clinical titles to the specializations carrying their NUCC codes
        $specializations = $this->specializationMapper->specializations(
            $meta,
            'schema_nucc_multiple',
            fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy),
            fn (string $taxonomy, string $metaKey): array => $this->exportTermMeta($xmlParser, $taxonomy, $metaKey),
            $unreadable
        );

        $data = [
            'blueprint' => 'clinical_expertise',
            'id' => $entryId,
            'title' => $title,
            ...$fields['data'],
            ...$terms['data'],
            ...$links['data'],
            ...($specializations === [] ? [] : ['clinical_specializations' => $specializations]),
            'original_wordpress_url' => $link,
            // The author key the migration redirect generator reads (wordpress-importer-archive#446),
            // written empty when the area has no author so an overwrite clears a stale one (#1187)
            'wordpress_author_login' => null,
            ...XpathHelper::extractMigrationRedirectMetadata($expertise),
            // The WordPress post this entry came from, named with its site (#928)
            ...WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $expertise),
            // The posts it names, to tell its own links from the other side's (#1283)
            ...SharedRelationships::stamp($meta, self::RELATIONSHIPS),
            // The WordPress parent the tree places it by (#1023)
            ...WordPressParent::stamp($parentId),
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

        // Surface the featured image's photo credit, where the blueprint carries the toggle
        // and the imported image has a credit (#789)
        if (
            isset($data['featured_image_16_9'], $fields['images']['featured_image_16_9'])
            && FeaturedImageCreditResolver::blueprintCarriesToggle($collectionHandle, 'clinical_expertise')
            && FeaturedImageCreditResolver::hasCredit($fields['images']['featured_image_16_9'], $xmlParser->getAttachments())
        ) {
            $data['featured_image_credit_query'] = true;
        }

        // Convert the page content to the area's text. The CTA bars resolve their links
        // against this entry too, which the conversion sets
        $body = XpathHelper::getStringValue($expertise, 'content:encoded');
        $text = $this->pageContent->importText(
            $body,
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
        $data['content'] = $text['content'];
        $unreadable = [...$unreadable, ...$text['unreadable']];

        // Build each CTA bar the way the CTA block does, as a row of the `cta` replicator
        $notes = $fields['notes'];

        // Without the field the text is saved and shown nowhere, which nothing else would say
        if ($text['content'] !== null && ! $this->blueprintHasContent($collectionHandle)) {
            $notes[] = 'content: the clinical_expertise blueprint has no content field, so the text does not show';
        }

        $bars = [];

        if ($fields['ctas'] !== []) {
            $bars = array_map(
                fn (array $values): array => [...($this->ctaParser->parseModule($values, $site, $assetImporter, $output) ?? []), 'type' => 'new_set'],
                $fields['ctas']
            );
            $data['cta'] = $bars;

            if (\count($bars) > self::CTA_LIMIT) {
                $notes[] = 'cta: '.\count($bars).' CTA bars, more than the field allows ('.self::CTA_LIMIT.')';
            }
        }

        // Take out the page builder rows an earlier import wrote for this text, and keep an
        // editor's (#1366)
        if ($existing instanceof Entry) {
            $names = [$title, $entrySlug, $existing->get('title')];

            // A bar that has moved from the text to the area's own bars was a row before
            $kept = FormerPageRows::without($existing->get('page_builder'), $names, array_map(
                static fn (array $bar): array => [...$bar, 'type' => 'uamsweb_block_cta'],
                $bars
            ));

            // Build the rows of the blocks still in the text only when a row is left to compare.
            // Building them for nothing gives the same result, only slower
            // owner: @joshdaugherty, review: 2027-06-30
            // @pest-mutate-ignore: BooleanAndToBooleanOr
            if ($kept !== [] && str_contains($body, 'wp:acf/')) {
                $former = $this->pageContent->import(
                    $body,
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
                $kept = FormerPageRows::without($kept, $names, $former['data']['page_builder'] ?? []);
            }

            if ($kept !== []) {
                $data['page_builder'] = $kept;
                $notes[] = 'page_builder: kept what this import did not write: '.FormerPageRows::names($kept);
            }
        }

        // Write every field the import owns that has no value as null, so an overwrite clears
        // one WordPress emptied rather than keeping it (#1176, #1187)
        $owned = [...ExpertiseFieldMapper::fields(), 'regions', ...array_column(self::RELATIONSHIPS, 'field'), 'clinical_specializations', 'page_builder', 'cta'];

        // The credit toggle, only where the blueprint has the field
        if (FeaturedImageCreditResolver::blueprintCarriesToggle($collectionHandle, 'clinical_expertise')) {
            $owned[] = 'featured_image_credit_query';
        }

        foreach ($owned as $field) {
            if (! \array_key_exists($field, $data)) {
                $data[$field] = null;
            }
        }

        // Report every value left out, and every value to check
        $this->report('expertise_values_not_imported', '; not imported', $unreadable, $site, $postId, $title, $output);

        // Leave each link to a post no entry carries to the final pass, which reports it (#816)
        $this->holdUnresolvedLinks('expertise_values_not_imported', $collectionHandle, $site, $postId, $title, $links['missing']);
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
     * Determine whether the area blueprint has the field its text goes in.
     *
     * @param  string  $collectionHandle  The collection handle
     * @return bool Whether it has
     */
    private function blueprintHasContent(string $collectionHandle): bool
    {
        // An entry cannot be saved without its collection, so the import fails either way
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: RemoveNullSafeOperator
        $blueprint = CollectionFacade::find($collectionHandle)?->entryBlueprint('clinical_expertise');

        // Nor can it without its blueprint
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: InstanceOfToTrue
        return $blueprint instanceof Blueprint && $blueprint->hasField('content') === true;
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
