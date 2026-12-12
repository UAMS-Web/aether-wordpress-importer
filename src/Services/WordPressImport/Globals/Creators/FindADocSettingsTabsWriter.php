<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators;

use Closure;
use Statamic\Facades\GlobalSet;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Tab;
use Statamic\Globals\Variables as StatamicVariables;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsOutcome;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\FindADocSettingsTabsResult;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\FindADocSettingsPages;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\BardParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WpAutoP;

/**
 * Writes the Find-a-Doc settings options pages to the tabs of `uams_fad_settings` (#692).
 *
 * The fields are read off the global's blueprint, tab by tab, so a field the host adds or drops
 * is followed without a change here. A field is copied when the blueprint makes it a `text`,
 * `textarea`, `toggle` or `radio` field and its tab's options page carries a value under the same
 * name, or under the same name with ACF's `_system` suffix (`location_alert_heading_system` fills
 * `location_alert_heading`). A radio value must be one of the field's options.
 *
 * The five default brand organization fields are `entries` fields on the host and term-slug
 * choices in WordPress, under a shorter name (`fad_default_brandorg_clinical` fills
 * `fad_default_brand_organization_clinical`). Each slug is matched to an organization by
 * {@see FindADocBrandOrganizationMatcher}; a slug with no single match is reported rather than
 * written, and the slugs that do match are written.
 *
 * A `bard` field is filled from ACF's `wysiwyg` or `textarea` HTML, paragraphed as WordPress
 * would show it and parsed to Bard the way the other WordPress rich text is. Markup that parses
 * to nothing, such as an empty paragraph, leaves the field alone like an empty value. Three of
 * the location fields carry a longer host name (`location_afterhours_descr_system` fills
 * `location_after_hours_description`). Replicators are not copied yet.
 *
 * An `assets` field is an image: ACF stores the attachment id, and the field is filled with the
 * path the image imports to, through the importer the caller passes (see
 * {@see FindADocSettingsImages}). A value that is not an id is reported as unwritable, and an id
 * whose image cannot be imported as unimported; either leaves the field alone. Without an importer,
 * as on a run that reads no attachments, the image fields are not copied at all.
 *
 * **A value WordPress left empty is not written.** ACF answers null for a field the page was
 * never saved with, and an empty string for one saved blank; both leave the host field as it
 * is, so the blueprint default or an editor's value stands. A text value that is not a string,
 * or a toggle value that is not one of ACF's stored forms, is reported rather than written.
 *
 * **A re-run writes nothing it already wrote.** A field already holding the value is not set
 * again, and the global is saved only when a field changed. A tab whose options page the site
 * does not serve leaves its fields as they are. A run whose pages hold no value at all, which is
 * every site where the plugin is active but its settings were never saved, reads as having no
 * options page and says nothing; a blueprint carrying none of the served tabs is reported as a
 * missing global.
 *
 * The global is network-wide and WordPress keeps these settings per site, so the last site
 * imported with saved settings is the one the global holds, as with the removal rules.
 */
final class FindADocSettingsTabsWriter
{
    /**
     * The blueprint field types this copies, by the value each one stores.
     *
     * @var list<string>
     */
    public const array COPIED_TYPES = ['text', 'textarea', 'toggle', 'radio', 'entries', 'bard', 'assets'];

    /**
     * The WordPress names of the host fields whose name differs by more than the `_system` suffix.
     *
     * Only an `entries` field named here is copied, since a reference needs its own resolver.
     * The rich text names are the location fields WordPress shortened.
     *
     * @var array<string, string>
     */
    public const array NAME_ALIASES = [
        'fad_default_brand_organization_clinical' => 'fad_default_brandorg_clinical',
        'fad_default_brand_organization_affiliation' => 'fad_default_brandorg_affiliation',
        'fad_default_brand_organization_credit' => 'fad_default_brandorg_credit',
        'fad_default_brand_organization_locationcreated' => 'fad_default_brandorg_locationcreated',
        'fad_default_brand_organization_copyright' => 'fad_default_brandorg_copyright',
        'location_after_hours_description' => 'location_afterhours_descr_system',
        'location_telemed_description' => 'location_telemed_descr_system',
        'location_prescription_pharmacy' => 'location_prescription_pharm_system',
    ];

