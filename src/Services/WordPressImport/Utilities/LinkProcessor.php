<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SimpleXMLElement;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\ImportWordPress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetUtils;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MaterializationScope;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\ImportedAddresses;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\RetiredClinicalAddress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks\SiteLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Traits\DisabledUploadHandlingTrait;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Traits\LinkProcessorDeferredResolutionTrait;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Traits\LinkProcessorPostLookupTrait;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\Traits\LinkProcessorUrlReplacementTrait;

/**
 * Processes HTML to import files linked in <a> tags and update href attributes.
 *
 * Handles links to specific file types (e.g., PDF, DOCX, XLSX, PPTX) by importing
 * them into Statamic's asset containers and updating the href to point to the new
 * file location. Also processes internal WordPress page links by converting them
 * to Statamic entry URLs. Designed for use in WordPress import parsers to
 * preprocess content before Tiptap parsing, ensuring compatibility with
 * Statamic's asset system and maintaining internal link integrity.
 *
 * @phpstan-type DeferredLinkData array{
 *     url: string,
 *     post_name: string,
 *     post_id: string,
 *     post_type: string,
 *     collection_handle: ?string,
 *     source_collection_handle: string,
 *     site: string,
 *     fragment: ?string,
 *     query: ?string
 * }
 * @phpstan-type PostData array{post_id: string, post_name: string, post_type: string}
 * @phpstan-type ParsedUrlComponents array{
 *     base: string,
 *     fragment: ?string,
 *     query: ?string
 * }
 * @phpstan-type ResolvedDeferredLink array{
 *     statamic_url: string,
 *     target_entry: Entry,
 *     wordpress_url: string,
 *     fragment: ?string,
 *     query: ?string
 * }
 */
class LinkProcessor
{
    /**
     * Provides shared functionality for handling disabled uploads.
     *
     * This trait encapsulates common logic for checking upload status, logging
     * disabled upload messages, and finding attachments by ID. It eliminates code
     * duplication between image and file processors.
     */
    use DisabledUploadHandlingTrait;

    /**
     * Resolves the deferred internal links once every entry exists.
     */
    use LinkProcessorDeferredResolutionTrait;

    /**
     * Finds the export post a WordPress link points to.
     */
    use LinkProcessorPostLookupTrait;

    /**
     * Replaces a resolved WordPress URL in an entry's fields.
     */
    use LinkProcessorUrlReplacementTrait;

    /**
     * Map of entry IDs to their deferred internal links for later processing.
     *
     * This array stores internal links that could not be resolved during initial
     * processing because the target entries had not been imported yet. The links are
     * processed after all entries are imported. PHP stores an all-digit entry ID as
     * an integer key, so the keys are typed as either (#170).
     *
     * @var array<int|string, array<int, DeferredLinkData>>
     */
    protected static $deferredInternalLinks = [];

    /**
     * Map of WordPress URLs to post IDs for internal link resolution.
     *
     * This map is populated during the import process and used to resolve internal
     * WordPress page links that may have different URL structures than the actual
     * post permalinks.
     *
     * @var array<string, string>
     */
    protected static $urlToPostIdMap = [];

    /**
     * Cache of successfully processed internal links.
     *
     * Maps WordPress URLs to their corresponding Statamic entry references to avoid
     * redundant processing of the same links.
     *
     * @var array<string, string> Format: ['https://path.to/page' => 'statamic://entry::abcd1234']
     */
    protected static $processedLinksCache = [];

    /**
     * The addresses the imported entries came from, once a link has needed them.
     */
    private static ?ImportedAddresses $importedAddresses = null;

    /**
     * The links typed from the root that this run read from WordPress (#1308).
     *
     * Every entry has to be saved before their place is known, so the pass over the saved entries at the end of the run
     * gives it to them.
     *
     * @var array<string, true>
     */
    private static array $rootLinks = [];

    /**
     * Cached XML path from ProcessingContext.
     *
     * Stores the XML path to avoid repeated calls to ProcessingContext::getXmlPath()
     * during link processing operations.
     *
     * @var ?string
     */
    protected static $cachedXmlPath;

    /**
     * XML file path for this instance.
     *
     * Stores the XML path passed to process() method for use in link conversion.
     */
    protected ?string $xmlPath = null;

    /**
     * Cache of unresolved internal links for reporting.
     *
     * Stores internal links that could not be resolved during processing for later
     * reporting at the end of post type imports.
     *
     * Uses associative array format for automatic deduplication and O(1) lookup time.
     * URLs are stored as keys with boolean values for efficient storage and retrieval.
     *
     * @var array<string, bool> Format: ['url' => true]
     */
    protected static $unresolvedLinksCache = [];

    /**
     * Processes a single URL string through LinkProcessor.
     *
     * Wraps the URL in an HTML anchor tag, processes it through LinkProcessor, and
     * extracts the processed URL. This is useful for processing URLs in string fields
     * (like button_url) that aren't part of HTML content.
     *
     * @param  string  $url  The URL to process
     * @param  string  $statamicSiteHandle  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing files
     * @param  OutputInterface  $output  Console output for logging
     * @param  ?string  $statamicEntryId  The Statamic entry ID being processed (for deferred processing)
     * @param  ?string  $statamicEntryCollectionHandle  The Statamic entry collection handle (for deferred processing)
     * @return string The processed URL (may be converted to Statamic entry reference or file URL)
     */
    public static function processUrlString(
        string $url,
        string $statamicSiteHandle,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ?string $statamicEntryId = null,
        ?string $statamicEntryCollectionHandle = null
    ): string {
        // Check if URL is empty
        if ($url === '') {
            // Return empty string if URL is empty
            return $url;
        }

        // Create LinkProcessor instance
        $linkProcessor = new self;

        // Wrap URL in HTML anchor tag for processing
        $html = "<a href=\"{$url}\">link</a>";

        // Get XML path from ProcessingContext for link resolution
        $xmlPath = ProcessingContext::getXmlPath();

        // Process the HTML through LinkProcessor
        $processedHtml = $linkProcessor->process(
            $html,
            $statamicSiteHandle,
            $assetImporter,
            $output,
            $statamicEntryId,
            $statamicEntryCollectionHandle,
            $xmlPath
        );

        // Load the processed HTML to extract the updated URL
        $doc = TextProcessor::loadHtml($processedHtml);

        // Get the anchor tag from the processed HTML
        $link = $doc->getElementsByTagName('a')->item(0);

        // Extract the processed URL or fall back to original if processing failed. The
        // link goes in as an anchor and always comes back as one, so the nullsafe
        // operator only satisfies the type of `item()`.
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: RemoveNullSafeOperator
        $processedUrl = $link?->getAttribute('href') ?? $url;

        // Return the processed URL
        return $processedUrl;
    }

