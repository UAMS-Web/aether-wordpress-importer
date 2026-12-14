<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * Collects the origins a run's Embedded Form blocks load their forms from, and reports
 * which of them the destination's allowed list still needs (#732).
 *
 * A form renders in the migrated site only when its origin is on the page builder's
 * `allowed_origins` setting. The importer does not write that setting, so it says what
 * the setting needs instead: each origin the imported blocks use, with a count of pages,
 * whether the source network allowed it, and whether the destination allows it.
 *
 * An origin is read the way the page builder reads one
 * (`UAMSWeb\Aether\PageBuilder\EmbeddedForms\Origins`): an https URL with a host and no
 * credentials, lowercased, with the port kept only when it is not 443. The page builder
 * is not a dependency of this package, so the rule is restated here rather than called.
 * A form address must carry its scheme, as the page builder requires, while an entry in
 * an allowed list may be a bare host.
 */
final class EmbeddedFormOrigins
{
    /**
     * The network option the source keeps its allowed origins in, served by the
     * migration API from v0.12.0 (UAMS-Web/aether-wordpress-migration-api#200).
     */
    public const string SOURCE_OPTION = 'uamswp_embedded_forms_allowed_origins';

    /**
     * The page builder's reader of its `allowed_origins` setting, called when the host
     * app has it.
     */
    public const string DESTINATION_READER = 'UAMSWeb\Aether\PageBuilder\EmbeddedForms\AllowedList';

    /**
     * The page of each form recorded for an origin, keyed by origin. A page is listed once
     * for each form and pass that recorded it.
     *
     * @var array<string, list<?string>>
     */
    private static array $origins = [];

    /**
     * Forget the origins a previous run recorded.
     */
    public static function clear(): void
    {
        self::$origins = [];
    }

    /**
     * Whether the run has recorded any origin.
     */
    public static function hasOrigins(): bool
    {
        return self::$origins !== [];
    }

    /**
     * The pages each recorded origin is used on, counted.
     *
     * @return array<string, int> The page count, keyed by origin
     */
    public static function pageCounts(): array
    {
        return \array_map(
            static fn (array $pages): int => \count(\array_unique($pages)),
            self::$origins
        );
    }

    /**
     * Record the form address of an imported Embedded Form block.
     *
     * An address that is not a valid https address is reported with its page and is
     * not counted as an origin. A block read by more than one pass over the same page
     * counts that page once.
     *
     * @param  string  $formUrl  The block's form address
     * @param  ?string  $pageSlug  The page slug
     * @param  ?string  $pageUrl  The page's WordPress address
     */
    public static function record(
        string $formUrl,
        ?string $pageSlug,
        ?string $pageUrl
    ): void {
        $origin = self::formOrigin($formUrl);

        // Report an address no origin can be read from, naming its page
        if ($origin === null) {
            ImportWarningManager::addWarning('content', 'embedded_form_invalid_address', [
                'page_slug' => $pageSlug,
                'page_url' => $pageUrl,
                'form_url' => $formUrl,
                'reason' => 'The form address is not a valid https address, so the page builder will not render the form, and it is not counted as an origin.',
            ]);

            return;
        }

        // Name the page by its address, since two pages under different parents can share a
        // slug, or by its slug when it has no address
        self::$origins[$origin][] = ($pageUrl ?? '') === '' ? $pageSlug : $pageUrl;
    }

    /**
     * The origin of a form address, or null when it is not a valid https address.
     *
     * @param  string  $url  The form address
     * @return ?string The origin, such as `https://forms.example.org`
     */
    public static function formOrigin(
        string $url
    ): ?string {
        // A form address must name its scheme; only an allowed list accepts a bare host
        if (! \str_contains($url, '://')) {
            return null;
        }

        return self::originOf($url);
    }

