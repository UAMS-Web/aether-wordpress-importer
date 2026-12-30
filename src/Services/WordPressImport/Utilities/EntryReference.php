<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * The two forms an entry link is saved in (#1284).
 *
 * Bard text and table cells take `statamic://entry::<id>`, with any query and fragment after it. A Statamic Link
 * field looks up an entry only when its value starts with `entry::`, and takes everything after that as the id, so
 * it prints the first form as it is and finds no entry for an id with a fragment.
 */
final class EntryReference
{
    /**
     * How an entry link in text starts, before the id.
     */
    public const string TEXT = 'statamic://entry::';

    /**
     * How an entry link in a Link field starts, before the id.
     */
    public const string LINK_FIELD = 'entry::';

    /**
     * The handles of the Link fields the importer writes an address to.
     *
     * @var list<string>
     */
    private const array LINK_FIELDS = ['button_url', 'more_button_url', 'url', 'logo_link'];

    /**
     * Whether a field is a Link field.
     *
     * @param  int|string  $handle  The field's handle, or its position in a list
     * @return bool True for a Link field
     */
    public static function isLinkField(
        int|string $handle
    ): bool {
        // Handles are strings, and no position in a list reads as one of them
        return \in_array((string) $handle, self::LINK_FIELDS, true);
    }

    /**
     * What a Link field holds for a converted address.
     *
     * An entry link with a query or a fragment cannot be held, so the WordPress address stays, and is reported.
     *
     * @param  string  $converted  The converted address, which may be an entry link in the form for text
     * @param  string  $address  The WordPress address it was converted from
     * @return string The value for the field
     */
    public static function forLinkField(
        string $converted,
        string $address
    ): string {
        if (! \str_starts_with($converted, self::TEXT)) {
            return $converted;
        }

        if (\strpbrk($converted, '?#') !== false) {
            ImportWarningManager::addWarning('content', 'link_field_address_kept', [
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'url' => $address,
                'consequence' => 'the page is imported, but a button cannot link to an entry with a query or fragment, so it keeps the WordPress address',
            ]);

            return $address;
        }

        return self::LINK_FIELD.\substr($converted, \strlen(self::TEXT));
    }
}