    /**
     * Processes the address of a Link field, and gives the value the field can hold.
     *
     * The address is converted as {@see self::processUrlString()} converts it. An entry link is then written in the
     * form a Link field resolves, which is not the form text takes ({@see EntryReference}, #1284).
     *
     * @param  string  $url  The URL to process
     * @param  string  $statamicSiteHandle  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing files
     * @param  OutputInterface  $output  Console output for logging
     * @param  ?string  $statamicEntryId  The Statamic entry ID being processed (for deferred processing)
     * @param  ?string  $statamicEntryCollectionHandle  The Statamic entry collection handle (for deferred processing)
     * @return string The value for the field
     */
    public static function processLinkField(
        string $url,
        string $statamicSiteHandle,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ?string $statamicEntryId = null,
        ?string $statamicEntryCollectionHandle = null
    ): string {
        return EntryReference::forLinkField(
            self::processUrlString(
                $url,
                $statamicSiteHandle,
                $assetImporter,
                $output,
                $statamicEntryId,
                $statamicEntryCollectionHandle
            ),
            $url
        );
    }

    /**
     * Determines if a URL points to a file that should be imported as an asset.
     *
     * Uses the same regex pattern as the process() method to identify URLs with file
     * extensions that indicate downloadable assets rather than web pages.
     *
     * @param  string  $wordPressUrl  The URL to check
     * @return bool True if the URL appears to be a file asset, false otherwise
     */
    public static function isFileUrl(
        string $wordPressUrl
    ): bool {
        // Use regex pattern to match URLs with file extensions (an empty URL
        // matches nothing)
        return (bool) \preg_match(
            '/^(?:https?|ftp):\/\/[^\s\/$.?#][^\s\/]*\.[a-zA-Z0-9]{2,5}(?:\/[-._a-zA-Z0-9\/]*\.(?!aspx|asp|cfm|htm|html)[-\.a-zA-z0-9]{2,25})$/',
            $wordPressUrl
        );
    }

    /**
     * Processes HTML to import linked files and update <a> tag href attributes.
     *
     * Uses TextProcessor to load the input HTML into a DOMDocument and extract the
     * processed HTML. Identifies <a> tags with supported file extensions, imports the
     * files using AssetImporter, and updates href attributes to Statamic URLs. Also
     * processes internal WordPress page links by converting them to Statamic entry
     * URLs. Returns the processed HTML for further parsing (e.g., by Tiptap).
     *
     * @param  string  $html  The input HTML content containing potential <a> tags
     * @param  string  $statamicSiteHandle  The Statamic site handle for asset subfolder naming
     *                                      (e.g., 'student_information_system')
     * @param  AssetImporter  $assetImporter  Instance for importing files into Statamic
     * @param  OutputInterface  $output  Console output for logging import progress or errors
     * @param  ?string  $statamicEntryId  The Statamic entry ID being processed (for deferred processing)
     * @param  ?string  $statamicEntryCollectionHandle  The Statamic collection handle of the source entry being processed
     * @param  ?string  $xmlPath  Optional XML file path for link resolution (falls back to ProcessingContext if
     *                            not provided)
     * @return string The processed HTML with updated href attributes
     */
    public function process(
        string $html,
        string $statamicSiteHandle,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ?string $statamicEntryId = null,
        ?string $statamicEntryCollectionHandle = null,
        ?string $xmlPath = null
    ): string {
        // ---
        // Get XML path from parameter or ProcessingContext
        // ---

        // Use provided XML path, or fall back to ProcessingContext if not provided
        $effectiveXmlPath = $xmlPath ?? ProcessingContext::getXmlPath();

        // Store XML path for use in link conversion
        $this->xmlPath = $effectiveXmlPath;

        // ---
        // Cache XML path if available
        // ---

        // Check if XML path is available before caching
        if ($effectiveXmlPath !== null) {
            // Cache the XML path for future use in link conversion
            self::$cachedXmlPath = $effectiveXmlPath;
        }

        // Check if HTML content is empty or only whitespace
        if (\trim($html) === '') {
            // Return early if no content to process
            return $html;
        }

        // Load HTML using TextProcessor
        $doc = TextProcessor::loadHtml($html);

        // Get base blog URL from AssetImporter for internal link detection
        $wordPressBaseBlogUrl = $assetImporter->getBaseBlogUrl();

        // Process <a> tags with file extensions and internal page links
        $links = $doc->getElementsByTagName('a');

        // Loop through each link element to process href attributes
        foreach ($links as $link) {
            // Get the href attribute value from the link element
            $href = $link->getAttribute('href');

            if (SiteLinks::isFromRoot($href)) {
                self::$rootLinks[$href] = true;
            }

            $retired = RetiredClinicalAddress::stored($href);

            // A condition or a service has no page, so its old address is kept for the site's redirect (#1386)
            if ($retired !== null) {
                $link->setAttribute('href', $retired);

                continue;
            }

            // A query or a fragment, such as `#page=3`, is no part of the file's own address (#1356)
            [$fileUrl, $ending] = FileReference::split($href);

            // Check if the link points to a supported file type. A script with a query is a page.
            if (self::isFileUrl($fileUrl) && ($ending === '' || ! \str_ends_with(\strtolower($fileUrl), '.php'))) {
                // Check if file uploads are disabled
                if (
                    self::checkUploadsDisabled(
                        $assetImporter,
                        $output,
                        'linked file: '.basename($href),
                        'file'
                    )
                ) {
                    // Keep the original URL when uploads are disabled
                    continue;
                }

                // Import the file and get the new path
                $newPath = $assetImporter->importFile(
                    $fileUrl,
                    $statamicSiteHandle,
                    $output,
                    'files',
                    SameSitePolicy::LINK_DIFFERENT_SITE
                );

                // Check if the file was successfully imported, rather than
                // returned as its own URL to link to (#408)
                if (
                    ! in_array($newPath, [null, '', $fileUrl], true)
                ) {
                    // Link to the imported file by name, so no host is saved
                    $newUrl = FileReference::TEXT.$newPath.$ending;

                    // Update the link's href attribute with the new URL
                    $link->setAttribute(
                        'href',
                        $newUrl
                    );
                }
            } elseif (
                $wordPressBaseBlogUrl !== null && $wordPressBaseBlogUrl !== ''
                && $this->isKbLink(
                    $href,
                    $wordPressBaseBlogUrl
                )
            ) { // Check if the link is a kbtopic or kb link
                // Convert the kbtopic or kb link to a Statamic entry URL
                $newUrl = $this->convertKbLink(
                    $href,
                    $wordPressBaseBlogUrl,
                    $output
                );

                // Check if a new URL was generated for the link
                if ($newUrl !== null && $newUrl !== '') {
                    // Update the link's href attribute with the Statamic URL
                    $link->setAttribute(
                        'href',
                        $newUrl
                    );
                }
            } elseif (
                $wordPressBaseBlogUrl !== null && $wordPressBaseBlogUrl !== ''
                && $this->isInternalPageLink(
                    $href,
                    $wordPressBaseBlogUrl
                )
            ) { // Check if the link is an internal WordPress page link
                // Convert the internal WordPress link to a Statamic entry URL
                $newUrl = $this->convertInternalPageLink(
                    $href,
                    $statamicSiteHandle,
                    $assetImporter,
                    $output,
                    $statamicEntryId
                );

                // Check if a new URL was generated for the internal link
                if ($newUrl !== null && $newUrl !== '') {
                    // Update the link's href attribute with the Statamic URL
                    $link->setAttribute(
                        'href',
                        $newUrl
                    );
                }
            }
        }

        // Preserve the exact structure by saving HTML carefully
        $innerHtml = TextProcessor::getInnerHtml($doc);

        // Return the processed HTML with updated href attributes
        return $innerHtml;
    }

