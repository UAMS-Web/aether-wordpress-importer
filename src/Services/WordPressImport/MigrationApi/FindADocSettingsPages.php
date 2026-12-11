<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi;

/**
 * Reads the Find-a-Doc settings options pages from the migration API's `/options` (#692).
 *
 * Each tab of the host's `uams_fad_settings` global takes its values from one ACF options page
 * of the `UAMSWP-Find-a-Doc` plugin, listed in {@see self::tabPages()}. The three taxonomy tabs
 * share one page. The values come from the payload's structured `acf` member, keyed by options
 * page and then by field name, which is the shape ACF reads them back in.
 *
 * Two tabs have no page here: the Remove Medical Ontology tab is read by
 * {@see FindADocRemovalRules}, and `csv_export` holds no fields. `uams_health_talk_podcast` has
 * none on the WordPress side: the plugin's provider template writes the podcast widget's
 * client, station, program and script URL into the page as literals, and the host blueprint
 * carries the same values as its defaults.
 *
 * A WXR export carries no options table, so the API is the only source.
 */
final class FindADocSettingsPages
{
    /**
     * The options page each `uams_fad_settings` tab is read from, keyed by tab handle.
     *
     * Built in a method rather than a constant so that each line runs, and a test can see it.
     *
     * @return array<string, string> The options page of each tab, keyed by tab handle
     */
    public static function tabPages(): array
    {
        return [
            'main' => 'fad-settings',
            'clinical_providers' => 'uamswp-fad-providers',
            'clinical_locations' => 'uamswp-fad-locations',
            'clinical_areas_of_expertise' => 'uamswp-fad-expertise',
            'clinical_resources' => 'uamswp-fad-resources',
            'conditions' => 'uamswp-fad-tax',
            'treatments' => 'uamswp-fad-tax',
            'conditions_and_treatments' => 'uamswp-fad-tax',
            'mychart_open_scheduling' => 'uamswp-fad-mychart',
        ];
    }

    /**
     * The settings pages an `/options` payload serves.
     *
     * A page the site does not serve is left out, and so is a page whose `names` view is not an
     * object, so a tab reading a missing page leaves its fields as they are. ACF answers null for
     * a field the page was never saved with; that value is kept here, and the writer leaves the
     * field alone.
     *
     * @param  array<int|string, mixed>  $payload  The decoded options-endpoint payload
     * @return array<string, array<string, mixed>> Each page the payload serves, its values keyed by field name
     */
    public static function fromPayload(
        array $payload
    ): array {
        // The structured view is keyed by options page, and served as [] on a site with none
        $acf = $payload['acf'] ?? null;
        $acf = \is_array($acf) ? $acf : [];

        $pages = [];

        // The three taxonomy tabs share a page, which is read again under the same key
        foreach (self::tabPages() as $page) {
            $view = $acf[$page] ?? null;
            $names = \is_array($view) ? ($view['names'] ?? null) : null;

            // A page served without its field names has nothing this can read by name
            if (! \is_array($names)) {
                continue;
            }

            $values = [];

            foreach ($names as $name => $value) {
                // PHP keys a numeric name as an int with or without the cast, which only states the type
                // @pest-mutate-ignore: RemoveStringCast
                $values[(string) $name] = $value;
            }

            $pages[$page] = $values;
        }

        return $pages;
    }
}
