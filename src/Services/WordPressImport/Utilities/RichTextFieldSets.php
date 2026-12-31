<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Illuminate\Support\Collection as SetCollection;
use Statamic\Facades\Collection;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;

/**
 * Keeps a Bard field to the sets it declares (#1342).
 *
 * Statamic numbers the sets of a Bard field only when the field declares sets, and
 * its set node reads that number. A set stored in a field with none therefore ends
 * the page that shows the field in a server error.
 */
final class RichTextFieldSets
{
    /**
     * The attributes of an opening tag, a quoted `>` included.
     */
    private const string ATTRIBUTES = '(?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*+)?+';

    /**
     * The sets a Bard field of an entry blueprint declares.
     *
     * Only a field at the top of the blueprint is read. A rich-text field in a
     * replicator row, named by a dotted path, counts as declaring none.
     *
     * @param  string  $collection  The collection handle
     * @param  string  $blueprint  The entry blueprint handle
     * @param  string  $field  The field handle
     * @return list<array-key> The set handles; none when the host has no such Bard field
     */
    public static function declaredBy(
        string $collection,
        string $blueprint,
        string $field
    ): array {
        $entryBlueprint = Collection::findByHandle($collection)?->entryBlueprint($blueprint);
        $blueprintField = $entryBlueprint instanceof Blueprint ? $entryBlueprint->field($field) : null;
        $fieldtype = $blueprintField instanceof Field ? $blueprintField->fieldtype() : null;

        if (! $fieldtype instanceof Bard) {
            return [];
        }

        // Statamic flattens the set groups, and reads the older ungrouped form as well
        $sets = $fieldtype->flattenedSetsConfig();

        // Statamic declares no return type and always answers a collection, so no test sees another
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: InstanceOfToTrue
        return $sets instanceof SetCollection ? array_keys($sets->all()) : [];
    }

    /**
     * How many tables the HTML holds, a nested one counted as well.
     *
     * @param  string  $html  The HTML
     * @return int The number of tables
     */
    public static function countTables(
        string $html
    ): int {
        // Only a pattern that cannot be compiled answers false, so the cast is for the declared type
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: RemoveIntegerCast
        return (int) preg_match_all('~<table(?=[\s>])~i', $html);
    }

    /**
     * Writes each table as its cells, one paragraph per cell, in reading order.
     *
     * A cell may hold paragraphs and lists of its own. The converter ends the cell's
     * paragraph ahead of each, as a browser does, so they stay what they are.
     *
     * @param  string  $html  The HTML
     * @return string The HTML without tables
     */
    public static function withoutTables(
        string $html
    ): string {
        if (self::countTables($html) === 0) {
            return $html;
        }

        // Each cell, and the caption, becomes a paragraph
        $cells = preg_replace(
            ['~<(?:td|th|caption)'.self::ATTRIBUTES.'>~i', '~</(?:td|th|caption)\s*>~i'],
            ["\n\n<p>", "</p>\n\n"],
            $html
        );

        // The table's other tags go, and the block's comments, which would have the block converted to a set.
        // A failed match keeps the HTML as it is, and withoutOtherSets() then removes the table
        return preg_replace(
            ['~</?(?:table|thead|tbody|tfoot|tr|colgroup|col)'.self::ATTRIBUTES.'>~i', '~<!--\s*/?wp:table(?:\s.*?)?-->~s'],
            '',
            $cells ?? $html
        ) ?? $html;
    }

    /**
     * Removes the sets a field does not declare from converted content, and names each one.
     *
     * @param  array<int|string, mixed>  $content  The Bard content
     * @param  list<array-key>  $declared  The sets the field declares
     * @return array{content: list<mixed>, removed: list<string>} The content the field can hold, and what each removed set was
     */
    public static function withoutOtherSets(
        array $content,
        array $declared
    ): array {
        $kept = [];
        $removed = [];

        // A set is valid only at the top of the content, so only that level holds any
        foreach ($content as $node) {
            $values = \is_array($node) && ($node['type'] ?? null) === 'set' ? self::values($node) : null;

            if ($values === null || \in_array($values['type'] ?? null, $declared, true)) {
                $kept[] = $node;

                continue;
            }

            $removed[] = self::describe($values);
        }

        return ['content' => $kept, 'removed' => $removed];
    }

    /**
     * Reads a set's values.
     *
     * @param  array<array-key, mixed>  $set  The set
     * @return array<array-key, mixed> The values, empty when the set holds none
     */
    private static function values(
        array $set
    ): array {
        $attributes = $set['attrs'] ?? null;
        $values = \is_array($attributes) ? ($attributes['values'] ?? null) : null;

        return \is_array($values) ? $values : [];
    }

    /**
     * Says what a set was, so an editor can find it in WordPress.
     *
     * @param  array<array-key, mixed>  $values  The set's values
     * @return string The image and its caption, or the type of any other set
     */
    private static function describe(
        array $values
    ): string {
        $text = static fn (string $key): string => \is_string($values[$key] ?? null) ? trim($values[$key]) : '';
        $type = $text('type');

        if ($type !== 'image') {
            return $type === '' ? 'a set with no type' : "a '{$type}' set";
        }

        $image = $text('image');
        $caption = trim(strip_tags($text('caption')));

        return ($image === '' ? 'an image with no file' : "the image '{$image}'")
            .($caption === '' ? '' : " with the caption '{$caption}'");
    }
}
