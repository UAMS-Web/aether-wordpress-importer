<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Blocks;

use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Statamic\Fieldtypes\RowId;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\AcfFieldNormalizer;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocEntryResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FindADocTermResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\UnresolvedReferenceCollector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Parses WordPress ACF Find-a-Doc Providers blocks into Statamic page_builder
 * replicator sets.
 *
 *   - Converts the ACF Find-a-Doc Providers block attributes
 *     (e.g., field_block_fad_providers_heading,
 *     field_block_fad_providers_filter_ids) into a Statamic
 *     uamsweb_block_fad_providers replicator set for the landing_page blueprint's
 *     page_builder field. Processes post IDs for expertise, locations, and
 *     providers, resolving each to the entry that post was imported as by its
 *     `wordpress_source` (#914, #929), and
 *     tracks region taxonomy terms for validation. Validates required fields and
 *     handles conditional "more" link fields.
 *   - Normalizes ACF field names using `AcfFieldNormalizer` utility for
 *     consistent field mapping across different WordPress ACF data structures.
 */
class FindADocProvidersParser
{
    /**
     * Array to store region taxonomy terms and their associated page slugs for
     * validation.
     *
     * @var array<string, array<string>>
     */
    private static array $termsUsed = [];

    /**
     * Create the parser.
     *
     * @param  FindADocEntryResolver  $resolver  Resolves a block's post IDs to the entries those posts became
     * @param  FindADocTermResolver  $termResolver  Resolves a block's region IDs to the terms those became
     */
    public function __construct(
        private readonly FindADocEntryResolver $resolver = new FindADocEntryResolver,
        private readonly FindADocTermResolver $termResolver = new FindADocTermResolver
    ) {}

    /**
     * Defines the mapping between field-based ACF field names and standard field
     * names.
     *
     * @return array<string, string> The field mappings
     */
    private function getFieldMappings(): array
    {
        return [
            'field_block_fad_providers_heading' => 'block_fad_providers_heading',
            'field_block_fad_providers_description' => 'block_fad_providers_description',
            'field_block_fad_providers_background_color' => 'block_fad_providers_background_color',
            'field_block_fad_providers_filter_aoe' => 'block_fad_providers_filter_aoe',
            'field_block_fad_providers_filter_location' => 'block_fad_providers_filter_location',
            'field_block_fad_providers_filter_region' => 'block_fad_providers_filter_region',
            'field_block_fad_providers_filter_ids' => 'block_fad_providers_filter_ids',
            'field_block_fad_providers_more' => 'block_fad_providers_more',
            'field_block_fad_providers_more_text' => 'block_fad_providers_more_text',
            'field_block_fad_providers_more_button_text' => 'block_fad_providers_more_button_text',
            'field_block_fad_providers_more_button_url' => 'block_fad_providers_more_button_url',
            'field_block_fad_providers_more_button_description' => 'block_fad_providers_more_button_description',
        ];
    }

    /**
     * Defines which nested structures should be processed.
     *
     * @return array<string> The nested structure keys
     */
    private function getNestedStructures(): array
    {
        return [];
    }

    /**
     * Builds a map of term IDs to their slugs and parent IDs from XML terms.
     *
     * A term's parent is the first term carrying its parent slug, as WordPress
     * exports name the parent by slug rather than by ID.
     *
     * @param  array<int|string, mixed>  $terms  Array of SimpleXMLElement term objects from XML
     * @return array<string, array{slug: string, parent_id: ?string}> Associative array
     *                                                                mapping term IDs to slug and parent ID
     */
    private function buildTermMap(
        array $terms
    ): array {
        // Read the ID, slug and parent slug of each XML term
        $entries = [];
        foreach ($terms as $term) {
            if (! $term instanceof SimpleXMLElement) {
                continue;
            }

            $entries[] = [
                XpathHelper::getStringValue($term, 'wp:term_id'),
                XpathHelper::getStringValue($term, 'wp:term_slug'),
                XpathHelper::getStringValue($term, 'wp:term_parent'),
            ];
        }

        // Index each slug by the ID of the first term carrying it
        $idsBySlug = [];
        foreach ($entries as [$id, $slug]) {
            $idsBySlug[$slug] ??= $id;
        }

        // Map each term with an ID and a slug to its slug and parent ID
        $termMap = [];
        foreach ($entries as [$id, $slug, $parentSlug]) {
            if ($id === '' || $slug === '') {
                continue;
            }

            $termMap[$id] = [
                'slug' => $slug,
                'parent_id' => $parentSlug === '' ? null : ($idsBySlug[$parentSlug] ?? null),
            ];
        }

        return $termMap;
    }

    /**
     * Constructs the full slug path for a term, recursively prepending ancestor slugs.
     *
     * @param  string  $termId  The term ID
     * @param  array<string, array{slug: string, parent_id: ?string}>  $termMap  Map
     *                                                                           of term IDs to their slugs and parent IDs
     * @param  array<int, string>  $visited  Term IDs visited in current recursion
     * @return string The full slug path (e.g., 'grandparent_parent_term') or term slug if no parent
     */
    private function getFullTermSlug(
        string $termId,
        array $termMap,
        array &$visited = []
    ): string {
        // Fall back to a placeholder slug for a term the export does not carry
        if (! isset($termMap[$termId])) {
            return "term-$termId";
        }

        $term = $termMap[$termId];
        $slug = $term['slug'];

        // Prevent infinite recursion due to circular parent references
        if (\in_array($termId, $visited, true)) {
            return $slug;
        }

        $visited[] = $termId;

        // Prepend the ancestors' path when the parent is a mapped term
        $parentId = $term['parent_id'];
        if ($parentId === null || ! isset($termMap[$parentId])) {
            return $slug;
        }

        return $this->getFullTermSlug($parentId, $termMap, $visited).'_'.$slug;
    }

    /**
     * Resolves post IDs to the entries those posts were imported as, leaving each one no
     * entry carries for a later run (#998).
     *
     * @param  array<int, string>  $ids  The WordPress post IDs from the block
     * @param  string  $postType  The WordPress post type (`expertise`, `location` or `provider`)
     * @param  string  $site  The Statamic site handle
     * @param  ?string  $pageSlug  The page slug for the report
     * @param  string  $field  The block's field
     * @param  UnresolvedReferenceCollector  $references  Notes each reference, found or not
     * @return list<string> The entry IDs found, in the block's order
     */
    private function resolvePosts(
        array $ids,
        string $postType,
        string $site,
        ?string $pageSlug,
        string $field,
        UnresolvedReferenceCollector $references
    ): array {
        $entryIds = [];

        foreach ($ids as $id) {
            $entryId = $this->resolver->entryIdFor($postType, $id, $site);

            if ($entryId === null) {
                // The final pass reports one a later run can still answer, so only the rest are reported here
                if (! $references->missing($field, WordPressSource::POST, $postType, $id)) {
                    FindADocEntryResolver::reportUnresolved($postType, $id, $site, $pageSlug);
                }

                continue;
            }

            $references->found($field, $entryId);

            // A post a block names twice is one entry once
            if (! \in_array($entryId, $entryIds, true)) {
                $entryIds[] = $entryId;
            }
        }

        return $entryIds;
    }

    /**
     * Parses a WordPress ACF Find-a-Doc Providers block into a Statamic page_builder
     * replicator set.
     *
     *   - Maps block attributes to a uamsweb_block_fad_providers set, processing post
     *     IDs for expertise, locations, and providers into the Statamic entry IDs
     *     found by `wordpress_source` (#914, #929), and region taxonomy terms into full
     *     hierarchical slugs. Validates required fields, omits empty optional fields, and tracks
     *     region terms for validation.
     *   - Uses AcfFieldNormalizer for consistent field mapping across different
     *     WordPress ACF data structures.
     *
     * @param  array<int|string, mixed>  $attributes  The block attributes from the wp:acf/fad-providers comment
     * @param  string  $site  The Statamic site handle (e.g., 'default') for asset paths
     * @param  AssetImporter  $assetImporter  Instance for importing images (unused)
     * @param  OutputInterface  $output  Console output for logging progress and errors
     * @param  array<int|string, mixed>  $terms  Array of SimpleXMLElement term objects from XML
     * @param  array<int|string, mixed>  $items  Unused: a block's posts are resolved against imported entries, not the export (#914)
     * @param  ?string  $pageSlug  The page slug for taxonomy term tracking (optional)
     * @return array<int|string, mixed> The Statamic uamsweb_block_fad_providers replicator set
     */
    public function parse(
        array $attributes,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        array $terms = [],
        array $items = [],
        ?string $pageSlug = null
    ): array {
        // Handle attributes with or without 'data' key
        $data = isset($attributes['data']) && \is_array($attributes['data'])
            ? $attributes['data']
            : $attributes;

        // Normalize field names using AcfFieldNormalizer
        $normalizedData = AcfFieldNormalizer::normalize(
            $data,
            $this->getFieldMappings(),
            $this->getNestedStructures()
        );

        // Map basic fields using normalized keys
        $heading = HtmlTagStripper::strip(
            $this->readStringValue(
                $normalizedData,
                'block_fad_providers_heading'
            )
        );
        $description = HtmlTagStripper::strip(
            $this->readStringValue(
                $normalizedData,
                'block_fad_providers_description'
            )
        );
        $backgroundColor = $this->readStringValue(
            $normalizedData,
            'block_fad_providers_background_color',
            'bg-white'
        );
        $filterAoe = $this->normalizeIdList(
            $normalizedData['block_fad_providers_filter_aoe'] ?? []
        );
        $filterLocation = $this->normalizeIdList(
            $normalizedData['block_fad_providers_filter_location'] ?? []
        );
        $filterRegion = $this->normalizeIdList(
            $normalizedData['block_fad_providers_filter_region'] ?? []
        );
        $filterIds = $this->normalizeIdList(
            $normalizedData['block_fad_providers_filter_ids'] ?? []
        );
        $moreQuery = ($normalizedData['block_fad_providers_more'] ?? '0') === '1';
        $moreHeading = HtmlTagStripper::strip(
            $this->readStringValue(
                $normalizedData,
                'block_fad_providers_more_text'
            )
        );
        $moreButtonText = HtmlTagStripper::strip(
            $this->readStringValue(
                $normalizedData,
                'block_fad_providers_more_button_text'
            )
        );
        $moreButtonUrlData = $normalizedData['block_fad_providers_more_button_url'] ?? [];
        if (! \is_array($moreButtonUrlData)) {
            $moreButtonUrlData = [];
        }

        $originalMoreButtonUrl = $this->readStringValue(
            $moreButtonUrlData,
            'url'
        );

        // Process URL through LinkProcessor to handle internal links and file imports
        $moreButtonUrl = LinkProcessor::processUrlString(
            $originalMoreButtonUrl,
            $site,
            $assetImporter,
            $output,
            ProcessingContext::getStatamicEntryId(),
            ProcessingContext::getCollectionHandle()
        );
        $moreButtonTarget = isset($moreButtonUrlData['target']) && $moreButtonUrlData['target'] === '_blank';
        $moreButtonDescription = HtmlTagStripper::strip(
            $this->readStringValue(
                $normalizedData,
                'block_fad_providers_more_button_description'
            )
        );

        // Validate required fields
        if ($heading === '') {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'site' => $site,
                    'page_slug' => $pageSlug,
                ]
            );

            // Log warning about missing required heading
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'FindADocProvidersParser::parse: Skipping wp:acf/fad-providers block due to missing required heading',
                    $logData['page_url']
                ),
                $logData['context']
            );

            return [];
        }

        if ($description === '') {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'site' => $site,
                    'page_slug' => $pageSlug,
                ]
            );

            // Log warning about missing required description
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'FindADocProvidersParser::parse: Skipping wp:acf/fad-providers block due to missing required description',
                    $logData['page_url']
                ),
                $logData['context']
            );

            return [];
        }

        if ($filterAoe === [] && $filterLocation === [] && $filterRegion === [] && $filterIds === []) {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'site' => $site,
                    'page_slug' => $pageSlug,
                ]
            );

            // Log warning about missing required filters
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'FindADocProvidersParser::parse: Skipping wp:acf/fad-providers block due to missing required filters',
                    $logData['page_url']
                ),
                $logData['context']
            );

            return [];
        }

        // Resolve the post IDs to the entries those posts were imported as
        $references = new UnresolvedReferenceCollector;
        $expertise = $this->resolvePosts($filterAoe, 'expertise', $site, $pageSlug, 'expertise', $references);
        $locations = $this->resolvePosts($filterLocation, 'location', $site, $pageSlug, 'clinical_locations', $references);
        $providers = $this->resolvePosts($filterIds, 'provider', $site, $pageSlug, 'providers', $references);

        // Map and track region taxonomy terms
        $regions = [];
        $termMap = $this->buildTermMap($terms);
        foreach ($filterRegion as $id) {
            // The stamped term decides: a seeded term's slug can differ from the WordPress one (`northwest-arkansas`
            // for `northwest`), so the export's slug is only for a term nothing is stamped with (#931)
            $fullSlug = $this->termResolver->slugFor('region', $id);

            $isMissing = $fullSlug === null && ! isset($termMap[$id]);
            $fullSlug ??= $this->getFullTermSlug($id, $termMap);

            if (! $isMissing) {
                $references->found('regions', $fullSlug);
            } elseif (! $references->missing('regions', WordPressSource::TERM, 'region', $id, $fullSlug)) {
                FindADocTermResolver::reportUnresolved('region', $id, $site, $pageSlug);
            }

            $regions[] = $fullSlug;
            if ($pageSlug !== null && $pageSlug !== '') {
                self::$termsUsed[$id] ??= [];

                if (
                    ! \in_array(
                        $pageSlug,
                        self::$termsUsed[$id],
                        true
                    )
                ) {
                    self::$termsUsed[$id][] = $pageSlug;
                }
            }
        }

        // Validate "more" link fields if enabled
        if ($moreQuery && ($moreHeading === '' || $moreButtonText === '' || $moreButtonUrl === '')) {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'site' => $site,
                    'page_slug' => $pageSlug,
                    'more_heading' => $moreHeading,
                    'more_button_text' => $moreButtonText,
                    'more_button_url' => $moreButtonUrl,
                ]
            );

            // Log warning about missing required more link fields
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'FindADocProvidersParser::parse: Skipping wp:acf/fad-providers block due to missing required more link fields',
                    $logData['page_url']
                ),
                $logData['context']
            );

            return [];
        }

        // Build the replicator set
        $result = [
            'id' => (new RowId)->generate(), // Unique ID for replicator set
            'type' => 'uamsweb_block_fad_providers', // Statamic fieldset handle
            'block_heading' => $heading, // Required text
            'hide_block_heading' => false, // Default to false, not supported in WordPress
            'block_description' => \substr($description, 0, 290), // Required textarea, truncate to 290 chars
            'background_color' => $backgroundColor, // Required select
            'more_query' => $moreQuery, // Required TrueFalse
            // The WordPress theme's provider block filtered facets over
            // admin-ajax.php unconditionally, so filtering was effectively always
            // on. The Statamic toggle defaults to false (a static list), which would
            // silently turn filtering off for every imported block — set it to
            // preserve the source behavior. The ACF payload carries no per-block
            // toggle to map through. wordpress-importer-archive#421
            'enable_filtering' => true,
            'enabled' => true, // Standard for replicator sets
        ];

        // Include optional fields
        if ($expertise !== []) {
            $result['expertise'] = $expertise; // Optional entries
        }

        if ($locations !== []) {
            $result['clinical_locations'] = $locations; // Optional entries
        }

        if ($regions !== []) {
            $result['regions'] = $regions; // Optional terms_search_index
        }

        if ($providers !== []) {
            $result['providers'] = $providers; // Optional entries
        }

        if ($moreQuery) {
            $result['more_heading'] = $moreHeading; // Required if more_query=true
            $result['more_button_text'] = $moreButtonText; // Required if more_query=true
            $result['more_button_url'] = $moreButtonUrl; // Required if more_query=true
            $result['more_button_target'] = $moreButtonTarget; // Required if more_query=true
            if ($moreButtonDescription !== '') {
                $result['more_button_link_description'] = $moreButtonDescription; // Optional
            }
        }

        // Keep the references still open for the save of the entry that holds the block
        $references->hold($result);

        return $result;
    }

    /**
     * Gets the region taxonomy terms used by Find-a-Doc Providers blocks with their
     * page slugs.
     *
     * @return array<string, array<string>> Associative array of region terms and page slugs
     */
    public static function getTermsUsed(): array
    {
        return self::$termsUsed;
    }

    /**
     * Resets the terms used array (for testing or cleanup).
     */
    public static function resetTermsUsed(): void
    {
        self::$termsUsed = [];
    }

    /**
     * Reads a string value from an associative payload.
     *
     * @param  array<int|string, mixed>  $data  Payload to read from
     * @param  string  $key  Key to read
     * @param  string  $default  Fallback value when key is absent
     * @return string Normalized string value
     */
    private function readStringValue(
        array $data,
        string $key,
        string $default = ''
    ): string {
        // Return default when key is missing from payload
        if (! isset($data[$key])) {
            return $default;
        }

        // Convert scalar payloads to strings for downstream use
        if (\is_scalar($data[$key])) {
            return (string) $data[$key];
        }

        // Fallback for unsupported value types
        return $default;
    }

    /**
     * Normalizes mixed filter input into a list of string IDs.
     *
     * @param  mixed  $value  Raw filter value from ACF data
     * @return array<int, string> Normalized list of string IDs
     */
    private function normalizeIdList(
        mixed $value
    ): array {
        // Wrap scalar values to preserve legacy single-value payloads
        if (! \is_array($value)) {
            $value = [$value];
        }

        // Normalize list entries into non-empty string IDs
        $normalized = [];
        foreach ($value as $item) {
            if (\is_scalar($item)) {
                $id = (string) $item;
                if ($id !== '') {
                    $normalized[] = $id;
                }
            }
        }

        // Return normalized ID list
        return $normalized;
    }
}
