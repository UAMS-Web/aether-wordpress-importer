<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns\FindsExistingLocations;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\Concerns\ReadsLocationMedia;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationBrandMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationDescriptionMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFacilityMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationLanguageMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationParentOverrides;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationRegularHoursMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationRepeaterMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSchemaMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationServiceLineMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationSpecialHoursMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportFailures;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\StageTimer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressParent;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `clinical_locations` entries for WordPress `location` posts (wordpress-importer#7).
 *
 * Each location becomes an entry on the `location` blueprint. Its plain values come
 * from `LocationFieldMapper`, its rich text is converted to Bard, and its weekly
 * hours become `regular_hours` rules through `LocationRegularHoursMapper`, and its
 * current modified hours `special_hours` sets through `LocationSpecialHoursMapper`.
 * Its repeaters (additional phones, NPI, Epic DEP ids, Press Ganey ids, MyChart scheduling options)
 * become replicators through `LocationRepeaterMapper`, and its terms are matched to
 * existing Statamic terms through `LocationTermMatcher`, and its building to its
 * `points_of_interest` entry through `LocationFacilityMatcher`, and its service lines to
 * `organizations` entries through `LocationServiceLineMatcher`, and its interpreter
 * languages to BCP 47 codes through `LocationLanguageMapper`, and its schema fields
 * through `LocationSchemaMapper`, and its third-party brand to its `organizations`
 * entry through `LocationBrandMatcher`. Its featured image (`_thumbnail_id`), wayfinding
 * photo and photo gallery are imported into the `images` container. Each
 * location is placed under its WordPress parent location (`location_parent_id`,
 * when `location_parent` is on) in the collection's structure tree: the parent is
 * a structural one, so it is handed to `TreeBuilder` through the page data rather
 * than stored as a field. A child location writes only the address and parking parts
 * its override switches turn on, and inherits the rest from its parent, through
 * `LocationParentOverrides` (wordpress-importer#84). An overwritten location for which
 * WordPress names no building keeps its facility, its answer and its floor (#1347).
 *
 * Its links to providers, areas of expertise, conditions, treatments and clinical
 * resources are resolved through `ClinicalRelationshipMapper` to the entries those
 * imports made, in WordPress order (#700). Most of those post types import after
 * locations, so a post no entry carries yet is finished in the final deferred pass
 * (`DeferredClinicalResourceLinks`), and one still without an entry is reported then.
 * The links a save writes are the whole field; the final pass adds the ones it finishes
 * to the field as that save left it.
 *
 * Overwriting a location updates the saved entry in place and replaces its data with
 * what the import writes, as a first import of the same post would (#818). A value
 * WordPress no longer holds is gone, links and repeater rows included. The entry keeps
 * its ID; its slug, title and WordPress URL when the post carries none; and its place in
 * the tree when the post names no parent. A Press Ganey id set in the Control Panel is
 * replaced too, which reverses #863's rule that kept it.
 *
 * A value a mapper could not read, or chose not to import, is left out and recorded
 * as a `location_values_not_imported` content warning naming the site, the WordPress
 * post id and title, and the value, so the run's summary lists it. A value imported
 * as written but worth an editor's check is recorded as `location_values_to_check`.
 */
class LocationEntryCreator extends BaseEntryCreator
{
    use FindsExistingLocations;
    use ReadsFindADocItems;
    use ReadsLocationMedia;

    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'location';

    /**
     * The blueprint every imported location uses.
     */
    public const string BLUEPRINT = 'location';

    /**
     * What a location is called in a console line and an untitled entry.
     */
    public const string ITEM_LABEL = 'Location';

    /**
     * Each link to another Find-a-Doc post: its meta key, as its entry field and the
     * collection its posts are imported into (#700).
     *
     * @var array<string, array{field: string, collection: string}>
     */
    public const array RELATIONSHIPS = [
        'physician_locations' => ['field' => 'physician_locations', 'collection' => 'people'],
        'location_expertise' => ['field' => 'expertise', 'collection' => 'clinical_expertise'],
        'location_conditions_cpt' => ['field' => 'conditions', 'collection' => 'clinical_conditions'],
        'location_treatments_cpt' => ['field' => 'treatments', 'collection' => 'clinical_services'],
        'location_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
    ];

    /**
     * Every entry field the import owns, so it writes each on every import (#1190).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so a
     * field WordPress emptied, or one a child location inherits, is written as `null`
     * rather than left out.
     *
     * @return list<string> The fields, without repeats
     */
    public static function ownedFields(): array
    {
        return [
            ...LocationFieldMapper::fields(),
            // The parking facility inherit switch a child location writes
            'parking_facility_inherit_query',
            ...LocationRepeaterMapper::FIELDS,
            ...array_column(LocationTermMatcher::TAXONOMIES, 'field'),
            'facility',
            'service_line_query',
            'service_line',
            'interpreter_query',
            'interpreter_language',
            ...LocationSchemaMapper::fields(),
            'brand_organization',
            'featured_image',
            'wayfinding_image',
            'gallery_image',
            ...array_column(self::RELATIONSHIPS, 'field'),
            'regular_hours',
            'about',
            'description_sections',
            'special_hours',
            'wordpress_source_site',
            'wordpress_author_login',
        ];
    }

    /**
     * The export's portal details for the term report, by parser, so they are read once.
     *
     * @var array<int, array<string, string>>
     */
    private array $portalDetails = [];

    /**
     * Create the creator.
     *
     * @param  LocationFieldMapper  $fieldMapper  Maps the plain values
     * @param  LocationRegularHoursMapper  $hoursMapper  Maps the weekly hours
     * @param  LocationSpecialHoursMapper  $specialHoursMapper  Maps the modified hours
     * @param  LocationRepeaterMapper  $repeaterMapper  Maps the repeaters
     * @param  LocationTermMatcher  $termMatcher  Matches the terms
     * @param  LocationFacilityMatcher  $facilityMatcher  Matches the building
     * @param  LocationServiceLineMatcher  $serviceLineMatcher  Matches the service lines
     * @param  LocationLanguageMapper  $languageMapper  Maps the interpreter languages
     * @param  LocationSchemaMapper  $schemaMapper  Maps the schema fields
     * @param  LocationBrandMatcher  $brandMatcher  Matches the third-party brand
     * @param  LocationDescriptionMapper  $descriptionMapper  Splits the description into the lead and its sections
     * @param  LocationParentOverrides  $parentOverrides  Keeps only the address and parking a child location overrides
     * @param  ClinicalRelationshipMapper  $relationshipMapper  Resolves the links to other Find-a-Doc posts, leaving a post no entry carries yet for the final pass
     */
    public function __construct(
        private readonly LocationFieldMapper $fieldMapper = new LocationFieldMapper,
        private readonly LocationRegularHoursMapper $hoursMapper = new LocationRegularHoursMapper,
        private readonly LocationSpecialHoursMapper $specialHoursMapper = new LocationSpecialHoursMapper,
        private readonly LocationRepeaterMapper $repeaterMapper = new LocationRepeaterMapper,
        private readonly LocationTermMatcher $termMatcher = new LocationTermMatcher,
        private readonly LocationFacilityMatcher $facilityMatcher = new LocationFacilityMatcher,
        private readonly LocationServiceLineMatcher $serviceLineMatcher = new LocationServiceLineMatcher,
        private readonly LocationLanguageMapper $languageMapper = new LocationLanguageMapper,
        private readonly LocationSchemaMapper $schemaMapper = new LocationSchemaMapper,
        private readonly LocationBrandMatcher $brandMatcher = new LocationBrandMatcher,
        private readonly LocationDescriptionMapper $descriptionMapper = new LocationDescriptionMapper,
        private readonly LocationParentOverrides $parentOverrides = new LocationParentOverrides,
        private readonly ClinicalRelationshipMapper $relationshipMapper = new ClinicalRelationshipMapper(self::RELATIONSHIPS, deferMissing: true)
    ) {}

    /**
     * Whether the entries store the WordPress parent the tree places them by (#1023).
     */
    protected function tracksWordPressParent(): bool
    {
        return true;
    }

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

        // Read the slugs the export sets, for the items that carry none (#894)
        $this->readExportSlugs($xmlStreamParser, self::POST_TYPE);

        // Import each location
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $location) {
            ImportFailures::attempt(self::POST_TYPE);
            $stages = new StageTimer;

            // A location Statamic cannot save is reported and the rest still import (#909)
            try {
                $this->importLocation(
                    $location,
                    $site,
                    $collectionHandle,
                    $xmlParser,
                    $assetImporter,
                    $output,
                    $contentProcessor,
                    $stages
                );
            } catch (RuntimeException $failure) {
                $slug = Str::trim(XpathHelper::getStringValue($location, 'wp:post_name'));
                $postId = XpathHelper::getStringValue($location, 'wp:post_id');
                ImportFailures::record(self::POST_TYPE, $slug, $postId, $failure->getMessage());
                $output->writeln("<error>Location '{$slug}' (post {$postId}) was not imported: {$failure->getMessage()}</error>");
            }

            // Name the stage a slow location spent its time in, a location that failed included (#907)
            $stages->report($output, "Location '".Str::trim(XpathHelper::getStringValue($location, 'wp:post_name'))."'");

            // Release the location before the next one in this long-running loop
            unset($location);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        $this->resolveParentsOutsideExport($collectionHandle, $site, self::sourceUrlKey($xmlParser->getBaseBlogUrl()), $output);

        return $this->pageData;
    }

    /**
     * Match explicitly requested parents that were omitted from this export.
     */
    private function resolveParentsOutsideExport(
        string $collection,
        string $site,
        ?string $sourceSite,
        OutputInterface $output
    ): void {
        $resolved = [];
        foreach ($this->pageData as $key => $row) {
            if (! \is_array($row)) {
                continue;
            }

            $parent = $row['parent'] ?? null;
            if (! \is_string($parent) || ! ctype_digit($parent) || $parent === '0' || isset($this->pageData[$parent])) {
                continue;
            }

            // A post id and a blog identify the parent, so the URL the lookup also takes is never read
            if (! array_key_exists($parent, $resolved)) {
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                $resolved[$parent] = $sourceSite === null
                    ? null
                    : $this->findExistingLocation($collection, $site, (int) $parent, $sourceSite, '')?->id();
            }

            $entry = $resolved[$parent];
            if (\is_string($entry)) {
                $this->pageData[$key] = [...$row, 'requested_parent_entry' => $entry];

                continue;
            }

            $this->pageData[$key] = [...$row, 'parent' => ''];
            $title = $row['title'] ?? null;
            $this->report(
                'location_values_not_imported',
                '; keeping the saved parent when available',
                ["location parent {$parent}: no matching location from this WordPress site"],
                $site,
                (string) $key,
                \is_string($title) ? $title : '',
                $output
            );
        }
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
     * @param  StageTimer  $stages  Times each stage
     */
    private function importLocation(
        SimpleXMLElement $location,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ContentProcessor $contentProcessor,
        StageTimer $stages
    ): void {
        // Read the location's identity
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($location, 'title'));
        $slug = Str::trim(XpathHelper::getStringValue($location, 'wp:post_name'));
        $postId = XpathHelper::getStringValue($location, 'wp:post_id');

        // Note the post as one the run carries, so a link to it is not read as a link to nothing (#816)
        $this->recordRunPost($collectionHandle, $site, $postId);
        $status = Str::trim(XpathHelper::getStringValue($location, 'wp:status'));
        $menuOrder = (int) XpathHelper::getStringValue($location, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($location);
        $link = Str::trim(XpathHelper::getStringValue($location, 'link'));
        $meta = $this->postMeta($location);

        // Record the location's URL for accurate log context
        ProcessingContext::setWordPressPageLink($link);

        // Generate the entry slug and id
        [$entrySlug, $entryId] = $this->generateSlugAndId(
            $this->slugForItem($collectionHandle, $site, $slug, $postId, $title),
            $postId,
            $title
        );

        // The WordPress site and post ID stay the same when a location is renamed.
        $sourceSite = self::sourceUrlKey($xmlParser->getBaseBlogUrl());
        $existing = $this->findExistingLocation(
            $collectionHandle,
            $site,
            WordPressSource::id($postId),
            $sourceSite,
            $link
        );
        $stages->mark('finding the saved entry');

        // An empty parent signals a rerun that should use the saved tree. Zero places the entry at the root.
        // A missing value is blank: neither 0 nor 1, and no parent id
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $parentChoice = $meta['location_parent'] ?? '';
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        $requestedParent = Str::trim($meta['location_parent_id'] ?? '');
        $parentId = match (true) {
            $parentChoice === '0' => '0',
            $parentChoice === '1' && ctype_digit($requestedParent) => $requestedParent,
            // The behavior is always a string, which no loose comparison confuses with these
            // @pest-mutate-ignore: TrueToFalse
            $existing instanceof Entry && \in_array($this->entryOverwriteBehavior, ['Overwrite matching files', 'Skip matching files'], true) => '',
            default => '0',
        };

        // Honor "Skip matching files", keeping the skipped entry in the tree
        if ($existing instanceof Entry && $this->entryOverwriteBehavior === 'Skip matching files') {
            LinkProcessor::registerUrlMapping($link, $postId);
            $this->addPageData($postId, $entryId, $parentId, $menuOrder, $title, $link, $existing);
            $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");

            return;
        }

        $previous = $this->entryOverwriteBehavior === 'Overwrite matching files' ? $existing : null;
        $savedSlug = $previous?->slug();
        if ($slug === '' && \is_string($savedSlug)) {
            $entrySlug = $savedSlug;
        }

        // Read the content under the ID the save is given, so what it holds back is found by it (#1275)
        $existingId = $existing?->id();
        if (\is_string($existingId)) {
            $entryId = $existingId;
        }

        $output->writeln("Processing location '$entrySlug'...");

        // Map the plain values and the weekly hours
        $fields = $this->fieldMapper->map($meta);
        $hours = $this->hoursMapper->map($meta);
        $special = $this->specialHoursMapper->map($meta);
        $repeaters = $this->repeaterMapper->map($meta);
        $description = $this->descriptionMapper->map($meta);
        $categories = $this->categories($location);
        // A missing Google Business Profile category is reported with the collection a
        // curator lists in the seeded term's `collections` (wordpress-importer#50)
        $details = $this->portalDetails($xmlParser);

        foreach ($categories as $category) {
            if ($category['taxonomy'] === 'gmb_cat_location') {
                $details["gmb_cat_location:{$category['slug']}"] = "seed it with {$collectionHandle} in its collections";
            }
        }

        $terms = $this->termMatcher->map($categories, $details);
        $facility = $this->facilityMatcher->map($categories);
        $serviceLines = $this->serviceLineMatcher->map($meta['location_service_line'] ?? '', $this->exportTerms($xmlParser, 'service_line'));
        $languages = $this->languages($categories, $meta['location_interpreter_languages'] ?? '', $xmlParser);
        $interpreter = $this->languageMapper->map($languages['terms']);
        $schema = $this->schemaMapper->map($meta);
        $brand = $this->brandMatcher->map($meta, $this->exportTerms($xmlParser, 'brand_organization'));
        $stages->mark('fields and terms');
        $images = $this->images($meta, $site, $xmlParser, $assetImporter, $output, $link);
        $stages->mark('images');
        $links = $this->relationshipMapper->map($meta, $site);
        $stages->mark('links');

        $data = [
            'blueprint' => self::BLUEPRINT,
            'id' => $entryId,
            'title' => $title,
            // A location whose post stores no usable choice follows the usual rules (#867)
            'provider_qualification' => LocationFieldMapper::DEFAULT_PROVIDER_QUALIFICATION,
            ...$fields['data'],
            ...$repeaters['data'],
            ...$terms['data'],
            ...$facility['data'],
            ...$serviceLines['data'],
            ...$interpreter['data'],
            ...$schema['data'],
            ...$brand['data'],
            ...$images['data'],
            ...$links['data'],
            'original_wordpress_url' => $link,
            // The author key the migration redirect generator reads (wordpress-importer-archive#446)
            ...XpathHelper::extractMigrationRedirectMetadata($location),
            // The site-qualified source key (#942)
            ...WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $location),
            // The posts it names, to tell its own links from the other side's (#1283)
            ...SharedRelationships::stamp($meta, self::RELATIONSHIPS),
            // The WordPress parent the tree places it by (#1023)
            ...WordPressParent::stamp($parentId),
        ];

        if ($sourceSite !== null) {
            $data['wordpress_source_site'] = $sourceSite;
        }

        if ($hours['rules'] !== []) {
            $data['regular_hours'] = $hours['rules'];
        }

        // A child writes only the address and parking parts it overrides, and inherits the rest
        $overrides = $this->parentOverrides->apply($meta, $data, $fields['richText']);
        $data = $overrides['data'];

        // Convert each rich-text value to Bard
        $toBard = fn (string $html, string $field): ?array => $this->toBard($html, $field, 'location', $site, $assetImporter, $output, $xmlParser, $title, $postId, $link, $data, $collectionHandle, $entrySlug, $entryId, $contentProcessor);

        foreach ($overrides['richText'] as $handle => $html) {
            $content = $toBard($html, $handle);

            if ($content !== null) {
                $data[$handle] = $content;
            }
        }

        // On a top-level location, only a usable body implies that parking instructions should
        // stop inheriting; a child's switches already set its inheritance
        foreach (LocationFieldMapper::PARKING_INHERIT as $handle => [$overrideKey, $bodyKey]) {
            if (! LocationParentOverrides::isChild($meta) && ($meta[$overrideKey] ?? '') === '' && ! isset($data[LocationFieldMapper::RICH_TEXT[$bodyKey]])) {
                unset($data[$handle]);
            }
        }

        // The lead description, and each description section with its body converted to Bard
        $lead = $toBard($description['lead'], 'about');

        if ($lead !== null) {
            $data['about'] = $lead;
        }

        $sections = [];

        foreach ($description['sets'] as $index => $set) {
            // Every set has a body, and a blank one would convert to nothing as well
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $body = $toBard($description['bodies'][$index] ?? '', "description_sections.{$index}.body");

            if ($body !== null) {
                $sections[] = [...$set, 'body' => $body];
            }
        }

        if ($sections !== []) {
            $data['description_sections'] = $sections;
        }

        // Each current modified-hours set, its description converted to Bard
        if ($special['sets'] !== []) {
            $sets = $special['sets'];

            foreach ($special['descriptions'] as $index => $html) {
                $content = $toBard($html, "special_hours.{$index}.description");

                if ($content !== null) {
                    $sets[$index]['description'] = $content;
                } elseif (($sets[$index]['telemedicine_note_only'] ?? false) === true) {
                    unset($sets[$index], $special['notes'][$index]);
                    $special['unreadable'][] = 'telemedicine modified hours: the notice could not be converted';
                }
            }

            // Only the last set, the telemedicine notice, is ever removed, so the keys stay a list
            if ($sets !== []) {
                // @pest-mutate-ignore: UnwrapArrayValues
                $data['special_hours'] = array_values($sets);
            }
        }

        // Each scheduling option's fallback, converted to Bard. A fallback is read from a
        // scheduling row, so the options are always there when a fallback is
        // @pest-mutate-ignore: CoalesceRemoveLeft
        $options = $data['mychart_scheduling_options'] ?? null;
        if (\is_array($options)) {
            foreach ($repeaters['fallbacks'] as $index => $html) {
                $content = $toBard($html, "mychart_scheduling_options.{$index}.fallback");

                // @pest-mutate-ignore: CoalesceRemoveLeft
                if ($content !== null && \is_array($options[$index] ?? null)) {
                    $options[$index]['fallback'] = $content;
                }
            }

            $data['mychart_scheduling_options'] = $options;
        }

        $stages->mark('rich text');

        // Report every value left out, and every value to check
        $this->report(
            'location_values_not_imported',
            '; not imported',
            [...$fields['unreadable'], ...$description['unreadable'], ...$hours['unreadable'], ...$special['unreadable'], ...$repeaters['unreadable'], ...$terms['unreadable'], ...$facility['unreadable'], ...$serviceLines['unreadable'], ...$languages['unreadable'], ...$interpreter['unreadable'], ...$schema['unreadable'], ...$brand['unreadable'], ...$images['unreadable'], ...$links['unreadable']],
            $site,
            $postId,
            $title,
            $output
        );
        $this->report('location_values_to_check', '', [...$special['notes']], $site, $postId, $title, $output);

        // Record when WordPress last modified the location
        $this->addUpdatedAtField(
            $data,
            $location,
            'LocationEntryCreator::importLocation'
        );

        // An overwrite keeps the saved title and URL when the post carries none, since a
        // location without them could not be named or found again (#818)
        if ($previous instanceof Entry) {
            foreach (['title' => $title, 'original_wordpress_url' => $link] as $handle => $incoming) {
                if (Str::trim($incoming) === '') {
                    $data[$handle] = $previous->get($handle);
                }
            }

            foreach ($this->keptFacilityFields($meta, $categories, $data) as $handle) {
                $data[$handle] = $previous->get($handle);
            }
        }

        // ---
        // Write every field the import owns that has no value as null, so an overwrite
        // clears one WordPress emptied, or one a child now inherits, rather than keeping
        // it (#1176, #1190). Statamic leaves null values out of the file.
        // ---
        foreach (self::ownedFields() as $field) {
            if (! \array_key_exists($field, $data)) {
                $data[$field] = null;
            }
        }

        $published = $status === 'publish' || ($status === '' && $previous?->published() === true);
        $entry = $this->saveEntry(
            $collectionHandle,
            $site,
            $entrySlug,
            $data,
            $output,
            null,
            $published,
            $postDate
        );
        $stages->mark('save');

        // A save either returns the entry or throws; the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if ($entry instanceof Entry) {
            $savedTitle = $data['title'] ?? null;
            // The data always carries the URL; the default only states the type
            // @pest-mutate-ignore: CoalesceRemoveLeft
            $savedLink = $data['original_wordpress_url'] ?? null;
            $pageLink = \is_string($savedLink) ? $savedLink : $link;
            LinkProcessor::registerUrlMapping($pageLink, $postId);
            $this->addPageData(
                $postId,
                $entryId,
                $parentId,
                $menuOrder,
                \is_string($savedTitle) && $savedTitle !== '' ? $savedTitle : 'Untitled '.self::ITEM_LABEL,
                $pageLink,
                $entry
            );

            // Finish the links to posts imported after the location once every collection exists
            $savedId = $entry->id();
            if ($links['pending'] !== [] && \is_string($savedId)) {
                DeferredClinicalResourceLinks::defer($collectionHandle, $savedId, $site, $postId, $title, self::ITEM_LABEL, $links['pending'], $this->relationshipMapper, 'location_values_not_imported');
            }
        }
    }

    /**
     * Get the facility fields an overwritten location keeps as they are (#1347).
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @param  list<array{taxonomy: string, slug: string, name: string}>  $categories  The location's `<category>` elements
     * @param  array<int|string, mixed>  $data  The values to write
     * @return list<string> The fields to keep
     */
    private function keptFacilityFields(array $meta, array $categories, array $data): array
    {
        // WordPress names no building, so a link added by hand stays, with its answer and floor
        if (LocationFacilityMatcher::buildings($categories) === []) {
            return ['facility', 'facility_query', 'facility_level'];
        }

        // The building it names matched an entry, or is the parent's to give
        $inherits = LocationParentOverrides::isChild($meta) && ($data['parent_address_override_facility_query'] ?? false) !== true;

        return isset($data['facility']) || $inherits ? [] : ['facility'];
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
