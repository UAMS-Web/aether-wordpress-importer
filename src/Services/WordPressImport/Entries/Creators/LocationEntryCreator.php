<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredClinicalResourceLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationBrandMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationDescriptionMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationEntryWriter;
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
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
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
 * `facilities` entry through `LocationFacilityMatcher`, and its service lines to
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
 * `LocationParentOverrides` (wordpress-importer#84).
 *
 * Its links to providers, areas of expertise, conditions, treatments and clinical
 * resources are resolved through `ClinicalRelationshipMapper` to the entries those
 * imports made, in WordPress order (#700). Most of those post types import after
 * locations, so a post no entry carries yet is finished in the final deferred pass
 * (`DeferredClinicalResourceLinks`), and one still without an entry is reported then.
 * The host keeps each link on both sides, and a target's own import may already have
 * added itself to the field, so the location's links are added to the saved ones rather
 * than replacing them.
 *
 * A value a mapper could not read, or chose not to import, is left out and recorded
 * as a `location_values_not_imported` content warning naming the site, the WordPress
 * post id and title, and the value, so the run's summary lists it. A value imported
 * as written but worth an editor's check is recorded as `location_values_to_check`.
 */
class LocationEntryCreator extends BaseEntryCreator
{
    use ReadsFindADocItems;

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
            $slug,
            $postId,
            $title
        );

        // The WordPress site and post ID stay the same when a location is renamed.
        $migrationMetadata = XpathHelper::extractMigrationRedirectMetadata($location);
        $postNumber = $migrationMetadata['wordpress_post_id'] ?? null;
        $sourceSite = self::sourceUrlKey($xmlParser->getBaseBlogUrl());
        $existing = $this->findExistingLocation(
            $collectionHandle,
            $site,
            \is_int($postNumber) ? $postNumber : null,
            $sourceSite,
            $link
        );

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
        $images = $this->images($meta, $site, $xmlParser, $assetImporter, $output, $link);
        $links = $this->relationshipMapper->map($meta, $site);

        $data = [
            'blueprint' => self::BLUEPRINT,
            'id' => $existing?->id() ?? $entryId,
            'title' => $title,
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
            // Loose keys the migration redirect generator reads (wordpress-importer-archive#446)
            ...$migrationMetadata,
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
        $toBard = fn (string $html): ?array => $this->toBard($html, $site, $assetImporter, $output, $xmlParser, $title, $postId, $link, $data, $collectionHandle, $entrySlug, $entryId, $contentProcessor);

        foreach ($overrides['richText'] as $handle => $html) {
            $content = $toBard($html);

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
        $lead = $toBard($description['lead']);

        if ($lead !== null) {
            $data['about'] = $lead;
        }

        $sections = [];

        foreach ($description['sets'] as $index => $set) {
            // Every set has a body, and a blank one would convert to nothing as well
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            $body = $toBard($description['bodies'][$index] ?? '');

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
                $content = $toBard($html);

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
                $content = $toBard($html);

                // @pest-mutate-ignore: CoalesceRemoveLeft
                if ($content !== null && \is_array($options[$index] ?? null)) {
                    $options[$index]['fallback'] = $content;
                }
            }

            $data['mychart_scheduling_options'] = $options;
        }

        $telemedicineDisabled = ($meta[LocationRegularHoursMapper::TELEMEDICINE_QUERY] ?? null) === '0';
        $telemedicineNoticeCanceled = $telemedicineDisabled || ($meta[LocationSpecialHoursMapper::TELEMEDICINE_SWITCH] ?? null) === '0';
        $incomingNotices = $data['special_hours'] ?? null;
        // Modes are strings, which no loose comparison confuses with these
        // @pest-mutate-ignore: TrueToFalse
        $telemedicineNoticeImported = \is_array($incomingNotices)
            && \in_array('wordpress_telemedicine', array_map(self::specialHoursMode(...), $incomingNotices), true);
        if ($previous instanceof Entry && ($telemedicineNoticeCanceled || $telemedicineNoticeImported)) {
            $savedNotices = $previous->get('special_hours');
            // @pest-mutate-ignore: TrueToFalse
            if (\is_array($savedNotices) && \in_array('telemedicine', array_map(self::specialHoursMode(...), $savedNotices), true)) {
                $special['notes'][] = 'telemedicine modified hours: review the saved telemedicine notice without an import ID if it came from WordPress';
            }
        }

        // A Press Ganey id the entry already holds is kept, since it may have been set in the
        // Control Panel; a different one from WordPress is reported for review (#863)
        $pressGaneyNotes = [];
        $savedPressGaney = self::rowItems($previous?->get('press_ganey_id'));
        $incomingPressGaney = self::rowItems($data['press_ganey_id'] ?? null);
        if ($savedPressGaney !== [] && $incomingPressGaney !== []) {
            if ($savedPressGaney !== $incomingPressGaney) {
                $pressGaneyNotes[] = \sprintf(
                    "press_ganey_id: the entry holds '%s' and WordPress holds '%s', so the entry's value is kept",
                    implode(', ', $savedPressGaney),
                    implode(', ', $incomingPressGaney)
                );
            }

            unset($data['press_ganey_id']);
        }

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
        $this->report('location_values_to_check', '', [...$special['notes'], ...$facility['notes'], ...$pressGaneyNotes], $site, $postId, $title, $output);

        // Record when WordPress last modified the location
        $this->addUpdatedAtField(
            $data,
            $location,
            'LocationEntryCreator::importLocation'
        );

        if ($previous instanceof Entry) {
            $data = $this->mergeLocationUpdate($previous, $data, $telemedicineDisabled, $telemedicineNoticeCanceled);
        } else {
            // Statamic also leaves null values out of the file; the filter keeps the entry's data clean
            // @pest-mutate-ignore: UnwrapArrayFilter
            $data = array_filter($data, static fn (mixed $value): bool => $value !== null);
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
     * Apply populated WordPress values over saved fields on a location rerun.
     *
     * @param  array<int|string, mixed>  $incoming  Mapped WordPress values
     * @param  bool  $telemedicineDisabled  WordPress explicitly turned off the service
     * @param  bool  $telemedicineNoticeCanceled  WordPress explicitly turned off the temporary schedule or service
     * @return array<int|string, mixed> Updated location fields
     */
    private function mergeLocationUpdate(
        Entry $existing,
        array $incoming,
        bool $telemedicineDisabled,
        bool $telemedicineNoticeCanceled
    ): array {
        $existingData = $existing->data();
        // An entry's data is always a collection; the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $existingData instanceof Collection) {
            throw new RuntimeException('Could not read saved location fields before updating the entry.');
        }

        // Mappers use null only for an explicit "None" selection.
        $clears = array_filter($incoming, static fn (mixed $value): bool => $value === null);
        $saved = array_diff_key($existingData->all(), $clears);
        $updates = array_filter($incoming, static fn (mixed $value): bool => $value !== null
            && $value !== []
            && (! \is_string($value) || Str::trim($value) !== ''));

        // Each address component is a separate WordPress field. Populated lists replace the saved list.
        $address = $updates['address'] ?? null;
        $savedAddress = $saved['address'] ?? null;
        if (\is_array($address) && \is_array($savedAddress)) {
            $updates['address'] = array_replace($savedAddress, $address);
        }

        // These lists combine independent WordPress sources. Update only the groups an import populated.
        $groupBy = [
            'description_sections' => static fn (mixed $row): string => \is_array($row) && \is_string($row['type'] ?? null) ? $row['type'] : '',
            'regular_hours' => self::weeklyHoursMode(...),
            'special_hours' => self::specialHoursMode(...),
        ];
        foreach ($groupBy as $field => $group) {
            $rows = $saved[$field] ?? null;
            $incomingRows = $updates[$field] ?? null;
            if (\is_array($rows) && \is_array($incomingRows)) {
                $updates[$field] = $this->mergeRowsByGroup($rows, $incomingRows, $group);
            }
        }

        // The service switch also controls the weekly telemedicine schedule.
        $weeklyHours = $updates['regular_hours'] ?? $saved['regular_hours'] ?? null;
        if ($telemedicineDisabled && \is_array($weeklyHours)) {
            $updates['regular_hours'] = array_values(array_filter(
                $weeklyHours,
                static fn (mixed $row): bool => self::weeklyHoursMode($row) !== 'telemedicine'
            ));
        }

        // Only the entry with a WordPress set ID can be removed by its cancellation.
        $specialHours = $updates['special_hours'] ?? $saved['special_hours'] ?? null;
        if ($telemedicineNoticeCanceled && \is_array($specialHours)) {
            $updates['special_hours'] = array_values(array_filter(
                $specialHours,
                static fn (mixed $row): bool => self::specialHoursMode($row) !== 'wordpress_telemedicine'
            ));
        }

        // The host adds a link from the other side too, so a location's links join the saved ones
        foreach (self::RELATIONSHIPS as ['field' => $field]) {
            $links = $updates[$field] ?? null;
            if (\is_array($links)) {
                $updates[$field] = DeferredClinicalResourceLinks::withSavedLinks(array_values(array_filter($links, \is_string(...))), $saved[$field] ?? null);
            }
        }

        return array_replace($saved, $updates);
    }

    /**
     * Replace incoming groups at their first saved position, keeping other rows in order.
     *
     * @param  array<mixed>  $saved  Saved rows
     * @param  array<mixed>  $incoming  New rows
     * @param  callable(mixed): string  $group  The group each row came from
     * @return list<mixed> Updated rows
     */
    private function mergeRowsByGroup(array $saved, array $incoming, callable $group): array
    {
        $updates = [];
        foreach ($incoming as $row) {
            $updates[$group($row)][] = $row;
        }

        $rows = [];
        foreach ($saved as $row) {
            $key = $group($row);
            if (! isset($updates[$key])) {
                $rows[] = $row;

                continue;
            }

            array_push($rows, ...$updates[$key]);
            $updates[$key] = [];
        }

        foreach ($updates as $remaining) {
            array_push($rows, ...$remaining);
        }

        return $rows;
    }

    /**
     * The `item` value of each row of a list field, in order.
     *
     * @param  mixed  $rows  The field's saved or mapped rows
     * @return list<string> Each row's item, leaving out a row without one
     */
    private static function rowItems(mixed $rows): array
    {
        $items = [];

        foreach (\is_array($rows) ? $rows : [] as $row) {
            $item = \is_array($row) ? ($row['item'] ?? null) : null;

            if (\is_string($item) && $item !== '') {
                $items[] = $item;
            }
        }

        return $items;
    }

    private static function weeklyHoursMode(mixed $row): string
    {
        return \is_array($row) && ($row['service_mode'] ?? null) === 'telemedicine' ? 'telemedicine' : 'in_person';
    }

    private static function specialHoursMode(mixed $row): string
    {
        // Holiday and mixed-mode sets are maintained in Statamic.
        if (! \is_array($row) || ($row['type'] ?? null) !== 'temporary_change') {
            return '';
        }

        if (($row['id'] ?? null) === LocationSpecialHoursMapper::TELEMEDICINE_SET_ID) {
            return 'wordpress_telemedicine';
        }

        $rules = $row['rules'] ?? [];
        if ($rules === [] && ($row['telemedicine_note_only'] ?? false) === true) {
            return 'telemedicine';
        }

        $modes = \is_array($rules) ? array_values(array_unique(array_map(self::weeklyHoursMode(...), $rules))) : [];

        return \count($modes) > 1 ? '' : ($modes[0] ?? 'in_person');
    }

    /**
     * Find the original import within the destination site and collection, even after a rename.
     */
    private function findExistingLocation(
        string $collectionHandle,
        string $site,
        ?int $postId,
        ?string $sourceSite,
        string $link
    ): ?Entry {
        if ($postId === null && $link === '') {
            return null;
        }

        $query = EntryQueryHelper::query();
        $query->where('collection', $collectionHandle);
        $query->where('site', $site);
        if ($postId !== null) {
            $query->where('wordpress_post_id', $postId);
        } else {
            $query->where('original_wordpress_url', $link);
        }

        $matches = $query->get();

        // A query answers a collection; the assertion only states the type
        // @pest-mutate-ignore: RemoveFunctionCall
        \assert(\is_iterable($matches));
        $original = null;

        foreach ($matches as $match) {
            // Imports made with "Create an additional file" are intentionally separate. An entry query
            // answers only entries, so the type check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            if (! $match instanceof Entry || ! self::isOriginalFromSource($match, $sourceSite, $link)) {
                continue;
            }

            if ($original instanceof Entry) {
                throw new RuntimeException("More than one location in '{$collectionHandle}' on site '{$site}' matches '{$link}'. Resolve the duplicate before reimporting it.");
            }

            $original = $match;
        }

        return $original;
    }

    private static function isOriginalFromSource(
        Entry $entry,
        ?string $sourceSite,
        string $link
    ): bool {
        $slug = $entry->slug();
        if (\is_string($slug) && \preg_match('/_copy-\d+$/D', $slug) === 1) {
            return false;
        }

        $storedSite = $entry->get('wordpress_source_site');
        if (\is_string($storedSite) && $sourceSite !== null) {
            return $storedSite === $sourceSite;
        }

        // Older imports only saved the page URL. Find-a-Doc's route starts with /location/ on its own blog.
        $storedUrl = $entry->get('original_wordpress_url');
        if (! \is_string($storedUrl)) {
            return false;
        }

        $storedPath = self::sourceUrlKey($storedUrl);

        return $storedUrl === $link || (
            $sourceSite !== null && $storedPath !== null && \str_starts_with($storedPath, $sourceSite.'/location/')
        );
    }

    /**
     * Keep the blog path to distinguish subdirectory sites with overlapping post IDs.
     */
    private static function sourceUrlKey(string $url): ?string
    {
        $parts = \parse_url($url);
        if (! isset($parts['host'])) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return \strtolower($parts['host']).$port.\rtrim($parts['path'] ?? '', '/');
    }

    /**
     * The creator has already resolved source identity. The save must only use that exact ID.
     */
    protected function findExistingEntry(
        string $collectionHandle,
        string $site,
        string $entryId,
        string $entrySlug
    ): ?Entry {
        $entry = EntryFacade::find($entryId);

        return $entry instanceof Entry && $entry->collectionHandle() === $collectionHandle && $entry->locale() === $site
            ? $entry
            : null;
    }

    /**
     * Apply changes to a copy so a save listener that refuses the update leaves the live entry intact.
     */
    protected function prepareEntryForOverwrite(Entry $existingEntry): Entry
    {
        return clone $existingEntry;
    }

    /**
     * Save through the location writer, which throws when the save is refused.
     */
    protected function persistImportedEntry(Entry $entry): bool
    {
        LocationEntryWriter::save($entry);

        return true;
    }

    /**
     * Import a location's images into the `images` container.
     *
     * `_thumbnail_id` becomes `featured_image` and `location_wayfinding_photo` becomes
     * `wayfinding_image`, each one attachment id; `location_photo_gallery`, a serialized
     * list of attachment ids, becomes `gallery_image` in its stored order. An attachment
     * that does not import is reported by id.
     *
     * @param  array<string, string>  $meta  The location's postmeta, one value per key
     * @param  string  $site  The Statamic site handle
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output
     * @param  string  $link  The location's WordPress URL, for log context
     * @return array{data: array<string, string|list<string>>, unreadable: list<string>} The image fields, and a description of each image left out
     */
    private function images(
        array $meta,
        string $site,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        string $link
    ): array {
        $data = [];
        $unreadable = [];
        $import = function (string $id, string $description) use ($xmlParser, $site, $assetImporter, $output, $link, &$unreadable): ?string {
            $path = FileProcessor::importFileFromAttachmentWithDisabledUploadHandling(
                $id,
                $xmlParser->getAttachments(),
                $site,
                $assetImporter,
                $output,
                'images',
                $description,
                'LocationEntryCreator::images',
                $link
            );

            // With uploads off the path is the attachment URL, which is never blank; the blank
            // check guards an asset importer that answers an empty path
            // @pest-mutate-ignore: EmptyStringToNotEmpty
            if ($path === null || $path === '') {
                $unreadable[] = "{$description}: attachment {$id} was not imported";

                return null;
            }

            return $path;
        };

        // The two single images
        foreach (['_thumbnail_id' => ['featured_image', 'featured image'], 'location_wayfinding_photo' => ['wayfinding_image', 'wayfinding photo']] as $key => [$handle, $description]) {
            $id = trim($meta[$key] ?? '');

            if ($id === '' || $id === '0') {
                continue;
            }

            $path = $import($id, $description);

            if ($path !== null) {
                $data[$handle] = $path;
            }
        }

        // The gallery, in its stored order
        $stored = trim($meta['location_photo_gallery'] ?? '');

        if ($stored === '') {
            return ['data' => $data, 'unreadable' => $unreadable];
        }

        $ids = @unserialize($stored, ['allowed_classes' => false]);

        if (! \is_array($ids)) {
            $unreadable[] = "location_photo_gallery: '{$stored}' is not a list of attachment ids";

            return ['data' => $data, 'unreadable' => $unreadable];
        }

        $gallery = [];

        foreach ($ids as $id) {
            $id = \is_int($id) || \is_string($id) ? trim((string) $id) : '';

            if (! ctype_digit($id)) {
                $unreadable[] = 'location_photo_gallery: '.var_export($id, true).' is not an attachment id';

                continue;
            }

            $path = $import($id, 'gallery image');

            // Paths are URLs or asset paths, which no loose comparison equates when they differ
            // @pest-mutate-ignore: TrueToFalse
            if ($path !== null && ! \in_array($path, $gallery, true)) {
                $gallery[] = $path;
            }
        }

        if ($gallery !== []) {
            $data['gallery_image'] = $gallery;
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Describe each export `portal` term by its `portal_url` and `portal_content`, so a
     * portal the host lacks can be added from its report (wordpress-importer#45).
     *
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @return array<string, string> The descriptions, keyed `portal:{slug}`
     */
    private function portalDetails(
        XmlParser $xmlParser
    ): array {
        $key = spl_object_id($xmlParser);

        // A new parser is a new export, so the details read from the last one are dropped
        if (isset($this->portalDetails[$key])) {
            return $this->portalDetails[$key];
        }

        $details = [];

        foreach ($xmlParser->getTerms() as $term) {
            if (! $term instanceof SimpleXMLElement || XpathHelper::getStringValue($term, 'wp:term_taxonomy') !== 'portal') {
                continue;
            }

            // Read the two term fields a curator needs to add the portal
            $values = [];

            $termMeta = $term->xpath('wp:termmeta');

            foreach (\is_array($termMeta) ? $termMeta : [] as $meta) {
                $name = XpathHelper::getStringValue($meta, 'wp:meta_key');

                if ($name === 'portal_url' || $name === 'portal_content') {
                    // The replacement fails only on invalid UTF-8, which a parsed export cannot hold
                    // @pest-mutate-ignore: RemoveStringCast
                    $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags(XpathHelper::getStringValue($meta, 'wp:meta_value'))));

                    if ($value !== '') {
                        $values[$name] = mb_strlen($value) > 120 ? mb_substr($value, 0, 117).'...' : $value;
                    }
                }
            }

            $described = [];

            foreach (['portal_url', 'portal_content'] as $name) {
                if (isset($values[$name])) {
                    $described[] = "{$name} '{$values[$name]}'";
                }
            }

            if ($described !== []) {
                $details['portal:'.XpathHelper::getStringValue($term, 'wp:term_slug')] = implode(', ', $described);
            }
        }

        $this->portalDetails = [$key => $details];

        return $details;
    }

    /**
     * Collect a location's interpreter languages: its `language` terms, then any term id
     * in `location_interpreter_languages` that they do not already name.
     *
     * @param  list<array{taxonomy: string, slug: string, name: string}>  $categories  The location's `<category>` elements
     * @param  string  $value  The stored `location_interpreter_languages` value
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @return array{terms: list<array{slug: string, name: string}>, unreadable: list<string>} The terms in order, and a description of each value left out
     */
    private function languages(
        array $categories,
        string $value,
        XmlParser $xmlParser
    ): array {
        $terms = [];
        $unreadable = [];

        foreach ($categories as $category) {
            if ($category['taxonomy'] === 'language') {
                $terms[$category['slug']] = ['slug' => $category['slug'], 'name' => $category['name']];
            }
        }

        if (trim($value) === '') {
            return ['terms' => array_values($terms), 'unreadable' => []];
        }

        // The ACF field keeps a serialized list of term ids, or one bare id
        $ids = ctype_digit(trim($value)) ? [trim($value)] : @unserialize($value, ['allowed_classes' => false]);

        if (! \is_array($ids)) {
            return ['terms' => array_values($terms), 'unreadable' => ["location_interpreter_languages: '{$value}' is not a list of term ids"]];
        }

        $defined = $this->exportTerms($xmlParser, 'language');

        foreach ($ids as $id) {
            // A numeric string key is stored as an integer, so the cast only states the type
            // @pest-mutate-ignore: RemoveStringCast
            $term = (\is_int($id) || \is_string($id)) ? ($defined[(string) $id] ?? null) : null;

            if ($term === null) {
                $unreadable[] = 'location_interpreter_languages: term '.var_export($id, true).' is not in the export';

                continue;
            }

            $terms[$term['slug']] ??= $term;
        }

        return ['terms' => array_values($terms), 'unreadable' => $unreadable];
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
