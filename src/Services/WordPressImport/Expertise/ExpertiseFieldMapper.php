<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Expertise;

use Closure;
use Illuminate\Support\Str;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\FindADocSchemaTypeComposer;

/**
 * Maps a WordPress Find-a-Doc area of expertise's values onto the `clinical_expertise` blueprint (wordpress-importer#6).
 *
 * The field map is the one recorded on #6 from the blueprint normalization
 * (`UAMS-Web/uams-statamic-archive#800`).
 *
 * - The post excerpt becomes `excerpt`. When it is blank, the short description
 *   WordPress cached in `expertise_selected_post_excerpt` is used instead and noted,
 *   because `excerpt` is required and the page-header intro it may come from is not
 *   imported.
 * - Each `expertise_alternate_names` row's text becomes an `alternate_name` row, and
 *   each `schema_sameas` row's URL a `same_as` row, as written.
 * - `expertise_youtube_link` becomes `video_url`, and `expertise_podcast_name`
 *   becomes `podcast_topic_name_uams_health_talk`.
 * - Each relationship section's feature-page overrides keep their own fields, with
 *   `short_desc` renamed to `excerpt`: the intro and short description as written,
 *   and the `short_desc_query` switch, `0` or `1`, as a boolean.
 * - Each `expertise_cta` row's `cta_bar_*` values are returned for the creator to
 *   build a CTA bar from. A button link WordPress did not store as a readable ACF link
 *   is left out of its row and reported, since the CTA builder would read it as no
 *   link at all.
 *
 * - `_thumbnail_id` and each section's `fpage_featured_image` are returned as attachment
 *   ids for the creator to import, into `featured_image_16_9` and the section's
 *   `fpage_featured_image`. An id that is not digits is left out and reported.
 * - `schema_medicalspecialty_multiple` and `schema_medicinesystem` become the member
 *   lists `schema_medical_specialty` and `schema_medicine_system`, composed by
 *   `FindADocSchemaTypeComposer::members()`. An explicit "None" writes null, clearing
 *   a saved value on a rerun; a name that is not a schema.org name is reported.
 *
 * The six relationships and the clinical specializations (`schema_nucc_multiple`) are
 * left to the creator, which resolves them to entries. The medical codes are not
 * imported, as decided on #6, and are reported when present. Not written yet, and
 * reported when present so nothing goes missing unnoticed: the two sub-menu options
 * (`hide_sub_areas_of_expertise`, `hide_from_sub_menu`), which the recorded field map
 * does not place. `expertise_type`, `expertise_brandorg`
 * and `expertise_medical_terms` are dropped by that map and are not read. A value the field does not accept is left
 * out and reported; a value imported as written but worth an editor's check is
 * noted. An empty value is not written.
 */
final class ExpertiseFieldMapper
{
    /**
     * The longest excerpt an `excerpt` field accepts.
     */
    public const int EXCERPT_LIMIT = 160;

    /**
     * The longest intro a feature-page intro field accepts.
     */
    public const int INTRO_LIMIT = 117;

    /**
     * Each relationship section with the full set of feature-page overrides: its
     * WordPress prefix and its Statamic prefix.
     *
     * @var array<string, string>
     */
    public const array SECTIONS = [
        'expertise_providers' => 'clinical_providers',
        'expertise_locations' => 'clinical_locations',
        'expertise_descendant' => 'clinical_expertise_descendant',
        'expertise_associated' => 'clinical_expertise_related',
        'expertise_clinical_resources' => 'clinical_resources',
    ];

    /**
     * Each feature-page intro outside those sections: the WordPress key and the Statamic field.
     *
     * @var array<string, string>
     */
    // PCOV records no line for a constant's value, so the mutation plugin never runs these
    // items' mutants; ExpertiseFieldMapperTest pins the whole array, and removing an item by
    // hand fails it
    // @pest-mutate-ignore: RemoveArrayItem
    public const array INTROS = [
        'expertise_condition_treatment_fpage_intro' => 'clinical_conditions_services_fpage_intro',
        'expertise_conditions_fpage_intro' => 'clinical_conditions_fpage_intro',
        'expertise_treatments_fpage_intro' => 'clinical_services_fpage_intro',
    ];

