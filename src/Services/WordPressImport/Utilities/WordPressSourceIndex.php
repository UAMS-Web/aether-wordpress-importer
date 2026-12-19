<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Str;
use Statamic\Entries\Entry;
use Statamic\Stache\Indexes\Value;

/**
 * Indexes one part of the `wordpress_source` value without resolving a blueprint for each entry (#907).
 *
 * Statamic's own index asks each entry for its blueprint, to let the field's type convert the value. No blueprint
 * declares `wordpress_source`, so the answer never changes, but every entry dispatches `EntryBlueprintFound`, whose
 * listeners may rebuild the blueprint. Over the 4,387 people of a pilot import, linking one location took 190.7
 * seconds that way and 1.5 seconds this way.
 *
 * The value is read as Statamic reads it otherwise, so a localized entry still answers with its origin's value.
 */
final class WordPressSourceIndex extends Value
{
    /**
     * The indexes to register, by the column {@see WordPressSource::constrain()} queries.
     *
     * @return array<string, class-string<self>> The index class for each column
     */
    public static function columns(): array
    {
        return [
            WordPressSource::KEY.'->id' => self::class,
            WordPressSource::KEY.'->type' => self::class,
            WordPressSource::KEY.'->site' => self::class,
        ];
    }

    /**
     * Read the indexed part of one entry's value.
     *
     * @param  mixed  $item  The entry
     * @return mixed The part, or null when the entry carries no value
     */
    #[\Override]
    public function getItemValue($item): mixed
    {
        // The entries store holds only entries; the check narrows the type
        // @pest-mutate-ignore: InstanceOfToTrue
        $source = $item instanceof Entry ? $item->value(WordPressSource::KEY) : null;
        $column = $this->name();

        // An index is always named by a column; the check narrows the type
        // @pest-mutate-ignore: BooleanAndToBooleanOr
        return \is_array($source) && \is_string($column)
            ? ($source[Str::after($column, WordPressSource::KEY.'->')] ?? null)
            : null;
    }
}