    /**
     * Determines if a URL is an internal WordPress page link.
     *
     * Checks if the URL belongs to the same WordPress site by comparing it against
     * the base blog URL. Excludes file links by checking if the extracted slug
     * contains a dot (indicating a file extension).
     *
     * @param  string  $wordPressUrl  The URL to check
     * @param  string  $wordPressBaseBlogUrl  The base WordPress blog URL
     * @return bool True if the URL is an internal page link, false otherwise
     */
    protected function isInternalPageLink(
        string $wordPressUrl,
        string $wordPressBaseBlogUrl
    ): bool {
        // Check if the URL is already a Statamic reference, to an entry or to a file
        if (
            \str_starts_with(
                $wordPressUrl,
                'statamic://'
            )
        ) {
            // Return false if the URL is already a Statamic reference
            return false;
        }

        // Check if the URL belongs to the same WordPress site
        if (
            ! AssetUtils::isSameSiteUrl(
                $wordPressUrl,
                $wordPressBaseBlogUrl
            )
        ) {
            // Return false if URL is not from the same site
            return false;
        }

        // Extract the slug to check if it's a file
        $wordPressPostName = $this->extractPageSlugFromUrl(
            $wordPressUrl,
            $wordPressBaseBlogUrl
        );

        // Check if slug extraction was successful (a slug is never empty: a path
        // left empty after trimming has none)
        if ($wordPressPostName === null) {
            // Return false if no slug could be extracted
            return false;
        }

        // Check if the slug contains a dot (indicating a file extension)
        // If it passes all checks, it's likely a page link
        // Return false if slug contains a dot (it's a file, not a page)
        return ! str_contains(
            $wordPressPostName,
            '.'
        );
    }

    /**
     * Determines if a URL is a kbtopic or kb link.
     *
     * Checks if the URL belongs to the same WordPress site and matches the
     * pattern /kbtopic/* or /kb/*.
     *
     * @param  string  $wordPressUrl  The URL to check
     * @param  string  $wordPressBaseBlogUrl  The base WordPress blog URL
     * @return bool True if the URL is a kbtopic or kb link, false otherwise
     */
    protected function isKbLink(
        string $wordPressUrl,
        string $wordPressBaseBlogUrl
    ): bool {
        // Check if the URL is already a Statamic reference, to an entry or to a file
        if (
            \str_starts_with(
                $wordPressUrl,
                'statamic://'
            )
        ) {
            // Return false if the URL is already a Statamic reference
            return false;
        }

        // Check if the URL belongs to the same WordPress site
        if (
            ! AssetUtils::isSameSiteUrl(
                $wordPressUrl,
                $wordPressBaseBlogUrl
            )
        ) {
            // Return false if URL is not from the same site
            return false;
        }

        // Extract the path from the URL
        $path = $this->extractPathFromUrl(
            $wordPressUrl,
            $wordPressBaseBlogUrl
        );

        // Check if path extraction was successful (an empty path matches neither
        // prefix below)
        if ($path === null) {
            // Return false if no path could be extracted
            return false;
        }

        // Get MinervaKB settings from processing context
        $minervaKbSettings = ProcessingContext::getMinervaKbSettings();
        if (! \is_array($minervaKbSettings)) {
            $minervaKbSettings = [];
        }

        // Get category slug from settings, default to 'kbtopic'
        $categorySlug = self::normalizeSettingSlug(
            $minervaKbSettings,
            'category_slug',
            'kbtopic'
        );

        // Get article slug from settings, default to 'kb'
        $articleSlug = self::normalizeSettingSlug(
            $minervaKbSettings,
            'article_slug',
            'kb'
        );

        // Build the category path prefix
        $categoryPathPrefix = "/{$categorySlug}/";

        // Build the article path prefix
        $articlePathPrefix = "/{$articleSlug}/";

        // Check if the path starts with the category path prefix or article path prefix
        return
            \str_starts_with(
                $path,
                $categoryPathPrefix
            )
            || \str_starts_with(
                $path,
                $articlePathPrefix
            );
    }