    /**
     * Each value not written yet: the WordPress key and what it holds.
     *
     * @var array<string, string>
     */
    // PCOV records no line for a constant's value, so the mutation plugin never runs these
    // items' mutants; ExpertiseFieldMapperTest pins the whole array, and removing an item by
    // hand fails it
    // @pest-mutate-ignore: RemoveArrayItem
    public const array NOT_YET = [
        'hide_sub_areas_of_expertise' => 'the hide sub-areas option, which the field map does not place',
        'hide_from_sub_menu' => 'the hide from sub-menu option, which the field map does not place',
    ];

    /**
     * The values each CTA bar row stores, after its `expertise_cta_{row}_` prefix.
     *
     * @var list<string>
     */
    public const array CTA_FIELDS = [
        'cta_bar_heading',
        'cta_bar_body',
        'cta_bar_action_type',
        'cta_bar_button_text',
        'cta_bar_button_url',
        'cta_bar_button_description',
        'cta_bar_phone_prepend',
        'cta_bar_phone',
    ];

    /**
     * Each schema.org enumeration member list: the WordPress key and the Statamic field.
     *
     * @var array<string, string>
     */
    public const array MEMBERS = [
        'schema_medicalspecialty_multiple' => 'schema_medical_specialty',
        'schema_medicinesystem' => 'schema_medicine_system',
    ];

    /**
     * Makes each row's id.
     */
    private readonly Closure $rowId;

    /**
     * Every entry field `map()` can write, and every image field it hands the creator (#1187).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so the
     * creator writes each of these on every import, `null` where `map()` produced no
     * value, and a field WordPress emptied is cleared rather than kept.
     *
     * @return list<string> The fields, in a fixed order
     */
    public static function fields(): array
    {
        $fields = ['featured_image_16_9', 'excerpt', 'alternate_name', 'same_as', 'video_url', 'podcast_topic_name_uams_health_talk'];

        // Each section's four feature-page overrides
        foreach (self::SECTIONS as $to) {
            $fields = [...$fields, "{$to}_fpage_intro", "{$to}_fpage_excerpt", "{$to}_fpage_excerpt_query", "{$to}_fpage_featured_image"];
        }

        return [...$fields, ...array_values(self::INTROS), ...array_values(self::MEMBERS)];
    }

    /**
     * Create the mapper.
     *
     * @param  ?Closure  $rowId  Makes each row's id; a random 8-character id when null
     * @param  FindADocSchemaTypeComposer  $schemaType  Composes the member lists
     */
    public function __construct(
        ?Closure $rowId = null,
        private readonly FindADocSchemaTypeComposer $schemaType = new FindADocSchemaTypeComposer
    ) {
        $this->rowId = $rowId ?? static fn (): string => Str::random(8);
    }

    /**
     * Map an area of expertise's values.
     *
     * @param  array<string, string>  $meta  The area's postmeta, one value per key
     * @param  string  $excerpt  The post excerpt
     * @return array{data: array<string, mixed>, images: array<string, string>, ctas: list<array<string, string>>, unreadable: list<string>, notes: list<string>} The entry data, each image field's attachment id, each CTA bar row's values, a description of each value left out, and of each value to check
     */
    public function map(
        array $meta,
        string $excerpt = ''
    ): array {
        $data = [];
        $images = [];
        $unreadable = [];
        $notes = [];

        // The featured image, for the creator to import
        $this->image($images, $unreadable, $meta, '_thumbnail_id', 'featured_image_16_9');

        // The excerpt, or WordPress's cached short description when it is blank
        $description = trim(strip_tags($excerpt));

        if ($description === '') {
            $description = trim(strip_tags($meta['expertise_selected_post_excerpt'] ?? ''));

            if ($description !== '') {
                $notes[] = 'excerpt: the post excerpt is blank, so expertise_selected_post_excerpt is used';
            }
        }

        $this->text($data, $notes, 'excerpt', $description, self::EXCERPT_LIMIT);

        // One alternate name row per non-empty row text
        $rows = [];

        foreach ($this->rowIndexes($meta, 'expertise_alternate_names') as $row) {
            $name = trim($meta["expertise_alternate_names_{$row}_text"] ?? '');

            if ($name !== '') {
                $rows[] = ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, 'text' => $name];
            }
        }

