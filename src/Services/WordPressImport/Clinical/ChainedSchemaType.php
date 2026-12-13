<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

/**
 * Builds the stored value of a chained `schema_type` field (wordpress-importer#3, #4).
 *
 * A chained field stores one root-to-leaf path through schema.org types as
 * `{ value, selections }`: `selections` is the path, starting at the field's starting
 * type, and `value` is its last type. The Find-a-Doc post types record the path as one
 * or more subtype radios, each an empty value or `0` when none applies, so a path stops
 * at the first radio left blank.
 */
final class ChainedSchemaType
{
    /**
     * Compose a chained value from its starting type and the subtypes below it.
     *
     * @param  string  $root  The field's starting type, such as `MedicalCondition`
     * @param  list<string>  $subtypes  Each subtype radio's stored value, in order from the root
     * @return array{value: string, selections: list<string>} The stored value
     */
    public static function compose(
        string $root,
        array $subtypes = []
    ): array {
        $selections = [$root];

        // Follow the path down until a radio records no subtype
        foreach ($subtypes as $subtype) {
            $subtype = trim($subtype);

            if ($subtype === '' || $subtype === '0') {
                break;
            }

            $selections[] = $subtype;
        }

        return ['value' => $selections[\count($selections) - 1], 'selections' => $selections];
    }
}