    /**
     * The suffix ACF's Find-a-Doc pages give a few field names the host blueprint drops.
     */
    public const string SYSTEM_SUFFIX = '_system';

    /**
     * Create the writer.
     *
     * @param  FindADocBrandOrganizationMatcher  $brands  Matches a brand organization term slug to an entry
     */
    public function __construct(
        private readonly FindADocBrandOrganizationMatcher $brands = new FindADocBrandOrganizationMatcher
    ) {}

    /**
     * Write the pages to the global.
     *
     * @param  array<string, array<string, mixed>>  $pages  The settings pages the site serves, from {@see FindADocSettingsPages}
     * @param  array<string, string>  $brandTerms  The `brand_organization_uams` term names, keyed by slug
     * @param  (Closure(string): ?string)|null  $images  Imports an attachment by id and gives its asset path, or null when it cannot; null copies no image field
     * @return FindADocSettingsTabsResult What happened, and what was left out
     */
    public function write(
        array $pages,
        array $brandTerms = [],
        ?Closure $images = null
    ): FindADocSettingsTabsResult {
        // Only the tabs whose page the site serves are touched
        $tabs = \array_keys(\array_filter(
            FindADocSettingsPages::tabPages(),
            static fn (string $page): bool => isset($pages[$page])
        ));

        // A site with none of the pages leaves the global alone
        if ($tabs === []) {
            return new FindADocSettingsTabsResult(FindADocSettingsOutcome::NoOptionsPage);
        }

        // Take the global's default-site variables, which its fields are not localized from
        $variables = GlobalSet::findByHandle(FindADocSettingsGlobalCreator::GLOBAL_HANDLE)?->inDefaultSite();

        if (! $variables instanceof StatamicVariables) {
            return new FindADocSettingsTabsResult(FindADocSettingsOutcome::GlobalMissing, $tabs);
        }

        // Variables fall back to an empty blueprint when the global set has none, so there is always one
        /** @var Blueprint $blueprint */
        $blueprint = $variables->blueprint();
        $carried = \array_values(\array_filter($tabs, static fn (string $tab): bool => $blueprint->tabs()->get($tab) instanceof Tab));

        // A blueprint carrying none of the served tabs has nowhere to put them, so it is reported
        if ($carried === []) {
            return new FindADocSettingsTabsResult(FindADocSettingsOutcome::GlobalMissing, $tabs);
        }

        $written = 0;
        $unchanged = 0;
        $unwritable = [];
        $unmatched = [];
        $unimported = [];

        foreach ($carried as $tab) {
            $values = $pages[FindADocSettingsPages::tabPages()[$tab]];

            foreach ($this->copiedFields($blueprint, $tab) as $handle => [$field, $type]) {
                // An image needs an importer, and a run without one leaves the field as it is
                if ($type === 'assets' && ! $images instanceof Closure) {
                    continue;
                }

                $raw = $this->wordPressValue($values, $handle);

                // An empty or unsaved WordPress field leaves the host field alone
                if (\in_array($raw, [null, '', []], true)) {
                    continue;
                }

                if ($type === 'entries') {
                    $references = $this->references($field, $raw, $brandTerms);

                    foreach ($references['unmatched'] as $reference) {
                        $unmatched[] = ['tab' => $tab, 'field' => $handle, ...$reference];
                    }

                    // A field none of whose references matched is left as it is
                    if ($references['writable'] && $references['value'] === null) {
                        continue;
                    }

                    $value = $references['value'];
                } elseif ($type === 'assets') {
                    $attachment = $this->attachmentId($raw);

                    if ($attachment === null) {
                        $unwritable[] = ['tab' => $tab, 'field' => $handle, 'type' => $type];

                        continue;
                    }

                    $value = $images($attachment);

                    // An image that could not be imported is reported, and the field left alone
                    if ($value === null) {
                        $unimported[] = ['tab' => $tab, 'field' => $handle, 'attachment' => $attachment];

                        continue;
                    }
                } else {
                    $value = $this->hostValue($field, $type, $raw);

                    // Rich text that parses to nothing is as empty as a blank value
                    if ($value === []) {
                        continue;
                    }
                }

                // A value the host field cannot hold is reported, and the field left alone
                if ($value === null) {
                    $unwritable[] = ['tab' => $tab, 'field' => $handle, 'type' => $type];

                    continue;
                }

                if ($variables->get($handle) === $value) {
                    $unchanged++;

                    continue;
                }

                $variables->set($handle, $value);
                $written++;
            }
        }

        // Saving an unchanged global would rewrite the file for nothing
        if ($written > 0) {
            $variables->save();
        }

        // Pages served but never saved hold no value, which is the common case and says nothing
        $outcome = match (true) {
            $written > 0 => FindADocSettingsOutcome::Written,
            $unchanged > 0 || $unwritable !== [] || $unmatched !== [] || $unimported !== [] => FindADocSettingsOutcome::Unchanged,
            default => FindADocSettingsOutcome::NoOptionsPage,
        };

        return new FindADocSettingsTabsResult(
            $outcome,
            $carried,
            $written,
            $unchanged,
            $unwritable,
            $unmatched,
            $unimported
        );
    }