        if ($rows !== []) {
            $data['alternate_name'] = $rows;
        }

        // One same-as row per non-empty row URL
        $rows = [];

        foreach ($this->rowIndexes($meta, 'schema_sameas') as $row) {
            $url = trim($meta["schema_sameas_{$row}_schema_sameas_url"] ?? '');

            if ($url !== '') {
                $rows[] = ['id' => ($this->rowId)(), 'type' => 'new_set', 'enabled' => true, 'url' => $url];
            }
        }

        if ($rows !== []) {
            $data['same_as'] = $rows;
        }

        // The video URL and the podcast topic, as written
        $this->text($data, $notes, 'video_url', trim($meta['expertise_youtube_link'] ?? ''));
        $this->text($data, $notes, 'podcast_topic_name_uams_health_talk', trim($meta['expertise_podcast_name'] ?? ''));

        // Each section's feature-page overrides, kept apart per section
        foreach (self::SECTIONS as $from => $to) {
            $this->text($data, $notes, "{$to}_fpage_intro", trim($meta["{$from}_fpage_intro"] ?? ''), self::INTRO_LIMIT);
            $this->text($data, $notes, "{$to}_fpage_excerpt", trim($meta["{$from}_fpage_short_desc"] ?? ''), self::EXCERPT_LIMIT);

            // The switch: WordPress keeps 0 for no and 1 for yes
            $query = trim($meta["{$from}_fpage_short_desc_query"] ?? '');

            if ($query === '0' || $query === '1') {
                $data["{$to}_fpage_excerpt_query"] = $query === '1';
            } elseif ($query !== '') {
                $unreadable[] = "{$from}_fpage_short_desc_query: '{$query}' is not 0 or 1";
            }

            // The section's image, for the creator to import
            $this->image($images, $unreadable, $meta, "{$from}_fpage_featured_image", "{$to}_fpage_featured_image");
        }

        foreach (self::INTROS as $from => $to) {
            $this->text($data, $notes, $to, trim($meta[$from] ?? ''), self::INTRO_LIMIT);
        }

        // Each CTA bar row's values, for the creator to build the bar from
        $ctas = [];

        foreach ($this->rowIndexes($meta, 'expertise_cta') as $row) {
            $values = [];

            foreach (self::CTA_FIELDS as $field) {
                $value = $meta["expertise_cta_{$row}_{$field}"] ?? '';

                if (trim($value) !== '') {
                    $values[$field] = $value;
                }
            }

            // A link the CTA builder cannot read is left out and reported
            if (isset($values['cta_bar_button_url']) && ! $this->readableLink($values['cta_bar_button_url'])) {
                $unreadable[] = "expertise_cta row {$row}: cta_bar_button_url is not a readable link";
                unset($values['cta_bar_button_url']);
            }

            if ($values !== []) {
                $ctas[] = $values;
            }
        }

        // Each member list; an explicit "None" clears the field, nothing stored leaves it out
        foreach (self::MEMBERS as $key => $field) {
            $members = $this->schemaType->members($meta, $key);
            $unreadable = [...$unreadable, ...$members['unreadable']];

            if ($members['value'] !== []) {
                $data[$field] = $members['value'];
            }
        }