    /**
     * Converts a kbtopic or kb link to a Statamic entry URL.
     *
     * Extracts the slug from the URL path (/kbtopic/slug or /kb/slug) and
     * attempts to find the corresponding Statamic entry using the KbLinkRegistry.
     * If found, returns the Statamic entry reference URL.
     *
     * @param  string  $wordPressUrl  The kbtopic or kb URL
     * @param  string  $wordPressBaseBlogUrl  The base WordPress blog URL
     * @param  OutputInterface  $output  Console output for logging
     * @return ?string The Statamic entry reference URL if found, null otherwise
     */
    protected function convertKbLink(
        string $wordPressUrl,
        string $wordPressBaseBlogUrl,
        OutputInterface $output
    ): ?string {
        // Check if the URL is provided
        if ($wordPressUrl === '') {
            // Return null if the URL is not provided
            return null;
        }

        // Parse URL components to separate base URL from fragment and query
        $urlComponents = self::parseUrlComponents($wordPressUrl);

        // Extract the base URL for searching
        $baseUrl = $urlComponents['base'];

        // Extract the fragment identifier (e.g., #section)
        $fragment = $urlComponents['fragment'];

        // Extract the query string (e.g., ?param=value)
        $query = $urlComponents['query'];

        // Construct search URL without fragment for caching
        $searchUrl = $baseUrl.($query ?? '');

        // Check if we've already successfully processed this link
        if (isset(self::$processedLinksCache[$searchUrl])) {
            // Get the cached Statamic entry reference for this URL
            $cachedResult = self::$processedLinksCache[$searchUrl];

            // Inform user that we're using a cached result
            $output->writeln("  - <comment>Using cached result for KB link: {$wordPressUrl} -> {$cachedResult}</comment>");

            // Return the cached Statamic entry reference, with this link's own fragment
            return $cachedResult.($fragment ?? '');
        }

        // Extract the path from the URL
        $path = $this->extractPathFromUrl(
            $wordPressUrl,
            $wordPressBaseBlogUrl
        );

        // Check if path extraction was successful
        if ($path === null || $path === '') {
            // Return null if no path could be extracted
            return null;
        }

        // Initialize entry ID variable
        $entryId = null;

        // Get MinervaKB settings from processing context
        $minervaKbSettings = ProcessingContext::getMinervaKbSettings();
        if (! \is_array($minervaKbSettings)) {
            $minervaKbSettings = [];
        }

        // Get category slug from settings, default to 'kbtopic'
        $categorySlug = self::normalizeSettingSlug(
            $minervaKbSettings,
            'category_slug',
            'kbtopic'
        );

        // Get article slug from settings, default to 'kb'
        $articleSlug = self::normalizeSettingSlug(
            $minervaKbSettings,
            'article_slug',
            'kb'
        );

        // Build the category path prefix
        $categoryPathPrefix = "/{$categorySlug}/";

        // Build the article path prefix
        $articlePathPrefix = "/{$articleSlug}/";

        // Check if the path starts with the category path prefix
        if (
            \str_starts_with(
                $path,
                $categoryPathPrefix
            )
        ) {
            // Extract the slug from the path (remove category path prefix)
            $slug = \substr(
                $path,
                \strlen($categoryPathPrefix)
            );

            // Remove trailing slash if present
            $slug = \rtrim(
                $slug,
                '/'
            );

            // Look up the entry ID in the registry
            $entryId = KbLinkRegistry::getKbtopicEntryIdBySlug($slug);
        } elseif (
            \str_starts_with(
                $path,
                $articlePathPrefix
            )
        ) { // Check if the path starts with the article path prefix
            // Extract the slug from the path (remove article path prefix)
            $slug = \substr(
                $path,
                \strlen($articlePathPrefix)
            );

            // Remove trailing slash if present
            $slug = \rtrim(
                $slug,
                '/'
            );

            // Look up the entry ID in the registry
            $entryId = KbLinkRegistry::getKbPostEntryId($slug);
        }

        // Check if an entry ID was found
        if ($entryId === null || $entryId === '') {
            // Cache the unresolved link for later reporting. Only the cache's keys
            // are read (processUnresolvedLinksForPostType() counts and lists them),
            // so the value stored is never seen.
            // @pest-mutate-ignore: TrueToFalse
            self::$unresolvedLinksCache[$searchUrl] = true;

            // Return null if no entry ID was found
            return null;
        }

        // Generate the Statamic entry reference URL using shared helper method
        $statamicUrl = self::generateEntryReference(
            $entryId,
            $fragment,
            $query
        );

        // Store the successful conversion in the cache
        self::rememberConversion($searchUrl, $statamicUrl);

        // Inform user of successful link conversion
        $output->writeln("  - <info>Converted KB link: {$wordPressUrl} -> {$statamicUrl}</info>");

        // Return the converted Statamic entry reference
        return $statamicUrl;
    }

    /**
     * Extracts the path from a WordPress URL.
     *
     * Removes the base blog URL and returns the path portion of the URL with
     * leading slash.
     *
     * @param  string  $wordPressUrl  The WordPress URL
     * @param  string  $wordPressBaseBlogUrl  The base WordPress blog URL
     * @return ?string The extracted path with leading slash or null if extraction fails
     */
    protected function extractPathFromUrl(
        string $wordPressUrl,
        string $wordPressBaseBlogUrl
    ): ?string {
        // Extract the base path using shared helper method
        $path = $this->extractBasePathFromUrl(
            $wordPressUrl,
            $wordPressBaseBlogUrl
        );

        // Check if path extraction was successful
        if ($path === null) {
            // Return null if path could not be extracted
            return null;
        }

        // ---
        // Ensure path starts with /
        // ---

        // Check if path does not start with a leading slash
        if (
            ! \str_starts_with(
                $path,
                '/'
            )
        ) {
            // Prepend leading slash to path
            return "/{$path}";
        }

        // Return the extracted path with leading slash
        return $path;
    }

    /**
     * Extracts the base path from a WordPress URL (shared helper method).
     *
     * Removes the base blog URL, query parameters, and fragments, returning the
     * path without leading or trailing slashes. This is used by both
     * extractPathFromUrl and extractPageSlugFromUrl to avoid code duplication.
     *
     * @param  string  $wordPressUrl  The WordPress URL
     * @param  string  $wordPressBaseBlogUrl  The base WordPress blog URL
     * @return ?string The extracted path without leading/trailing slashes or null if extraction fails
     */
    private function extractBasePathFromUrl(
        string $wordPressUrl,
        string $wordPressBaseBlogUrl
    ): ?string {
        // Remove protocol from the URL for comparison
        $normalizedUrl = \preg_replace(
            '#^https?:#',
            '',
            $wordPressUrl
        );

        // Remove protocol from the base blog URL for comparison
        $normalizedBaseBlogUrl = \preg_replace(
            '#^https?:#',
            '',
            $wordPressBaseBlogUrl
        );

        // Preserve inputs if protocol stripping fails
        $url = $normalizedUrl ?? $wordPressUrl;
        $wordPressBaseBlogUrl = $normalizedBaseBlogUrl ?? $wordPressBaseBlogUrl;

        // Remove leading slashes from the URL
        $url = \ltrim(
            $url,
            '/'
        );

        // Remove leading slashes from the base blog URL
        $wordPressBaseBlogUrl = \ltrim(
            $wordPressBaseBlogUrl,
            '/'
        );

        // Check if URL starts with base blog URL
        if (
            ! \str_starts_with(
                $url,
                $wordPressBaseBlogUrl
            )
        ) {
            // Return null if URL doesn't belong to the same site
            return null;
        }

        // Remove the base blog URL from the beginning of the path
        $path = \substr(
            $url,
            \strlen($wordPressBaseBlogUrl)
        );

        // Remove query parameters from the path (strtok() gives false for an
        // empty path or one of nothing but question marks, both of which are no
        // path, and likewise for the fragment below)
        $path = (string) strtok(
            $path,
            '?'
        );

        // Remove URL fragments from the path, and return it
        return (string) strtok(
            $path,
            '#'
        );
    }

    /**
     * Converts an internal WordPress page link to a Statamic entry URL.
     *
     * Extracts the page slug from the WordPress URL and attempts to find the
     * corresponding Statamic entry. If found, returns the Statamic entry URL. If not
     * found, stores the link for deferred processing and returns null. When the link
     * points to an attachment post type, extracts the attachment URL and processes it
     * as a file URL instead.
     *
     * @param  string  $wordPressUrl  The internal WordPress page URL
     * @param  string  $statamicSiteHandle  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing files
     * @param  OutputInterface  $output  Console output for logging
     * @param  ?string  $statamicEntryId  The Statamic entry ID being processed (for deferred processing)
     * @return ?string The Statamic entry URL if found, processed file URL if attachment, null otherwise
     */
    private function convertInternalPageLink(
        string $wordPressUrl,
        string $statamicSiteHandle,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ?string $statamicEntryId = null
    ): ?string {
        // Check if the URL is provided
        if ($wordPressUrl === '') {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext([]);

            // Log warning if the URL is not provided
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'LinkProcessor::convertInternalPageLink: URL not provided',
                    $logData['page_url']
                ),
                $logData['context']
            );