    /**
     * The fields of one tab this copies, with their types.
     *
     * @param  Blueprint  $blueprint  The global's blueprint
     * @param  string  $tab  The tab handle
     * @return array<string, array{0: Field, 1: string}> The fields and their types, keyed by handle
     */
    private function copiedFields(
        Blueprint $blueprint,
        string $tab
    ): array {
        $found = $blueprint->tabs()->get($tab);
        $fields = [];

        // Only tabs the blueprint carries reach here, so the check only narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $all = $found instanceof Tab ? $found->fields()->all() : [];

        foreach ($all as $handle => $field) {
            // A tab's fields are always Field objects; the check only narrows the type
            // @pest-mutate-ignore: InstanceOfToTrue
            $type = $field instanceof Field ? $field->type() : null;

            // A reference is copied only where this knows the field it comes from; a handle is a
            // string key, so the cast only narrows the type
            // @pest-mutate-ignore: RemoveStringCast
            if ($type === 'entries' && ! isset(self::NAME_ALIASES[(string) $handle])) {
                continue;
            }

            // A tab field is always a Field, and a type a string or null, which no copied type equals loosely
            // @pest-mutate-ignore: TrueToFalse, InstanceOfToTrue
            if ($field instanceof Field && \in_array($type, self::COPIED_TYPES, true)) {
                // A field handle is always a string key; the cast only states the type
                // @pest-mutate-ignore: RemoveStringCast
                $fields[(string) $handle] = [$field, $type];
            }
        }

        return $fields;
    }

    /**
     * The WordPress value for a host field, under its own name, the `_system` one or its alias.
     *
     * @param  array<string, mixed>  $values  The options page's values, keyed by field name
     * @param  string  $handle  The host field handle
     */
    private function wordPressValue(
        array $values,
        string $handle
    ): mixed {
        if (isset(self::NAME_ALIASES[$handle])) {
            return $values[self::NAME_ALIASES[$handle]] ?? null;
        }

        return \array_key_exists($handle, $values)
            ? $values[$handle]
            : ($values[$handle.self::SYSTEM_SUFFIX] ?? null);
    }

