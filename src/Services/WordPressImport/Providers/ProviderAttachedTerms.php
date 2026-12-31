<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers;

use Closure;

/**
 * Fills a provider's empty term fields from the terms attached to the post (#1333).
 *
 * The Find-a-Doc plugin sets `load_terms` on these fields, so WordPress shows the attached
 * terms even when the field's postmeta is absent. Most providers' associations and boards are
 * stored that way only. A field with a stored value keeps it, in the order an editor chose.
 *
 * The plugin's other provider term fields have `load_terms` off: WordPress shows only their
 * postmeta, so terms attached for them are not read. `physician_portal` has it on, but the
 * import does not read that field.
 */
final class ProviderAttachedTerms
{
    /**
     * The fields WordPress reads from the attached terms: each meta key, as its taxonomy.
     *
     * @var array<string, string>
     */
    public const array FIELDS = [
        'physician_title' => 'clinical_title',
        'physician_boards' => 'board',
        'physician_associations' => 'association',
        'physician_recognitions' => 'recognition',
        'physician_gmb_cat' => 'gmb_cat_provider',
    ];

    /**
     * Give each empty field the ids of its attached terms, as the postmeta would hold them.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  list<array{taxonomy: string, slug: string, name: string}>  $attached  The terms attached to the post
     * @param  Closure(string): array<array-key, array{slug: string, name: string}>  $terms  The export's terms in one taxonomy, by term id
     * @return array{meta: array<string, string>, unreadable: list<string>} The postmeta, and each attached term the export does not define
     */
    public static function fill(array $meta, array $attached, Closure $terms): array
    {
        $unreadable = [];

        foreach (self::FIELDS as $key => $taxonomy) {
            $stored = trim($meta[$key] ?? '');

            // An empty list is no value either
            if ($stored !== '' && $stored !== 'a:0:{}') {
                continue;
            }

            $ids = [];

            foreach ($attached as $term) {
                if ($term['taxonomy'] !== $taxonomy) {
                    continue;
                }

                // The post names a term by its slug, and the field by its id
                $id = array_find_key($terms($taxonomy), static fn (array $listed): bool => $listed['slug'] === $term['slug']);

                if ($id === null) {
                    $unreadable[] = "{$key}: attached term '{$term['slug']}' ({$term['name']}) is not in the export";
                } else {
                    $ids[] = (string) $id;
                }
            }

            if ($ids !== []) {
                $meta[$key] = serialize($ids);
            }
        }

        return ['meta' => $meta, 'unreadable' => $unreadable];
    }
}