    /**
     * The origin of an allowed-list entry, which may be a bare host or a URL.
     *
     * @param  string  $entry  The entry
     * @return ?string The origin, or null when the entry is not a valid https origin
     */
    public static function originOf(
        string $entry
    ): ?string {
        // Read a bare host as https
        $url = \trim($entry);

        if (! \str_contains($url, '://')) {
            $url = "https://{$url}";
        }

        $parts = \parse_url($url);

        // Accept only an https URL with a host and no credentials
        if (! \is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (\strtolower($parts['scheme']) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        // Refuse a host with any character a browser could read differently than PHP does
        $host = \strtolower($parts['host']);

        if (\preg_match('/^[a-z0-9.-]+\z/', $host) !== 1) {
            return null;
        }

        // Keep a port only when it is not the https default
        $port = isset($parts['port']) && $parts['port'] !== 443 ? ":{$parts['port']}" : '';

        return "https://{$host}{$port}";
    }

    /**
     * The origins an allowed list holds, without duplicates or entries that are not
     * valid https origins.
     *
     * @param  mixed  $entries  The list, as stored: a list of strings, or one string of lines
     * @return ?list<string> The origins, or null when the value is not a list
     */
    public static function parseList(
        mixed $entries
    ): ?array {
        // Accept the list stored as one string of lines as well
        if (\is_string($entries)) {
            $lines = \preg_split('/\R/', $entries);
            $entries = \is_array($lines) ? $lines : [];
        }

        if (! \is_array($entries)) {
            return null;
        }

        // Key each origin by itself, so a repeated one is kept once, at its first place
        $origins = [];

        foreach ($entries as $entry) {
            $origin = \is_string($entry) ? self::originOf($entry) : null;

            if ($origin !== null) {
                $origins[$origin] = $origin;
            }
        }

        return \array_values($origins);
    }

    /**
     * The source network's allowed origins from a migration API `/options` payload.
     *
     * A network serves the list under `network_options`; a single site has no network
     * table and keeps the same list as a site row under `options`. A payload with no
     * `network_options` at all comes from a migration API older than v0.12.0, which
     * cannot say, so it reads as unavailable rather than as an empty list.
     *
     * @param  array<int|string, mixed>  $payload  The decoded options-endpoint payload
     * @return ?list<string> The origins, or null when the payload cannot say
     */
    public static function sourceOriginsFromPayload(
        array $payload
    ): ?array {
        $network = $payload['network_options'] ?? null;
        $options = $payload['options'] ?? null;

        // The network's list, where it keeps one
        if (\is_array($network) && \array_key_exists(self::SOURCE_OPTION, $network)) {
            return self::parseList($network[self::SOURCE_OPTION]);
        }

        // A single site's row
        if (\is_array($options) && \array_key_exists(self::SOURCE_OPTION, $options)) {
            return self::parseList($options[self::SOURCE_OPTION]);
        }

        // A migration API that serves network options and has no list says the list is empty
        return \is_array($network) ? [] : null;
    }

    /**
     * The destination's allowed origins, read from the page builder when the host app has it.
     *
     * @param  string  $reader  The class whose static `origins()` returns the list
     * @return ?list<string> The origins, or null when the page builder is not installed
     */
    public static function destinationOrigins(
        string $reader = self::DESTINATION_READER
    ): ?array {
        // The page builder is not a dependency of this package
        if (! \class_exists($reader) || ! \method_exists($reader, 'origins')) {
            return null;
        }

        return self::parseList($reader::origins());
    }

    /**
     * Report the recorded origins against the source and destination lists.
     *
     * Reports nothing when the run imported no Embedded Form block with a valid address.
     * Otherwise it reports the source list, or that it was unavailable; each origin the
     * pages need, with its page count and whether each list holds it; and, as a warning
     * of its own, each origin the destination list lacks.
     *
     * @param  ?list<string>  $source  The source network's origins, or null when unavailable
     * @param  string  $sourceUnavailableReason  Why the source list is unavailable, when it is
     * @param  ?list<string>  $destination  The destination's origins, or null when unavailable
     */
    public static function report(
        ?array $source,
        string $sourceUnavailableReason,
        ?array $destination
    ): void {
        // Nothing to say about a run that imported no form with an origin
        if (self::$origins === []) {
            return;
        }

        // Say what the source network allowed, or that the run could not read it
        ImportWarningManager::addWarning('content', 'embedded_form_source_origins', $source === null
            ? ['available' => false, 'reason' => $sourceUnavailableReason]
            : ['available' => true, 'origins' => $source]);

        // Say once that the destination list could not be read
        if ($destination === null) {
            ImportWarningManager::addWarning('content', 'embedded_form_destination_origins', [
                'available' => false,
                'reason' => 'The page builder is not installed in this app, so its allowed_origins setting could not be read.',
            ]);
        }

        $counts = self::pageCounts();
        \ksort($counts);

        foreach ($counts as $origin => $pages) {
            // Every origin starts with `https://`, so in_array()'s strict flag, which
            // phpstan-strict-rules requires, changes no result
            // @pest-mutate-ignore: TrueToFalse
            $onSource = $source === null ? null : \in_array($origin, $source, true);

            // The same holds for the destination list
            // @pest-mutate-ignore: TrueToFalse
            $onDestination = $destination === null ? null : \in_array($origin, $destination, true);

            ImportWarningManager::addWarning('content', 'embedded_form_origins', [
                'origin' => $origin,
                'pages' => $pages,
                'on_source_list' => $onSource,
                'on_destination_list' => $onDestination,
            ]);

            // Flag an origin the destination list lacks
            if ($onDestination === false) {
                ImportWarningManager::addWarning('content', 'embedded_form_origins_missing_from_destination', [
                    'origin' => $origin,
                    'pages' => $pages,
                    'reason' => "The page builder's allowed_origins setting does not hold this origin, so its forms will not render until a site owner adds it.",
                ]);
            }
        }
    }
}