            // Return null if the URL is not provided
            return null;
        }

        // Parse URL components to separate base URL from fragment and query
        $urlComponents = self::parseUrlComponents($wordPressUrl);

        // Extract the base URL for searching and caching
        $baseUrl = $urlComponents['base'];

        // Extract the fragment identifier (e.g., #section)
        $fragment = $urlComponents['fragment'];

        // Extract the query string (e.g., ?param=value)
        $query = $urlComponents['query'];

        // ---
        // Construct search URL without fragment for XML lookup (XML <link> elements don't
        // include fragments)
        // ---
        $searchUrl = $baseUrl.($query ?? '');

        // ---
        // Always get the current page link from processing context (don't cache across
        // pages)
        // ---
        $currentPageLink = ProcessingContext::getWordPressPageLink();

        // ---
        // Parse current page link to get its base URL and query for comparison
        // ---

        // Parse current page link into components (base, query, fragment)
        $currentPageUrlComponents = $currentPageLink !== null ? self::parseUrlComponents($currentPageLink) : null;

        // ---
        // Construct search URL from current page (base + query, without fragment) for
        // comparison
        // ---
        $currentPageSearchUrl = $currentPageUrlComponents !== null
            ? ($currentPageUrlComponents['base'].($currentPageUrlComponents['query'] ?? ''))
            : null;

        // Check if this is a same-page link (search URL matches current page search URL)
        if (
            $currentPageSearchUrl !== null && $currentPageSearchUrl !== ''
            && $searchUrl === $currentPageSearchUrl
        ) {
            // The href is the fragment, if any (query string is not needed for
            // same-page links)
            $hrefValue = $fragment ?? '';

            // Inform user of same-page link conversion
            $output->writeln("  - <info>Converted same-page link: {$wordPressUrl} -> {$hrefValue}</info>");

            // Return the fragment for href (query string is dropped for same-page links)
            return $hrefValue;
        }

        // ---
        // Check if we've already successfully processed this link (use search URL for
        // caching)
        // ---
        if (isset(self::$processedLinksCache[$searchUrl])) {
            // Get the cached Statamic entry reference for this URL
            $cachedResult = self::$processedLinksCache[$searchUrl];

            // Inform user that we're using a cached result
            $output->writeln("  - <comment>Using cached result for internal link: {$wordPressUrl} -> {$cachedResult}</comment>");

            // Return the cached Statamic entry reference, with this link's own fragment
            return $cachedResult.($fragment ?? '');
        }

        // Use instance XML path if available, otherwise get from ProcessingContext
        $currentXmlPath = $this->xmlPath ?? ProcessingContext::getXmlPath();

        // Check if the current XML path is not null
        if ($currentXmlPath !== null) {
            // Cache the current XML path for future use
            self::$cachedXmlPath = $currentXmlPath;
        }

        // Use the cached path, which is now the current one when there is one
        $xmlPath = self::$cachedXmlPath;

        // Check if the XML path is available
        if ($xmlPath === null || $xmlPath === '') {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                ['wordpress_url' => $wordPressUrl]
            );

            // Log warning if the XML path is not available
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    'LinkProcessor::convertInternalPageLink: XML not provided',
                    $logData['page_url']
                ),
                $logData['context']
            );

            // Return null if the XML path is not available
            return null;
        }

        // Attempt to convert the internal WordPress link to a Statamic entry URL
        try {
            // An entry an earlier command imported from this address. It is looked for first, since the
            // export may not hold its type, and searching it fetches the page before giving up (#1282)
            $statamicUrl = self::convertToImportedEntry($wordPressUrl, $searchUrl, $searchUrl, $output);

            if ($statamicUrl !== null) {
                return $statamicUrl;
            }

            // ---
            // Search for the URL without fragment in the XML file (XML <link> elements don't
            // include fragments)
            // ---
            $postData = $this->findPostDataByUrl(
                $searchUrl,
                $xmlPath // No final URL yet, we'll try redirects if this fails
            );

            // Convert the post found for the URL
            if ($postData !== null) {
                return $this->convertFoundPost(
                    $postData,
                    $xmlPath,
                    $wordPressUrl,
                    $searchUrl,
                    $fragment,
                    $query,
                    $statamicSiteHandle,
                    $assetImporter,
                    $output,
                    $statamicEntryId,
                    'Converted internal link'
                );
            }

            // ---
            // Step 2: Else, do an HTTP request for the search URL, determine if there is a
            // redirect
            // ---
            $finalUrl = $this->followRedirects($searchUrl);

            // Check if the URL was redirected to a different location (a failed
            // fetch gives null, and a resolved one is never empty)
            if (
                ! in_array($finalUrl, [null, $searchUrl], true)
            ) {
                // Step 2.A: If redirected, get and store the final URL
                // Step 2.A.i: Repeat step 1, using both the original URL and final URL for search
                $postData = $this->findPostDataByUrl(
                    $searchUrl,
                    $xmlPath,
                    $finalUrl // Pass both original and final URL for comprehensive search
                );

                // Convert the post found for the redirected URL
                if ($postData !== null) {
                    return $this->convertFoundPost(
                        $postData,
                        $xmlPath,
                        $wordPressUrl,
                        $searchUrl,
                        $fragment,
                        $query,
                        $statamicSiteHandle,
                        $assetImporter,
                        $output,
                        $statamicEntryId,
                        'Converted internal link (via redirect)'
                    );
                }

                // The redirect can lead to an entry an earlier command imported (#1282)
                $statamicUrl = self::convertToImportedEntry($wordPressUrl, $searchUrl, $finalUrl, $output);

                if ($statamicUrl !== null) {
                    return $statamicUrl;
                }
            }

            // Else, return the HREF URL (unchanged)

            // Cache the unresolved link for later reporting (use search URL as key).
            // Only the cache's keys are read, so the value stored is never seen.
            // @pest-mutate-ignore: TrueToFalse
            self::$unresolvedLinksCache[$searchUrl] = true;

            // A scoped run may not have read the target's type, which fails this search exactly
            // as a broken link does; say so, so the operator can tell the two apart (wordpress-importer-archive#1179).
            MaterializationScope::reportUnresolvedLink($wordPressUrl);

            // Return the original URL with fragment/query preserved
            return $wordPressUrl;
        }

        // Handle any exceptions that occur during link conversion
        catch (\Exception $exception) {
            // Display error message to user
            $output->writeln("<error>Error converting internal link '{$wordPressUrl}': {$exception->getMessage()}</error>");

            // Log the error for debugging and monitoring
            Log::error(
                'LinkProcessor::convertInternalPageLink: Error converting internal link',
                [
                    'wordpress_url' => $wordPressUrl,
                    'error' => $exception->getMessage(),
                ]
            );

            // Return null to indicate the link could not be converted
            return null;
        }
    }

    /**
     * Converts a link to the entry an earlier command imported from an address.
     *
     * The addresses are read once in a run. An entry the run adds after that is found through the export, or by the
     * pass over the saved entries at the end of the run.
     *
     * @param  string  $wordPressUrl  The link as written
     * @param  string  $searchUrl  The link without its fragment, the cache key
     * @param  string  $address  The address to look for: the link's own, or the one it redirects to
     * @param  OutputInterface  $output  Console output for logging
     * @return ?string The entry reference with the link's query and fragment, or null when no entry has the address
     */
    private static function convertToImportedEntry(
        string $wordPressUrl,
        string $searchUrl,
        string $address,
        OutputInterface $output
    ): ?string {
        self::$importedAddresses ??= ImportedAddresses::read();
        $entryId = self::$importedAddresses->find($address);

        if ($entryId === null) {
            return null;
        }

        $components = self::parseUrlComponents($wordPressUrl);
        $statamicUrl = self::generateEntryReference($entryId, $components['fragment'], $components['query']);
        self::rememberConversion($searchUrl, $statamicUrl);
        $output->writeln("  - <info>Converted internal link by its imported address: {$wordPressUrl} -> {$statamicUrl}</info>");

        return $statamicUrl;
    }

    /**
     * Remembers a converted link for the next one to the same address, which can have another fragment.
     *
     * @param  string  $searchUrl  The link without its fragment
     * @param  string  $statamicUrl  The entry reference
     */
    private static function rememberConversion(
        string $searchUrl,
        string $statamicUrl
    ): void {
        self::$processedLinksCache[$searchUrl] = Str::before($statamicUrl, '#');
    }

    /**
     * Reports a link to an entry that is not published, which leads visitors nowhere until it is (#1285).
     *
     * The export search finds an unpublished post by the address it would have when published.
     *
     * @param  Entry  $target  The entry the link points to
     * @param  string  $wordPressUrl  The link as written
     * @return bool Whether the entry is not published
     */
    private static function reportUnpublishedTarget(
        Entry $target,
        string $wordPressUrl
    ): bool {
        if ($target->published() === true) {
            return false;
        }

        ImportWarningManager::addWarning('content', 'link_to_unpublished_entry', [
            'page_url' => ProcessingContext::getWordPressPageLink(),
            'url' => $wordPressUrl,
            'entry' => self::normalizeEntryId($target->id()),
            'consequence' => 'the link points to the imported page, which visitors cannot open until it is published',
        ]);

        return true;
    }

    /**
     * Converts the WordPress post found for an internal link to a Statamic entry
     * reference, or to the imported file for an attachment.
     *
     * A redirect rule is not linkable. An entry not imported yet is deferred when
     * the link's own entry is known.
     *
     * @param  PostData  $postData  The post found for the link
     * @param  string  $xmlPath  The export path, for an attachment's URL
     * @param  string  $wordPressUrl  The link as written
     * @param  string  $searchUrl  The link without its fragment, the cache key
     * @param  ?string  $fragment  The link's fragment
     * @param  ?string  $query  The link's query
     * @param  string  $statamicSiteHandle  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing files
     * @param  OutputInterface  $output  Console output for logging
     * @param  ?string  $statamicEntryId  The entry the link is in, for deferral
     * @param  string  $conversion  How the conversion is described when reported
     * @return ?string The entry reference or file URL, or null
     */
    private function convertFoundPost(
        array $postData,
        string $xmlPath,
        string $wordPressUrl,
        string $searchUrl,
        ?string $fragment,
        ?string $query,
        string $statamicSiteHandle,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ?string $statamicEntryId,
        string $conversion
    ): ?string {
        // Extract the WordPress post name, ID and type from the found data
        $wordPressPostName = $postData['post_name'];
        $wordPressPostId = $postData['post_id'];
        $wordPressPostType = $postData['post_type'];

        // Skip redirect_rule post types as they are imported into redirects global,
        // not a collection, and should not be linked to
        if ($wordPressPostType === 'redirect_rule') {
            return null;
        }

        // Handle an attachment by processing its URL as a file
        if ($wordPressPostType === 'attachment') {
            // Find the attachment item in XML to extract the attachment URL
            $attachmentItem = XpathHelper::findItemByPostId(
                $xmlPath,
                $wordPressPostId,
                'attachment'
            );

            // Extract the attachment URL from the XML item (the item can be
            // missing: an exact link match reads the post ID's whole value, and
            // this query compares single text nodes)
            $attachmentUrl = $attachmentItem instanceof SimpleXMLElement
                ? XpathHelper::getStringValue(
                    $attachmentItem,
                    'wp:attachment_url'
                )
                : '';

            // Return null if the attachment URL could not be extracted
            if ($attachmentUrl === '') {
                return null;
            }

            // Process the attachment URL as a file URL
            return $this->processAttachmentUrlAsFile(
                $attachmentUrl,
                $statamicSiteHandle,
                $assetImporter,
                $output,
                $fragment ?? ''
            );
        }

        // Map the WordPress post type to Statamic target collection handle (every
        // mapped handle is non-empty)
        $statamicTargetCollectionHandle = self::mapPostTypeToCollection($wordPressPostType);

        // Initialize entry variable for lookup results
        $statamicTargetEntry = null;

        // Check if we have a target collection handle to search
        if ($statamicTargetCollectionHandle !== null) {
            // A fresh lookup evicts the entry's cached item from the Stache, but the
            // reference is built from the entry's ID, which a stale cached copy
            // shares, so it changes nothing this method returns.
            $statamicTargetEntry = EntryFinder::findEntryForLink(
                $statamicTargetCollectionHandle,
                $wordPressPostId,
                $wordPressPostName,
                $searchUrl,
                // @pest-mutate-ignore: TrueToFalse
                true,
                $statamicSiteHandle
            );
        }

        // Check if the Statamic entry was found
        if ($statamicTargetEntry instanceof Entry) {
            // Generate the Statamic entry reference
            $statamicUrl = self::generateEntryReference(
                $statamicTargetEntry,
                $fragment,
                $query
            );

            // Store the successful conversion in the cache (use search URL as key), unless each link needs reporting
            if (! self::reportUnpublishedTarget($statamicTargetEntry, $wordPressUrl)) {
                self::rememberConversion($searchUrl, $statamicUrl);
            }

            // Inform user of successful link conversion
            $output->writeln("  - <info>{$conversion}: {$wordPressUrl} -> {$statamicUrl}</info>");

            // Return the converted Statamic entry reference
            return $statamicUrl;
        }

        // If we have a current entry ID, defer the link for later processing
        if ($statamicEntryId !== null && $statamicEntryId !== '') {
            // Store the link for deferred processing after all entries are imported
            $this->storeDeferredLink(
                $statamicEntryId,
                ProcessingContext::getCollectionHandle() ?? 'pages',
                $wordPressUrl,
                $wordPressPostName,
                $wordPressPostId,
                $wordPressPostType,
                $statamicSiteHandle,
                $output,
                $fragment,
                $query
            );
        }

        // Return null to indicate the link could not be converted immediately
        return null;
    }

    /**
     * Extracts the page slug from a WordPress URL.
     *
     * Removes the base blog URL, the query and fragment, and any trailing slashes,
     * and returns the last path segment as written, percent-encoding included.
     * Its only caller checks the slug for a dot, to tell a file from a page.
     *
     * @param  string  $wordPressUrl  The WordPress page URL
     * @param  string  $wordPressBaseBlogUrl  The base WordPress blog URL
     * @return ?string The extracted page slug or null if extraction fails
     */
    private function extractPageSlugFromUrl(
        string $wordPressUrl,
        string $wordPressBaseBlogUrl
    ): ?string {
        // Extract the base path using shared helper method
        $path = $this->extractBasePathFromUrl(
            $wordPressUrl,
            $wordPressBaseBlogUrl
        );

        // Check if path extraction was successful
        if ($path === null) {
            // Return null if path could not be extracted
            return null;
        }

        // Remove trailing slashes (a leading one only adds an empty first segment)
        $path = \rtrim(
            $path,
            '/'
        );

        // Check if the path is empty after processing
        if ($path === '') {
            // Return null if no path remains
            return null;
        }

        // Split the path into segments for hierarchical URL handling
        $pathSegments = \explode(
            '/',
            $path
        );

        // Get the final segment as the slug
        $finalSlug = end($pathSegments);

        // Return the final slug for both simple and hierarchical URLs
        // The calling method will handle fallback approaches if needed
        return $finalSlug;
    }

    /**
     * Registers a WordPress URL to post ID mapping for internal link resolution.
     *
     * This method allows the import system to register mappings between WordPress
     * URLs and their corresponding post IDs. These mappings are used to resolve
     * internal links that point to different URL structures than the actual
     * post permalinks.
     *
     * @param  string  $wordPressUrl  The WordPress URL
     * @param  string  $wordPressPostId  The corresponding WordPress post ID
     */
    public static function registerUrlMapping(
        string $wordPressUrl,
        string $wordPressPostId
    ): void {
        // Store the URL to post ID mapping for internal link resolution
        self::$urlToPostIdMap[$wordPressUrl] = $wordPressPostId;
    }

    /**
     * Generates a Statamic entry reference URL from an entry object or entry ID.
     *
     * Creates a Statamic entry reference in the format "statamic://entry::{entry_id}"
     * for use in internal links. This provides a direct reference to the entry
     * that doesn't depend on URL generation or routing configuration.
     *
     * @param  Entry|string  $entryOrId  The Statamic entry object or entry ID string
     * @param  ?string  $fragment  The fragment identifier (optional)
     * @param  ?string  $query  The query string (optional)
     * @return string The Statamic entry reference URL
     */
    public static function generateEntryReference(
        Entry|string $entryOrId,
        ?string $fragment = null,
        ?string $query = null
    ): string {
        // Extract entry ID from Entry object or use string directly
        $entryId = $entryOrId instanceof Entry
            ? self::normalizeEntryId($entryOrId->id())
            : $entryOrId;

        // Build the reference with the query, then the fragment. The query precedes
        // the fragment per standard URL syntax (`?query#fragment`) and the shape
        // Statamic 6 expects for Bard entry links (statamic/cms#11468), keeping the
        // `?` outside the fragment so consumers can re-parse the query; the
        // fragment goes last so the `#` terminates the URL. A missing or empty part
        // adds nothing.
        return "statamic://entry::{$entryId}".($query ?? '').($fragment ?? '');
    }

    /**
     * Maps WordPress post type to Statamic collection handle.
     *
     * Uses the same default mappings as ImportWordPress command to determine
     * the correct Statamic collection for a given WordPress post type.
     *
     * @param  string  $wordPressPostType  The WordPress post type
     * @return ?string The Statamic collection handle, or null if not found
     */
    public static function mapPostTypeToCollection(
        string $wordPressPostType
    ): ?string {
        // Get default mappings from ImportWordPress command
        $defaultMappings = ImportWordPress::getDefaultMappings();

        // Check if the post type exists in the mappings
        if (isset($defaultMappings[$wordPressPostType])) {
            // Get the mapping for the post type
            $mapping = $defaultMappings[$wordPressPostType];

            // Check if the post type is a collection
            if ($mapping['type'] === 'collection') {
                // Return the collection handle
                return $mapping['handle'];
            }
        }

        // Return null if no collection mapping found
        return null;
    }

    /**
     * Gets all deferred internal links.
     *
     * Returns the map of entry IDs to their deferred internal links.
     * Used for unified deferred processing.
     *
     * @return array<int|string, array<int, DeferredLinkData>> Deferred links map
     */
    public static function getDeferredInternalLinks(): array
    {
        // Return all deferred internal links
        return self::$deferredInternalLinks;
    }

    /**
     * The links typed from the root that this run read from WordPress.
     *
     * @return array<string, true> The links, as keys
     */
    public static function getRootLinks(): array
    {
        return self::$rootLinks;
    }

    /**
     * Sets the deferred internal links array.
     *
     * Used by DeferredProcessingCoordinator to remove processed links from
     * the deferred links array after processing them during post type imports.
     *
     * @param  array<int|string, array<int, DeferredLinkData>>  $deferredLinks  Updated deferred links
     */
    public static function setDeferredInternalLinks(
        array $deferredLinks
    ): void {
        // Update the deferred internal links array with the provided links
        self::$deferredInternalLinks = $deferredLinks;
    }

    /**
     * Clears all deferred processing data.
     *
     * This method should be called at the beginning of each import process
     * to ensure clean state between imports.
     */
    public static function clearDeferredData(): void
    {
        // Clear the deferred internal links array
        self::$deferredInternalLinks = [];

        // Clear the URL to post ID mapping
        self::$urlToPostIdMap = [];

        // Clear the processed links cache
        self::$processedLinksCache = [];

        // Forget the addresses, so the next run reads the entries this one saved
        self::$importedAddresses = null;
        self::$rootLinks = [];

        // Clear the unresolved links cache
        self::$unresolvedLinksCache = [];
    }

    /**
     * Follows HTTP redirects to find the ultimate URL.
     *
     * This method makes an HTTP HEAD request to the given URL and follows
     * redirects to find the final destination URL. This is useful for resolving
     * internal links that may redirect to different URL structures.
     *
     * The URL comes from the WXR being imported, so the chain is walked by
     * {@see GuardedHttpFetcher}, which refuses any hop targeting a non-public
     * address (wordpress-importer-archive#534).
     *
     * @param  string  $wordPressUrl  The URL to follow redirects for
     * @return ?string The ultimate URL after following redirects, or null if failed
     */
    private function followRedirects(
        string $wordPressUrl
    ): ?string {
        // Resolve the redirect chain, re-validating every hop against the
        // egress guard before its request is sent
        return GuardedHttpFetcher::resolveFinalUrl($wordPressUrl);
    }

    /**
     * Stores a deferred link for later processing.
     *
     * @param  string  $statamicSourceEntryId  The Statamic entry ID containing the link
     * @param  string  $statamicSourceEntryCollection  The Statamic collection handle of the entry containing the link
     * @param  string  $wordPressUrl  The original WordPress URL
     * @param  string  $wordPressPostName  The WordPress post name
     * @param  string  $wordPressPostId  The WordPress post ID
     * @param  string  $wordPressPostType  The WordPress post type
     * @param  string  $statamicSiteHandle  The Statamic site handle
     * @param  OutputInterface  $output  Console output for user feedback
     * @param  ?string  $fragment  The fragment identifier (optional)
     * @param  ?string  $query  The query string (optional)
     */
    private function storeDeferredLink(
        string $statamicSourceEntryId,
        string $statamicSourceEntryCollection,
        string $wordPressUrl,
        string $wordPressPostName,
        string $wordPressPostId,
        string $wordPressPostType,
        string $statamicSiteHandle,
        OutputInterface $output,
        ?string $fragment = null,
        ?string $query = null
    ): void {
        self::$deferredInternalLinks[$statamicSourceEntryId] ??= [];

        // Map the WordPress post type to Statamic target collection handle
        $statamicTargetCollectionHandle = self::mapPostTypeToCollection($wordPressPostType);

        // Store the link data for later processing after all entries are imported
        self::$deferredInternalLinks[$statamicSourceEntryId][] = [
            'url' => $wordPressUrl,
            'post_name' => $wordPressPostName,
            'post_id' => $wordPressPostId,
            'post_type' => $wordPressPostType,
            'collection_handle' => $statamicTargetCollectionHandle,
            'source_collection_handle' => $statamicSourceEntryCollection,
            'site' => $statamicSiteHandle,
            'fragment' => $fragment,
            'query' => $query,
        ];

        // Inform user that the link will be processed later
        $output->writeln(
            "  - <comment>Internal link processing deferred for {$wordPressUrl} (WordPress slug: {$wordPressPostName}; WordPress ID: {$wordPressPostId}, WordPress post type: {$wordPressPostType})</comment>"
        );
    }

    /**
     * Parses a URL to extract the base URL, fragment, and query components.
     *
     * Separates the URL into its components for processing. The base URL is used
     * for searching and matching, while fragment and query are stored separately
     * for later use in Bard link attributes.
     *
     * @param  string  $wordPressUrl  The full URL to parse
     * @return ParsedUrlComponents Parsed URL parts
     */
    private static function parseUrlComponents(
        string $wordPressUrl
    ): array {
        // Initialize base URL with the full URL
        $base = $wordPressUrl;

        // Initialize fragment identifier as null
        $fragment = null;

        // Initialize query string as null
        $query = null;

        // Check if URL contains a fragment identifier (#section)
        if (
            str_contains(
                $wordPressUrl,
                '#'
            )
        ) {
            // Split URL at the first # character
            $parts = \explode(
                '#',
                $wordPressUrl,
                2
            );

            // Set base URL to the part before the fragment
            $base = $parts[0];

            // Set fragment identifier with the # prefix
            $fragment = "#{$parts[1]}";
        }

        // Check if base URL contains a query string (?param=value)
        if (
            str_contains(
                $base,
                '?'
            )
        ) {
            // Split base URL at the first ? character
            $parts = \explode(
                '?',
                $base,
                2
            );

            // Set base URL to the part before the query string
            $base = $parts[0];

            // Set query string with the ? prefix
            $query = "?{$parts[1]}";
        }

        // Return the parsed URL components
        return [
            'base' => $base,
            'fragment' => $fragment,
            'query' => $query,
        ];
    }

    /**
     * Processes an attachment URL as a file URL.
     *
     * When an internal link points to an attachment post type, this method
     * extracts the attachment URL and processes it through the file import
     * workflow, similar to how file URLs are handled in the process() method.
     *
     * @param  string  $attachmentUrl  The attachment URL to process
     * @param  string  $statamicSiteHandle  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Instance for importing files
     * @param  OutputInterface  $output  Console output for logging
     * @param  string  $fragment  The fragment of the link, kept after the file (its query names the attachment's page)
     * @return string A reference to the file if successful, otherwise the original attachment URL
     */
    private function processAttachmentUrlAsFile(
        string $attachmentUrl,
        string $statamicSiteHandle,
        AssetImporter $assetImporter,
        OutputInterface $output,
        string $fragment = ''
    ): string {
        // Check if file uploads are disabled
        if (
            self::checkUploadsDisabled(
                $assetImporter,
                $output,
                'linked attachment: '.basename($attachmentUrl),
                'file'
            )
        ) {
            // Return the original URL when uploads are disabled
            return $attachmentUrl;
        }

        // Check if the attachment URL is a file URL
        if (! self::isFileUrl($attachmentUrl)) {
            // Return the original URL if it's not a file URL
            return $attachmentUrl;
        }

        // Import the file and get the new path
        $newPath = $assetImporter->importFile(
            $attachmentUrl,
            $statamicSiteHandle,
            $output,
            'files',
            SameSitePolicy::LINK_DIFFERENT_SITE
        );

        // A file on another site is returned as its own URL, to link to as
        // it is (#408)
        if ($newPath === $attachmentUrl) {
            return $attachmentUrl;
        }

        // Check if the file was successfully imported
        if ($newPath !== null && $newPath !== '') {
            // Link to the imported file by name, so no host is saved (#1356)
            $newUrl = FileReference::TEXT.$newPath.$fragment;

            // Inform user of successful attachment URL conversion
            $output->writeln("  - <info>Converted attachment link to file: {$attachmentUrl} -> {$newUrl}</info>");

            // Return the reference to the file
            return $newUrl;
        }

        // Return the original URL if import failed
        return $attachmentUrl;
    }

    /**
     * Gets a Minerva setting slug with fallback normalization.
     *
     * @param  array<int|string, mixed>  $settings  Minerva settings array
     * @param  string  $key  Setting key to read
     * @param  string  $default  Default fallback slug
     * @return string Normalized non-empty slug
     */
    private static function normalizeSettingSlug(
        array $settings,
        string $key,
        string $default
    ): string {
        $value = $settings[$key] ?? null;

        if (\is_string($value) && $value !== '') {
            return $value;
        }

        return $default;
    }

    /**
     * Normalizes mixed entry IDs to a string value.
     *
     * @param  mixed  $entryId  Raw entry ID value
     * @return string Normalized entry ID
     */
    private static function normalizeEntryId(
        $entryId
    ): string {
        if (\is_string($entryId)) {
            return $entryId;
        }

        if (\is_int($entryId) || \is_float($entryId)) {
            return (string) $entryId;
        }

        return '';
    }
}
