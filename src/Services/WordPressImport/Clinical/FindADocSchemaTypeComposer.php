<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

/**
 * Composes `schema_type` field values from a Find-a-Doc post's schema meta
 * (wordpress-importer#3, wordpress-importer#4).
 *
 * The Find-a-Doc field groups clone their schema fields from `group_uamswp_schema.json`.
 * A clone with `prefix_name` off stores under the schema group's own key (for treatments,
 * `schema_medicalentity_subtype_availableservice`, not `treatment_procedure_schema_*`), and
 * one with it on stores under the long key; the caller names the key either way.
 *
 * Two shapes, matching the `schema_type` fieldtype's storage:
 *
 * - **Chained**: WordPress asks one radio per level (the root type, then a subtype radio for
 *   each type that has one, each shown only when its parent type is chosen). The answers
 *   collapse into one path, `{selections: [root, ..., leaf], value: leaf}`. The walk follows
 *   only the chosen path, so an answer ACF kept for a radio it no longer shows (a test
 *   subtype on a post since moved to a procedure) is never read. `0` is WordPress's "None"
 *   ("this type is specific enough") and ends the path at the type above it, with
 *   `chain_complete: true`: the fieldtype refuses to save a path that stops above a type
 *   with subtypes unless it carries that flag, which its "Stop here" choice sets (#784). A
 *   blank radio is no answer, so a path it ends carries no flag and the Control Panel asks
 *   the editor to finish it.
 * - **Members**: a checkbox or multiple select of enumeration members, stored as a
 *   serialized list, becomes a list of member names. `0` alone is an explicit "None" and
 *   composes to null, which clears a saved value on a rerun; the fields' own "None applies"
 *   option is not enabled, so it cannot be kept as a value.
 *
 * Every name must look like a schema.org name (a capital, then letters). A value that does
 * not is left out and reported. Whether a name is one the field offers is the fieldtype's
 * to decide when the entry is next saved; this package does not carry the schema.org list.
 */
final class FindADocSchemaTypeComposer
{
    /**
     * WordPress's stored value for "None".
     */
    public const string NONE = '0';

    /**
     * What a schema.org type or enumeration member name looks like.
     */
    private const string NAME = '/^[A-Z][A-Za-z]+$/D';

    /**
     * Compose a chained `schema_type` value.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $rootKey  The meta key of the root type radio
     * @param  array<string, string>  $steps  Each type that has a subtype radio, as that radio's meta key
     * @return array{value: array{selections: list<string>, chain_complete?: true, value: string}|null, unreadable: list<string>} The value (null when no root type is chosen), and a description of each value left out
     */
    public function chained(
        array $meta,
        string $rootKey,
        array $steps
    ): array {
        $unreadable = [];
        $root = trim($meta[$rootKey] ?? '');

        if ($root === '' || $root === self::NONE) {
            return ['value' => null, 'unreadable' => $unreadable];
        }

        if (preg_match(self::NAME, $root) !== 1) {
            $unreadable[] = "{$rootKey}: '{$root}' is not a schema.org type name";

            return ['value' => null, 'unreadable' => $unreadable];
        }

        $selections = [$root];
        $type = $root;

        // Follow the chosen subtype of each type until a type has no radio, or no answer. A
        // path takes each radio at most once, so it has at most one step per radio; bounding
        // the walk by them means no changed line in it can loop forever
        foreach ($steps as $_) {
            // A type with no radio still has none on the next pass, so carrying on to the end
            // of the bound composes the same path as stopping here
            // @pest-mutate-ignore: BreakToContinue
            if (! isset($steps[$type])) {
                break;
            }

            $key = $steps[$type];
            $subtype = trim($meta[$key] ?? '');

            // Reading the same unanswered radio again finds it unanswered again, so carrying
            // on to the end of the bound composes the same path as stopping here
            // @pest-mutate-ignore: BreakToContinue
            if ($subtype === '') {
                break;
            }

            // "None" is the editor stopping here, which the fieldtype records as a complete chain
            if ($subtype === self::NONE) {
                return ['value' => ['selections' => $selections, 'chain_complete' => true, 'value' => $type], 'unreadable' => $unreadable];
            }

            if (preg_match(self::NAME, $subtype) !== 1) {
                $unreadable[] = "{$key}: '{$subtype}' is not a schema.org type name";

                break;
            }

            // ---
            // A type already on the path would walk the same radios again. Every value here
            // matched the type-name pattern, so none is numeric and a loose comparison
            // matches exactly what the strict one does
            // ---
            // @pest-mutate-ignore: TrueToFalse
            if (\in_array($subtype, $selections, true)) {
                $unreadable[] = "{$key}: '{$subtype}' is already on the path ".implode(' > ', $selections);

                break;
            }

            $selections[] = $subtype;
            $type = $subtype;
        }

        return ['value' => ['selections' => $selections, 'value' => $type], 'unreadable' => $unreadable];
    }

    /**
     * Compose a list of enumeration members.
     *
     * @param  array<string, string>  $meta  The post's postmeta, one value per key
     * @param  string  $key  The meta key of the checkbox or multiple select
     * @return array{value: list<string>|null, unreadable: list<string>} The member names (an empty list when nothing is stored, null for an explicit "None"), and a description of each value left out
     */
    public function members(
        array $meta,
        string $key
    ): array {
        $unreadable = [];
        $value = trim($meta[$key] ?? '');

        // A select saved with one choice can hold the bare value; an empty field reads as
        // one blank choice, which the loop below leaves out
        $list = preg_match('/^a:\d+:\{.*\}$/sD', $value) === 1
            ? StoredValue::unserialize($value)
            : [$value];

        if (! \is_array($list)) {
            $unreadable[] = "{$key}: '{$value}' is not a list";

            return ['value' => [], 'unreadable' => $unreadable];
        }

        // "None" on its own is an answer, not an empty field
        if (\count($list) === 1 && \in_array(reset($list), [self::NONE, 0], true)) {
            return ['value' => null, 'unreadable' => $unreadable];
        }

        $members = [];

        foreach ($list as $member) {
            // "None" beside a real choice adds nothing to it, nor does a blank one
            if (\in_array($member, [self::NONE, 0, ''], true)) {
                continue;
            }

            if (! \is_string($member) || preg_match(self::NAME, $member) !== 1) {
                $unreadable[] = "{$key}: ".var_export($member, true).' is not a schema.org member name';

                continue;
            }

            // Every member here matched the type-name pattern, so none is numeric and a
            // loose comparison matches exactly what the strict one does
            // @pest-mutate-ignore: TrueToFalse
            if (! \in_array($member, $members, true)) {
                $members[] = $member;
            }
        }

        return ['value' => $members, 'unreadable' => $unreadable];
    }
}