    /**
     * The value a host field stores for a non-empty WordPress value.
     *
     * @param  Field  $field  The host field
     * @param  string  $type  The host field type
     * @param  mixed  $value  The WordPress value
     * @return string|bool|array<int|string, mixed>|null The host value, or null when the host field cannot hold it
     */
    private function hostValue(
        Field $field,
        string $type,
        mixed $value
    ): string|bool|array|null {
        // ACF stores a true_false field as 1 or 0, and its read can answer either form
        if ($type === 'toggle') {
            return match ($value) {
                true, 1, '1' => true,
                false, 0, '0' => false,
                default => null,
            };
        }

        if (! \is_string($value)) {
            return null;
        }

        // ACF keeps rich text as HTML, and a textarea as lines WordPress paragraphs on display
        if ($type === 'bard') {
            return new BardParser()->parse(new WpAutoP()->process($value));
        }

        // A radio holds only one of its own options
        if ($type === 'radio') {
            return \in_array($value, $this->optionKeys($field), true) ? $value : null;
        }

        return $value;
    }

    /**
     * The attachment id an image field stores, in either form ACF answers it in.
     *
     * @param  mixed  $value  The WordPress value
     * @return string|null The id, or null when the value is not one
     */
    private function attachmentId(
        mixed $value
    ): ?string {
        if (\is_int($value)) {
            return $value > 0 ? (string) $value : null;
        }

        return \is_string($value) && \preg_match('/^[1-9][0-9]*$/', $value) === 1 ? $value : null;
    }

    /**
     * The keys of a choice field's options, in either of the forms a blueprint writes them.
     *
     * @param  Field  $field  The host field
     * @return list<string> The option keys
     */
    private function optionKeys(
        Field $field
    ): array {
        $options = $field->get('options');
        $keys = [];

        foreach (\is_array($options) ? $options : [] as $key => $option) {
            // The list form names each key; the map form keys each label by it
            $found = \is_array($option) ? ($option['key'] ?? null) : $key;

            if (\is_string($found) || \is_int($found)) {
                $keys[] = (string) $found;
            }
        }

        return $keys;
    }

    /**
     * The entries a brand organization field stores for WordPress's term slugs.
     *
     * A radio in WordPress stores one slug and a checkbox a list. Each slug is matched on its
     * own; the ones with no single match are returned for reporting, and the rest are written.
     *
     * @param  Field  $field  The host `entries` field
     * @param  mixed  $value  The WordPress value
     * @param  array<string, string>  $brandTerms  The term names, keyed by slug
     * @return array{value: string|list<string>|null, writable: bool, unmatched: list<array{slug: string, name: string|null, reason: string}>} The host value (null when nothing matched), whether WordPress's value has a form the field can hold, and the slugs left out
     */
    private function references(
        Field $field,
        mixed $value,
        array $brandTerms
    ): array {
        $slugs = \is_string($value) ? [$value] : $value;

        // Only a slug, or a list of them, is a value the field can be filled from
        if (! \is_array($slugs) || ! \array_is_list($slugs) || \array_filter($slugs, static fn (mixed $slug): bool => ! \is_string($slug)) !== []) {
            return ['value' => null, 'writable' => false, 'unmatched' => []];
        }

        $single = $field->get('max_items') === 1;

        // A field holding one entry cannot take several
        if ($single && \count($slugs) > 1) {
            return ['value' => null, 'writable' => false, 'unmatched' => []];
        }

        $ids = [];
        $unmatched = [];

        /** @var list<string> $slugs */
        foreach ($slugs as $slug) {
            $match = $this->brands->match($slug, $brandTerms);

            if ($match['id'] === null) {
                // An unmatched slug always carries its reason; the cast only narrows the type
                // @pest-mutate-ignore: RemoveStringCast
                $unmatched[] = ['slug' => $slug, 'name' => $match['name'], 'reason' => (string) $match['reason']];

                continue;
            }

            $ids[] = $match['id'];
        }

        $ids = \array_values(\array_unique($ids));

        return [
            'value' => $ids === [] ? null : ($single ? $ids[0] : $ids),
            'writable' => true,
            'unmatched' => $unmatched,
        ];
    }
}
