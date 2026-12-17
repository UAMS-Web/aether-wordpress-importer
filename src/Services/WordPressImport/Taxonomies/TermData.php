<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Taxonomies;

use Illuminate\Support\Collection;
use Statamic\Taxonomies\Term;

/**
 * Replaces what an existing term holds with what the import writes (#819).
 *
 * An overwrite keeps the term, and so its id and every reference to it, and replaces its
 * data. A value added by hand does not survive, in the default site or in any other.
 */
final class TermData
{
    /**
     * The keys the Control Panel writes to record an edit, which are not part of the content.
     *
     * @var list<string>
     */
    private const array EDIT_RECORD = ['updated_at', 'updated_by'];

    /**
     * Replace a term's data, without saving it.
     *
     * @param  Term  $term  The existing term
     * @param  array<string, mixed>  $data  Everything the import writes to the term
     * @return bool Whether the term held anything else, and so needs saving
     */
    public static function replace(Term $term, array $data): bool
    {
        $default = $term->defaultLocale();
        $localizations = $term->localizations();
        $changed = false;

        // Every term answers a collection of its sites; the type test is for the analyzer
        // @pest-mutate-ignore: InstanceOfToTrue
        foreach ($localizations instanceof Collection ? $localizations->keys() : [] as $site) {
            $new = $site === $default ? $data : [];

            if (self::sorted($term->dataForLocale($site)) === self::sorted(new Collection($new))) {
                continue;
            }

            $term->dataForLocale($site, $new);
            $changed = true;
        }

        // A term read from its file holds its blueprint beside its data as well, and saves that one
        if ($changed && \is_string($data['blueprint'] ?? null)) {
            $term->blueprint($data['blueprint']);
        }

        return $changed;
    }

    /**
     * A site's data ready to compare: without the edit record, and in key order.
     *
     * @param  mixed  $data  The data Statamic answers for the site
     * @return array<mixed> The data
     */
    private static function sorted(mixed $data): array
    {
        // Every site answers a collection; the type test is for the analyzer
        // @pest-mutate-ignore: InstanceOfToTrue
        $values = $data instanceof Collection ? $data->except(self::EDIT_RECORD)->all() : [];

        // The order the keys are stored in says nothing about the values
        \ksort($values);

        return $values;
    }
}
