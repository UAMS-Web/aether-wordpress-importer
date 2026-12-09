<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi;

/**
 * Reads the Find-a-Doc medical ontology removal rules from the migration API's `/options` (#71).
 *
 * The rules live on the ACF options page `uamswp-fad-remove-ontology`, in the repeater
 * `remove_ontology_criteria`. Each row holds two ACF checkbox taxonomy fields,
 * `remove_service_lines` (`service_line` terms) and `remove_regions` (`region` terms).
 * WordPress stores the repeater flat in `wp_options`, a row count beside numbered keys, so
 * this reads the structured view the endpoint serves beside the flat table (the payload's
 * `acf` member, keyed by options page and then by field name), in which the repeater is
 * already assembled into rows.
 *
 * A WXR export carries no options table, so the API is the only source.
 */
final class FindADocRemovalRules
{
    /**
     * The ACF options page the rules are kept on.
     */
    public const string OPTIONS_PAGE = 'uamswp-fad-remove-ontology';

    /**
     * The repeater holding the rules.
     */
    public const string REPEATER = 'remove_ontology_criteria';

    /**
     * The `wp_options` row ACF stores the repeater's row count in.
     */
    public const string COUNT_OPTION = 'options_remove_ontology_criteria';

    /**
     * The sub-field naming the service lines a rule removes.
     */
    public const string SERVICE_LINES = 'remove_service_lines';

    /**
     * The sub-field naming the regions a rule removes.
     */
    public const string REGIONS = 'remove_regions';

    /**
     * Read the rules for one network site.
     *
     * @param  Client  $client  The migration API client
     * @param  int|null  $site  The network site id, or null for the API's default site
     * @return list<array{service_lines: list<string>, regions: list<string>}>|null The rules, or null when the site has no removal options page
     *
     * @throws MigrationApiException When the options endpoint cannot be read
     */
    public static function read(
        Client $client,
        ?int $site = null
    ): ?array {
        return self::fromPayload($client->get('options', $site));
    }

    /**
     * Read the names of a taxonomy's terms, keyed by term id.
     *
     * The rules name terms by id, and the host matches them by name, so the names come from
     * `/terms/<taxonomy>`, which 404s rather than serving nothing for a taxonomy it does not
     * expose.
     *
     * @param  Client  $client  The migration API client
     * @param  string  $taxonomy  The WordPress taxonomy, `service_line` or `region`
     * @param  int|null  $site  The network site id, or null for the API's default site
     * @return array<int|string, string> The term names, keyed by term id
     *
     * @throws MigrationApiException When the terms endpoint cannot be read
     */
    public static function termNames(
        Client $client,
        string $taxonomy,
        ?int $site = null
    ): array {
        return self::namesFromRecords($client->paginate('terms/'.$taxonomy, $site));
    }

    /**
     * The term names a `/terms/<taxonomy>` read holds, keyed by term id.
     *
     * @param  array<int|string, mixed>  $records  The decoded term records
     * @return array<int|string, string> The term names, keyed by term id
     */
    public static function namesFromRecords(
        array $records
    ): array {
        $names = [];

        foreach ($records as $record) {
            $id = \is_array($record) ? ($record['id'] ?? null) : null;
            $name = \is_array($record) ? ($record['name'] ?? null) : null;

            if ((\is_int($id) || \is_string($id)) && \is_string($name)) {
                // WordPress stores a term name HTML-escaped, so "&" arrives as "&amp;"
                $names[(string) $id] = \html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $names;
    }

    /**
     * The rules an `/options` payload records.
     *
     * Null means the site has no removal options page at all, which is not the same as a page
     * with no rules: only the second clears the rules already imported. Each rule lists the
     * WordPress term ids of its two sub-fields, in the order WordPress stores them; either list
     * may be empty.
     *
     * The flat table's row count, `options_remove_ontology_criteria`, is checked against the
     * assembled rows when the payload carries it, so a structured view that lost rows is refused
     * rather than imported as fewer rules.
     *
     * @param  array<int|string, mixed>  $payload  The decoded options-endpoint payload
     * @return list<array{service_lines: list<string>, regions: list<string>}>|null The rules, or null when the site has no removal options page
     *
     * @throws MigrationApiException When the assembled rows disagree with ACF's row count
     */
    public static function fromPayload(
        array $payload
    ): ?array {
        // The structured view is keyed by options page, and served as [] on a site with none
        $acf = $payload['acf'] ?? null;
        $page = \is_array($acf) ? ($acf[self::OPTIONS_PAGE] ?? null) : null;

        if (! \is_array($page)) {
            return null;
        }

        // Each page carries its fields by name; a page whose repeater is absent has no rules
        $names = $page['names'] ?? null;
        $rows = \is_array($names) ? ($names[self::REPEATER] ?? null) : null;
        $rows = \is_array($rows) ? $rows : [];

        // ACF's own row count is the arity; assembled rows that disagree with it were cut short
        $options = $payload['options'] ?? null;
        $count = \is_array($options) ? ($options[self::COUNT_OPTION] ?? null) : null;

        if ((\is_int($count) || \is_string($count)) && \preg_match('/^\d+$/', (string) $count) === 1 && (int) $count !== \count($rows)) {
            throw new MigrationApiException(\sprintf(
                'The options endpoint serves %d %s row(s) where %s counts %d.',
                \count($rows),
                self::REPEATER,
                self::COUNT_OPTION,
                (int) $count
            ));
        }

        // Normalize each row's two sub-fields to lists of term ids
        $rules = [];

        foreach ($rows as $row) {
            $row = \is_array($row) ? $row : [];

            $rules[] = [
                'service_lines' => self::termIds($row[self::SERVICE_LINES] ?? null),
                'regions' => self::termIds($row[self::REGIONS] ?? null),
            ];
        }

        return $rules;
    }

    /**
     * The term ids an ACF checkbox taxonomy value holds.
     *
     * ACF returns the stored value: a list of ids, a single id when only one was saved, or an
     * empty value when none was.
     *
     * @param  mixed  $value  The sub-field's value
     * @return list<string> The term ids, as strings
     */
    private static function termIds(
        mixed $value
    ): array {
        $values = \is_array($value) ? $value : [$value];
        $ids = [];

        foreach ($values as $id) {
            // Only a whole number names a term
            if ((\is_int($id) || \is_string($id)) && \preg_match('/^[1-9]\d*$/', (string) $id) === 1) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }
}
