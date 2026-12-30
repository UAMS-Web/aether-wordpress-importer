<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Keeps, when an entry is imported again, the links that only the other entry's WordPress post names (#1283).
 *
 * The site stores a Find-a-Doc link on both entries, and saving one of them brings the other in line. WordPress
 * can name the link on one post alone, so an overwrite holding only the links of its own post would take the
 * rest off both entries. Each imported entry therefore stores the post IDs its own post names, by field. A link
 * the new export does not name stays while the other entry's stored list names it, and goes otherwise, so one
 * removed in WordPress is still removed here.
 */
final class SharedRelationships
{
    /**
     * The entry key holding the post IDs the entry's own post names, by field.
     */
    public const string KEY = 'wordpress_relationships';

    /**
     * The pairs of fields the site keeps in line, each as its two `collection.field` names.
     *
     * They match the relationships the site registers. A pair naming one field twice links entries of one
     * collection to each other through that field.
     *
     * @var list<array{string, string}>
     */
    public const array PAIRS = [
        ['people.clinical_locations', 'clinical_locations.physician_locations'],
        ['people.expertise', 'clinical_expertise.clinical_providers'],
        ['people.conditions', 'clinical_conditions.clinical_providers'],
        ['people.treatments', 'clinical_services.clinical_providers'],
        ['people.clinical_resources', 'clinical_resources.clinical_providers'],
        ['clinical_expertise.clinical_locations', 'clinical_locations.expertise'],
        ['clinical_expertise.clinical_conditions', 'clinical_conditions.clinical_expertise'],
        ['clinical_expertise.clinical_services', 'clinical_services.clinical_expertise'],
        ['clinical_expertise.clinical_resources', 'clinical_resources.clinical_expertise'],
        ['clinical_locations.conditions', 'clinical_conditions.clinical_locations'],
        ['clinical_locations.treatments', 'clinical_services.clinical_locations'],
        ['clinical_locations.clinical_resources', 'clinical_resources.clinical_locations'],
        ['clinical_conditions.clinical_resources', 'clinical_resources.clinical_conditions'],
        ['clinical_services.clinical_resources', 'clinical_resources.clinical_services'],
        ['clinical_conditions.schema_primary_prevention', 'clinical_services.schema_primary_prevention'],
        ['clinical_conditions.schema_secondary_prevention', 'clinical_services.schema_secondary_prevention'],
        ['clinical_conditions.schema_possible_treatment', 'clinical_services.schema_treated_medical_condition'],
        ['clinical_conditions.schema_typical_test', 'clinical_services.schema_used_to_diagnose'],
        ['clinical_expertise.clinical_expertise_related', 'clinical_expertise.clinical_expertise_related'],
        ['clinical_resources.clinical_resources', 'clinical_resources.clinical_resources'],
        ['clinical_services.schema_duplicate_therapy', 'clinical_services.schema_duplicate_therapy'],
    ];

    /**
     * Build the data that stores the post IDs a post names.
     *
     * A post naming none stores an empty list, which tells it from an entry imported before the list was kept.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  array<string, array{field: string, collection: string}>  $relationships  Each link: its meta key, as its entry field and target collection
     * @return array{wordpress_relationships: array<string, list<int>>} The data
     */
    public static function stamp(
        array $meta,
        array $relationships
    ): array {
        $named = [];

        foreach ($relationships as $key => ['field' => $field]) {
            $value = \trim($meta[$key] ?? '');

            // One bare ID, or a serialized list; the relationship mapper reports a value that is neither
            $ids = \ctype_digit($value) ? [$value] : ($value === '' ? [] : StoredValue::unserialize($value));

            foreach (\is_array($ids) ? $ids : [] as $id) {
                $id = \is_int($id) || \is_string($id) ? WordPressSource::id($id) : null;

                if ($id !== null && ! \in_array($id, $named[$field] ?? [], true)) {
                    $named[$field][] = $id;
                }
            }
        }

        return [self::KEY => $named];
    }

    /**
     * Give the data of an overwrite the saved links that the other entry's post names.
     *
     * @param  string  $collection  The collection of the entry
     * @param  array<int|string, mixed>  $data  The data the import writes
     * @param  Entry  $overwritten  The entry as it was
     * @return array<int|string, mixed> The data
     */
    public static function keep(
        string $collection,
        array $data,
        Entry $overwritten
    ): array {
        $source = WordPressSource::read($data[WordPressSource::KEY] ?? null);
        $named = $data[self::KEY] ?? null;

        // Only an item that says what its own post names can be told from the other side
        if ($source === null || ! \is_array($named)) {
            return $data;
        }

        $before = $overwritten->get(self::KEY);

        foreach (self::fields($collection) as $field => $otherField) {
            $namedBefore = \is_array($before) ? $before[$field] ?? null : null;
            $links = self::ids($data[$field] ?? null);
            $kept = $links;

            foreach (\array_diff(self::ids($overwritten->get($field)), $links) as $id) {
                if (self::isNamedBy($id, $otherField, $source, isset($named[$field]) ? null : $namedBefore ?? [])) {
                    $kept[] = $id;
                }
            }

            if ($kept !== $links) {
                $data[$field] = $kept;
            }
        }

        return $data;
    }

    /**
     * List the shared fields of a collection, each with the field it is kept in line with.
     *
     * @param  string  $collection  The collection
     * @return array<string, string> The other entry's field, by the field of the collection
     */
    private static function fields(
        string $collection
    ): array {
        $fields = [];

        foreach (self::PAIRS as [$one, $other]) {
            foreach ([[$one, $other], [$other, $one]] as [$here, $there]) {
                [$owner, $field] = \explode('.', $here);

                if ($owner === $collection) {
                    $fields[$field] = \explode('.', $there)[1];
                }
            }
        }

        return $fields;
    }

    /**
     * Tell whether a linked entry's own post names the post being imported.
     *
     * An entry imported before the list was kept cannot say. Its link is kept only where the post being imported
     * names nothing in the field, and did not name that entry's post the last time either.
     *
     * @param  string  $id  The linked entry's ID
     * @param  string  $field  The linked entry's field
     * @param  array{site: string, id: int, type: string}  $source  The post being imported
     * @param  mixed  $namedBefore  The post IDs the imported post named last time, or null when it names some now
     * @return bool Whether it does
     */
    private static function isNamedBy(
        string $id,
        string $field,
        array $source,
        mixed $namedBefore
    ): bool {
        $entry = EntryFacade::find($id);

        if (! $entry instanceof Entry) {
            return false;
        }

        $named = $entry->get(self::KEY);
        $other = WordPressSource::read($entry->get(WordPressSource::KEY));

        if (! \is_array($named)) {
            return \is_array($namedBefore) && ! \in_array($other['id'] ?? null, $namedBefore, true);
        }

        $ids = $named[$field] ?? null;

        // Post IDs mean the same post only within one source site
        return ($other['site'] ?? null) === $source['site'] && \is_array($ids) && \in_array($source['id'], $ids, true);
    }

    /**
     * Read the entry IDs a field holds.
     *
     * @param  mixed  $value  The field's value
     * @return list<string> The IDs
     */
    private static function ids(
        mixed $value
    ): array {
        return \array_values(\array_filter(\is_array($value) ? $value : [$value], \is_string(...)));
    }
}