        // The medical codes are not imported: no area of expertise on uamshealth.com has one
        $codes = trim($meta['schema_medicalcode'] ?? '');

        if ($codes !== '' && $codes !== '0') {
            $unreadable[] = 'schema_medicalcode: the medical codes are not imported, as no area of expertise is expected to carry one';
        }

        // The values this version does not write yet
        foreach (self::NOT_YET as $key => $holds) {
            $value = trim($meta[$key] ?? '');

            if ($value !== '' && $value !== '0') {
                $unreadable[] = "{$key}: no importer for {$holds} yet";
            }
        }

        return ['data' => $data, 'images' => $images, 'ctas' => $ctas, 'unreadable' => $unreadable, 'notes' => $notes];
    }

    /**
     * Record an image field's attachment id, reporting one that is not digits.
     *
     * @param  array<string, string>  $images  Each image field's attachment id
     * @param  list<string>  $unreadable  The values left out
     * @param  array<string, string>  $meta  The area's postmeta, one value per key
     * @param  string  $key  The WordPress key
     * @param  string  $field  The Statamic field
     */
    private function image(
        array &$images,
        array &$unreadable,
        array $meta,
        string $key,
        string $field
    ): void {
        $id = trim($meta[$key] ?? '');

        // No image is stored as empty or 0
        if ($id === '' || $id === '0') {
            return;
        }

        if (! ctype_digit($id)) {
            $unreadable[] = "{$key}: '{$id}' is not an attachment id";

            return;
        }

        $images[$field] = $id;
    }

    /**
     * Whether a stored button link is an ACF link array with a URL.
     *
     * @param  string  $value  The stored value
     * @return bool True when it unserializes to an array with a non-empty `url`
     */
    private function readableLink(
        string $value
    ): bool {
        // ACF stores a link as a serialized array, so anything else is not one
        if (! str_starts_with(trim($value), 'a:')) {
            // Only a string starting `a:` unserializes to an array, so without this return the
            // unserialize below still answers false; it only spares unserializing the value
            // @pest-mutate-ignore: RemoveEarlyReturn
            return false;
        }

        // Objects are never allowed; a malformed array reads as false and is reported
        $link = @unserialize(trim($value), ['allowed_classes' => false]);

        return \is_array($link) && \is_string($link['url'] ?? null) && trim($link['url']) !== '';
    }

    /**
     * Write a non-empty text value, noting one longer than its field's limit.
     *
     * @param  array<string, mixed>  $data  The entry data
     * @param  list<string>  $notes  The values to check
     * @param  string  $field  The Statamic field
     * @param  string  $value  The trimmed value
     * @param  ?int  $limit  The field's character limit, or null for none
     */
    private function text(
        array &$data,
        array &$notes,
        string $field,
        string $value,
        ?int $limit = null
    ): void {
        // An empty value writes nothing
        if ($value === '') {
            return;
        }

        $data[$field] = $value;

        // A value past the limit is imported whole and noted for an editor
        if ($limit !== null && mb_strlen($value) > $limit) {
            $notes[] = "{$field}: longer than {$limit} characters (".mb_strlen($value).')';
        }
    }

    /**
     * The row indexes a WordPress repeater stores, from its row count.
     *
     * @param  array<string, string>  $meta  The area's postmeta, one value per key
     * @param  string  $repeater  The repeater's key
     * @return list<int> The indexes, from 0; none when the count is not digits
     */
    private function rowIndexes(
        array $meta,
        string $repeater
    ): array {
        $count = $meta[$repeater] ?? '0';

        // A count that is not digits reads no rows
        if (! ctype_digit($count)) {
            return [];
        }

        // A string of digits compares as the number it holds
        // @pest-mutate-ignore: RemoveIntegerCast
        $total = (int) $count;

        // A hand-written loop bound could only be mutated into an endless loop
        return $total > 0 ? range(0, $total - 1) : [];
    }
}
