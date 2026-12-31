<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Statamic\Entries\Entry;
use Statamic\Exceptions\BlueprintNotFoundException;
use Statamic\Fields\Blueprint;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources\ClinicalResourceFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FeaturedImageCreditResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `clinical_resources` entries for WordPress Find-a-Doc `clinical-resource` posts (wordpress-importer#5).
 *
 * Each resource becomes an entry on the blueprint its `clinical_resource_type` names,
 * with values from `ClinicalResourceFieldMapper` and each rich-text value converted to
 * Bard. A resource whose type has no blueprint is not imported. Its links to
 * providers, locations, areas of expertise, conditions, treatments and related
 * resources are resolved by `ClinicalRelationshipMapper` to the entries those posts
 * were imported as. A linked post no entry carries yet is left to the final deferred
 * pass (`DeferredClinicalResourceLinks`, #795), which links it once the run's other
 * entries exist and reports it only if it still has none. A
 * video's transcript is converted inside its `segments` row. Its featured images, an
 * infographic's image and a document's PDF files are imported from their attachments,
 * the images into the `images` container and the PDFs into `files`; one that does not
 * import is reported, and a document row whose file does not import is left out. The
 * digital source type is not imported, as WordPress never released its field (#775).
 *
 * A Provider Spotlight (#58) links only its featured provider, as `featured_provider`,
 * and its related resources. The site mirrors the featured provider into
 * `clinical_providers` and copies the provider's ontology onto the spotlight on save, so
 * the providers and ontology links WordPress stored are not imported. A featured
 * provider imported later in the run is linked by the same deferred pass. Wherever the
 * featured provider is written, the spotlight's `publish_depends_on` tether is written
 * with the same provider (#65), so the site suppresses the spotlight when the provider
 * goes dark; every other resource type leaves the tether to editors.
 *
 * A resource left out, or a value the mapper could not read or this version does not
 * write, is recorded as a `clinical_resource_values_not_imported` content warning naming
 * the site, the WordPress post id and title, and the value, so the run's summary lists
 * it. A value imported as written but worth an editor's check is recorded as
 * `clinical_resource_values_to_check`.
 */
class ClinicalResourceEntryCreator extends BaseEntryCreator
{
    use ReadsFindADocItems;

    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'clinical-resource';

    /**
     * What a clinical resource is called in a console line and an untitled entry.
     */
    public const string ITEM_LABEL = 'Clinical resource';

    /**
     * The outcome of a resource saved as an entry.
     */
    private const string IMPORTED = 'imported';

    /**
     * The outcome of a resource left alone because its entry exists and the run skips matching files.
     */
    private const string EXISTING = 'already existing';

    /**
     * The outcome of a resource left out because its type has no blueprint.
     */
    private const string NO_BLUEPRINT = 'with no blueprint for their type';

    /**
     * The outcome of a resource whose entry did not save.
     */
    private const string NOT_SAVED = 'whose entry was not saved';

    /**
     * Each link to another Find-a-Doc post: its meta key, as its entry field and the
     * collection its posts are imported into. Every blueprint carries these six fields,
     * from the `uamsweb_clinical_resource_related` fieldset.
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array RELATIONSHIPS = [
        'clinical_resource_providers' => ['field' => 'clinical_providers', 'collection' => 'people'],
        'clinical_resource_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        'clinical_resource_aoe' => ['field' => 'clinical_expertise', 'collection' => 'clinical_expertise'],
        'clinical_resource_conditions' => ['field' => 'clinical_conditions', 'collection' => 'clinical_conditions'],
        'clinical_resource_treatments' => ['field' => 'clinical_services', 'collection' => 'clinical_services'],
        'clinical_resource_related' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
    ];

    /**
     * Each link a Provider Spotlight imports (#58): its featured provider and its related
     * resources. The site derives its providers and ontology from the featured provider.
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array SPOTLIGHT_RELATIONSHIPS = [
        ClinicalResourceFieldMapper::SPOTLIGHT_PROVIDER => ['field' => ClinicalResourceFieldMapper::FEATURED_PROVIDER, 'collection' => 'people'],
        'clinical_resource_related' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
    ];

    /**
     * Create the creator.
     *
     * @param  ClinicalResourceFieldMapper  $fieldMapper  Maps the values
     * @param  ClinicalRelationshipMapper  $relationshipMapper  Resolves the links to other Find-a-Doc posts, leaving a post no entry carries yet pending
     * @param  ClinicalRelationshipMapper  $spotlightRelationshipMapper  Resolves a Provider Spotlight's links, leaving a post no entry carries yet pending
     */
    public function __construct(
        private readonly ClinicalResourceFieldMapper $fieldMapper = new ClinicalResourceFieldMapper,
        private readonly ClinicalRelationshipMapper $relationshipMapper = new ClinicalRelationshipMapper(self::RELATIONSHIPS, deferMissing: true),
        private readonly ClinicalRelationshipMapper $spotlightRelationshipMapper = new ClinicalRelationshipMapper(self::SPOTLIGHT_RELATIONSHIPS, deferMissing: true)
    ) {}

    /**
     * Create entries for every clinical resource in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`clinical_resources`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Handed to the Bard conversion
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprints' SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Converts each rich-text value to Bard
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Unused; part of the shared signature
     * @return array<int|string, mixed> The page data recorded for each saved resource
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
            'ClinicalResourceEntryCreator::createEntries'
        );

        // Read the slugs the export sets, for the items that carry none (#894)
        $this->readExportSlugs($xmlStreamParser, self::POST_TYPE);

        // Import each clinical resource, counting what became of every one the stream yields
        $outcomes = [];

        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $resource) {
            $outcome = $this->importResource($resource, $site, $collectionHandle, $xmlParser, $assetImporter, $output, $contentProcessor);

            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;

            // Release the resource before the next one in this long-running loop
            unset($resource);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        $this->reportOutcomes($outcomes, $site, $output);

        return $this->pageData;
    }

    /**
     * Say how many of the resources the progress total counted were not imported, and why.
     *
     * The total counts every resource the stream yields, so a difference from the
     * resources imported is a count of what the loop left out, and each is reported
     * here by its outcome rather than dropped (#926).
     *
     * @param  array<string, int>  $outcomes  The number of resources by outcome
     * @param  string  $site  The Statamic site handle
     * @param  OutputInterface  $output  Console output
     */
    private function reportOutcomes(array $outcomes, string $site, OutputInterface $output): void
    {
        $read = array_sum($outcomes);
        $imported = $outcomes[self::IMPORTED] ?? 0;
        unset($outcomes[self::IMPORTED]);

        // Every resource became an entry, so there is nothing to account for
        if ($read === $imported) {
            return;
        }

        $parts = [];

        foreach ($outcomes as $outcome => $count) {
            $parts[] = "{$count} {$outcome}";
        }

        $message = 'Clinical resources: '.$read.' read, '.$imported.' imported, '.($read - $imported).' not imported ('.implode(', ', $parts).').';

        $output->writeln("<comment>{$message}</comment>");
        Log::warning("ClinicalResourceEntryCreator::createEntries: {$message}", ['site' => $site, 'read' => $read, 'imported' => $imported, 'outcomes' => $outcomes]);
    }

    /**
     * Import one clinical resource.
     *
     * @param  SimpleXMLElement  $resource  The resource's `<item>` element
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser instance, for the Bard conversion
     * @param  AssetImporter  $assetImporter  Asset importer, for the Bard conversion, the images and the PDFs
     * @param  OutputInterface  $output  Console output
     * @param  ContentProcessor  $contentProcessor  Converts each rich-text value to Bard
     * @return string What became of the resource: one of the outcome constants
     */
    private function importResource(
        SimpleXMLElement $resource,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ContentProcessor $contentProcessor
    ): string {
        // Read the resource's identity
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($resource, 'title'));
        $slug = XpathHelper::getStringValue($resource, 'wp:post_name');
        $postId = XpathHelper::getStringValue($resource, 'wp:post_id');

        // Note the post as one the run carries, so a link to it is not read as a link to nothing (#816)
        $this->recordRunPost($collectionHandle, $site, $postId);
        $status = XpathHelper::getStringValue($resource, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($resource, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($resource);
        $link = XpathHelper::getStringValue($resource, 'link');
        $meta = $this->postMeta($resource);
        ProcessingContext::setWordPressPageLink($link);

        // Map the values
        $fields = $this->fieldMapper->map(
            $meta,
            XpathHelper::getStringValue($resource, 'excerpt:encoded')
        );
        $blueprint = $fields['blueprint'];

        // A resource whose type has no blueprint is reported and left out
        if ($blueprint === null) {
            $this->report('clinical_resource_values_not_imported', '; the resource is not imported', $fields['unreadable'], $site, $postId, $title, $output);
            Log::warning("ClinicalResourceEntryCreator::importResource: Clinical resource {$postId} '{$title}' is not imported: ".implode('; ', $fields['unreadable']), ['site' => $site, 'post_id' => $postId, 'title' => $title, 'status' => $status, 'entry_url' => $link]);

            return self::NO_BLUEPRINT;
        }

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

            return self::EXISTING;
        }

        $output->writeln("Processing clinical resource '$entrySlug'...");

        // Resolve the links to the entries their posts were imported as, a spotlight's own
        $relationshipMapper = $blueprint === ClinicalResourceFieldMapper::SPOTLIGHT ? $this->spotlightRelationshipMapper : $this->relationshipMapper;
        $links = $relationshipMapper->map($meta, $site);

        $data = [
            'blueprint' => $blueprint,
            'id' => $entryId,
            'title' => $title,
            ...$fields['data'],
            ...ClinicalResourceFieldMapper::withPublishDependency($links['data']),
            'original_wordpress_url' => $link,
            // The author key the migration redirect generator reads (wordpress-importer-archive#446),
            // written empty when the resource has no author so an overwrite clears a stale one (#1185)
            'wordpress_author_login' => null,
            ...XpathHelper::extractMigrationRedirectMetadata($resource),
            // The WordPress post this entry came from, named with its site (#928)
            ...WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $resource),
            // The posts it names, to tell its own links from the other side's (#1283)
            ...SharedRelationships::stamp($meta, $blueprint === ClinicalResourceFieldMapper::SPOTLIGHT ? self::SPOTLIGHT_RELATIONSHIPS : self::RELATIONSHIPS),
        ];

        // Convert each rich-text value to Bard, writing a dotted path into its replicator
        // row; one with no text writes nothing
        foreach ($fields['bodies'] as $field => $html) {
            $content = $this->toBard($html, $field, 'clinical_resource', $site, $assetImporter, $output, $xmlParser, $title, $postId, $link, $data, $collectionHandle, $entrySlug, $entryId, $contentProcessor);

            if ($content !== null) {
                // The first key is the entry field; any further keys reach inside its rows
                $keys = explode('.', $field);
                $first = array_shift($keys);
                $current = $data[$first] ?? [];
                $data[$first] = $keys === [] ? $content : self::put(\is_array($current) ? $current : [], $keys, $content);
            }
        }

        // Import each image from its attachment, reporting one that does not import
        $files = [];

        foreach ($fields['images'] as $field => $attachmentId) {
            $path = $this->importAttachment($attachmentId, 'images', $field, $site, $xmlParser, $assetImporter, $output, $link);

            if ($path === null) {
                $files[] = "{$field}: attachment {$attachmentId} was not imported";

                continue;
            }

            $data[$field] = $path;
        }

        // Surface the featured image's photo credit, where the blueprint carries the toggle
        // and the imported image has a credit (#789)
        if (
            isset($data['featured_image_16_9'], $fields['images']['featured_image_16_9'])
            && FeaturedImageCreditResolver::blueprintCarriesToggle($collectionHandle, $blueprint)
            && FeaturedImageCreditResolver::hasCredit($fields['images']['featured_image_16_9'], $xmlParser->getAttachments())
        ) {
            $data['featured_image_credit_query'] = true;
        }

        // Import each document row's PDF, leaving out a row whose file does not import
        $documents = [];

        foreach ($fields['documents'] as $document) {
            $path = $this->importAttachment($document['attachment'], 'files', "{$document['key']}_document_file", $site, $xmlParser, $assetImporter, $output, $link);

            if ($path === null) {
                $files[] = "{$document['key']}: attachment {$document['attachment']} was not imported, so the row is not imported";

                continue;
            }

            $documents[] = [...$document['row'], 'file' => $path];
        }

        if ($documents !== []) {
            $data['documents'] = $documents;
        }

        // Write every field the import owns that has no value as null, so an overwrite clears
        // one WordPress emptied rather than keeping it (#1176, #1185), and with it the fields of
        // the type an overwritten entry had before (#1252)
        $previousBlueprint = $existing instanceof Entry && $this->entryOverwriteBehavior === 'Overwrite matching files' ? self::storedBlueprint($existing) : null;
        $this->writeEmptyOwnedFields($data, $blueprint, $previousBlueprint, $collectionHandle);

        // Report every value left out, and every value to check
        $this->report('clinical_resource_values_not_imported', '; not imported', [...$fields['unreadable'], ...$links['unreadable'], ...$files], $site, $postId, $title, $output);
        $this->report('clinical_resource_values_to_check', '', $fields['notes'], $site, $postId, $title, $output);

        // Record when WordPress last modified the resource
        $this->addUpdatedAtField(
            $data,
            $resource,
            'ClinicalResourceEntryCreator::importResource'
        );

        // Register the resource's URL for internal link resolution
        LinkProcessor::registerUrlMapping($link, $postId);

        // Save, published only when the resource is published in WordPress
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
            // Leave each link to a post no entry carries yet to the final pass, keyed by
            // the id the entry was saved under, which an additional file changes
            $savedId = $entry->id();

            if ($links['pending'] !== [] && \is_string($savedId)) {
                DeferredClinicalResourceLinks::defer($collectionHandle, $savedId, $site, $postId, $title, self::ITEM_LABEL, $links['pending'], $relationshipMapper);
            }

            $this->addPageData(
                $postId,
                $entryId,
                '0',
                $menuOrder,
                $title !== '' ? $title : 'Untitled '.self::ITEM_LABEL,
                $link,
                $entry
            );

            return self::IMPORTED;
        }

        Log::warning("ClinicalResourceEntryCreator::importResource: Clinical resource {$postId} '{$title}' did not save as an entry", ['site' => $site, 'post_id' => $postId, 'title' => $title, 'status' => $status, 'entry_url' => $link]);

        return self::NOT_SAVED;
    }

    /**
     * Import one attachment into an asset container.
     *
     * @param  string  $attachmentId  The WordPress attachment id
     * @param  string  $container  The asset container
     * @param  string  $description  What the file is, for the log
     * @param  string  $site  The site handle
     * @param  XmlParser  $xmlParser  Parser instance, for the attachments
     * @param  AssetImporter  $assetImporter  Imports the file
     * @param  OutputInterface  $output  Console output
     * @param  string  $link  The resource's WordPress URL, for the log
     * @return ?string The asset path, or the attachment URL with uploads off; null when it does not import
     */
    private function importAttachment(
        string $attachmentId,
        string $container,
        string $description,
        string $site,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        string $link
    ): ?string {
        $path = FileProcessor::importFileFromAttachmentWithDisabledUploadHandling(
            $attachmentId,
            $xmlParser->getAttachments(),
            $site,
            $assetImporter,
            $output,
            $container,
            $description,
            'ClinicalResourceEntryCreator::importResource',
            $link
        );

        // With uploads off the path is the attachment URL, which is never blank; the blank
        // check guards an asset importer that answers an empty path
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return $path === '' ? null : $path;
    }

    /**
     * Write each field the import owns, and has no value for, as null (#1185).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so a
     * field WordPress emptied must be written empty or the stale value survives. The same
     * holds for the fields of the type an overwritten entry had before, which its new type
     * does not write (#1252). They are cleared only when the type changed: the site stores
     * the providers and ontology links it derives for a spotlight in fields another type
     * owns. A value already in the data is left as it is.
     *
     * @param  array<int|string, mixed>  &$data  The entry data, completed in place
     * @param  string  $blueprint  The blueprint the resource is saved under
     * @param  ?string  $previousBlueprint  The blueprint of the entry being overwritten, or null when there is none to clear
     * @param  string  $collectionHandle  The collection the resource is saved in
     */
    private function writeEmptyOwnedFields(
        array &$data,
        string $blueprint,
        ?string $previousBlueprint,
        string $collectionHandle
    ): void {
        $fields = self::importedFields($blueprint, $collectionHandle);

        // The previous type's fields; the same type again adds none
        if ($previousBlueprint !== null) {
            $fields = [...$fields, ...self::importedFields($previousBlueprint, $collectionHandle)];
        }

        foreach ($fields as $field) {
            if (! \array_key_exists($field, $data)) {
                $data[$field] = null;
            }
        }
    }

    /**
     * The fields an import writes on a blueprint: the mapped values
     * (`ClinicalResourceFieldMapper::ownedFields()`), the links the blueprint imports, and
     * the featured image's credit toggle where the blueprint carries it.
     *
     * @param  string  $blueprint  The blueprint
     * @param  string  $collectionHandle  The collection the blueprint belongs to
     * @return list<string> The field handles
     */
    private static function importedFields(
        string $blueprint,
        string $collectionHandle
    ): array {
        // The links a spotlight imports differ from every other blueprint's
        $relationships = $blueprint === ClinicalResourceFieldMapper::SPOTLIGHT ? self::SPOTLIGHT_RELATIONSHIPS : self::RELATIONSHIPS;
        $fields = [...ClinicalResourceFieldMapper::ownedFields($blueprint), ...array_column($relationships, 'field')];

        // The credit toggle, only where the blueprint has the field
        if (FeaturedImageCreditResolver::blueprintCarriesToggle($collectionHandle, $blueprint)) {
            $fields[] = 'featured_image_credit_query';
        }

        return $fields;
    }

    /**
     * The blueprint a stored entry was imported on.
     *
     * @param  Entry  $entry  The stored entry
     * @return ?string The handle, or null for a blueprint no import writes or one that no longer exists
     */
    private static function storedBlueprint(Entry $entry): ?string
    {
        try {
            $blueprint = $entry->blueprint();
        } catch (BlueprintNotFoundException) {
            // An entry left on a removed blueprint has no known fields to clear, and still imports
            return null;
        }

        // An entry's blueprint is always a Blueprint; the check only narrows the type
        // owner: @joshdaugherty, review: 2027-03-29
        // @pest-mutate-ignore: InstanceOfToTrue
        $handle = $blueprint instanceof Blueprint ? $blueprint->handle() : null;

        return array_find(ClinicalResourceFieldMapper::BLUEPRINTS, static fn (string $known): bool => $known === $handle);
    }

    /**
     * Write a value at a path of keys inside an array.
     *
     * @param  array<array-key, mixed>  $array  The array
     * @param  non-empty-list<string>  $keys  The keys, outermost first
     * @param  mixed  $value  The value
     * @return array<array-key, mixed> The array with the value written
     */
    private static function put(
        array $array,
        array $keys,
        mixed $value
    ): array {
        $key = array_shift($keys);

        // The last key takes the value; an earlier one descends, making the level it lacks
        if ($keys === []) {
            $array[$key] = $value;

            // Without this return put() recurses on an empty key list until the process dies, so the
            // mutant can only time out, never fail a test
            // @pest-mutate-ignore: RemoveEarlyReturn
            return $array;
        }

        $current = $array[$key] ?? [];
        $array[$key] = self::put(\is_array($current) ? $current : [], $keys, $value);

        return $array;
    }

    /**
     * Indicates whether this content type uses ShowPeople functionality.
     *
     * @return bool Always false; clinical resources carry no ShowPeople shortcodes
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Get the post categories this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; clinical resources carry no categories
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Get the post tags this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; clinical resources carry no tags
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
        // Clinical resources write no taxonomy terms
    }
}
